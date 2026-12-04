<?php
/**
 * Core tests without WordPress: certificate reader, message signing, reply parsing.
 *
 * Usage: php tests/core.php <dir with playground .p12 files and password_pokladni_cert_playground.txt> [--live]
 * The test certificates are published on eet.gov.cz (CAEET_Playground_2026_v1.zip). With --live the
 * signed message is also sent to the tax authority's playground.
 */

define( 'ABSPATH', __DIR__ . '/' ); // Lets the plugin classes load outside WordPress.
function remove_accents( $s ) { return iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $s ); }
require __DIR__ . '/../includes/class-eetsr-pkcs12.php';
require __DIR__ . '/../includes/class-eetsr-message.php';

$fail = 0;
function ok( $cond, $name ) {
	global $fail;
	echo ( $cond ? '  ok   ' : '  FAIL ' ) . $name . "\n";
	$fail += $cond ? 0 : 1;
}

$dir = rtrim( $argv[1] ?? '', '/' );
$pw  = trim( (string) @file_get_contents( $dir . '/password_pokladni_cert_playground.txt' ) );
$p12 = glob( $dir . '/*.p12' );
if ( ! $p12 ) {
	exit( "No .p12 files in '$dir'.\n" );
}

echo "Certificate reader\n";
foreach ( $p12 as $file ) {
	$r = EETSR_Pkcs12::read( file_get_contents( $file ), $pw );
	ok( is_array( $r ) && openssl_x509_check_private_key( $r['cert'], $r['pkey'] ), basename( $file ) . ' opens and key matches' );
	$cn = is_array( $r ) ? openssl_x509_parse( $r['cert'] )['subject']['CN'] : '';
	ok( false !== strpos( basename( $file ), $cn ) && '' !== $cn, 'subject is ' . $cn );
}
ok( 'password' === EETSR_Pkcs12::read( file_get_contents( $p12[0] ), 'wrong' ), 'wrong password is reported' );
ok( 'format' === EETSR_Pkcs12::read( 'not a certificate', $pw ), 'garbage is reported' );
ok( 'format' === EETSR_Pkcs12::read( substr( file_get_contents( $p12[0] ), 0, 900 ), $pw ), 'truncated file is reported' );

