<?php
/**
 * Plugin settings and the stored certificate.
 *
 * @package EETSalesRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EETSR_Settings {

	const OPTION      = 'eetsr_settings';
	const CERT_OPTION = 'eetsr_certificate';

	public static function defaults() {
		return array(
			'mode'     => 'off',       // off | verify | live.
			'unit'     => '',          // Number of the registration unit from MOJE dane.
			'register' => 'eshop',     // Cash register id, chosen by the merchant.
			'gateways' => array( 'cod' ),
			'shipping' => array(),     // Empty = any shipping method.
			'status'   => 'completed', // Order status that means the money was handed over; '' = manual only.
			'refunds'  => 'yes',
			'timeout'  => 5,
			'show_pok' => 'no',
			'email'    => '',
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$out   = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		if ( '' === $out['email'] ) {
			$out['email'] = (string) get_option( 'admin_email' );
		}
		return $out;
	}

	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function sanitize( array $in ) {
		$d   = self::defaults();
		$out = array(
			'mode'     => in_array( $in['mode'] ?? '', array( 'off', 'verify', 'live' ), true ) ? $in['mode'] : 'off',
			'unit'     => preg_match( '/^[1-9][0-9]{0,8}$/', trim( (string) ( $in['unit'] ?? '' ) ) ) ? trim( (string) $in['unit'] ) : '',
			'register' => EETSR_Message::id( $in['register'] ?? '', 20 ),
			'gateways' => array_values( array_map( 'sanitize_key', (array) ( $in['gateways'] ?? array() ) ) ),
			'shipping' => array_values( array_map( 'sanitize_key', (array) ( $in['shipping'] ?? array() ) ) ),
			'status'   => sanitize_key( $in['status'] ?? '' ),
			'refunds'  => empty( $in['refunds'] ) || 'no' === $in['refunds'] ? 'no' : 'yes',
			'timeout'  => min( 30, max( 2, (int) ( $in['timeout'] ?? $d['timeout'] ) ) ),
			'show_pok' => empty( $in['show_pok'] ) || 'no' === $in['show_pok'] ? 'no' : 'yes',
			'email'    => sanitize_email( $in['email'] ?? '' ),
		);
		if ( '' === $out['register'] ) {
			$out['register'] = $d['register'];
		}
		return $out;
	}

	public static function save( array $in ) {
		update_option( self::OPTION, self::sanitize( $in ) );
	}

	/** What is still missing before sales can be sent; empty when ready. */
	public static function missing() {
		$missing = array();
		if ( ! self::certificate() ) {
			$missing[] = __( 'the certificate', 'eet-sales-registration-for-woocommerce' );
		}
		if ( '' === self::get( 'unit' ) ) {
			$missing[] = __( 'the registration unit number', 'eet-sales-registration-for-woocommerce' );
		}
		return $missing;
	}

	// Certificate ---------------------------------------------------------------------------------

	/**
	 * Stores the certificate from an uploaded .p12 file. The private key is kept encrypted in the
	 * database, never in the uploads folder.
	 *
	 * @return true|string True, or an error message for the admin.
	 */
	public static function store_certificate( $binary, $password ) {
		$read = EETSR_Pkcs12::read( $binary, $password );
		if ( 'password' === $read ) {
			return __( 'The password does not match the certificate file.', 'eet-sales-registration-for-woocommerce' );
		}
		if ( ! is_array( $read ) ) {
			return __( 'This file is not a certificate the plugin can read. Upload the .p12 file downloaded from MOJE daně.', 'eet-sales-registration-for-woocommerce' );
		}
		$info = openssl_x509_parse( $read['cert'] );
		$eic  = isset( $info['subject']['CN'] ) ? (string) $info['subject']['CN'] : '';
		if ( ! preg_match( '/^CZ[0-9]{8,10}$/', $eic ) ) {
			return __( 'The certificate does not contain a taxpayer number (EIČ). It does not look like a cash-register certificate for EET.', 'eet-sales-registration-for-woocommerce' );
		}
		delete_option( 'eetsr_last_test' );
		$key = self::encrypt( $read['pkey'] );
		if ( '' === $key ) {
			return __( 'The server cannot encrypt the private key (OpenSSL with AES-256-GCM is required).', 'eet-sales-registration-for-woocommerce' );
		}
		update_option(
			self::CERT_OPTION,
			array(
				'cert'       => $read['cert'],
				'pkey'       => $key,
				'eic'        => $eic,
				'valid_from' => (int) $info['validFrom_time_t'],
				'valid_to'   => (int) $info['validTo_time_t'],
				'uploaded'   => time(),
			),
			false
		);
		return true;
	}

	/** @return array|null Keys: cert, eic, valid_from, valid_to, uploaded. Never contains the private key. */
	public static function certificate() {
		$stored = get_option( self::CERT_OPTION );
		if ( ! is_array( $stored ) || empty( $stored['cert'] ) || empty( $stored['pkey'] ) ) {
			return null;
		}
		unset( $stored['pkey'] );
		return $stored;
	}

	/** @return string PEM private key, or '' when it cannot be decrypted (e.g. the site salts changed). */
	public static function private_key() {
		$stored = get_option( self::CERT_OPTION );
		return is_array( $stored ) && ! empty( $stored['pkey'] ) ? self::decrypt( $stored['pkey'] ) : '';
	}

	public static function delete_certificate() {
		delete_option( self::CERT_OPTION );
		delete_option( 'eetsr_last_test' );
	}

	private static function secret() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|eetsr', true );
	}

	private static function encrypt( $plain ) {
		if ( ! function_exists( 'openssl_encrypt' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			return '';
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$enc = openssl_encrypt( $plain, 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, $iv, $tag );
		return false === $enc ? '' : base64_encode( $iv . $tag . $enc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	private static function decrypt( $stored ) {
		$raw = base64_decode( (string) $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}
}
