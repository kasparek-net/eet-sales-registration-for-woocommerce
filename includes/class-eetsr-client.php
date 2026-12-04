<?php
/**
 * Sends a signed message to the tax authority.
 *
 * @package EETSalesRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EETSR_Client {

	const PRODUCTION = 'https://trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4';
	const PLAYGROUND = 'https://pg.trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4';

	public static function endpoint() {
		$url = ( defined( 'EETSR_PLAYGROUND' ) && EETSR_PLAYGROUND ) ? self::PLAYGROUND : self::PRODUCTION;
		/**
		 * Address of the tax authority's service. Developers can point it to the playground.
		 *
		 * @param string $url
		 */
		return (string) apply_filters( 'eetsr_endpoint', $url );
	}

	public static function is_playground() {
		return self::endpoint() !== self::PRODUCTION;
	}

	/**
	 * @param string $xml     Signed SOAP envelope.
	 * @param int    $timeout Response limit in seconds.
	 * @param string $uuid    Id of the sent message; a reply that names another message is not trusted.
	 * @return array Keys: result ('confirmed', 'verified', 'rejected' or 'retry'), pok, code, message,
	 *               warnings, test, trace.
	 */
	public static function send( $xml, $timeout, $uuid = '' ) {
		$response = wp_remote_post(
			self::endpoint(),
			array(
				'timeout'     => max( 2, (int) $timeout ),
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'text/xml; charset=utf-8',
					'SOAPAction'   => '"http://fs.gov.cz/eet/OdeslaniTrzby"',
				),
				'body'        => $xml,
			)
		);

		$out = array(
			'result'   => 'retry',
			'pok'      => '',
			'code'     => null,
			'message'  => '',
			'warnings' => array(),
			'test'     => false,
			'trace'    => '',
		);
		if ( is_wp_error( $response ) ) {
			/* translators: %s: technical reason. */
			$out['message'] = sprintf( __( 'The tax authority did not answer (%s).', 'eet-sales-registration-for-woocommerce' ), $response->get_error_message() );
			return $out;
		}
		$out['trace'] = substr( (string) wp_remote_retrieve_header( $response, 'x-global-transaction-id' ), 0, 64 );
		$reply        = EETSR_Message::parse_reply( wp_remote_retrieve_body( $response ) );
		if ( ! $reply ) {
			/* translators: %d: HTTP status code. */
			$out['message'] = sprintf( __( 'Unexpected reply from the tax authority (HTTP %d).', 'eet-sales-registration-for-woocommerce' ), (int) wp_remote_retrieve_response_code( $response ) );
			return $out;
		}

		if ( '' !== $uuid && '' !== $reply['uuid'] && 0 !== strcasecmp( $uuid, $reply['uuid'] ) ) {
			$out['message'] = __( 'The reply of the tax authority belongs to a different message. The sale will be sent again.', 'eet-sales-registration-for-woocommerce' );
			return $out;
		}

		$out = array_merge( $out, array_intersect_key( $reply, $out ) );
		if ( '' !== $reply['pok'] ) {
			$out['result'] = 'confirmed';
		} elseif ( 0 === $reply['code'] ) {
			$out['result'] = 'verified';
		} elseif ( $reply['code'] < 0 ) {
			$out['result'] = 'retry'; // Temporary technical error on their side.
		} else {
			$out['result'] = 'rejected';
		}
		return $out;
	}
}
