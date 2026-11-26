<?php
/**
 * The unit operations a migration is made of. They run either locally or on
 * the remote site (through Remote\Server), with the same code on both ends.
 *
 * @package EzMigrate
 */

namespace EzMigrate;

use EzMigrate\Db\Db;
use EzMigrate\Db\Exporter;
use EzMigrate\Db\Finalizer;
use EzMigrate\Db\Importer;
use EzMigrate\Files\Files;

defined( 'ABSPATH' ) || exit;

class Operations {

	/** Which permission a remote caller needs for each operation. */
	const PERMISSIONS = array(
		'info'         => 'any',
		'export_chunk' => 'pull',
		'files_read'   => 'pull',
		'prepare'      => 'push',
		'import_chunk' => 'push',
		'finalize'     => 'push',
		'files_write'  => 'push',
		'files_delete' => 'push',
		'files_scan'   => 'either',
		'cleanup'      => 'either',
	);

	/**
	 * @param string $op
	 * @param array  $payload
	 * @param bool   $remote Called by another site (enforces the allow push / pull settings).
	 *
	 * @return array
	 */
	public static function dispatch( $op, array $payload, $remote ) {
		if ( ! isset( self::PERMISSIONS[ $op ] ) ) {
			throw new \InvalidArgumentException( 'Unknown operation: ' . $op );
		}
		if ( $remote ) {
			self::check_permission( self::PERMISSIONS[ $op ] );
		}
		if ( is_multisite() && 'info' !== $op ) {
			throw new \RuntimeException( __( 'Multisite networks are not supported yet.', 'ez-migrate' ) );
		}
		$method = 'op_' . $op;
		return self::$method( $payload );
	}

	private static function check_permission( $needed ) {
		$s = Settings::get();
		$ok = 'any' === $needed
			|| ( 'pull' === $needed && $s['allow_pull'] )
			|| ( 'push' === $needed && $s['allow_push'] )
			|| ( 'either' === $needed && ( $s['allow_pull'] || $s['allow_push'] ) );
		if ( ! $ok ) {
			$what = 'push' === $needed ? __( 'Allow push (accept data from other sites)', 'ez-migrate' ) : __( 'Allow pull (let other sites download this site)', 'ez-migrate' );
			/* translators: %s: setting label */
			throw new \RuntimeException( sprintf( __( 'The remote site refuses this. Turn on "%s" in its EZ Migrate settings.', 'ez-migrate' ), $what ) );
		}
	}

	/**
	 * Largest request body this site accepts comfortably.
	 */
	public static function max_request_bytes() {
		$post = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) );
		$post = $post > 0 ? $post : 8 * MB_IN_BYTES;
		return (int) min( 8 * MB_IN_BYTES, $post * 0.6 );
	}

	private static function op_info() {
		global $wpdb;
		$s     = Settings::get();
		$roots = array();
		foreach ( array( 'themes', 'plugins', 'muplugins' ) as $root ) {
			$roots[ $root ] = Files::top_level( $root );
		}
		return array(
			'plugin_version'     => EZ_MIGRATE_VERSION,
			'home_url'           => untrailingslashit( home_url() ),
			'site_url'           => untrailingslashit( site_url() ),
			'path'               => untrailingslashit( wp_normalize_path( ABSPATH ) ),
			'uploads_path'       => Files::root_path( 'uploads' ),
			'prefix'             => $wpdb->prefix,
			'multisite'          => is_multisite(),
			'wp_version'         => get_bloginfo( 'version' ),
			'php_version'        => PHP_VERSION,
			'db_version'         => (string) Db::value( 'SELECT VERSION()' ),
			'tables'             => Db::list_tables(),
			'max_request_bytes'  => self::max_request_bytes(),
			'max_allowed_packet' => Db::max_allowed_packet(),
			'allow_pull'         => (bool) $s['allow_pull'],
			'allow_push'         => (bool) $s['allow_push'],
			'roots'              => $roots,
			'post_types'         => self::post_types(),
		);
	}

	/**
	 * Post types present in the database, with their number of rows.
	 */
	private static function post_types() {
		global $wpdb;
		$out = array();
		if ( ! Db::table_exists( $wpdb->prefix . 'posts' ) ) {
			return $out;
		}
		foreach ( Db::rows( 'SELECT post_type, COUNT(*) AS n FROM ' . Db::ident( $wpdb->prefix . 'posts' ) . ' GROUP BY post_type ORDER BY post_type' ) as $row ) {
			$out[] = array( 'name' => $row['post_type'], 'count' => (int) $row['n'] );
		}
		return $out;
	}

	private static function op_prepare() {
		Db::drop_temp_tables();
		return array( 'ok' => true );
	}

	private static function op_export_chunk( array $p ) {
		return Exporter::export_chunk( $p );
	}

	private static function op_import_chunk( array $p ) {
		return array( 'executed' => Importer::run( (array) $p['statements'], true ) );
	}

	private static function op_finalize( array $p ) {
		return Finalizer::finalize( $p );
	}

	private static function op_cleanup() {
		Db::drop_temp_tables();
		return array( 'ok' => true );
	}

	private static function op_files_scan( array $p ) {
		$root = (string) $p['root'];
		$only = isset( $p['only'] ) && is_array( $p['only'] ) ? array_map( 'strval', $p['only'] ) : null;
		return array( 'files' => Files::scan( $root, $only ) );
	}

	private static function op_files_read( array $p ) {
		return array( 'items' => Files::read( (string) $p['root'], (array) $p['items'] ) );
	}

	private static function op_files_write( array $p ) {
		return Files::write( (string) $p['root'], (array) $p['items'] );
	}

	private static function op_files_delete( array $p ) {
		return array( 'deleted' => Files::delete( (string) $p['root'], (array) $p['paths'] ) );
	}
}