echo "Formatting\n";
ok( '250.00' === EETSR_Message::amount( 250 ), 'amount 250' );
ok( '-187.20' === EETSR_Message::amount( -187.2 ), 'amount -187.2' );
ok( '0.56' === EETSR_Message::amount( 0.555 + 0.001 ), 'amount rounds' );
ok( '0.00' === EETSR_Message::amount( -0.001 ), 'no negative zero' );
ok( '2027-01-09T04:25:28+01:00' === EETSR_Message::time( gmmktime( 3, 25, 28, 1, 9, 2027 ) ), 'winter time' );
ok( '2027-06-09T05:25:28+02:00' === EETSR_Message::time( gmmktime( 3, 25, 28, 6, 9, 2027 ) ), 'summer time' );
ok( 'E-shop 1' === EETSR_Message::id( 'E-shop 1!*', 20 ), 'id keeps allowed characters only' );
ok( 25 === strlen( EETSR_Message::id( str_repeat( 'a', 40 ), 25 ) ), 'id is cut to length' );
ok( 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', EETSR_Message::uuid() ), 'uuid v4' );

echo "Signed message\n";
$r    = EETSR_Pkcs12::read( file_get_contents( $p12[0] ), $pw );
$eic  = openssl_x509_parse( $r['cert'] )['subject']['CN'];
$sale = array(
	'eic' => $eic, 'unit' => 11, 'register' => 'eshop', 'number' => 'T-' . time(), 'time' => time() - 60,
	'amount' => 1234.5, 'first' => true, 'verify' => false, 'uuid' => EETSR_Message::uuid(), 'sent' => time(),
);
$xml = EETSR_Message::build( $sale, $r['cert'], $r['pkey'] );
ok( is_string( $xml ) && strlen( $xml ) < 12000, 'message is built and under 12 kB (' . strlen( (string) $xml ) . ' B)' );

$doc = new DOMDocument();
$doc->loadXML( $xml );
$xp = new DOMXPath( $doc );
$xp->registerNamespace( 'ds', EETSR_Message::NS_DS );
$xp->registerNamespace( 's', EETSR_Message::NS_SOAP );
$xp->registerNamespace( 'e', EETSR_Message::NS_EET );
$body = $xp->query( '//s:Body' )->item( 0 );
ok( base64_encode( hash( 'sha256', $body->C14N( true, false ), true ) ) === $xp->evaluate( 'string(//ds:DigestValue)' ), 'digest matches the body after reparsing' );
$si = $xp->query( '//ds:SignedInfo' )->item( 0 );
ok( 1 === openssl_verify( $si->C14N( true, false ), base64_decode( $xp->evaluate( 'string(//ds:SignatureValue)' ) ), $r['cert'], OPENSSL_ALGO_SHA256 ), 'signature verifies against the certificate' );

$xsd = $dir . '/../EETXMLSchema.xsd';
if ( is_file( $xsd ) ) {
	$inner = new DOMDocument();
	$inner->appendChild( $inner->importNode( $xp->query( '//e:Trzba' )->item( 0 ), true ) );
	libxml_use_internal_errors( true );
	ok( $inner->schemaValidate( $xsd ), 'Trzba validates against the official XSD' );
	$bad = array_merge( $sale, array( 'amount' => 1e9 ) );
	$d2  = new DOMDocument();
	$d2->loadXML( EETSR_Message::build( $bad, $r['cert'], $r['pkey'] ) );
	$i2 = new DOMDocument();
	$i2->appendChild( $i2->importNode( $d2->getElementsByTagNameNS( EETSR_Message::NS_EET, 'Trzba' )->item( 0 ), true ) );
	ok( ! $i2->schemaValidate( $xsd ), 'out-of-range amount fails the XSD (sanity check of the validator)' );
}

echo "Reply parsing\n";
$wrap = function ( $inner ) {
	return '<soapenv:Envelope xmlns:soapenv="' . EETSR_Message::NS_SOAP . '"><soapenv:Body><eet:Odpoved xmlns:eet="' . EETSR_Message::NS_EET . '">' . $inner . '</eet:Odpoved></soapenv:Body></soapenv:Envelope>';
};
$a = EETSR_Message::parse_reply( $wrap( '<eet:Hlavicka uuid_zpravy="u1" dat_prij="x"/><eet:Potvrzeni pok="987a6be5-6af5-44f3-b4fc-987654321000-ff" test="true"/><eet:Varovani kod_varov="1"> EIC  neshoda </eet:Varovani>' ) );
ok( $a && '987a6be5-6af5-44f3-b4fc-987654321000-ff' === $a['pok'] && $a['test'] && null === $a['code'] && array( 1 => 'EIC neshoda' ) === $a['warnings'], 'confirmation with warning' );
$b = EETSR_Message::parse_reply( $wrap( '<eet:Hlavicka dat_odmit="x"/><eet:Chyba kod="-1"> Docasna technicka chyba </eet:Chyba>' ) );
ok( $b && -1 === $b['code'] && '' === $b['pok'] && 'Docasna technicka chyba' === $b['message'], 'temporary error' );
$c = EETSR_Message::parse_reply( $wrap( '<eet:Hlavicka/><eet:Chyba kod="0">ok</eet:Chyba>' ) );
ok( $c && 0 === $c['code'], 'verification mode reply has code 0' );
ok( false === EETSR_Message::parse_reply( '<html>502</html>' ) && false === EETSR_Message::parse_reply( '' ), 'non-SOAP reply is rejected' );

if ( in_array( '--live', $argv, true ) ) {
	echo "Playground\n";
	$send = function ( $xml ) {
		$ch = curl_init( 'https://pg.trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4' );
		curl_setopt_array( $ch, array(
			CURLOPT_POST => true, CURLOPT_POSTFIELDS => $xml, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true,
			CURLOPT_HTTPHEADER => array( 'Content-Type: text/xml; charset=utf-8', 'SOAPAction: "http://fs.gov.cz/eet/OdeslaniTrzby"' ),
		) );
		$raw  = curl_exec( $ch );
		$code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$size = curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
		$err  = curl_error( $ch );
		return array( $code, substr( (string) $raw, $size ), $err, substr( (string) $raw, 0, $size ) );
	};
	list( $code, $reply, $err, $headers ) = $send( $xml );
	$p = EETSR_Message::parse_reply( $reply );
	echo "  HTTP $code $err\n  " . substr( preg_replace( '/\s+/', ' ', $reply ), 0, 600 ) . "\n";
	ok( 200 === $code && $p && '' !== $p['pok'] && $p['test'] && '-ff' === substr( $p['pok'], -3 ), 'sale accepted, test POK returned' );
	ok( $p && $sale['uuid'] === $p['uuid'], 'reply refers to our message' );
	ok( false !== stripos( $headers, 'X-Global-Transaction-Id' ), 'tracing header present' );

	$verify = array_merge( $sale, array( 'verify' => true, 'uuid' => EETSR_Message::uuid(), 'number' => $sale['number'] . 'V' ) );
	list( $code, $reply ) = $send( EETSR_Message::build( $verify, $r['cert'], $r['pkey'] ) );
	$p = EETSR_Message::parse_reply( $reply );
	ok( $p && 0 === $p['code'], 'verification mode returns code 0: ' . ( $p['message'] ?? '' ) );

	$refund = array_merge( $sale, array( 'amount' => -200, 'uuid' => EETSR_Message::uuid(), 'number' => $sale['number'] . 'R' ) );
	list( $code, $reply ) = $send( EETSR_Message::build( $refund, $r['cert'], $r['pkey'] ) );
	$p = EETSR_Message::parse_reply( $reply );
	ok( $p && '' !== $p['pok'], 'negative amount (refund) accepted' );

	$tampered = str_replace( 'celk_trzba="1234.50"', 'celk_trzba="1234.51"', $xml );
	list( $code, $reply ) = $send( $tampered );
	$p = EETSR_Message::parse_reply( $reply );
	ok( $p && 4 === $p['code'], 'tampered message is rejected with code 4: ' . ( $p['message'] ?? '' ) );
}

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit( $fail ? 1 : 0 );
