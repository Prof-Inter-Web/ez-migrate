<?php
/**
 * Thin wrapper around WordPress' mysqli connection.
 *
 * Queries go straight to mysqli instead of $wpdb->query() so that wpdb's charset
 * "sanitizing" (strip_invalid_text) and placeholder escaping never alter data
 * being migrated.
 *
 * @package EzMigrate
 */

namespace EzMigrate\Db;

defined( 'ABSPATH' ) || exit;

class Db {

	const TEMP_PREFIX = '_ezmtmp_';
	const OLD_PREFIX  = '_ezmold_';

	/**
	 * Whether WordPress talks to MySQL/MariaDB through mysqli. When it does not
	 * (WordPress Playground and other SQLite setups emulate MySQL), every query
	 * goes through $wpdb instead.
	 */
	public static function native() {
		global $wpdb;
		if ( ! $wpdb->dbh && method_exists( $wpdb, 'db_connect' ) && ! defined( 'DB_ENGINE' ) ) {
			$wpdb->db_connect();
		}
		return $wpdb->dbh instanceof \mysqli;
	}

	/**
	 * @return \mysqli
	 */
	public static function link() {
		global $wpdb;
		if ( ! $wpdb->dbh instanceof \mysqli ) {
			$wpdb->db_connect();
		}
		if ( ! $wpdb->dbh instanceof \mysqli ) {
			throw new \RuntimeException( 'EZ Migrate needs a mysqli database connection.' );
		}
		return $wpdb->dbh;
	}

	/**
	 * @return \mysqli_result|bool
	 */
	public static function query( $sql ) {
		if ( ! self::native() ) {
			return self::wpdb_run( $sql, false );
		}
		try {
			$result = mysqli_query( self::link(), $sql );
		} catch ( \mysqli_sql_exception $e ) {
			throw new \RuntimeException( self::describe_error( $e->getMessage(), $sql ), (int) $e->getCode(), $e );
		}
		if ( false === $result ) {
			$link = self::link();
			throw new \RuntimeException( self::describe_error( mysqli_error( $link ), $sql ), mysqli_errno( $link ) );
		}
		return $result;
	}

