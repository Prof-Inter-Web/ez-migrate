<?php
/**
 * Lossless wire format: gzip'd JSON in which strings that are not valid UTF-8
 * (raw bytes stored in text columns) are carried as base64, so no byte is ever altered.
 *
 * @package RelayMigrate
 */

namespace RelayMigrate\Remote;

defined( 'ABSPATH' ) || defined( 'RELAY_MIGRATE_TESTING' ) || exit;

class Codec {

	const BIN = "\x00b64";

	public static function encode( $data ) {
		$json = json_encode( self::wrap( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			throw new \RuntimeException( 'Cannot encode payload: ' . json_last_error_msg() );
		}
		return gzencode( $json, 6 );
	}

	public static function decode( $body ) {
		if ( '' === $body ) {
			return array();
		}
		$json = @gzdecode( $body ); // phpcs:ignore
		if ( false === $json ) {
			throw new \RuntimeException( 'Corrupt payload (gzip).' );
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( 'Corrupt payload (JSON).' );
		}
		return self::unwrap( $data );
	}

	private static function wrap( $value ) {
		if ( is_string( $value ) ) {
			if ( preg_match( '//u', $value ) && 0 !== strpos( $value, self::BIN ) ) {
				return $value;
			}
			return self::BIN . base64_encode( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::wrap( $v );
			}
		}
		return $value;
	}

	private static function unwrap( $value ) {
		if ( is_string( $value ) ) {
			return 0 === strpos( $value, self::BIN ) ? base64_decode( substr( $value, strlen( self::BIN ) ) ) : $value;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::unwrap( $v );
			}
		}
		return $value;
	}
}
