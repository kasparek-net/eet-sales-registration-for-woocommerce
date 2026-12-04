<?php
/**
 * Integration test inside WordPress + WooCommerce, against the tax authority's playground.
 *
 * Usage: wp eval-file tests/wp.php <dir with playground .p12 files and the password file>
 * Creates and deletes its own orders; restores the plugin settings afterwards.
 */

$dir = rtrim( $args[0] ?? '', '/' );
$pw  = trim( (string) @file_get_contents( $dir . '/password_pokladni_cert_playground.txt' ) );
$p12 = $dir . '/CA_EET-Playground-CZ00000019.p12';
if ( ! is_file( $p12 ) || ! class_exists( 'EETSR_Registrar' ) ) {
	WP_CLI::error( 'Missing test certificate or the plugin is not active.' );
}

if ( ! class_exists( 'EETSR_Admin' ) ) {
	require_once EETSR_PLUGIN_PATH . 'includes/class-eetsr-admin.php';
}
$fail = 0;
$ok   = function ( $cond, $name ) use ( &$fail ) {
	WP_CLI::log( ( $cond ? '  ok   ' : '  FAIL ' ) . $name );
	$fail += $cond ? 0 : 1;
};

$endpoint = EETSR_Client::PLAYGROUND;
add_filter( 'eetsr_endpoint', function () use ( &$endpoint ) { return $endpoint; } );
$mails = array();
add_filter( 'pre_wp_mail', function ( $null, $atts ) use ( &$mails ) { $mails[] = $atts; return true; }, 10, 2 );

$backup = array( get_option( EETSR_Settings::OPTION ), get_option( EETSR_Settings::CERT_OPTION ) );
$made   = array();
$order  = function ( $gateway, $total = 500, $shipping = '' ) use ( &$made ) {
	$o = wc_create_order();
	$i = new WC_Order_Item_Fee();
	$i->set_name( 'Test' );
	$i->set_total( $total );
	$o->add_item( $i );
	if ( $shipping ) {
		$s = new WC_Order_Item_Shipping();
		$s->set_method_id( $shipping );
		$s->set_method_title( $shipping );
		$o->add_item( $s );
	}
	$o->set_payment_method( $gateway );
	$o->set_currency( 'CZK' );
	$o->calculate_totals();
	$o->save();
	$made[] = $o->get_id();
	return $o;
};
$rows = function ( $o ) { return EETSR_Store::for_order( $o->get_id() ); };

