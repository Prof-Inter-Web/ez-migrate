<?php
/**
 * Swaps the imported temporary tables in place of the live ones.
 *
 * @package EzMigrate
 */

namespace EzMigrate\Db;

use EzMigrate\Settings;

defined( 'ABSPATH' ) || exit;

class Finalizer {

	/**
	 * @param array $args {
	 *     @type string[] $tables                 Final (destination) table names whose temp copy should go live.
	 *     @type string   $source_prefix          Table prefix the data came from.
	 *     @type bool     $keep_active_plugins    Keep the destination's active plugins list.
	 *     @type bool     $keep_blog_public       Keep the destination's "discourage search engines" setting.
	 * }
	 *
	 * @return array{tables:int}
	 */
	public static function finalize( array $args ) {
		global $wpdb;

		$tables        = array_values( array_unique( array_map( 'strval', (array) $args['tables'] ) ) );
		$source_prefix = isset( $args['source_prefix'] ) ? (string) $args['source_prefix'] : $wpdb->prefix;
		$dest_prefix   = $wpdb->prefix;
		$options_table = $dest_prefix . 'options';

		foreach ( $tables as $table ) {
			if ( ! Db::table_exists( Db::TEMP_PREFIX . $table ) ) {
				throw new \RuntimeException( sprintf( 'The migrated copy of %s is missing; nothing was changed.', $table ) );
			}
		}

		// Values that must survive the swap, read from the live options table.
		$preserve = array( Settings::OPTION, \EzMigrate\Profiles::OPTION );
		if ( ! empty( $args['keep_active_plugins'] ) ) {
			$preserve[] = 'active_plugins';
		}
		if ( ! empty( $args['keep_blog_public'] ) ) {
			$preserve[] = 'blog_public';
		}
		$preserved = array();
		if ( Db::table_exists( $options_table ) ) {
			foreach ( $preserve as $name ) {
				$rows = Db::rows( 'SELECT option_value, autoload FROM ' . Db::ident( $options_table ) . ' WHERE option_name = ' . Db::quote( $name ) );
				if ( $rows ) {
					$preserved[ $name ] = $rows[0];
				}
			}
		}

		// One atomic RENAME for all tables: live -> old, temp -> live.
		$renames = array();
		$old     = array();
		foreach ( $tables as $table ) {
			if ( Db::table_exists( $table ) ) {
				$old_name = substr( Db::OLD_PREFIX . $table, 0, 64 );
				Db::query( 'DROP TABLE IF EXISTS ' . Db::ident( $old_name ) );
				$renames[] = Db::ident( $table ) . ' TO ' . Db::ident( $old_name );
				$old[]     = $old_name;
			}
			$renames[] = Db::ident( Db::TEMP_PREFIX . $table ) . ' TO ' . Db::ident( $table );
		}
		Db::query( 'RENAME TABLE ' . implode( ', ', $renames ) );
		foreach ( $old as $old_name ) {
			Db::query( 'DROP TABLE IF EXISTS ' . Db::ident( $old_name ) );
		}

		if ( Db::table_exists( $options_table ) ) {
			// Prefix-dependent keys when source and destination prefixes differ.
			if ( $source_prefix !== $dest_prefix ) {
				Db::query( 'UPDATE ' . Db::ident( $options_table ) . ' SET option_name = ' . Db::quote( $dest_prefix . 'user_roles' ) . ' WHERE option_name = ' . Db::quote( $source_prefix . 'user_roles' ) );
				$usermeta = $dest_prefix . 'usermeta';
				if ( in_array( $usermeta, $tables, true ) ) {
					Db::query(
						'UPDATE ' . Db::ident( $usermeta ) . ' SET meta_key = CONCAT(' . Db::quote( $dest_prefix ) . ', SUBSTRING(meta_key, ' . ( strlen( $source_prefix ) + 1 ) . '))'
						. ' WHERE meta_key LIKE ' . Db::quote( Db::like( $source_prefix ) . '%' )
					);
				}
			}

			foreach ( $preserved as $name => $row ) {
				Db::query( 'DELETE FROM ' . Db::ident( $options_table ) . ' WHERE option_name = ' . Db::quote( $name ) );
				Db::query(
					'INSERT INTO ' . Db::ident( $options_table ) . ' (option_name, option_value, autoload) VALUES ('
					. Db::quote( $name ) . ', ' . Db::quote( $row['option_value'] ) . ', ' . Db::quote( $row['autoload'] ) . ')'
				);
			}

			// Keep this plugin active on the destination.
			$active = Db::value( 'SELECT option_value FROM ' . Db::ident( $options_table ) . " WHERE option_name = 'active_plugins'" );
			$list   = is_string( $active ) ? @unserialize( $active, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore
			$list   = is_array( $list ) ? $list : array();
			$self   = plugin_basename( EZ_MIGRATE_FILE );
			if ( ! in_array( $self, $list, true ) ) {
				$list[] = $self;
				Db::query( 'DELETE FROM ' . Db::ident( $options_table ) . " WHERE option_name = 'active_plugins'" );
				Db::query( 'INSERT INTO ' . Db::ident( $options_table ) . " (option_name, option_value, autoload) VALUES ('active_plugins', " . Db::quote( serialize( array_values( $list ) ) ) . ", 'yes')" );
			}

			Db::query( 'DELETE FROM ' . Db::ident( $options_table ) . " WHERE option_name = 'rewrite_rules'" );
		}

		wp_cache_flush();

		return array( 'tables' => count( $tables ) );
	}
}
