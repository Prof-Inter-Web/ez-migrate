<?php
/**
 * Saved migration profiles: presets that can be run again in one click or from WP-CLI.
 *
 * @package EzMigrate
 */

namespace EzMigrate;

defined( 'ABSPATH' ) || exit;

class Profiles {

	const OPTION = 'ez_migrate_profiles';

	/** Config keys a profile may store. */
	const KEYS = array( 'intent', 'connection', 'pairs', 'auto_pairs', 'options', 'tables', 'database', 'backup', 'gzip', 'files', 'delete_extra' );

	/**
	 * @return array<int,array{id:string,name:string,config:array,created:int,last_run:int|null}>
	 */
	public static function all() {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( $list ) : array();
	}

	public static function find( $id_or_name ) {
		foreach ( self::all() as $p ) {
			if ( $p['id'] === $id_or_name || 0 === strcasecmp( $p['name'], (string) $id_or_name ) ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * Create or update a profile.
	 */
	public static function save( $name, array $config, $id = '' ) {
		$name = trim( wp_strip_all_tags( (string) $name ) );
		if ( '' === $name ) {
			throw new \InvalidArgumentException( __( 'Give the profile a name.', 'ez-migrate' ) );
		}
		$clean = array();
		foreach ( self::KEYS as $key ) {
			if ( array_key_exists( $key, $config ) ) {
				$clean[ $key ] = $config[ $key ];
			}
		}
		if ( empty( $clean['intent'] ) || ! in_array( $clean['intent'], array( 'push', 'pull', 'export', 'find_replace', 'backup' ), true ) ) {
			throw new \InvalidArgumentException( __( 'This kind of migration cannot be saved as a profile.', 'ez-migrate' ) );
		}

		$list  = self::all();
		$found = false;
		foreach ( $list as &$p ) {
			if ( '' !== $id && $p['id'] === $id ) {
				$p['name']   = $name;
				$p['config'] = $clean;
				$found       = $p;
			}
		}
		unset( $p );
		if ( ! $found ) {
			$found  = array(
				'id'       => wp_generate_password( 8, false, false ),
				'name'     => $name,
				'config'   => $clean,
				'created'  => time(),
				'last_run' => null,
			);
			$list[] = $found;
		}
		update_option( self::OPTION, $list, false );
		return $found;
	}

	public static function delete( $id ) {
		$list = array_values( array_filter( self::all(), function ( $p ) use ( $id ) {
			return $p['id'] !== $id;
		} ) );
		update_option( self::OPTION, $list, false );
		return $list;
	}

	public static function touch( $id ) {
		$list = self::all();
		foreach ( $list as &$p ) {
			if ( $p['id'] === $id ) {
				$p['last_run'] = time();
			}
		}
		unset( $p );
		update_option( self::OPTION, $list, false );
	}
}
