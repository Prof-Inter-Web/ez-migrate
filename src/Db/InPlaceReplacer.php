<?php
/**
 * Runs find & replace over the rows of an existing table (used after a SQL file import).
 *
 * @package RelayMigrate
 */

namespace RelayMigrate\Db;

use RelayMigrate\Replacer;

defined( 'ABSPATH' ) || exit;

class InPlaceReplacer {

	const ROWS_PER_FETCH = 500;

	/**
	 * @param string $table      Table to update.
	 * @param array  $pairs      Find & replace pairs.
	 * @param int    $offset     Row offset to resume from.
	 * @param float  $time_limit Seconds.
	 * @param array  $skip       Column names to leave alone.
	 *
	 * @return array{offset:int,done:bool,updated:int,skipped:bool}
	 */
	public static function run( $table, array $pairs, $offset, $time_limit = 5.0, array $skip = array() ) {
		$replacer = new Replacer( $pairs );
		$pk       = Db::primary_key( $table );
		if ( ! $replacer->has_pairs() ) {
			return array( 'offset' => $offset, 'done' => true, 'updated' => 0, 'skipped' => false );
		}
		if ( empty( $pk ) ) {
			return array( 'offset' => $offset, 'done' => true, 'updated' => 0, 'skipped' => true );
		}

		$text = array();
		foreach ( Db::columns( $table ) as $c ) {
			if ( $c['text'] && ! $c['generated'] && ! in_array( $c['name'], $skip, true ) ) {
				$text[] = $c['name'];
			}
		}
		if ( empty( $text ) ) {
			return array( 'offset' => $offset, 'done' => true, 'updated' => 0, 'skipped' => false );
		}

		$select  = array_unique( array_merge( $pk, $text ) );
		$started = microtime( true );
		$updated = 0;
		$done    = false;

		Importer::prepare_session();

		while ( microtime( true ) - $started < $time_limit ) {
			$rows = Db::rows(
				'SELECT ' . implode( ', ', array_map( array( Db::class, 'ident' ), $select ) ) . ' FROM ' . Db::ident( $table )
				. ' ORDER BY ' . implode( ', ', array_map( array( Db::class, 'ident' ), $pk ) )
				. ' LIMIT ' . self::ROWS_PER_FETCH . ' OFFSET ' . (int) $offset
			);
			foreach ( $rows as $row ) {
				$set = array();
				foreach ( $text as $col ) {
					if ( null === $row[ $col ] ) {
						continue;
					}
					$new = $replacer->replace( $row[ $col ] );
					if ( $new !== $row[ $col ] ) {
						$set[] = Db::ident( $col ) . ' = ' . Db::quote( $new );
					}
				}
				if ( $set ) {
					$where = array();
					foreach ( $pk as $key ) {
						$where[] = Db::ident( $key ) . ' = ' . Db::quote( $row[ $key ] );
					}
					Db::query( 'UPDATE ' . Db::ident( $table ) . ' SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ) . ' LIMIT 1' );
					$updated++;
				}
			}
			$offset += count( $rows );
			if ( count( $rows ) < self::ROWS_PER_FETCH ) {
				$done = true;
				break;
			}
		}

		return array( 'offset' => $offset, 'done' => $done, 'updated' => $updated, 'skipped' => false );
	}
}
