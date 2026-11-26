<?php
/**
 * Exports a table as SQL statements, in resumable chunks, applying find & replace.
 *
 * @package EzMigrate
 */

namespace EzMigrate\Db;

use EzMigrate\Replacer;

defined( 'ABSPATH' ) || exit;

class Exporter {

	const ROWS_PER_FETCH = 500;

	/**
	 * Export part of a table.
	 *
	 * @param array $args {
	 *     @type string     $table           Source table name.
	 *     @type string     $dest_table      Name to use in the generated SQL.
	 *     @type array|null $cursor          Null to start (emits DROP/CREATE), or the cursor returned last time.
	 *     @type array      $pairs           Find & replace pairs.
	 *     @type array      $options         skip_guid, exclude_transients, exclude_revisions, exclude_spam.
	 *     @type string     $source_prefix   Table prefix of the source site (used to recognise core tables).
	 *     @type int        $max_bytes       Stop after this many bytes of SQL.
	 *     @type int        $statement_bytes Maximum size of a single INSERT statement.
	 *     @type float      $time_limit      Stop after this many seconds.
	 * }
	 *
	 * @return array{statements:string[],cursor:array,done:bool,rows:int,bytes:int}
	 */
	public static function export_chunk( array $args ) {
		$table           = (string) $args['table'];
		$dest            = isset( $args['dest_table'] ) ? (string) $args['dest_table'] : $table;
		$cursor          = isset( $args['cursor'] ) ? $args['cursor'] : null;
		$options         = isset( $args['options'] ) ? (array) $args['options'] : array();
		$prefix          = isset( $args['source_prefix'] ) ? (string) $args['source_prefix'] : $GLOBALS['wpdb']->prefix;
		$max_bytes       = isset( $args['max_bytes'] ) ? max( 65536, (int) $args['max_bytes'] ) : 2 * MB_IN_BYTES;
		$statement_bytes = isset( $args['statement_bytes'] ) ? max( 16384, (int) $args['statement_bytes'] ) : 512 * KB_IN_BYTES;
		$time_limit      = isset( $args['time_limit'] ) ? (float) $args['time_limit'] : 5.0;
		$replacer        = new Replacer( isset( $args['pairs'] ) ? (array) $args['pairs'] : array() );
		$started         = microtime( true );

		if ( ! Db::table_exists( $table ) ) {
			throw new \RuntimeException( sprintf( 'Table %s does not exist.', $table ) );
		}

		$statements = array();
		$bytes      = 0;

		$columns  = array_values( array_filter( Db::columns( $table ), function ( $c ) {
			return ! $c['generated'];
		} ) );
		$pk       = Db::primary_key( $table );
		$by_name  = array();
		foreach ( $columns as $c ) {
			$by_name[ $c['name'] ] = $c;
		}
		$keyset = 1 === count( $pk ) && isset( $by_name[ $pk[0] ] ) && preg_match( '/^(tiny|small|medium|big)?int/', $by_name[ $pk[0] ]['type'] );

		if ( null === $cursor ) {
			$create = Db::rows( 'SHOW CREATE TABLE ' . Db::ident( $table ) );
			$create = isset( $create[0]['Create Table'] ) ? $create[0]['Create Table'] : '';
			if ( '' === $create ) {
				throw new \RuntimeException( sprintf( 'Could not read the structure of %s.', $table ) );
			}
			$create = preg_replace( '/^CREATE TABLE `(?:[^`]|``)+`/', 'CREATE TABLE ' . Db::ident( $dest ), $create, 1 );

			$statements[] = 'DROP TABLE IF EXISTS ' . Db::ident( $dest );
			$statements[] = $create;
			$bytes       += strlen( $create );
			$cursor       = $keyset ? array( 'mode' => 'key', 'last' => null ) : array( 'mode' => 'offset', 'offset' => 0 );
		}

		$skip_columns = array();
		if ( ! empty( $options['skip_guid'] ) && self::table_is( $table, $prefix, 'posts' ) ) {
			$skip_columns['guid'] = true;
		}

		$where = self::row_filter( $table, $prefix, $options );
		$cols  = implode( ', ', array_map( array( Db::class, 'ident' ), wp_list_pluck( $columns, 'name' ) ) );
		$head  = 'INSERT INTO ' . Db::ident( $dest ) . ' (' . $cols . ') VALUES ';
		$order = empty( $pk ) ? '' : ' ORDER BY ' . implode( ', ', array_map( array( Db::class, 'ident' ), $pk ) );

		$total_rows = 0;
		$done       = false;
		$values     = array();
		$values_len = 0;

		while ( true ) {
			$conditions = $where;
			if ( 'key' === $cursor['mode'] && null !== $cursor['last'] ) {
				$conditions[] = Db::ident( $pk[0] ) . ' > ' . Db::quote( $cursor['last'] );
			}
			$sql = 'SELECT ' . $cols . ' FROM ' . Db::ident( $table );
			if ( $conditions ) {
				$sql .= ' WHERE ' . implode( ' AND ', $conditions );
			}
			$sql .= $order . ' LIMIT ' . self::ROWS_PER_FETCH;
			if ( 'offset' === $cursor['mode'] ) {
				$sql .= ' OFFSET ' . (int) $cursor['offset'];
			}

			$rows = Db::rows( $sql );

			foreach ( $rows as $row ) {
				$encoded = array();
				foreach ( $columns as $c ) {
					$v = $row[ $c['name'] ];
					if ( null === $v ) {
						$encoded[] = 'NULL';
					} elseif ( $c['binary'] ) {
						$encoded[] = '' === $v ? "''" : '0x' . bin2hex( $v );
					} else {
						if ( $c['text'] && ! isset( $skip_columns[ $c['name'] ] ) ) {
							$v = $replacer->replace( $v );
						}
						$encoded[] = Db::quote( $v );
					}
				}
				$tuple = '(' . implode( ',', $encoded ) . ')';

				if ( $values && $values_len + strlen( $tuple ) > $statement_bytes ) {
					$statements[] = $head . implode( ',', $values );
					$values       = array();
					$values_len   = 0;
				}
				$values[]    = $tuple;
				$values_len += strlen( $tuple ) + 1;
				$bytes      += strlen( $tuple ) + 1;
				$total_rows++;

				if ( 'key' === $cursor['mode'] ) {
					$cursor['last'] = $row[ $pk[0] ];
				} else {
					$cursor['offset']++;
				}
			}

			if ( count( $rows ) < self::ROWS_PER_FETCH ) {
				$done = true;
				break;
			}
			if ( $bytes >= $max_bytes || ( microtime( true ) - $started ) >= $time_limit ) {
				break;
			}
		}

		if ( $values ) {
			$statements[] = $head . implode( ',', $values );
		}

		return array(
			'statements' => $statements,
			'cursor'     => $cursor,
			'done'       => $done,
			'rows'       => $total_rows,
			'bytes'      => $bytes,
		);
	}

