<?php
/**
 * Decides which orders are registered, sends them and retries until they are delivered.
 *
 * @package EETSalesRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EETSR_Registrar {

	const RETRY_HOOK  = 'eetsr_retry';
	const HEALTH_HOOK = 'eetsr_health';
	/** The law gives 48 hours; keep trying a few days longer so a late sale still arrives. */
	const GIVE_UP_AFTER = 7 * DAY_IN_SECONDS;

	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status' ), 20, 4 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refund' ), 20, 2 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry' ) );
		add_action( self::HEALTH_HOOK, array( __CLASS__, 'health_check' ) );
		add_action( 'init', array( __CLASS__, 'schedule_health' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'show_pok' ) );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'show_pok_email' ), 20, 3 );
	}

	public static function schedule_health() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HEALTH_HOOK, array(), 'eetsr' ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HEALTH_HOOK, array(), 'eetsr' );
		}
	}

	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::RETRY_HOOK, array(), 'eetsr' );
			as_unschedule_all_actions( self::HEALTH_HOOK, array(), 'eetsr' );
		}
	}

	// Deciding ------------------------------------------------------------------------------------

	/**
	 * Whether the order's payment falls under registration according to the settings.
	 *
	 * @return true|string True, or the reason why not.
	 */
	public static function eligible( $order ) {
		$s = EETSR_Settings::all();
		if ( ! in_array( $order->get_payment_method(), $s['gateways'], true ) ) {
			return __( 'The payment method is not among those selected for registration.', 'eet-sales-registration-for-woocommerce' );
		}
		if ( $s['shipping'] ) {
			$match = false;
			foreach ( $order->get_shipping_methods() as $item ) {
				$match = $match || in_array( $item->get_method_id(), $s['shipping'], true );
			}
			if ( ! $match ) {
				return __( 'The shipping method is not among those selected for registration.', 'eet-sales-registration-for-woocommerce' );
			}
		}
		return self::registrable( $order );
	}

	/** Technical conditions that hold for manual registration too. */
	public static function registrable( $order ) {
		if ( 'CZK' !== $order->get_currency() ) {
			return __( 'Only orders in Czech crowns can be registered.', 'eet-sales-registration-for-woocommerce' );
		}
		if ( (float) $order->get_total() <= 0 ) {
			return __( 'The order total is zero.', 'eet-sales-registration-for-woocommerce' );
		}
		/**
		 * Last word on whether an order is registered. Return a string to refuse with a reason.
		 *
		 * @param true|string $allowed
		 * @param WC_Order    $order
		 */
		return apply_filters( 'eetsr_registrable', true, $order );
	}

	/** The row of the sale itself (not a refund) that counts in the current mode, if any. */
	public static function sale_row( $order_id, $verify ) {
		foreach ( EETSR_Store::for_order( $order_id ) as $row ) {
			if ( ! (int) $row->refund_id && (bool) (int) $row->verify === (bool) $verify ) {
				return $row;
			}
		}
		return null;
	}

	public static function on_status( $order_id, $from, $to, $order ) {
		$s = EETSR_Settings::all();
		if ( 'off' === $s['mode'] || '' === $s['status'] || $to !== $s['status'] || ! $order instanceof WC_Order ) {
			return;
		}
		if ( true !== self::eligible( $order ) || self::sale_row( $order_id, 'verify' === $s['mode'] ) ) {
			return;
		}
		self::register_sale( $order );
	}

	public static function on_refund( $order_id, $refund_id ) {
		$s = EETSR_Settings::all();
		if ( 'off' === $s['mode'] || 'yes' !== $s['refunds'] ) {
			return;
		}
		$verify = 'verify' === $s['mode'];
		$sale   = self::sale_row( $order_id, $verify );
		$refund = wc_get_order( $refund_id );
		if ( ! $sale || ! $refund ) {
			return; // Only money that was registered is registered back.
		}
		foreach ( EETSR_Store::for_order( $order_id ) as $row ) {
			if ( (int) $row->refund_id === (int) $refund_id ) {
				return;
			}
		}
		$amount = -1 * abs( (float) $refund->get_amount() );
		if ( 0.0 === $amount ) {
			return;
		}
		$order  = wc_get_order( $order_id );
		$number = EETSR_Message::id( $order ? $order->get_order_number() : $order_id, 25 - strlen( '-R' . $refund_id ) ) . '-R' . $refund_id;
		self::create( $order_id, (int) $refund_id, $amount, $number, $verify );
	}

	/**
	 * Registers the sale of an order now. Used by the status hook and the manual button.
	 *
	 * @return int Row id, or 0 when nothing was created.
	 */
	public static function register_sale( $order ) {
		$verify = 'verify' === EETSR_Settings::get( 'mode' );
		$number = EETSR_Message::id( $order->get_order_number(), 25 );
		if ( '' === $number ) {
			$number = (string) $order->get_id();
		}
		return self::create( $order->get_id(), 0, (float) $order->get_total(), $number, $verify );
	}

	private static function create( $order_id, $refund_id, $amount, $number, $verify ) {
		$s  = EETSR_Settings::all();
		$id = EETSR_Store::insert(
			array(
				'order_id'  => $order_id,
				'refund_id' => $refund_id,
				'amount'    => $amount,
				'number'    => $number,
				'unit'      => (int) $s['unit'],
				'register'  => $s['register'],
				'sale_time' => time(),
				'verify'    => $verify ? 1 : 0,
			)
		);
		if ( $id ) {
			self::send( $id );
		}
		return $id;
	}

	// Sending -------------------------------------------------------------------------------------

	/**
	 * Sends one row and stores the outcome.
	 *
	 * @return string Resulting status of the row.
	 */
	public static function send( $id ) {
		$row = EETSR_Store::get( $id );
		if ( ! $row || in_array( $row->status, array( EETSR_Store::SENT, EETSR_Store::VERIFIED ), true ) ) {
			return $row ? $row->status : '';
		}

		$cert = EETSR_Settings::certificate();
		$pkey = $cert ? EETSR_Settings::private_key() : '';
		$unit = (int) $row->unit ? (int) $row->unit : (int) EETSR_Settings::get( 'unit' );
		if ( ! $cert || '' === $pkey || ! $unit ) {
			$message = ! $cert || '' === $pkey
				? __( 'The certificate is missing or cannot be read. Upload it again in the settings.', 'eet-sales-registration-for-woocommerce' )
				: __( 'The registration unit number is missing in the settings.', 'eet-sales-registration-for-woocommerce' );
			return self::finish( $row, array( 'result' => 'retry', 'message' => $message ), false );
		}

		$uuid = EETSR_Message::uuid();
		$xml  = EETSR_Message::build(
			array(
				'eic'      => $cert['eic'],
				'unit'     => $unit,
				'register' => $row->register,
				'number'   => $row->number,
				'time'     => (int) $row->sale_time,
				'amount'   => (float) $row->amount,
				'first'    => 0 === (int) $row->attempts,
				'verify'   => (bool) (int) $row->verify,
				'uuid'     => $uuid,
				'sent'     => time(),
			),
			$cert['cert'],
			$pkey
		);
		if ( ! $xml ) {
			return self::finish( $row, array( 'result' => 'retry', 'message' => __( 'The message could not be signed with the stored certificate.', 'eet-sales-registration-for-woocommerce' ) ), false );
		}
		return self::finish( $row, EETSR_Client::send( $xml, (int) EETSR_Settings::get( 'timeout' ), $uuid ), true );
	}

	private static function finish( $row, array $reply, $attempted ) {
		$attempts = (int) $row->attempts + ( $attempted ? 1 : 0 );
		$data     = array(
			'attempts'   => $attempts,
			'message'    => substr( (string) ( $reply['message'] ?? '' ), 0, 255 ),
			'error_code' => $reply['code'] ?? null,
			'warnings'   => empty( $reply['warnings'] ) ? '' : wp_json_encode( $reply['warnings'] ),
			'trace'      => (string) ( $reply['trace'] ?? '' ),
			'test'       => empty( $reply['test'] ) ? 0 : 1,
		);
		$order = wc_get_order( (int) $row->order_id );

		switch ( $reply['result'] ) {
			case 'confirmed':
				$data['status']  = EETSR_Store::SENT;
				$data['pok']     = $reply['pok'];
				$data['sent_at'] = time();
				$data['message'] = '';
				/* translators: 1: amount, 2: confirmation code. */
				$note = sprintf( __( 'EET: sale of %1$s registered, confirmation code %2$s.', 'eet-sales-registration-for-woocommerce' ), EETSR_Message::amount( $row->amount ) . ' Kč', $reply['pok'] );
				break;
			case 'verified':
				$data['status']  = EETSR_Store::VERIFIED;
				$data['sent_at'] = time();
				/* translators: %s: amount. */
				$note = sprintf( __( 'EET verification mode: the message for %s was accepted. Nothing was registered.', 'eet-sales-registration-for-woocommerce' ), EETSR_Message::amount( $row->amount ) . ' Kč' );
				break;
			case 'rejected':
				$data['status'] = EETSR_Store::FAILED;
				/* translators: 1: error code, 2: error text from the tax authority. */
				$note = sprintf( __( 'EET: the tax authority rejected the sale (error %1$d: %2$s). It is not registered.', 'eet-sales-registration-for-woocommerce' ), (int) $reply['code'], $data['message'] );
				break;
			default:
				if ( time() - (int) $row->sale_time > self::GIVE_UP_AFTER ) {
					$data['status'] = EETSR_Store::FAILED;
				} else {
					$data['status'] = EETSR_Store::PENDING;
					self::schedule_retry( (int) $row->id, $attempts );
				}
				/* translators: %s: reason. */
				$note = 0 === (int) $row->attempts ? sprintf( __( 'EET: the sale could not be sent yet (%s). The plugin will keep trying.', 'eet-sales-registration-for-woocommerce' ), $data['message'] ) : '';
		}

		EETSR_Store::update( $row->id, $data );
		if ( $order && '' !== $note ) {
			$order->add_order_note( $note );
		}
		/**
		 * Fires after an attempt to register a sale.
		 *
		 * @param object $row   Row before the update.
		 * @param array  $data  New values, including 'status'.
		 * @param array  $reply Reply of the tax authority.
		 */
		do_action( 'eetsr_after_send', $row, $data, $reply );
		return $data['status'];
	}

	private static function schedule_retry( $id, $attempts ) {
		$delay = min( HOUR_IN_SECONDS, 5 * MINUTE_IN_SECONDS * max( 1, pow( 2, max( 0, $attempts - 1 ) ) ) );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( ! as_has_scheduled_action( self::RETRY_HOOK, array( $id ), 'eetsr' ) ) {
				as_schedule_single_action( time() + $delay, self::RETRY_HOOK, array( $id ), 'eetsr' );
			}
		} elseif ( ! wp_next_scheduled( self::RETRY_HOOK, array( $id ) ) ) {
			wp_schedule_single_event( time() + $delay, self::RETRY_HOOK, array( $id ) );
		}
	}

	public static function retry( $id ) {
		$row = EETSR_Store::get( $id );
		if ( $row && EETSR_Store::PENDING === $row->status ) {
			self::send( $id );
		}
	}

	// Watching ------------------------------------------------------------------------------------

	/** Problems the merchant has to know about; also shown as an admin notice. */
	public static function problems() {
		$out  = array();
		$mode = EETSR_Settings::get( 'mode' );
		if ( 'off' === $mode ) {
			return $out;
		}
		$missing = EETSR_Settings::missing();
		if ( $missing ) {
			/* translators: %s: list of missing settings. */
			$out[] = sprintf( __( 'Sales cannot be sent: %s is missing in the settings.', 'eet-sales-registration-for-woocommerce' ), implode( ', ', $missing ) );
		}
		$cert = EETSR_Settings::certificate();
		if ( $cert && $cert['valid_to'] < time() ) {
			$out[] = __( 'The certificate has expired. Download a new one in MOJE daně and upload it.', 'eet-sales-registration-for-woocommerce' );
		} elseif ( $cert && $cert['valid_to'] < time() + 30 * DAY_IN_SECONDS ) {
			/* translators: %s: date. */
			$out[] = sprintf( __( 'The certificate expires on %s. Download a new one in MOJE daně and upload it in time.', 'eet-sales-registration-for-woocommerce' ), wp_date( get_option( 'date_format' ), $cert['valid_to'] ) );
		}
		if ( $cert && '' === EETSR_Settings::private_key() ) {
			$out[] = __( 'The stored certificate cannot be decrypted (the security keys of the site have changed). Upload it again.', 'eet-sales-registration-for-woocommerce' );
		}
		$late = EETSR_Store::unsent( HOUR_IN_SECONDS );
		if ( $late ) {
			$out[] = sprintf(
				/* translators: 1: number of sales, 2: date and time of the oldest one. */
				_n( '%1$d sale has not reached the tax authority (since %2$s). The law allows 48 hours.', '%1$d sales have not reached the tax authority (the oldest since %2$s). The law allows 48 hours.', count( $late ), 'eet-sales-registration-for-woocommerce' ),
				count( $late ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $late[0]->sale_time )
			);
		}
		return $out;
	}

	public static function health_check() {
		$problems = self::problems();
		$email    = EETSR_Settings::get( 'email' );
		if ( ! $problems || ! is_email( $email ) ) {
			return;
		}
		$body = __( 'The EET plugin in your shop needs attention:', 'eet-sales-registration-for-woocommerce' ) . "\n\n- " . implode( "\n- ", $problems ) . "\n\n" . admin_url( 'admin.php?page=eetsr' ) . "\n";
		/* translators: %s: site name. */
		wp_mail( $email, sprintf( __( '[%s] EET: sales registration needs attention', 'eet-sales-registration-for-woocommerce' ), wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) ), $body );
	}

	// Customer ------------------------------------------------------------------------------------

	private static function pok_line( $order ) {
		if ( 'yes' !== EETSR_Settings::get( 'show_pok' ) || ! $order instanceof WC_Order ) {
			return '';
		}
		$row = self::sale_row( $order->get_id(), false );
		if ( ! $row || EETSR_Store::SENT !== $row->status ) {
			return '';
		}
		/* translators: %s: confirmation code. */
		return sprintf( __( 'Sale registered in EET, confirmation code: %s', 'eet-sales-registration-for-woocommerce' ), $row->pok );
	}

	public static function show_pok( $order ) {
		$line = self::pok_line( $order );
		if ( '' !== $line ) {
			echo '<p class="eetsr-pok">' . esc_html( $line ) . '</p>';
		}
	}

	public static function show_pok_email( $order, $sent_to_admin = false, $plain_text = false ) {
		$line = self::pok_line( $order );
		if ( '' !== $line ) {
			echo $plain_text ? "\n" . esc_html( $line ) . "\n" : '<p>' . esc_html( $line ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}
}
