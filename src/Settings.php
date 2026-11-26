<?php
/**
 * Plugin settings: connection key and what remote sites are allowed to do.
 *
 * @package RelayMigrate
 */

namespace RelayMigrate;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION = 'relay_migrate_settings';

	public static function defaults() {
		return array(
			'key'        => '',
			'allow_pull' => false,
			'allow_push' => false,
			'verify_ssl' => true,
		);
	}

	public static function get() {
		$settings = get_option( self::OPTION, array() );
		$settings = wp_parse_args( is_array( $settings ) ? $settings : array(), self::defaults() );
		if ( strlen( $settings['key'] ) < 32 ) {
			$settings['key'] = self::new_key();
			update_option( self::OPTION, $settings, false );
		}
		return $settings;
	}

	public static function update( array $changes ) {
		$settings = self::get();
		foreach ( array( 'allow_pull', 'allow_push', 'verify_ssl' ) as $flag ) {
			if ( array_key_exists( $flag, $changes ) ) {
				$settings[ $flag ] = (bool) $changes[ $flag ];
			}
		}
		update_option( self::OPTION, $settings, false );
		return $settings;
	}

	public static function regenerate_key() {
		$settings        = self::get();
		$settings['key'] = self::new_key();
		update_option( self::OPTION, $settings, false );
		return $settings['key'];
	}

	private static function new_key() {
		return wp_generate_password( 40, false, false );
	}

	/**
	 * What another site needs to connect to this one: URL on the first line, key on the second.
	 */
	public static function connection_info() {
		return untrailingslashit( site_url() ) . "\n" . self::get()['key'];
	}

	/**
	 * Parse pasted connection info ("URL\nKEY", or "URL KEY").
	 *
	 * @return array{url:string,key:string}
	 */
	public static function parse_connection_info( $text ) {
		$parts = preg_split( '/\s+/', trim( (string) $text ) );
		if ( count( $parts ) !== 2 || ! preg_match( '#^https?://#i', $parts[0] ) || strlen( $parts[1] ) < 32 ) {
			throw new \InvalidArgumentException( __( 'Paste the connection info from the other site: its URL on the first line and its key on the second.', 'relay-migrate' ) );
		}
		return array( 'url' => untrailingslashit( $parts[0] ), 'key' => $parts[1] );
	}
}
