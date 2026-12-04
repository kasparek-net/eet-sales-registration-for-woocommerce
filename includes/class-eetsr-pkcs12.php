<?php
/**
 * Reads the PKCS#12 (.p12) cash-register certificate.
 *
 * The tax authority issues the file in a legacy format (certificates encrypted with 40-bit RC2),
 * which OpenSSL 3 refuses to open without its legacy provider. Most hostings cannot enable that,
 * so when PHP's own reader fails the file is decoded here in plain PHP.
 *
 * @package EETSalesRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EETSR_Pkcs12 {

	const OID_DATA           = '1.2.840.113549.1.7.1';
	const OID_ENCRYPTED_DATA = '1.2.840.113549.1.7.6';
	const OID_KEY_BAG        = '1.2.840.113549.1.12.10.1.1';
	const OID_SHROUDED_BAG   = '1.2.840.113549.1.12.10.1.2';
	const OID_CERT_BAG       = '1.2.840.113549.1.12.10.1.3';
	const OID_PBE_3DES       = '1.2.840.113549.1.12.1.3';
	const OID_PBE_RC2_128    = '1.2.840.113549.1.12.1.5';
	const OID_PBE_RC2_40     = '1.2.840.113549.1.12.1.6';

	/**
	 * @param string $binary   Contents of the .p12 file.
	 * @param string $password Password of the file.
	 * @return array{cert:string,pkey:string,chain:string[]}|string PEM strings, or an error code:
	 *                         'password', 'format' or 'unsupported'.
	 */
	public static function read( $binary, $password ) {
		$out = array();
		if ( function_exists( 'openssl_pkcs12_read' ) && @openssl_pkcs12_read( $binary, $out, $password ) && ! empty( $out['cert'] ) && ! empty( $out['pkey'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return array(
				'cert'  => $out['cert'],
				'pkey'  => $out['pkey'],
				'chain' => isset( $out['extracerts'] ) ? array_values( (array) $out['extracerts'] ) : array(),
			);
		}
		while ( function_exists( 'openssl_error_string' ) && openssl_error_string() ) { // Drain the error queue.
			continue;
		}

		try {
			return self::read_legacy( $binary, $password );
		} catch ( Exception $e ) {
			return in_array( $e->getMessage(), array( 'password', 'unsupported' ), true ) ? $e->getMessage() : 'format';
		}
	}

	private static function read_legacy( $binary, $password ) {
		$pfx = self::children( self::parse( $binary ) );
		if ( count( $pfx ) < 2 ) {
			throw new Exception( 'format' );
		}
		$auth = self::children( $pfx[1] );
		if ( self::oid( $auth[0] ) !== self::OID_DATA ) {
			throw new Exception( 'unsupported' );
		}
		$auth_safe = self::octets( self::children( $auth[1] )[0] );
		$bmp       = self::bmp( $password );

		if ( isset( $pfx[2] ) ) {
			$mac    = self::children( $pfx[2] );
			$digest = self::children( $mac[0] );
			$algo   = self::hash_name( self::oid( self::children( $digest[0] )[0] ) );
			$iter   = isset( $mac[2] ) ? self::int( $mac[2] ) : 1;
			$key    = self::kdf( $bmp, $mac[1]['value'], 3, $iter, strlen( hash( $algo, '', true ) ), $algo );
			if ( ! hash_equals( self::octets( $digest[1] ), hash_hmac( $algo, $auth_safe, $key, true ) ) ) {
				throw new Exception( 'password' );
			}
		}

		$certs = array();
		$pkey  = '';
		foreach ( self::children( self::parse( $auth_safe ) ) as $info ) {
			$info = self::children( $info );
			$type = self::oid( $info[0] );
			if ( self::OID_DATA === $type ) {
				$safe = self::octets( self::children( $info[1] )[0] );
			} elseif ( self::OID_ENCRYPTED_DATA === $type ) {
				$enc  = self::children( self::children( self::children( $info[1] )[0] )[1] );
				$safe = self::decrypt( $enc[1], self::octets( $enc[2] ), $bmp );
			} else {
				continue;
			}
			foreach ( self::children( self::parse( $safe ) ) as $bag ) {
				$bag   = self::children( $bag );
				$id    = self::oid( $bag[0] );
				$value = self::children( $bag[1] )[0];
				if ( self::OID_CERT_BAG === $id ) {
					$cert    = self::children( $value );
					$certs[] = self::pem( self::octets( self::children( $cert[1] )[0] ), 'CERTIFICATE' );
				} elseif ( self::OID_SHROUDED_BAG === $id ) {
					$shrouded = self::children( $value );
					$pkey     = self::pem( self::decrypt( $shrouded[0], self::octets( $shrouded[1] ), $bmp ), 'PRIVATE KEY' );
				} elseif ( self::OID_KEY_BAG === $id ) {
					$pkey = self::pem( $value['raw'], 'PRIVATE KEY' );
				}
			}
		}

		if ( '' === $pkey || ! $certs ) {
			throw new Exception( 'format' );
		}
		$own   = '';
		$chain = array();
		foreach ( $certs as $cert ) {
			if ( '' === $own && openssl_x509_check_private_key( $cert, $pkey ) ) {
				$own = $cert;
			} else {
				$chain[] = $cert;
			}
		}
		if ( '' === $own ) {
			throw new Exception( 'format' );
		}
		return array(
			'cert'  => $own,
			'pkey'  => $pkey,
			'chain' => $chain,
		);
	}

	/** Decrypts data protected by a PKCS#12 password-based scheme. */
	private static function decrypt( $algorithm, $data, $bmp ) {
		$algorithm = self::children( $algorithm );
		$oid       = self::oid( $algorithm[0] );
		$params    = self::children( $algorithm[1] );
		$salt      = $params[0]['value'];
		$iter      = self::int( $params[1] );
		$iv        = self::kdf( $bmp, $salt, 2, $iter, 8, 'sha1' );

		if ( self::OID_PBE_3DES === $oid ) {
			$plain = openssl_decrypt( $data, 'des-ede3-cbc', self::kdf( $bmp, $salt, 1, $iter, 24, 'sha1' ), OPENSSL_RAW_DATA, $iv );
			if ( false === $plain ) {
				throw new Exception( 'password' );
			}
			return $plain;
		}
		if ( self::OID_PBE_RC2_40 === $oid || self::OID_PBE_RC2_128 === $oid ) {
			$bytes = self::OID_PBE_RC2_40 === $oid ? 5 : 16;
			return self::rc2_cbc_decrypt( $data, self::kdf( $bmp, $salt, 1, $iter, $bytes, 'sha1' ), $iv, $bytes * 8 );
		}
		throw new Exception( 'unsupported' );
	}

	/** PKCS#12 key derivation (RFC 7292, appendix B). */
	private static function kdf( $bmp, $salt, $id, $iterations, $length, $algo ) {
		$u = strlen( hash( $algo, '', true ) );
		$v = $u > 32 ? 128 : 64;
		$d = str_repeat( chr( $id ), $v );
		$i = self::fill( $salt, $v ) . self::fill( $bmp, $v );
		$a = '';
		while ( strlen( $a ) < $length ) {
			$block = hash( $algo, $d . $i, true );
			for ( $n = 1; $n < $iterations; $n++ ) {
				$block = hash( $algo, $block, true );
			}
			$a .= $block;
			if ( strlen( $a ) >= $length ) {
				break;
			}
			$b    = self::fill( $block, $v );
			$next = '';
			foreach ( str_split( $i, $v ) as $chunk ) {
				$carry = 1;
				for ( $k = $v - 1; $k >= 0; $k-- ) {
					$sum         = ord( $chunk[ $k ] ) + ord( $b[ $k ] ) + $carry;
					$chunk[ $k ] = chr( $sum & 0xff );
					$carry       = $sum >> 8;
				}
				$next .= $chunk;
			}
			$i = $next;
		}
		return substr( $a, 0, $length );
	}

	private static function fill( $data, $v ) {
		if ( '' === $data ) {
			return '';
		}
		$length = $v * (int) ceil( strlen( $data ) / $v );
		return substr( str_repeat( $data, (int) ceil( $length / strlen( $data ) ) ), 0, $length );
	}

	/** Password as a null-terminated big-endian UTF-16 string. */
	private static function bmp( $password ) {
		$out = '';
		foreach ( preg_split( '//u', (string) $password, -1, PREG_SPLIT_NO_EMPTY ) as $char ) {
			$out .= function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $char, 'UTF-16BE', 'UTF-8' ) : "\0" . $char;
		}
		return $out . "\0\0";
	}

	/** RC2 in CBC mode (RFC 2268), decryption only. */
	private static function rc2_cbc_decrypt( $data, $key, $iv, $bits ) {
		static $pi = null;
		if ( null === $pi ) {
			$pi = array_values( unpack( 'C*', pack( 'H*',
				'd978f9c419ddb5ed28e9fd794aa0d89dc67e37832b76538e624c6488448bfba2'
				. '179a59f587b34f1361456d8d09817d32bd8f40eb86b77b0bf09521225c6b4e82'
				. '54d66593ce60b21c7356c014a78cf1dc1275ca1f3bbee4d1423dd430a33cb626'
				. '6fbf0eda4669075727f21d9bbc944303f811c7f690ef3ee706c3d52fc8661ed7'
				. '08e8eade8052eef784aa72ac354d6a2a961ad2715a1549744b9fd05e0418a4ec'
				. 'c2e0416e0f51cbcc2491af50a1f47039997c3a8523b8b47afc02365b25559731'
				. '2d5dfa98e38a92ae05df2910676cbac9d300e6cfe19ea82c6316013f58e289a9'
				. '0d38341bab33ffb0bb480c5fb9b1cd2ec5f3db47e5a59c770aa62068fe7fc1ad'
			) ) );
		}
		if ( '' === $data || strlen( $data ) % 8 ) {
			throw new Exception( 'password' );
		}

		$l  = array_values( unpack( 'C*', $key ) );
		$t  = count( $l );
		$t8 = ( $bits + 7 ) >> 3;
		$tm = 0xff >> ( 8 * $t8 - $bits );
		for ( $i = $t; $i < 128; $i++ ) {
			$l[ $i ] = $pi[ ( $l[ $i - 1 ] + $l[ $i - $t ] ) & 0xff ];
		}
		$l[ 128 - $t8 ] = $pi[ $l[ 128 - $t8 ] & $tm ];
		for ( $i = 127 - $t8; $i >= 0; $i-- ) {
			$l[ $i ] = $pi[ $l[ $i + 1 ] ^ $l[ $i + $t8 ] ];
		}
		$k = array();
		for ( $i = 0; $i < 64; $i++ ) {
			$k[ $i ] = $l[ 2 * $i ] | ( $l[ 2 * $i + 1 ] << 8 );
		}

		$shift = array( 1, 2, 3, 5 );
		$out   = '';
		$prev  = $iv;
		foreach ( str_split( $data, 8 ) as $block ) {
			$r = array_values( unpack( 'v4', $block ) );
			$j = 63;
			foreach ( array( 5, 6, 5 ) as $round => $mixes ) {
				if ( $round ) {
					for ( $i = 3; $i >= 0; $i-- ) {
						$r[ $i ] = ( $r[ $i ] - $k[ $r[ ( $i + 3 ) & 3 ] & 63 ] ) & 0xffff;
					}
				}
				for ( $m = 0; $m < $mixes; $m++ ) {
					for ( $i = 3; $i >= 0; $i-- ) {
						$x       = $r[ $i ];
						$x       = ( ( $x >> $shift[ $i ] ) | ( $x << ( 16 - $shift[ $i ] ) ) ) & 0xffff;
						$a       = $r[ ( $i + 3 ) & 3 ];
						$r[ $i ] = ( $x - $k[ $j ] - ( $a & $r[ ( $i + 2 ) & 3 ] ) - ( ~$a & 0xffff & $r[ ( $i + 1 ) & 3 ] ) ) & 0xffff;
						--$j;
					}
				}
			}
			$out .= pack( 'v4', $r[0], $r[1], $r[2], $r[3] ) ^ $prev;
			$prev = $block;
		}

		$pad = ord( substr( $out, -1 ) );
		if ( $pad < 1 || $pad > 8 || substr( $out, -$pad ) !== str_repeat( chr( $pad ), $pad ) ) {
			throw new Exception( 'password' );
		}
		return substr( $out, 0, -$pad );
	}

	// ASN.1 (DER and BER with indefinite lengths) -------------------------------------------------

	private static function parse( $data, &$offset = 0 ) {
		$start = $offset;
		if ( $offset + 2 > strlen( $data ) ) {
			throw new Exception( 'format' );
		}
		$tag    = ord( $data[ $offset++ ] );
		$length = ord( $data[ $offset++ ] );
		$node   = array(
			'tag'         => $tag & 0x1f,
			'class'       => $tag >> 6,
			'constructed' => (bool) ( $tag & 0x20 ),
			'children'    => array(),
			'value'       => '',
		);

		if ( 0x80 === $length ) {
			while ( "\0\0" !== substr( $data, $offset, 2 ) ) {
				$node['children'][] = self::parse( $data, $offset );
			}
			$offset += 2;
		} else {
			if ( $length & 0x80 ) {
				$bytes  = $length & 0x7f;
				$length = 0;
				for ( $i = 0; $i < $bytes; $i++ ) {
					$length = ( $length << 8 ) | ord( $data[ $offset++ ] );
				}
			}
			if ( $offset + $length > strlen( $data ) ) {
				throw new Exception( 'format' );
			}
			$node['value'] = substr( $data, $offset, $length );
			if ( $node['constructed'] ) {
				$inner = 0;
				while ( $inner < $length ) {
					$node['children'][] = self::parse( $node['value'], $inner );
				}
			}
			$offset += $length;
		}
		$node['raw'] = substr( $data, $start, $offset - $start );
		return $node;
	}

	private static function children( $node ) {
		if ( ! $node['constructed'] ) {
			throw new Exception( 'format' );
		}
		return $node['children'];
	}

	/** Contents of an OCTET STRING, which BER may split into several pieces. */
	private static function octets( $node ) {
		if ( ! $node['constructed'] ) {
			return $node['value'];
		}
		$out = '';
		foreach ( $node['children'] as $child ) {
			$out .= self::octets( $child );
		}
		return $out;
	}

	private static function int( $node ) {
		$n = 0;
		foreach ( unpack( 'C*', $node['value'] ) as $byte ) {
			$n = ( $n << 8 ) | $byte;
		}
		return $n;
	}

	private static function oid( $node ) {
		$bytes = array_values( unpack( 'C*', $node['value'] ) );
		$parts = array( intdiv( $bytes[0], 40 ), $bytes[0] % 40 );
		$n     = 0;
		for ( $i = 1, $c = count( $bytes ); $i < $c; $i++ ) {
			$n = ( $n << 7 ) | ( $bytes[ $i ] & 0x7f );
			if ( ! ( $bytes[ $i ] & 0x80 ) ) {
				$parts[] = $n;
				$n       = 0;
			}
		}
		return implode( '.', $parts );
	}

	private static function hash_name( $oid ) {
		$map = array(
			'1.3.14.3.2.26'          => 'sha1',
			'2.16.840.1.101.3.4.2.1' => 'sha256',
			'2.16.840.1.101.3.4.2.2' => 'sha384',
			'2.16.840.1.101.3.4.2.3' => 'sha512',
		);
		if ( ! isset( $map[ $oid ] ) ) {
			throw new Exception( 'unsupported' );
		}
		return $map[ $oid ];
	}

	private static function pem( $der, $label ) {
		return "-----BEGIN $label-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END $label-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}
