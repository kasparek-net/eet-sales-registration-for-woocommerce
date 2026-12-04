<?php
/**
 * Admin: overview of registered sales, settings, order box, notices.
 *
 * @package EETSalesRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EETSR_Admin {

	const PAGE     = 'eetsr';
	const CAP      = 'manage_woocommerce';
	const PER_PAGE = 50;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_action( 'admin_post_eetsr_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_eetsr_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_eetsr_send', array( __CLASS__, 'handle_send' ) );
		add_action( 'admin_post_eetsr_register', array( __CLASS__, 'handle_register' ) );
		add_action( 'admin_post_eetsr_csv', array( __CLASS__, 'handle_csv' ) );
		add_action( 'admin_post_eetsr_delete_cert', array( __CLASS__, 'handle_delete_cert' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( EETSR_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy' ) );
		foreach ( array( 'manage_edit-shop_order_columns', 'manage_woocommerce_page_wc-orders_columns' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'orders_column' ), 20 );
		}
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'orders_column_cell' ), 10, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'orders_column_cell' ), 10, 2 );
	}

	public static function privacy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'EET 2.0 Sales Registration for WooCommerce',
			'<p>' . esc_html__( 'Sales paid in person are reported to the Czech Financial Administration as the law on sales registration requires. The report contains our taxpayer number, the place and time of the payment, the receipt number and the total amount. It contains no personal data of the customer.', 'eet-sales-registration-for-woocommerce' ) . '</p>'
		);
	}

	// Orders list ---------------------------------------------------------------------------------

	public static function orders_column( $columns ) {
		if ( 'off' === EETSR_Settings::get( 'mode' ) && ! array_sum( EETSR_Store::counts() ) ) {
			return $columns;
		}
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['eetsr'] = __( 'EET', 'eet-sales-registration-for-woocommerce' );
			}
		}
		return isset( $out['eetsr'] ) ? $out : $columns + array( 'eetsr' => __( 'EET', 'eet-sales-registration-for-woocommerce' ) );
	}

	public static function orders_column_cell( $column, $order ) {
		if ( 'eetsr' !== $column ) {
			return;
		}
		static $cache = array();
		$id = $order instanceof WC_Order ? $order->get_id() : (int) $order;
		if ( ! isset( $cache[ $id ] ) ) {
			$cache += EETSR_Store::for_orders( array( $id ) );
		}
		$worst = '';
		$rank  = array( EETSR_Store::VERIFIED => 1, EETSR_Store::SENT => 2, EETSR_Store::PENDING => 3, EETSR_Store::FAILED => 4 );
		foreach ( $cache[ $id ] as $row ) {
			if ( '' === $worst || $rank[ $row->status ] > $rank[ $worst ] ) {
				$worst = $row->status;
			}
		}
		if ( '' === $worst ) {
			echo '<span aria-hidden="true" style="color:#a7aaad">–</span>';
			return;
		}
		$colors = array( EETSR_Store::SENT => '#00a32a', EETSR_Store::PENDING => '#dba617', EETSR_Store::FAILED => '#d63638', EETSR_Store::VERIFIED => '#72aee6' );
		printf( '<span style="white-space:nowrap"><span aria-hidden="true" style="display:inline-block;width:8px;height:8px;border-radius:50%%;background:%s;margin-right:6px"></span>%s</span>', esc_attr( $colors[ $worst ] ), esc_html( self::statuses()[ $worst ] ) );
	}

	/** Steps of the setup with their state, in the order the merchant does them. */
	public static function checklist() {
		$s    = EETSR_Settings::all();
		$cert = EETSR_Settings::certificate();
		return array(
			array( (bool) $cert && $cert['valid_to'] > time() && '' !== EETSR_Settings::private_key(), __( 'Certificate uploaded', 'eet-sales-registration-for-woocommerce' ) ),
			array( '' !== $s['unit'], __( 'Registration unit number filled in', 'eet-sales-registration-for-woocommerce' ) ),
			array( (bool) $s['gateways'], __( 'Payment methods chosen', 'eet-sales-registration-for-woocommerce' ) ),
			array( (bool) get_option( 'eetsr_last_test' ), __( 'Connection checked', 'eet-sales-registration-for-woocommerce' ) ),
			array( 'live' === $s['mode'], __( 'Live mode switched on', 'eet-sales-registration-for-woocommerce' ) ),
		);
	}

	private static function render_checklist() {
		$steps = self::checklist();
		$done  = count( array_filter( array_column( $steps, 0 ) ) );
		if ( count( $steps ) === $done ) {
			return;
		}
		echo '<div class="card" style="max-width:900px;margin-top:16px"><h2 style="margin-top:0">';
		/* translators: 1: number of finished steps, 2: number of all steps. */
		printf( esc_html__( 'Setup: %1$d of %2$d done', 'eet-sales-registration-for-woocommerce' ), (int) $done, count( $steps ) );
		echo '</h2><ul style="margin:0">';
		foreach ( $steps as $step ) {
			printf(
				'<li style="margin-bottom:6px"><span class="dashicons %s" style="color:%s" aria-hidden="true"></span> %s<span class="screen-reader-text"> – %s</span></li>',
				$step[0] ? 'dashicons-yes-alt' : 'dashicons-marker',
				$step[0] ? '#00a32a' : '#a7aaad',
				esc_html( $step[1] ),
				esc_html( $step[0] ? __( 'done', 'eet-sales-registration-for-woocommerce' ) : __( 'to do', 'eet-sales-registration-for-woocommerce' ) )
			);
		}
		echo '</ul></div>';
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'eet-sales-registration-for-woocommerce' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'EET 2.0', 'eet-sales-registration-for-woocommerce' ), __( 'EET 2.0', 'eet-sales-registration-for-woocommerce' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function url( $tab = '', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $tab ? array( 'tab' => $tab ) : array(), $args ), admin_url( 'admin.php' ) );
	}

	private static function action_url( $action, array $args = array() ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => $action ), $args ), admin_url( 'admin-post.php' ) ), $action );
	}

	private static function guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'eet-sales-registration-for-woocommerce' ), 403 );
		}
	}

	private static function back( $tab, $code, $extra = '' ) {
		set_transient( 'eetsr_flash_' . get_current_user_id(), array( $code, $extra ), 60 );
		$ref = wp_get_referer();
		wp_safe_redirect( 'order' === $tab && $ref ? $ref : self::url( $tab ) );
		exit;
	}

	public static function statuses() {
		return array(
			EETSR_Store::SENT     => __( 'Registered', 'eet-sales-registration-for-woocommerce' ),
			EETSR_Store::PENDING  => __( 'Waiting to be sent', 'eet-sales-registration-for-woocommerce' ),
			EETSR_Store::FAILED   => __( 'Not registered', 'eet-sales-registration-for-woocommerce' ),
			EETSR_Store::VERIFIED => __( 'Verification only', 'eet-sales-registration-for-woocommerce' ),
		);
	}

	private static function time( $timestamp ) {
		return $timestamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp ) : '';
	}

	private static function money( $amount ) {
		return wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => 'CZK' ) ) );
	}

	/** Human explanation of what happened to a row. */
	private static function detail( $row ) {
		if ( EETSR_Store::SENT === $row->status ) {
			$text = $row->pok . ( (int) $row->test ? ' (' . __( 'playground, not valid', 'eet-sales-registration-for-woocommerce' ) . ')' : '' );
		} elseif ( null !== $row->error_code && (int) $row->error_code > 0 ) {
			/* translators: 1: error code, 2: error text. */
			$text = sprintf( __( 'Error %1$d: %2$s', 'eet-sales-registration-for-woocommerce' ), (int) $row->error_code, $row->message );
		} else {
			$text = (string) $row->message;
		}
		$warnings = $row->warnings ? json_decode( $row->warnings, true ) : array();
		foreach ( (array) $warnings as $code => $warning ) {
			/* translators: 1: warning code, 2: warning text. */
			$text .= ' · ' . sprintf( __( 'Warning %1$d: %2$s', 'eet-sales-registration-for-woocommerce' ), (int) $code, $warning );
		}
		return $text;
	}

	// Notices -------------------------------------------------------------------------------------

	public static function notices() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$screen = get_current_screen();
		$ours   = $screen && false !== strpos( (string) $screen->id, self::PAGE );
		$flash  = get_transient( 'eetsr_flash_' . get_current_user_id() );
		if ( $flash ) {
			delete_transient( 'eetsr_flash_' . get_current_user_id() );
			list( $code, $extra ) = $flash;
			$messages             = array(
				'saved'      => array( 'success', __( 'Settings saved.', 'eet-sales-registration-for-woocommerce' ) ),
				'cert_ok'    => array( 'success', __( 'Settings saved and the certificate was stored.', 'eet-sales-registration-for-woocommerce' ) ),
				'cert_gone'  => array( 'success', __( 'The certificate was removed.', 'eet-sales-registration-for-woocommerce' ) ),
				'cert_error' => array( 'error', __( 'Settings saved, but the certificate was not stored:', 'eet-sales-registration-for-woocommerce' ) . ' ' . $extra ),
				'test_ok'    => array( 'success', __( 'Connection works: the tax authority accepted a verification message signed with your certificate. Nothing was registered.', 'eet-sales-registration-for-woocommerce' ) . ( $extra ? ' ' . $extra : '' ) ),
				'test_error' => array( 'error', __( 'The verification message failed:', 'eet-sales-registration-for-woocommerce' ) . ' ' . $extra ),
				'sent'       => array( 'success', __( 'The sale was sent and accepted.', 'eet-sales-registration-for-woocommerce' ) ),
				'not_sent'   => array( 'error', __( 'The sale was not accepted:', 'eet-sales-registration-for-woocommerce' ) . ' ' . $extra ),
			);
			if ( isset( $messages[ $code ] ) ) {
				printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $messages[ $code ][0] ), esc_html( $messages[ $code ][1] ) );
			}
		}

		if ( ! $ours && ! ( $screen && ( 'woocommerce' === $screen->parent_base || 'dashboard' === $screen->id || 'plugins' === $screen->id ) ) ) {
			return;
		}
		foreach ( EETSR_Registrar::problems() as $problem ) {
			printf(
				'<div class="notice notice-error"><p><strong>EET 2.0:</strong> %s <a href="%s">%s</a></p></div>',
				esc_html( $problem ),
				esc_url( self::url() ),
				esc_html__( 'Open the overview', 'eet-sales-registration-for-woocommerce' )
			);
		}
	}

	// Page ----------------------------------------------------------------------------------------

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) && 'settings' === $_GET['tab'] ? 'settings' : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="wrap"><h1>' . esc_html__( 'EET 2.0 – sales registration', 'eet-sales-registration-for-woocommerce' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( array(
			'overview' => __( 'Overview', 'eet-sales-registration-for-woocommerce' ),
			'settings' => __( 'Settings', 'eet-sales-registration-for-woocommerce' ),
		) as $key => $label ) {
			printf( '<a class="nav-tab%s" href="%s">%s</a>', $tab === $key ? ' nav-tab-active' : '', esc_url( self::url( 'overview' === $key ? '' : $key ) ), esc_html( $label ) );
		}
		echo '</nav>';
		'settings' === $tab ? self::render_settings() : self::render_overview();
		echo '</div>';
	}

	private static function mode_label( $mode ) {
		$labels = array(
			'off'    => __( 'Off', 'eet-sales-registration-for-woocommerce' ),
			'verify' => __( 'Verification mode', 'eet-sales-registration-for-woocommerce' ),
			'live'   => __( 'Live', 'eet-sales-registration-for-woocommerce' ),
		);
		return $labels[ $mode ] ?? $mode;
	}

	private static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		$out    = array(
			'status' => isset( self::statuses()[ $status ] ) ? $status : '',
			'search' => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'from'   => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
			'to'     => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
		);
		foreach ( array( 'from', 'to' ) as $key ) {
			$out[ $key ] = preg_match( '/^\d{4}-\d\d-\d\d$/', $out[ $key ] ) ? $out[ $key ] : '';
		}
		// phpcs:enable
		return $out;
	}

	private static function query_args( array $f ) {
		$tz = wp_timezone();
		return array(
			'status' => $f['status'],
			'search' => $f['search'],
			'from'   => $f['from'] ? ( new DateTimeImmutable( $f['from'] . ' 00:00:00', $tz ) )->getTimestamp() : 0,
			'to'     => $f['to'] ? ( new DateTimeImmutable( $f['to'] . ' 23:59:59', $tz ) )->getTimestamp() : 0,
		);
	}

	private static function render_overview() {
		$s      = EETSR_Settings::all();
		$f      = self::filters();
		$paged  = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result = EETSR_Store::query( array_merge( self::query_args( $f ), array( 'limit' => self::PER_PAGE, 'offset' => ( $paged - 1 ) * self::PER_PAGE ) ) );
		$counts = EETSR_Store::counts();
		$labels = self::statuses();

		if ( 'off' !== $s['mode'] || ! array_sum( $counts ) ) {
			self::render_checklist();
		}
		$month = EETSR_Store::summary( ( new DateTimeImmutable( 'first day of this month 00:00:00', wp_timezone() ) )->getTimestamp() );
		echo '<p style="font-size:14px;margin:16px 0 8px">';
		/* translators: 1: number of sales, 2: amount. */
		echo esc_html( sprintf( _n( 'This month: %1$d sale registered, %2$s in total.', 'This month: %1$d sales registered, %2$s in total.', $month['count'], 'eet-sales-registration-for-woocommerce' ), $month['count'], self::money( $month['total'] ) ) ) . ' ';
		/* translators: %s: current mode. */
		printf( esc_html__( 'Mode: %s.', 'eet-sales-registration-for-woocommerce' ), '<strong>' . esc_html( self::mode_label( $s['mode'] ) ) . '</strong>' );
		if ( 'off' === $s['mode'] ) {
			echo ' ' . esc_html__( 'Nothing is sent to the tax authority.', 'eet-sales-registration-for-woocommerce' );
		} elseif ( 'verify' === $s['mode'] ) {
			echo ' ' . esc_html__( 'Messages are sent only to check that everything works; no sale is registered.', 'eet-sales-registration-for-woocommerce' );
		}
		if ( EETSR_Client::is_playground() ) {
			echo ' <strong>' . esc_html__( 'Developer playground is in use – confirmation codes are not valid.', 'eet-sales-registration-for-woocommerce' ) . '</strong>';
		}
		echo ' <a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Change in settings', 'eet-sales-registration-for-woocommerce' ) . '</a></p>';

		echo '<ul class="subsubsub">';
		$links = array( '' => __( 'All', 'eet-sales-registration-for-woocommerce' ) ) + $labels;
		$i     = 0;
		foreach ( $links as $key => $label ) {
			$n = '' === $key ? array_sum( $counts ) : ( $counts[ $key ] ?? 0 );
			printf(
				'<li><a href="%s"%s>%s <span class="count">(%d)</span></a>%s</li>',
				esc_url( self::url( '', $key ? array( 'status' => $key ) : array() ) ),
				$f['status'] === $key ? ' class="current"' : '',
				esc_html( $label ),
				(int) $n,
				++$i < count( $links ) ? ' |' : ''
			);
		}
		echo '</ul>';

		echo '<form method="get" style="clear:both;margin:8px 0"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		if ( $f['status'] ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $f['status'] ) . '">';
		}
		printf( '<label>%s <input type="date" name="from" value="%s"></label> ', esc_html__( 'From', 'eet-sales-registration-for-woocommerce' ), esc_attr( $f['from'] ) );
		printf( '<label>%s <input type="date" name="to" value="%s"></label> ', esc_html__( 'To', 'eet-sales-registration-for-woocommerce' ), esc_attr( $f['to'] ) );
		printf( '<input type="search" name="s" value="%s" placeholder="%s"> ', esc_attr( $f['search'] ), esc_attr__( 'Number or confirmation code', 'eet-sales-registration-for-woocommerce' ) );
		submit_button( __( 'Filter', 'eet-sales-registration-for-woocommerce' ), 'secondary', '', false );
		echo ' <a class="button" href="' . esc_url( self::action_url( 'eetsr_csv', array_filter( array( 'status' => $f['status'], 'from' => $f['from'], 'to' => $f['to'], 's' => $f['search'] ) ) ) ) . '">' . esc_html__( 'Export CSV', 'eet-sales-registration-for-woocommerce' ) . '</a>';
		echo '</form>';

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		foreach ( array(
			__( 'Date and time', 'eet-sales-registration-for-woocommerce' ),
			__( 'Order', 'eet-sales-registration-for-woocommerce' ),
			__( 'Receipt number', 'eet-sales-registration-for-woocommerce' ),
			__( 'Amount', 'eet-sales-registration-for-woocommerce' ),
			__( 'Status', 'eet-sales-registration-for-woocommerce' ),
			__( 'Confirmation code / reason', 'eet-sales-registration-for-woocommerce' ),
			'',
		) as $n => $th ) {
			echo '<th' . ( 5 === $n ? ' style="width:34%"' : '' ) . '>' . esc_html( $th ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $result['rows'] ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No sales yet. They appear here as soon as an order paid by a selected payment method reaches the chosen status.', 'eet-sales-registration-for-woocommerce' ) . '</td></tr>';
		}
		foreach ( $result['rows'] as $row ) {
			$order = wc_get_order( (int) $row->order_id );
			echo '<tr>';
			echo '<td>' . esc_html( self::time( $row->sale_time ) ) . '</td>';
			echo '<td>' . ( $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '#' . (int) $row->order_id ) . ( (int) $row->refund_id ? ' – ' . esc_html__( 'refund', 'eet-sales-registration-for-woocommerce' ) : '' ) . '</td>';
			echo '<td>' . esc_html( $row->number ) . '</td>';
			echo '<td>' . esc_html( self::money( $row->amount ) ) . '</td>';
			echo '<td>' . esc_html( $labels[ $row->status ] ?? $row->status ) . '</td>';
			echo '<td style="word-break:break-word">' . esc_html( self::detail( $row ) ) . '</td>';
			echo '<td>';
			if ( in_array( $row->status, array( EETSR_Store::PENDING, EETSR_Store::FAILED ), true ) ) {
				echo '<a class="button button-small" href="' . esc_url( self::action_url( 'eetsr_send', array( 'row' => (int) $row->id ) ) ) . '">' . esc_html__( 'Send again', 'eet-sales-registration-for-woocommerce' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $result['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}
	}

	private static function render_settings() {
		$s        = EETSR_Settings::all();
		$cert     = EETSR_Settings::certificate();
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$methods  = WC()->shipping() ? WC()->shipping()->get_shipping_methods() : array();

		self::render_checklist();
		echo '<div class="card" style="max-width:900px;margin-top:16px"><h2 style="margin-top:0">' . esc_html__( 'What is registered', 'eet-sales-registration-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'From 1 January 2027 the Czech tax authority must be told about every payment taken in person – cash always, and card or QR payments made face to face or in your shop. Payments made remotely are not registered: online card payments through a payment gateway, bank transfers, and cash on delivery collected by a postal service and transferred to your account.', 'eet-sales-registration-for-woocommerce' ) . '</p>';
		echo '<p>' . esc_html__( 'So an e-shop typically registers orders that customers pay when they pick them up, or pay to your own driver. Choose those payment methods below. If you are not sure whether a payment falls under registration, ask your accountant – the plugin sends what you tell it to.', 'eet-sales-registration-for-woocommerce' ) . ' <a href="https://eet.gov.cz/cs/koho-se-eet-tyka/kdo-musi-evidovat-trzby" target="_blank" rel="noopener">eet.gov.cz</a></p>';
		echo '<h3>' . esc_html__( 'Before you start', 'eet-sales-registration-for-woocommerce' ) . '</h3><ol>';
		echo '<li>' . esc_html__( 'In the MOJE daně portal (tax information box, DIS+) report your registration units – the e-shop and the shop or pick-up point where you take payments. Each unit gets a number.', 'eet-sales-registration-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'In the same portal create a cash-register certificate and download the .p12 file together with its password.', 'eet-sales-registration-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'Upload the file here, fill in the unit number and choose the payment methods.', 'eet-sales-registration-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'Press “Send a verification message”, or switch on the verification mode for a few days. When it works, switch to Live.', 'eet-sales-registration-for-woocommerce' ) . '</li>';
		echo '</ol></div>';

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="eetsr_save">';
		wp_nonce_field( 'eetsr_save' );
		echo '<table class="form-table" role="presentation">';

		echo '<tr><th scope="row">' . esc_html__( 'Mode', 'eet-sales-registration-for-woocommerce' ) . '</th><td><fieldset>';
		foreach ( array(
			'off'    => __( 'Off – nothing is sent.', 'eet-sales-registration-for-woocommerce' ),
			'verify' => __( 'Verification mode – orders are sent only as a test. The tax authority checks them and registers nothing.', 'eet-sales-registration-for-woocommerce' ),
			'live'   => __( 'Live – sales are registered.', 'eet-sales-registration-for-woocommerce' ),
		) as $key => $label ) {
			printf( '<label style="display:block;margin-bottom:6px"><input type="radio" name="eetsr[mode]" value="%s"%s> %s</label>', esc_attr( $key ), checked( $s['mode'], $key, false ), esc_html( $label ) );
		}
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Certificate', 'eet-sales-registration-for-woocommerce' ) . '</th><td>';
		if ( $cert ) {
			echo '<p><strong>' . esc_html( $cert['eic'] ) . '</strong> – ';
			/* translators: %s: date. */
			printf( esc_html__( 'valid until %s', 'eet-sales-registration-for-woocommerce' ), esc_html( wp_date( get_option( 'date_format' ), $cert['valid_to'] ) ) );
			echo ' <a href="' . esc_url( self::action_url( 'eetsr_delete_cert' ) ) . '" style="margin-left:12px;color:#b32d2e" onclick="return confirm(\'' . esc_js( __( 'Remove the certificate? Sales cannot be sent without it.', 'eet-sales-registration-for-woocommerce' ) ) . '\')">' . esc_html__( 'Remove', 'eet-sales-registration-for-woocommerce' ) . '</a></p>';
			echo '<p class="description">' . esc_html__( 'To replace it, upload a new file:', 'eet-sales-registration-for-woocommerce' ) . '</p>';
		}
		echo '<p><label>' . esc_html__( 'File (.p12)', 'eet-sales-registration-for-woocommerce' ) . '<br><input type="file" name="eetsr_cert" accept=".p12,.pfx,application/x-pkcs12"></label></p>';
		echo '<p><label>' . esc_html__( 'Password of the file', 'eet-sales-registration-for-woocommerce' ) . '<br><input type="password" name="eetsr_cert_password" autocomplete="new-password" class="regular-text"></label></p>';
		echo '<p class="description">' . esc_html__( 'The password is used once to open the file and is not saved. The private key is stored encrypted in the database.', 'eet-sales-registration-for-woocommerce' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="eetsr_unit">' . esc_html__( 'Registration unit number', 'eet-sales-registration-for-woocommerce' ) . '</label></th><td>';
		echo '<input type="text" inputmode="numeric" id="eetsr_unit" name="eetsr[unit]" value="' . esc_attr( $s['unit'] ) . '" class="small-text" style="width:120px">';
		echo '<p class="description">' . esc_html__( 'The number of the unit where the payment is taken (for example your pick-up point), as shown in MOJE daně.', 'eet-sales-registration-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="eetsr_register">' . esc_html__( 'Cash register name', 'eet-sales-registration-for-woocommerce' ) . '</label></th><td>';
		echo '<input type="text" id="eetsr_register" name="eetsr[register]" value="' . esc_attr( $s['register'] ) . '" maxlength="20" class="regular-text">';
		echo '<p class="description">' . esc_html__( 'Your own label for this e-shop as a cash register, up to 20 characters without diacritics.', 'eet-sales-registration-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Payment methods to register', 'eet-sales-registration-for-woocommerce' ) . '</th><td><fieldset>';
		foreach ( $gateways as $gateway ) {
			printf(
				'<label style="display:block;margin-bottom:4px"><input type="checkbox" name="eetsr[gateways][]" value="%s"%s> %s%s</label>',
				esc_attr( $gateway->id ),
				checked( in_array( $gateway->id, $s['gateways'], true ), true, false ),
				esc_html( wp_strip_all_tags( $gateway->get_method_title() ?: $gateway->get_title() ) ),
				'yes' === $gateway->enabled ? '' : ' <span style="color:#646970">(' . esc_html__( 'disabled', 'eet-sales-registration-for-woocommerce' ) . ')</span>'
			);
		}
		echo '<p class="description">' . esc_html__( 'Tick only methods where the customer pays you in person. Do not tick online card payments or bank transfers.', 'eet-sales-registration-for-woocommerce' ) . '</p></fieldset></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Only with these shipping methods', 'eet-sales-registration-for-woocommerce' ) . '</th><td><fieldset>';
		foreach ( $methods as $method ) {
			printf(
				'<label style="display:block;margin-bottom:4px"><input type="checkbox" name="eetsr[shipping][]" value="%s"%s> %s</label>',
				esc_attr( $method->id ),
				checked( in_array( $method->id, $s['shipping'], true ), true, false ),
				esc_html( wp_strip_all_tags( $method->get_method_title() ) )
			);
		}
		echo '<p class="description">' . esc_html__( 'Leave everything unticked to register the chosen payment methods with any shipping. Tick for example Local pickup when cash on delivery sent by a carrier should not be registered.', 'eet-sales-registration-for-woocommerce' ) . '</p></fieldset></td></tr>';

		echo '<tr><th scope="row"><label for="eetsr_status">' . esc_html__( 'Register when the order becomes', 'eet-sales-registration-for-woocommerce' ) . '</label></th><td><select id="eetsr_status" name="eetsr[status]">';
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$key = 0 === strpos( $key, 'wc-' ) ? substr( $key, 3 ) : $key;
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $s['status'], $key, false ), esc_html( $label ) );
		}
		printf( '<option value=""%s>%s</option>', selected( $s['status'], '', false ), esc_html__( 'Never automatically – only with the button in the order', 'eet-sales-registration-for-woocommerce' ) );
		echo '</select><p class="description">' . esc_html__( 'Pick the status you set at the moment the customer pays you. The sale is sent right then, with that date and time.', 'eet-sales-registration-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Refunds', 'eet-sales-registration-for-woocommerce' ) . '</th><td><label><input type="checkbox" name="eetsr[refunds]" value="yes"' . checked( $s['refunds'], 'yes', false ) . '> ' . esc_html__( 'When a registered order is refunded, send the refund as a negative sale.', 'eet-sales-registration-for-woocommerce' ) . '</label></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Confirmation code for the customer', 'eet-sales-registration-for-woocommerce' ) . '</th><td><label><input type="checkbox" name="eetsr[show_pok]" value="yes"' . checked( $s['show_pok'], 'yes', false ) . '> ' . esc_html__( 'Show the confirmation code in order e-mails and in the customer account.', 'eet-sales-registration-for-woocommerce' ) . '</label><p class="description">' . esc_html__( 'Not required by law – EET 2.0 has no receipt duty.', 'eet-sales-registration-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="eetsr_email">' . esc_html__( 'E-mail for warnings', 'eet-sales-registration-for-woocommerce' ) . '</label></th><td><input type="email" id="eetsr_email" name="eetsr[email]" value="' . esc_attr( $s['email'] ) . '" class="regular-text"><p class="description">' . esc_html__( 'Once a day, only when something is wrong: a sale that has not been delivered, or a certificate about to expire.', 'eet-sales-registration-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="eetsr_timeout">' . esc_html__( 'Wait for the reply', 'eet-sales-registration-for-woocommerce' ) . '</label></th><td><input type="number" id="eetsr_timeout" name="eetsr[timeout]" value="' . esc_attr( $s['timeout'] ) . '" min="2" max="30" class="small-text"> ' . esc_html__( 'seconds', 'eet-sales-registration-for-woocommerce' ) . '<p class="description">' . esc_html__( 'If the tax authority does not answer in time, the order is saved normally and the sale is sent again in a few minutes.', 'eet-sales-registration-for-woocommerce' ) . '</p></td></tr>';

		echo '</table>';
		submit_button( __( 'Save settings', 'eet-sales-registration-for-woocommerce' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Check the connection', 'eet-sales-registration-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Sends a verification message for 1 Kč signed with your certificate. The tax authority checks it and registers nothing.', 'eet-sales-registration-for-woocommerce' ) . '</p>';
		$ready = ! EETSR_Settings::missing();
		echo '<p><a class="button' . ( $ready ? '' : ' disabled' ) . '" href="' . esc_url( $ready ? self::action_url( 'eetsr_test' ) : '#' ) . '">' . esc_html__( 'Send a verification message', 'eet-sales-registration-for-woocommerce' ) . '</a>';
		if ( ! $ready ) {
			echo ' <span class="description">' . esc_html__( 'Upload the certificate and fill in the unit number first.', 'eet-sales-registration-for-woocommerce' ) . '</span>';
		}
		echo '</p>';
	}

	// Order box -----------------------------------------------------------------------------------

	public static function meta_box() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'eetsr_order', __( 'EET 2.0', 'eet-sales-registration-for-woocommerce' ), array( __CLASS__, 'render_meta_box' ), $screen, 'side', 'default' );
		}
	}

	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		$mode   = EETSR_Settings::get( 'mode' );
		$rows   = EETSR_Store::for_order( $order->get_id() );
		$labels = self::statuses();
		foreach ( $rows as $row ) {
			echo '<p style="margin:0 0 10px"><strong>' . esc_html( (int) $row->refund_id ? __( 'Refund', 'eet-sales-registration-for-woocommerce' ) : __( 'Sale', 'eet-sales-registration-for-woocommerce' ) ) . ' ' . esc_html( self::money( $row->amount ) ) . '</strong><br>';
			echo esc_html( $labels[ $row->status ] ?? $row->status ) . ' · ' . esc_html( self::time( $row->sale_time ) ) . '<br>';
			echo '<span style="word-break:break-all;color:#50575e">' . esc_html( self::detail( $row ) ) . '</span>';
			if ( in_array( $row->status, array( EETSR_Store::PENDING, EETSR_Store::FAILED ), true ) ) {
				echo '<br><a class="button button-small" style="margin-top:6px" href="' . esc_url( self::action_url( 'eetsr_send', array( 'row' => (int) $row->id, 'from' => 'order' ) ) ) . '">' . esc_html__( 'Send again', 'eet-sales-registration-for-woocommerce' ) . '</a>';
			}
			echo '</p>';
		}

		if ( 'off' === $mode ) {
			if ( ! $rows ) {
				echo '<p>' . esc_html__( 'Registration is switched off.', 'eet-sales-registration-for-woocommerce' ) . ' <a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'eet-sales-registration-for-woocommerce' ) . '</a></p>';
			}
			return;
		}
		if ( EETSR_Registrar::sale_row( $order->get_id(), 'verify' === $mode ) ) {
			return;
		}
		$eligible = EETSR_Registrar::eligible( $order );
		echo '<p>' . esc_html( true === $eligible ? __( 'This order will be registered automatically when it reaches the chosen status.', 'eet-sales-registration-for-woocommerce' ) : __( 'Not registered automatically:', 'eet-sales-registration-for-woocommerce' ) . ' ' . $eligible ) . '</p>';
		if ( true === EETSR_Registrar::registrable( $order ) ) {
			echo '<a class="button" href="' . esc_url( self::action_url( 'eetsr_register', array( 'order' => $order->get_id() ) ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Register the whole order total as a sale taken right now?', 'eet-sales-registration-for-woocommerce' ) ) . '\')">' . esc_html__( 'Register the sale now', 'eet-sales-registration-for-woocommerce' ) . '</a>';
		}
	}

	// Handlers ------------------------------------------------------------------------------------

	public static function handle_save() {
		check_admin_referer( 'eetsr_save' );
		self::guard();
		EETSR_Settings::save( isset( $_POST['eetsr'] ) ? (array) wp_unslash( $_POST['eetsr'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$code  = 'saved';
		$extra = '';
		if ( ! empty( $_FILES['eetsr_cert']['tmp_name'] ) && is_uploaded_file( $_FILES['eetsr_cert']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$size   = (int) filesize( $_FILES['eetsr_cert']['tmp_name'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$binary = $size > 0 && $size <= 65536 ? file_get_contents( $_FILES['eetsr_cert']['tmp_name'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions
			// The password must reach the reader exactly as typed, so it is not sanitized.
			$result = EETSR_Settings::store_certificate( (string) $binary, isset( $_POST['eetsr_cert_password'] ) ? (string) wp_unslash( $_POST['eetsr_cert_password'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$code   = true === $result ? 'cert_ok' : 'cert_error';
			$extra  = true === $result ? '' : $result;
		}
		self::back( 'settings', $code, $extra );
	}

	public static function handle_delete_cert() {
		check_admin_referer( 'eetsr_delete_cert' );
		self::guard();
		EETSR_Settings::delete_certificate();
		self::back( 'settings', 'cert_gone' );
	}

	public static function handle_test() {
		check_admin_referer( 'eetsr_test' );
		self::guard();
		$cert = EETSR_Settings::certificate();
		$pkey = EETSR_Settings::private_key();
		if ( ! $cert || '' === $pkey || EETSR_Settings::missing() ) {
			self::back( 'settings', 'test_error', __( 'The certificate or the unit number is missing.', 'eet-sales-registration-for-woocommerce' ) );
		}
		$uuid = EETSR_Message::uuid();
		$xml  = EETSR_Message::build(
			array(
				'eic'      => $cert['eic'],
				'unit'     => (int) EETSR_Settings::get( 'unit' ),
				'register' => EETSR_Settings::get( 'register' ),
				'number'   => 'TEST-' . time(),
				'time'     => time(),
				'amount'   => 1,
				'first'    => true,
				'verify'   => true,
				'uuid'     => $uuid,
				'sent'     => time(),
			),
			$cert['cert'],
			$pkey
		);
		$reply = $xml ? EETSR_Client::send( $xml, 15, $uuid ) : array( 'result' => 'retry', 'message' => __( 'The message could not be signed.', 'eet-sales-registration-for-woocommerce' ), 'warnings' => array() );
		if ( 'verified' === $reply['result'] ) {
			update_option( 'eetsr_last_test', time(), false );
			self::back( 'settings', 'test_ok', $reply['warnings'] ? __( 'Warnings:', 'eet-sales-registration-for-woocommerce' ) . ' ' . implode( '; ', $reply['warnings'] ) : '' );
		}
		self::back( 'settings', 'test_error', ( null !== ( $reply['code'] ?? null ) ? '[' . (int) $reply['code'] . '] ' : '' ) . $reply['message'] );
	}

	public static function handle_send() {
		check_admin_referer( 'eetsr_send' );
		self::guard();
		$id     = isset( $_GET['row'] ) ? (int) $_GET['row'] : 0;
		$status = EETSR_Registrar::send( $id );
		$row    = EETSR_Store::get( $id );
		$tab    = isset( $_GET['from'] ) && 'order' === $_GET['from'] ? 'order' : '';
		if ( in_array( $status, array( EETSR_Store::SENT, EETSR_Store::VERIFIED ), true ) ) {
			self::back( $tab, 'sent' );
		}
		self::back( $tab, 'not_sent', $row ? self::detail( $row ) : '' );
	}

	public static function handle_register() {
		check_admin_referer( 'eetsr_register' );
		self::guard();
		$order = wc_get_order( isset( $_GET['order'] ) ? (int) $_GET['order'] : 0 );
		$mode  = EETSR_Settings::get( 'mode' );
		if ( ! $order || 'off' === $mode || true !== EETSR_Registrar::registrable( $order ) || EETSR_Registrar::sale_row( $order->get_id(), 'verify' === $mode ) ) {
			self::back( 'order', 'not_sent', __( 'This order cannot be registered.', 'eet-sales-registration-for-woocommerce' ) );
		}
		$row = EETSR_Store::get( EETSR_Registrar::register_sale( $order ) );
		if ( $row && in_array( $row->status, array( EETSR_Store::SENT, EETSR_Store::VERIFIED ), true ) ) {
			self::back( 'order', 'sent' );
		}
		self::back( 'order', 'not_sent', $row ? self::detail( $row ) : '' );
	}

	public static function handle_csv() {
		check_admin_referer( 'eetsr_csv' );
		self::guard();
		$result = EETSR_Store::query( self::query_args( self::filters() ) );
		$labels = self::statuses();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="eet-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv(
			$out,
			array(
				__( 'Date and time', 'eet-sales-registration-for-woocommerce' ),
				__( 'Order', 'eet-sales-registration-for-woocommerce' ),
				__( 'Receipt number', 'eet-sales-registration-for-woocommerce' ),
				__( 'Amount', 'eet-sales-registration-for-woocommerce' ),
				__( 'Status', 'eet-sales-registration-for-woocommerce' ),
				__( 'Confirmation code', 'eet-sales-registration-for-woocommerce' ),
				__( 'Note', 'eet-sales-registration-for-woocommerce' ),
			),
			';'
		);
		foreach ( $result['rows'] as $row ) {
			$order = wc_get_order( (int) $row->order_id );
			fputcsv(
				$out,
				array(
					wp_date( 'Y-m-d H:i:s', (int) $row->sale_time ),
					$order ? $order->get_order_number() : $row->order_id,
					$row->number,
					EETSR_Message::amount( $row->amount ),
					$labels[ $row->status ] ?? $row->status,
					$row->pok,
					EETSR_Store::SENT === $row->status ? '' : self::detail( $row ),
				),
				';'
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
