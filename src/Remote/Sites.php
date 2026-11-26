<?php
/**
 * A migration talks to two "sites": this one (direct calls) and possibly a remote one (signed HTTP).
 *
 * @package RelayMigrate
 */

namespace RelayMigrate\Remote;

use RelayMigrate\Operations;

defined( 'ABSPATH' ) || exit;

interface Site {
	public function call( $op, array $payload = array() );
	public function is_remote();
}

class LocalSite implements Site {
	public function call( $op, array $payload = array() ) {
		return Operations::dispatch( $op, $payload, false );
	}

	public function is_remote() {
		return false;
	}
}

class RemoteSite implements Site {

	private $url;
	private $key;
	private $verify_ssl;
	private $auth;

	public function __construct( $url, $key, $verify_ssl = true ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			throw new \InvalidArgumentException( 'Invalid remote URL.' );
		}
		if ( isset( $parts['user'] ) ) {
			// http://user:pass@staging.example.com (sites behind HTTP basic auth).
			$this->auth = 'Basic ' . base64_encode( rawurldecode( $parts['user'] ) . ':' . rawurldecode( isset( $parts['pass'] ) ? $parts['pass'] : '' ) );
			$url        = preg_replace( '#^(https?://)[^@/]+@#i', '$1', $url );
		}
		$this->url        = untrailingslashit( $url );
		$this->key        = $key;
		$this->verify_ssl = $verify_ssl;
	}

	public function is_remote() {
		return true;
	}

	public function endpoint() {
		return $this->url . '/wp-admin/admin-ajax.php?action=' . Server::ACTION;
	}

	public function call( $op, array $payload = array() ) {
		// Retrying is only safe when running an operation twice does no harm.
		$attempts = in_array( $op, array( 'import_chunk', 'finalize' ), true ) ? 1 : 3;
		$body     = Codec::encode( $payload );
		$headers = array( 'Content-Type' => 'application/octet-stream' );
		if ( $this->auth ) {
			$headers['Authorization'] = $this->auth;
		}

		$last_error = '';
		for ( $attempt = 1; $attempt <= $attempts; $attempt++ ) {
			// A fresh signature for each attempt: nonces are single-use.
			$response = wp_remote_post(
				$this->endpoint(),
				array(
					'timeout'     => 180,
					'redirection' => 0,
					'sslverify'   => $this->verify_ssl,
					'headers'     => $headers + Signer::headers( $this->key, $op, $body ),
					'body'        => $body,
					'user-agent'  => 'RelayMigrate/' . RELAY_MIGRATE_VERSION,
				)
			);

			if ( is_wp_error( $response ) ) {
				$last_error = $response->get_error_message();
				if ( false !== stripos( $last_error, 'ssl' ) || false !== stripos( $last_error, 'certificate' ) ) {
					$last_error .= ' — ' . __( 'If the remote site uses a self-signed certificate, turn off SSL verification in the settings.', 'relay-migrate' );
					break;
				}
				sleep( $attempt );
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$text = (string) wp_remote_retrieve_body( $response );

			if ( in_array( $code, array( 301, 302, 307, 308 ), true ) ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				/* translators: %s: URL */
				throw new \RuntimeException( sprintf( __( 'The remote site redirects to %s. Use the URL shown in its own connection info.', 'relay-migrate' ), $location ) );
			}

			$pos = strpos( $text, Server::MARKER );
			if ( false === $pos ) {
				$last_error = self::describe_bad_response( $code, $text );
				if ( $code >= 500 || 0 === $code ) {
					sleep( $attempt );
					continue;
				}
				break;
			}

			$packed = base64_decode( trim( substr( $text, $pos + strlen( Server::MARKER ) ) ), true );
			$result = Codec::decode( false === $packed ? '' : $packed );
			if ( empty( $result['ok'] ) ) {
				throw new RemoteException( isset( $result['error'] ) ? $result['error'] : 'Unknown error on the remote site.' );
			}
			return isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
		}

		/* translators: %s: error message */
		throw new \RuntimeException( sprintf( __( 'Could not reach the remote site: %s', 'relay-migrate' ), $last_error ) );
	}

	private static function describe_bad_response( $code, $text ) {
		if ( '0' === trim( $text ) || '' === trim( $text ) ) {
			return sprintf( 'HTTP %d. Relay Migrate does not seem to be active on the remote site.', $code );
		}
		$plain = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) );
		return sprintf( 'HTTP %d: %s', $code, mb_substr( $plain, 0, 300 ) );
	}
}

class RemoteException extends \RuntimeException {
}