	/**
	 * Does $table look like the given core table of a site with $prefix?
	 */
	public static function table_is( $table, $prefix, $name ) {
		return $table === $prefix . $name;
	}

	/**
	 * WHERE conditions that drop data the user chose not to migrate.
	 *
	 * @return string[]
	 */
	private static function row_filter( $table, $prefix, array $options ) {
		$where = array();
		if ( ! empty( $options['exclude_transients'] ) && self::table_is( $table, $prefix, 'options' ) ) {
			$where[] = "`option_name` NOT LIKE '\\_transient\\_%'";
			$where[] = "`option_name` NOT LIKE '\\_site\\_transient\\_%'";
		}
		if ( ! empty( $options['exclude_revisions'] ) && self::table_is( $table, $prefix, 'posts' ) ) {
			$where[] = "`post_type` <> 'revision'";
		}
		if ( ! empty( $options['post_types'] ) && is_array( $options['post_types'] ) ) {
			$types = implode( ',', array_map( array( Db::class, 'quote' ), array_map( 'strval', $options['post_types'] ) ) );
			if ( self::table_is( $table, $prefix, 'posts' ) ) {
				$where[] = '`post_type` IN (' . $types . ')';
			} elseif ( self::table_is( $table, $prefix, 'postmeta' ) ) {
				$where[] = '`post_id` IN (SELECT `ID` FROM ' . Db::ident( $prefix . 'posts' ) . ' WHERE `post_type` IN (' . $types . '))';
			}
		}
		if ( ! empty( $options['exclude_spam'] ) && self::table_is( $table, $prefix, 'comments' ) ) {
			$where[] = "`comment_approved` <> 'spam'";
		}
		return $where;
	}
}
