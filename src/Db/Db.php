<?php
/**
 * Thin wrapper around WordPress' mysqli connection.
 *
 * Queries go straight to mysqli instead of $wpdb->query() so that wpdb's charset
 * "sanitizing" (strip_invalid_text) and placeholder escaping never alter data
 * being migrated.
 *
 * @package RelayMigrate
 */

namespace RelayMigrate\Db;

defined( 'ABSPATH' ) || exit;

class Db {

	const TEMP_PREFIX = '_rlytmp_';
	const OLD_PREFIX  = '_rlyold_';

	/**
	 * @return \mysqli
	 */
	public static function link() {
		global $wpdb;
		if ( ! $wpdb->dbh instanceof \mysqli ) {
			$wpdb->db_connect();
		}
		if ( ! $wpdb->dbh instanceof \mysqli ) {
			throw new \RuntimeException( 'Relay Migrate needs a mysqli database connection.' );
		}
		return $wpdb->dbh;
	}

	/**
	 * @return \mysqli_result|bool
	 */
	public static function query( $sql ) {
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
		return mysqli_real_escape_string( self::link(), (string) $value );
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
		return (int) self::value( 'SELECT @@max_allowed_packet' );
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