	private static function describe_error( $error, $sql ) {
		$excerpt = strlen( $sql ) > 300 ? substr( $sql, 0, 300 ) . '…' : $sql;
		return sprintf( 'Database error: %s [%s]', $error, $excerpt );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( $sql ) {
		if ( ! self::native() ) {
			$rows = self::wpdb_run( $sql, true );
			return is_array( $rows ) ? $rows : array();
		}
		$result = self::query( $sql );
		if ( ! $result instanceof \mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	public static function value( $sql ) {
		$rows = self::rows( $sql );
		if ( empty( $rows ) ) {
			return null;
		}
		return reset( $rows[0] );
	}

	public static function esc( $value ) {
		if ( ! self::native() ) {
			// Same escaping as mysqli_real_escape_string() for utf8mb4.
			return strtr( (string) $value, array( '\\' => '\\\\', "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "'" => "\\'", '"' => '\\"', "\x1a" => '\\Z' ) );
		}
		return mysqli_real_escape_string( self::link(), (string) $value );
	}

	/**
	 * Run a query through $wpdb (SQLite and other non-mysqli setups).
	 *
	 * @return mixed
	 */
	private static function wpdb_run( $sql, $select ) {
		global $wpdb;
		$wpdb->check_current_query = false;
		$wpdb->last_error          = '';
		$suppress                  = $wpdb->suppress_errors( true );
		try {
			$result = $select ? $wpdb->get_results( $sql, ARRAY_A ) : $wpdb->query( $sql );
		} catch ( \Throwable $e ) {
			$wpdb->suppress_errors( $suppress );
			throw new \RuntimeException( self::describe_error( $e->getMessage(), $sql ), 0, $e );
		}
		$wpdb->suppress_errors( $suppress );
		if ( '' !== (string) $wpdb->last_error || ( ! $select && false === $result ) ) {
			throw new \RuntimeException( self::describe_error( wp_strip_all_tags( (string) $wpdb->last_error ), $sql ) );
		}
		return $result;
	}

	/**
	 * Rename tables. On MySQL this is one atomic RENAME TABLE; on SQLite
	 * (where RENAME TABLE is not supported) each table is copied.
	 *
	 * @param array<int,array{0:string,1:string}> $renames List of [from, to].
	 */
	public static function rename_tables( array $renames ) {
		if ( ! $renames ) {
			return;
		}
		if ( self::native() ) {
			$parts = array();
			foreach ( $renames as $pair ) {
				$parts[] = self::ident( $pair[0] ) . ' TO ' . self::ident( $pair[1] );
			}
			self::query( 'RENAME TABLE ' . implode( ', ', $parts ) );
			return;
		}
		foreach ( $renames as $pair ) {
			list( $from, $to ) = $pair;
			$create = self::rows( 'SHOW CREATE TABLE ' . self::ident( $from ) );
			$create = isset( $create[0]['Create Table'] ) ? $create[0]['Create Table'] : '';
			if ( '' === $create ) {
				throw new \RuntimeException( sprintf( 'Could not read the structure of %s.', $from ) );
			}
			$cols = array();
			foreach ( self::columns( $from ) as $c ) {
				if ( ! $c['generated'] ) {
					$cols[] = self::ident( $c['name'] );
				}
			}
			$cols = implode( ', ', $cols );
			self::query( 'DROP TABLE IF EXISTS ' . self::ident( $to ) );
			self::query( preg_replace( '/^CREATE TABLE `(?:[^`]|``)+`/', 'CREATE TABLE ' . self::ident( $to ), $create, 1 ) );
			self::query( 'INSERT INTO ' . self::ident( $to ) . ' (' . $cols . ') SELECT ' . $cols . ' FROM ' . self::ident( $from ) );
			self::query( 'DROP TABLE ' . self::ident( $from ) );
		}
	}

	public static function quote( $value ) {
		return "'" . self::esc( $value ) . "'";
	}

	public static function ident( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	public static function like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	public static function table_exists( $table ) {
		return null !== self::value( 'SHOW TABLES LIKE ' . self::quote( self::like( $table ) ) );
	}

	/**
	 * Base tables (no views) with their approximate size.
	 *
	 * @return array<int,array{name:string,rows:int,bytes:int}>
	 */
	public static function list_tables() {
		$tables = array();
		foreach ( self::rows( 'SHOW TABLE STATUS' ) as $row ) {
			if ( null === $row['Engine'] && 'VIEW' === strtoupper( (string) $row['Comment'] ) ) {
				continue;
			}
			$name = $row['Name'];
			if ( 0 === strpos( $name, self::TEMP_PREFIX ) || 0 === strpos( $name, self::OLD_PREFIX ) ) {
				continue;
			}
			$tables[] = array(
				'name'  => $name,
				'rows'  => (int) $row['Rows'],
				'bytes' => (int) $row['Data_length'] + (int) $row['Index_length'],
			);
		}
		return $tables;
	}

	/**
	 * Column metadata for a table.
	 *
	 * @return array<int,array{name:string,type:string,binary:bool,text:bool,generated:bool}>
	 */
	public static function columns( $table ) {
		$columns = array();
		foreach ( self::rows( 'SHOW FULL COLUMNS FROM ' . self::ident( $table ) ) as $row ) {
			$type  = strtolower( $row['Type'] );
			$base  = preg_replace( '/[\s(].*$/', '', $type );
			$extra = strtolower( (string) $row['Extra'] );

			$columns[] = array(
				'name'      => $row['Field'],
				'type'      => $type,
				'binary'    => in_array( $base, array( 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection' ), true ),
				'text'      => in_array( $base, array( 'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json' ), true ),
				'generated' => false !== strpos( $extra, 'generated' ) || false !== strpos( $extra, 'virtual' ) || false !== strpos( $extra, 'stored' ),
			);
		}
		return $columns;
	}

	/**
	 * Primary key columns, in order.
	 *
	 * @return string[]
	 */
	public static function primary_key( $table ) {
		$keys = array();
		foreach ( self::rows( 'SHOW KEYS FROM ' . self::ident( $table ) . " WHERE Key_name = 'PRIMARY'" ) as $row ) {
			$keys[ (int) $row['Seq_in_index'] ] = $row['Column_name'];
		}
		ksort( $keys );
		return array_values( $keys );
	}

	public static function max_allowed_packet() {
		try {
			return (int) self::value( 'SELECT @@max_allowed_packet' );
		} catch ( \RuntimeException $e ) {
			return 0;
		}
	}

	/**
	 * Drop every leftover temporary table.
	 */
	public static function drop_temp_tables() {
		foreach ( array( self::TEMP_PREFIX, self::OLD_PREFIX ) as $prefix ) {
			foreach ( self::rows( 'SHOW TABLES LIKE ' . self::quote( self::like( $prefix ) . '%' ) ) as $row ) {
				self::query( 'DROP TABLE IF EXISTS ' . self::ident( reset( $row ) ) );
			}
		}
	}
}
