<?php
/**
 * Executes SQL statements produced by the Exporter (or read from a SQL file).
 *
 * @package RelayMigrate
 */

namespace RelayMigrate\Db;

defined( 'ABSPATH' ) || exit;

class Importer {

	/**
	 * Run statements. When $temp_only is true (the default) every statement must
	 * target a Relay Migrate temporary table, so a migration can never touch live
	 * tables before the final swap.
	 *
	 * @param string[] $statements
	 * @param bool     $temp_only
	 *
	 * @return int Number of statements executed.
	 */
	public static function run( array $statements, $temp_only = true ) {
		self::prepare_session();

		$count = 0;
		foreach ( $statements as $sql ) {
			$sql = trim( (string) $sql );
			if ( '' === $sql ) {
				continue;
			}
			if ( $temp_only && ! self::targets_temp_table( $sql ) ) {
				throw new \RuntimeException( 'Refusing to run a statement that does not target a temporary migration table: ' . substr( $sql, 0, 120 ) );
			}
			try {
				Db::query( $sql );
			} catch ( \RuntimeException $e ) {
				$fixed = self::compat_fix( $sql );
				if ( $fixed === $sql ) {
					throw $e;
				}
				Db::query( $fixed );
			}
			$count++;
		}
		return $count;
	}

	public static function prepare_session() {
		Db::query( 'SET SESSION FOREIGN_KEY_CHECKS = 0' );
		Db::query( "SET SESSION SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'" );
	}

	public static function targets_temp_table( $sql ) {
		$t = preg_quote( Db::TEMP_PREFIX, '/' );
		return (bool) preg_match( '/^(?:DROP TABLE IF EXISTS|CREATE TABLE|INSERT (?:IGNORE )?INTO) `' . $t . '/i', $sql );
	}

	/**
	 * Make a CREATE TABLE from a newer MySQL work on an older server (MySQL 8 collations on MariaDB, etc.).
	 */
	public static function compat_fix( $sql ) {
		if ( ! preg_match( '/^CREATE TABLE/i', $sql ) ) {
			return $sql;
		}
		$sql = preg_replace( '/utf8mb4_0900_\w+/i', 'utf8mb4_unicode_520_ci', $sql );
		$sql = preg_replace( '/utf8mb4_uca1400_\w+/i', 'utf8mb4_unicode_520_ci', $sql );
		$sql = preg_replace( '/utf8mb3_uca1400_\w+/i', 'utf8_unicode_520_ci', $sql );
		$sql = preg_replace( '/\s+COMPRESSION=\'[^\']*\'/i', '', $sql );
		return $sql;
	}
}
