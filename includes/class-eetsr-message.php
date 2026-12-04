<?php
/**
 * Builds and signs the data message of a registered sale, and reads the reply.
 *
 * Follows "Format a struktura udaju o evidovane trzbe", interface version 4.1: SOAP 1.1,
 * WS-Security, exclusive C14N, SHA-256 digest and RSA-SHA256 signature over the SOAP body only.
 *
 * @package EETSalesRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EETSR_Message {

	const NS_SOAP = 'http://schemas.xmlsoap.org/soap/envelope/';
	const NS_EET  = 'http://fs.gov.cz/eet/schema/v4';
	const NS_WSSE = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';
	const NS_WSU  = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd';
	const NS_DS   = 'http://www.w3.org/2000/09/xmldsig#';
	const C14N    = 'http://www.w3.org/2001/10/xml-exc-c14n#';
	const X509    = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-x509-token-profile-1.0#X509v3';
	const BASE64  = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary';

	/** Characters allowed in the cash register id and the receipt number. */
	const ID_CHARS = '0-9a-zA-Z\.,:;\/#\-_ ';

	/**
	 * @param array  $sale Keys: eic, unit, register, number, time (Unix), amount (float), first (bool),
	 *                     verify (bool), uuid, sent (Unix).
	 * @param string $cert Certificate, PEM.
	 * @param string $pkey Private key, PEM.
	 * @return string|false Signed SOAP envelope.
	 */
	public static function build( array $sale, $cert, $pkey ) {
		$doc      = new DOMDocument( '1.0', 'UTF-8' );
		$envelope = $doc->appendChild( $doc->createElementNS( self::NS_SOAP, 'soapenv:Envelope' ) );
		$header   = $envelope->appendChild( $doc->createElementNS( self::NS_SOAP, 'soapenv:Header' ) );
		$security = $header->appendChild( $doc->createElementNS( self::NS_WSSE, 'wsse:Security' ) );

		$token = $security->appendChild( $doc->createElementNS( self::NS_WSSE, 'wsse:BinarySecurityToken', self::cert_body( $cert ) ) );
		$token->setAttribute( 'EncodingType', self::BASE64 );
		$token->setAttribute( 'ValueType', self::X509 );
		$token->setAttributeNS( self::NS_WSU, 'wsu:Id', 'cert' );

		$body = $envelope->appendChild( $doc->createElementNS( self::NS_SOAP, 'soapenv:Body' ) );
		$body->setAttributeNS( self::NS_WSU, 'wsu:Id', 'body' );

		$trzba = $body->appendChild( $doc->createElementNS( self::NS_EET, 'eet:Trzba' ) );
		$head  = $trzba->appendChild( $doc->createElementNS( self::NS_EET, 'eet:Hlavicka' ) );
		$head->setAttribute( 'uuid_zpravy', $sale['uuid'] );
		$head->setAttribute( 'dat_odesl', self::time( $sale['sent'] ) );
		$head->setAttribute( 'prvni_zaslani', empty( $sale['first'] ) ? 'false' : 'true' );
		if ( ! empty( $sale['verify'] ) ) {
			$head->setAttribute( 'overeni', 'true' );
		}
		$data = $trzba->appendChild( $doc->createElementNS( self::NS_EET, 'eet:Data' ) );
		$data->setAttribute( 'eic_popl', $sale['eic'] );
		$data->setAttribute( 'id_jednotky', (string) $sale['unit'] );
		$data->setAttribute( 'id_pokl', $sale['register'] );
		$data->setAttribute( 'porad_cis', $sale['number'] );
		$data->setAttribute( 'dat_trzby', self::time( $sale['time'] ) );
		$data->setAttribute( 'celk_trzba', self::amount( $sale['amount'] ) );

		$signature   = $security->appendChild( $doc->createElementNS( self::NS_DS, 'ds:Signature' ) );
		$signed_info = $signature->appendChild( $doc->createElementNS( self::NS_DS, 'ds:SignedInfo' ) );
		$signed_info->appendChild( $doc->createElementNS( self::NS_DS, 'ds:CanonicalizationMethod' ) )->setAttribute( 'Algorithm', self::C14N );
		$signed_info->appendChild( $doc->createElementNS( self::NS_DS, 'ds:SignatureMethod' ) )->setAttribute( 'Algorithm', 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256' );
		$reference = $signed_info->appendChild( $doc->createElementNS( self::NS_DS, 'ds:Reference' ) );
		$reference->setAttribute( 'URI', '#body' );
		$reference->appendChild( $doc->createElementNS( self::NS_DS, 'ds:Transforms' ) )
			->appendChild( $doc->createElementNS( self::NS_DS, 'ds:Transform' ) )->setAttribute( 'Algorithm', self::C14N );
		$reference->appendChild( $doc->createElementNS( self::NS_DS, 'ds:DigestMethod' ) )->setAttribute( 'Algorithm', 'http://www.w3.org/2001/04/xmlenc#sha256' );
		$reference->appendChild( $doc->createElementNS( self::NS_DS, 'ds:DigestValue', base64_encode( hash( 'sha256', $body->C14N( true, false ), true ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$raw = '';
		if ( ! openssl_sign( $signed_info->C14N( true, false ), $raw, $pkey, OPENSSL_ALGO_SHA256 ) ) {
			return false;
		}
		$signature->appendChild( $doc->createElementNS( self::NS_DS, 'ds:SignatureValue', base64_encode( $raw ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$ref = $signature->appendChild( $doc->createElementNS( self::NS_DS, 'ds:KeyInfo' ) )
			->appendChild( $doc->createElementNS( self::NS_WSSE, 'wsse:SecurityTokenReference' ) )
			->appendChild( $doc->createElementNS( self::NS_WSSE, 'wsse:Reference' ) );
		$ref->setAttribute( 'URI', '#cert' );
		$ref->setAttribute( 'ValueType', self::X509 );

		return $doc->saveXML();
	}

	/**
	 * Reads the reply of the tax authority.
	 *
	 * @param string $xml SOAP reply.
	 * @return array|false Keys: pok, code (null when confirmed), message, warnings (code => text), test, uuid.
	 */
	public static function parse_reply( $xml ) {
		$doc = new DOMDocument();
		if ( '' === trim( (string) $xml ) || ! @$doc->loadXML( $xml, LIBXML_NONET ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}
		$reply = $doc->getElementsByTagNameNS( self::NS_EET, 'Odpoved' )->item( 0 );
		if ( ! $reply ) {
			return false;
		}
		$out = array(
			'pok'      => '',
			'code'     => null,
			'message'  => '',
			'warnings' => array(),
			'test'     => false,
			'uuid'     => '',
		);
		foreach ( $reply->childNodes as $node ) {
			if ( XML_ELEMENT_NODE !== $node->nodeType ) {
				continue;
			}
			if ( in_array( $node->getAttribute( 'test' ), array( 'true', '1' ), true ) ) {
				$out['test'] = true;
			}
			switch ( $node->localName ) {
				case 'Hlavicka':
					$out['uuid'] = $node->getAttribute( 'uuid_zpravy' );
					break;
				case 'Potvrzeni':
					$out['pok'] = $node->getAttribute( 'pok' );
					break;
				case 'Chyba':
					$out['code']    = (int) $node->getAttribute( 'kod' );
					$out['message'] = trim( preg_replace( '/\s+/', ' ', $node->textContent ) );
					break;
				case 'Varovani':
					$out['warnings'][ (int) $node->getAttribute( 'kod_varov' ) ] = trim( preg_replace( '/\s+/', ' ', $node->textContent ) );
					break;
			}
		}
		return ( '' !== $out['pok'] || null !== $out['code'] ) ? $out : false;
	}

	/** Amount with exactly two decimals, no leading zeros and no negative zero. */
	public static function amount( $amount ) {
		$text = number_format( round( (float) $amount, 2 ), 2, '.', '' );
		return '-0.00' === $text ? '0.00' : $text;
	}

	/** Local Czech time with its UTC offset, e.g. 2027-01-09T04:25:28+01:00. */
	public static function time( $timestamp ) {
		$date = new DateTime( '@' . (int) $timestamp );
		$date->setTimezone( new DateTimeZone( 'Europe/Prague' ) );
		return $date->format( 'Y-m-d\TH:i:sP' );
	}

	/** Makes a value fit the allowed characters and length of id_pokl (20) and porad_cis (25). */
	public static function id( $value, $max ) {
		$value = preg_replace( '/[^' . self::ID_CHARS . ']/', '', remove_accents( (string) $value ) );
		return substr( trim( $value ), 0, $max );
	}

	public static function uuid() {
		$b    = random_bytes( 16 );
		$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
		$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
	}

	private static function cert_body( $pem ) {
		return preg_replace( '/-----[^-]+-----|\s+/', '', $pem );
	}
}