try {
	WP_CLI::log( 'Certificate' );
	$ok( is_string( EETSR_Settings::store_certificate( 'garbage', $pw ) ), 'garbage file is refused with a message' );
	$ok( is_string( EETSR_Settings::store_certificate( file_get_contents( $p12 ), 'wrong' ) ), 'wrong password is refused with a message' );
	$ok( true === EETSR_Settings::store_certificate( file_get_contents( $p12 ), $pw ), 'test certificate is stored' );
	$cert = EETSR_Settings::certificate();
	$ok( 'CZ00000019' === $cert['eic'] && ! isset( $cert['pkey'] ), 'EIČ read from the certificate, key not exposed' );
	$raw = get_option( EETSR_Settings::CERT_OPTION );
	$ok( false === strpos( $raw['pkey'], 'PRIVATE KEY' ) && false !== strpos( EETSR_Settings::private_key(), 'PRIVATE KEY' ), 'private key is encrypted at rest and decrypts' );

	WP_CLI::log( 'Settings' );
	EETSR_Settings::save( array( 'mode' => 'live', 'unit' => '11', 'register' => 'E-shop č. 1', 'gateways' => array( 'cod' ), 'status' => 'completed', 'refunds' => 'yes', 'timeout' => 15, 'email' => 'shop@example.com' ) );
	$s = EETSR_Settings::all();
	$ok( 'E-shop c. 1' === $s['register'] && '11' === $s['unit'] && 'live' === $s['mode'], 'values are sanitized and saved' );
	EETSR_Settings::save( array( 'mode' => 'bogus', 'unit' => '0x', 'timeout' => 1 ) );
	$s = EETSR_Settings::all();
	$ok( 'off' === $s['mode'] && '' === $s['unit'] && 2 === $s['timeout'] && 'eshop' === $s['register'], 'invalid values fall back safely' );
	$base = array( 'mode' => 'live', 'unit' => '11', 'register' => 'eshop', 'gateways' => array( 'cod' ), 'status' => 'completed', 'refunds' => 'yes', 'timeout' => 15, 'email' => 'shop@example.com' );
	EETSR_Settings::save( $base );

	WP_CLI::log( 'Which orders are registered' );
	$bacs = $order( 'bacs' );
	$bacs->update_status( 'completed' );
	$ok( ! $rows( $bacs ), 'bank transfer order is not registered' );
	$cod = $order( 'cod', 1234.5 );
	$cod->update_status( 'processing' );
	$ok( ! $rows( $cod ), 'nothing is sent before the chosen status' );
	$cod->update_status( 'completed' );
	$r = $rows( $cod );
	$ok( 1 === count( $r ) && EETSR_Store::SENT === $r[0]->status && '-ff' === substr( $r[0]->pok, -3 ) && (int) $r[0]->test, 'cash order is registered on completion (playground POK): ' . ( $r[0]->message ?? '' ) );
	$ok( EETSR_Message::amount( $cod->get_total() ) === $r[0]->amount && $r[0]->number === (string) $cod->get_order_number() && 1 === (int) $r[0]->attempts, 'amount, receipt number and attempt count are stored: ' . $r[0]->amount . ' / ' . $r[0]->number . ' / ' . $cod->get_order_number() . ' / ' . $r[0]->attempts );
	$cod->update_status( 'processing' );
	$cod->update_status( 'completed' );
	$ok( 1 === count( $rows( $cod ) ), 'returning to the status does not register twice' );
	$notes = wc_get_order_notes( array( 'order_id' => $cod->get_id() ) );
	$ok( (bool) array_filter( $notes, function ( $n ) use ( $r ) { return false !== strpos( $n->content, $r[0]->pok ); } ), 'order note contains the confirmation code' );

	EETSR_Settings::save( array_merge( $base, array( 'shipping' => array( 'local_pickup' ) ) ) );
	$carrier = $order( 'cod', 300, 'flat_rate' );
	$carrier->update_status( 'completed' );
	$ok( ! $rows( $carrier ) && is_string( EETSR_Registrar::eligible( $carrier ) ), 'cash on delivery by a carrier is skipped when only pickup is selected' );
	$pickup = $order( 'cod', 300, 'local_pickup' );
	$pickup->update_status( 'completed' );
	$ok( 1 === count( $rows( $pickup ) ) && EETSR_Store::SENT === $rows( $pickup )[0]->status, 'cash on pickup is registered' );
	EETSR_Settings::save( $base );

	$eur = $order( 'cod' );
	$eur->set_currency( 'EUR' );
	$eur->save();
	$eur->update_status( 'completed' );
	$ok( ! $rows( $eur ), 'order in another currency is not sent' );

	WP_CLI::log( 'Refunds' );
	$refund = wc_create_refund( array( 'order_id' => $cod->get_id(), 'amount' => 200, 'reason' => 'test' ) );
	$r      = $rows( $cod );
	$ok( 2 === count( $r ) && '-200.00' === $r[1]->amount && EETSR_Store::SENT === $r[1]->status && (int) $r[1]->refund_id === $refund->get_id(), 'refund is sent as a negative sale: ' . ( $r[1]->message ?? '' ) );
	$ok( strlen( $r[1]->number ) <= 25 && $r[1]->number !== $r[0]->number, 'refund has its own receipt number (' . $r[1]->number . ')' );
	wc_create_refund( array( 'order_id' => $bacs->get_id(), 'amount' => 100 ) );
	$ok( ! $rows( $bacs ), 'refund of an unregistered order is not sent' );

	WP_CLI::log( 'Outage and retry' );
	$endpoint = 'https://127.0.0.1:9/eet';
	$down     = $order( 'cod', 777 );
	$down->update_status( 'completed' );
	$r = $rows( $down );
	$ok( EETSR_Store::PENDING === $r[0]->status && '' !== $r[0]->message && 1 === (int) $r[0]->attempts, 'unreachable service leaves the sale waiting: ' . $r[0]->message );
	$ok( 'completed' === wc_get_order( $down->get_id() )->get_status(), 'the order itself is saved normally' );
	$ok( false !== as_next_scheduled_action( EETSR_Registrar::RETRY_HOOK, array( (int) $r[0]->id ), 'eetsr' ), 'a retry is scheduled' );
	$ok( ! EETSR_Store::unsent( HOUR_IN_SECONDS ) && 1 === count( EETSR_Store::unsent() ), 'fresh waiting sale is not yet reported as late' );
	EETSR_Store::update( $r[0]->id, array( 'sale_time' => time() - 2 * HOUR_IN_SECONDS ) );
	$problems = EETSR_Registrar::problems();
	$ok( 1 === count( $problems ) && false !== strpos( $problems[0], '48' ), 'late sale shows up as a problem' );
	EETSR_Registrar::health_check();
	$ours = array_values( array_filter( $mails, function ( $m ) { return 'shop@example.com' === $m['to']; } ) );
	$ok( 1 === count( $ours ) && false !== strpos( $ours[0]['subject'], 'EET' ) && false !== strpos( $ours[0]['message'], $problems[0] ), 'one warning e-mail goes to the configured address' );

	$endpoint = EETSR_Client::PLAYGROUND;
	$sent_xml = '';
	add_filter( 'http_request_args', function ( $a ) use ( &$sent_xml ) { $sent_xml = is_string( $a['body'] ?? null ) ? $a['body'] : $sent_xml; return $a; } );
	EETSR_Registrar::retry( (int) $r[0]->id );
	$r = $rows( $down );
	$ok( EETSR_Store::SENT === $r[0]->status && 2 === (int) $r[0]->attempts, 'retry delivers the sale: ' . $r[0]->message );
	$ok( false !== strpos( $sent_xml, 'prvni_zaslani="false"' ) && false !== strpos( $sent_xml, 'dat_trzby="' . EETSR_Message::time( $r[0]->sale_time ) . '"' ), 'retry is marked as repeated and keeps the original sale time' );
	$ok( ! EETSR_Registrar::problems(), 'no problems remain' );

	WP_CLI::log( 'Reply that belongs to another message' );
	$fake = function () {
		return array(
			'headers'  => array(),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'body'     => '<s:Envelope xmlns:s="' . EETSR_Message::NS_SOAP . '"><s:Body><e:Odpoved xmlns:e="' . EETSR_Message::NS_EET . '"><e:Hlavicka uuid_zpravy="11111111-1111-4111-8111-111111111111" dat_prij="2027-01-01T10:00:00+01:00"/><e:Potvrzeni pok="987a6be5-6af5-44f3-b4fc-987654321000-01"/></e:Odpoved></s:Body></s:Envelope>',
		);
	};
	add_filter( 'pre_http_request', $fake );
	$alien = $order( 'cod', 99 );
	$alien->update_status( 'completed' );
	remove_filter( 'pre_http_request', $fake );
	$r = $rows( $alien );
	$ok( EETSR_Store::PENDING === $r[0]->status && '' === $r[0]->pok, 'a confirmation for a different message is not accepted' );
	$ok( EETSR_Store::SENT === EETSR_Registrar::send( (int) $r[0]->id ), 'the sale is delivered on the next attempt' );

	WP_CLI::log( 'Verification mode and manual registration' );
	EETSR_Settings::save( array_merge( $base, array( 'mode' => 'verify' ) ) );
	$v = $order( 'cod', 50 );
	$v->update_status( 'completed' );
	$r = $rows( $v );
	$ok( 1 === count( $r ) && EETSR_Store::VERIFIED === $r[0]->status && '' === $r[0]->pok && 1 === (int) $r[0]->verify, 'verification mode stores a verified row without a code' );
	EETSR_Settings::save( $base );
	$ok( ! EETSR_Registrar::sale_row( $v->get_id(), false ), 'a verified row does not count as registered in live mode' );
	$id = EETSR_Registrar::register_sale( $v );
	$ok( EETSR_Store::SENT === EETSR_Store::get( $id )->status, 'manual registration sends the sale' );
	EETSR_Settings::save( array_merge( $base, array( 'mode' => 'off' ) ) );
	$off = $order( 'cod' );
	$off->update_status( 'completed' );
	$ok( ! $rows( $off ) && ! EETSR_Registrar::problems(), 'mode off sends nothing and reports nothing' );

	WP_CLI::log( 'Missing setup' );
	EETSR_Settings::save( array_merge( $base, array( 'unit' => '' ) ) );
	$nu = $order( 'cod' );
	$nu->update_status( 'completed' );
	$r = $rows( $nu );
	$ok( EETSR_Store::PENDING === $r[0]->status && 0 === (int) $r[0]->attempts && (bool) EETSR_Registrar::problems(), 'missing unit number keeps the sale waiting and is reported' );
	EETSR_Settings::save( $base );
	$ok( EETSR_Store::SENT === EETSR_Registrar::send( (int) $r[0]->id ), 'after fixing the settings the sale goes through' );

	WP_CLI::log( 'Overview data' );
	$q = EETSR_Store::query( array( 'status' => EETSR_Store::SENT, 'limit' => 3 ) );
	$ok( 3 === count( $q['rows'] ) && $q['total'] >= 6, 'query filters by status and paginates (' . $q['total'] . ' sent)' );
	$q = EETSR_Store::query( array( 'search' => $rows( $cod )[0]->pok ) );
	$ok( 1 === $q['total'], 'search by confirmation code' );
	$sum = EETSR_Store::summary( time() - 3 * HOUR_IN_SECONDS ); // One test sale was moved two hours back.
	$ok( $sum['count'] >= 6 && $sum['total'] > 0, 'summary counts registered sales only (' . $sum['count'] . ', ' . $sum['total'] . ')' );
	$many = EETSR_Store::for_orders( array( $cod->get_id(), $bacs->get_id() ) );
	$ok( 2 === count( $many[ $cod->get_id() ] ) && array() === $many[ $bacs->get_id() ], 'rows of several orders are loaded at once' );

	WP_CLI::log( 'Setup checklist' );
	$steps = array_column( EETSR_Admin::checklist(), 0 );
	$ok( array( true, true, true, false, true ) === $steps, 'checklist reflects the settings; connection not yet checked' );
	update_option( 'eetsr_last_test', time(), false );
	EETSR_Settings::store_certificate( file_get_contents( $p12 ), $pw );
	$ok( false === get_option( 'eetsr_last_test' ), 'a new certificate asks for a new connection check' );
} finally {
	global $wpdb;
	foreach ( $made as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			foreach ( $o->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			$o->delete( true );
		}
		$wpdb->delete( EETSR_Store::table(), array( 'order_id' => $id ) );
	}
	as_unschedule_all_actions( EETSR_Registrar::RETRY_HOOK, array(), 'eetsr' );
	false === $backup[0] ? delete_option( EETSR_Settings::OPTION ) : update_option( EETSR_Settings::OPTION, $backup[0] );
	delete_option( 'eetsr_last_test' );
	false === $backup[1] ? delete_option( EETSR_Settings::CERT_OPTION ) : update_option( EETSR_Settings::CERT_OPTION, $backup[1], false );
}

$fail ? WP_CLI::error( "$fail FAILED" ) : WP_CLI::success( 'all passed' );
