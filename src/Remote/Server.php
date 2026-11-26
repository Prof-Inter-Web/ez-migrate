<?php
/**
 * Receives signed requests from another Relay Migrate site.
 *
 * Uses admin-ajax.php rather than the REST API because security plugins often
 * block or rename the REST API on production sites.
 *
 * @package RelayMigrate
 */

namespace RelayMigrate\Remote;

use RelayMigrate\Operations;
use RelayMigrate\Settings;

defined( 'ABSPATH' ) || exit;

class Server {

	const ACTION = 'relay_migrate_remote';
	const MARKER = "RELAYv1\n";

	public static function register() {
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function handle() {
		@set_time_limit( 300 ); // phpcs:ignore
		ignore_user_abort( true );
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		try {
			$body = (string) file_get_contents( 'php://input' );
			$op   = isset( $_SERVER['HTTP_X_RELAY_OP'] ) ? (string) $_SERVER['HTTP_X_RELAY_OP'] : '';
			Signer::verify(
				Settings::get()['key'],
				$op,
				isset( $_SERVER['HTTP_X_RELAY_TIME'] ) ? (string) $_SERVER['HTTP_X_RELAY_TIME'] : '',
				isset( $_SERVER['HTTP_X_RELAY_NONCE'] ) ? (string) $_SERVER['HTTP_X_RELAY_NONCE'] : '',
				isset( $_SERVER['HTTP_X_RELAY_SIGNATURE'] ) ? (string) $_SERVER['HTTP_X_RELAY_SIGNATURE'] : '',
				$body
			);
			$payload = Codec::decode( $body );
			$result  = array( 'ok' => true, 'data' => Operations::dispatch( $op, $payload, true ) );
		} catch ( \Throwable $e ) {
			$result = array( 'ok' => false, 'error' => $e->getMessage() );
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo self::MARKER . base64_encode( Codec::encode( $result ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}
}
