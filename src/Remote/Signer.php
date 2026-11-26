<?php
/**
 * HMAC request signing between two sites sharing a connection key.
 *
 * @package EzMigrate
 */

namespace EzMigrate\Remote;

defined( 'ABSPATH' ) || exit;

class Signer {

	const MAX_SKEW = 600;

	public static function signature( $key, $op, $time, $nonce, $body ) {
		return hash_hmac( 'sha256', implode( "\n", array( 'ez-migrate-v1', $op, $time, $nonce, hash( 'sha256', $body ) ) ), $key );
	}

	/**
	 * @return array<string,string>
	 */
	public static function headers( $key, $op, $body ) {
		$time  = (string) time();
		$nonce = bin2hex( random_bytes( 16 ) );
		return array(
			'X-EzMigrate-Op'        => $op,
			'X-EzMigrate-Time'      => $time,
			'X-EzMigrate-Nonce'     => $nonce,
			'X-EzMigrate-Signature' => self::signature( $key, $op, $time, $nonce, $body ),
		);
	}

	/**
	 * @throws \RuntimeException When the request is not authentic.
	 */
	public static function verify( $key, $op, $time, $nonce, $signature, $body ) {
		if ( ! preg_match( '/^[a-z_]{2,40}$/', (string) $op ) || ! ctype_digit( (string) $time ) || ! preg_match( '/^[a-f0-9]{32}$/', (string) $nonce ) ) {
			throw new \RuntimeException( 'Malformed request.' );
		}
		if ( abs( time() - (int) $time ) > self::MAX_SKEW ) {
			throw new \RuntimeException( 'The clocks of the two servers differ by more than 10 minutes.' );
		}
		$expected = self::signature( $key, $op, $time, $nonce, $body );
		if ( ! hash_equals( $expected, (string) $signature ) ) {
			throw new \RuntimeException( 'Invalid connection key. Copy the connection info again from the remote site.' );
		}
		$seen = 'ezm_nonce_' . $nonce;
		if ( get_transient( $seen ) ) {
			throw new \RuntimeException( 'This request was already received (replay refused).' );
		}
		set_transient( $seen, 1, 2 * self::MAX_SKEW );
	}
}
