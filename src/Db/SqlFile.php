<?php
/**
 * Reading and writing SQL dump files.
 *
 * @package RelayMigrate
 */

namespace RelayMigrate\Db;

defined( 'ABSPATH' ) || exit;

class SqlFile {

	/**
	 * Header written at the top of exports. Imports read it back to suggest find & replace values.
	 */
	public static function header( array $info ) {
		$lines = array(
			'-- Relay Migrate SQL export',
			'-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'-- Home URL: ' . $info['home_url'],
			'-- Site URL: ' . $info['site_url'],
			'-- Path: ' . $info['path'],
			'-- Table prefix: ' . $info['prefix'],
			'',
			'SET NAMES utf8mb4;',
			'SET FOREIGN_KEY_CHECKS = 0;',
			"SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';",
			'',
			'',
		);
		return implode( "\n", $lines );
	}

	/**
	 * Append text to a .sql or .sql.gz file.
	 */
	public static function append( $path, $text ) {
		if ( '.gz' === substr( $path, -3 ) ) {
			$fh = gzopen( $path, 'ab6' );
			if ( ! $fh ) {
				throw new \RuntimeException( 'Cannot write ' . basename( $path ) );
			}
			gzwrite( $fh, $text );
			gzclose( $fh );
			return;
		}
		if ( false === file_put_contents( $path, $text, FILE_APPEND ) ) {
			throw new \RuntimeException( 'Cannot write ' . basename( $path ) );
		}
	}

	public static function append_statements( $path, array $statements ) {
		if ( $statements ) {
			self::append( $path, implode( ";\n\n", $statements ) . ";\n\n" );
		}
	}

	/**
	 * Decompress a .gz file next to itself and return the new path.
	 */
	public static function gunzip( $path ) {
		$target = substr( $path, 0, -3 );
		$in     = gzopen( $path, 'rb' );
		$out    = fopen( $target, 'wb' );
		if ( ! $in || ! $out ) {
			throw new \RuntimeException( 'Cannot decompress ' . basename( $path ) );
		}
		while ( ! gzeof( $in ) ) {
			$chunk = gzread( $in, 1048576 );
			if ( false === $chunk ) {
				throw new \RuntimeException( 'The compressed file is corrupt.' );
			}
			fwrite( $out, $chunk );
		}
		gzclose( $in );
		fclose( $out );
		return $target;
	}

	/**
	 * Read the export header (first lines) if present.
	 *
	 * @return array<string,string>
	 */
	public static function read_header( $path ) {
		$fh = gzopen( $path, 'rb' ); // Also reads uncompressed files.
		if ( ! $fh ) {
			return array();
		}
		$head = (string) gzread( $fh, 4096 );
		gzclose( $fh );
		$info = array();
		$map  = array( 'Home URL' => 'home_url', 'Site URL' => 'site_url', 'Path' => 'path', 'Table prefix' => 'prefix' );
		foreach ( $map as $label => $key ) {
			if ( preg_match( '/^-- ' . preg_quote( $label, '/' ) . ': (.*)$/m', $head, $m ) ) {
				$info[ $key ] = trim( $m[1] );
			}
		}
		return $info;
	}

	/**
	 * Guess the table prefix used in a dump (the name of its options table, minus "options").
	 */
	public static function detect_prefix( $path ) {
		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			return null;
		}
		$carry = '';
		while ( ! feof( $fh ) ) {
			$buf = $carry . fread( $fh, 1048576 );
			if ( preg_match( '/CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`?(\w*?)options`?\s*\(/i', $buf, $m ) ) {
				fclose( $fh );
				return $m[1];
			}
			$carry = substr( $buf, -200 );
		}
		fclose( $fh );
		return null;
	}

	/**
	 * Read complete statements starting at a byte offset.
	 *
	 * @return array{statements:string[],offset:int,done:bool}
	 */
	public static function read_statements( $path, $offset, $max_bytes = 2097152 ) {
		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			throw new \RuntimeException( 'Cannot open ' . basename( $path ) );
		}
		$size = filesize( $path );
		fseek( $fh, $offset );

		$statements = array();
		$buffer     = '';
		$consumed   = 0;
		$eof        = false;
		$read_bytes = 0;

		while ( true ) {
			$parsed = self::split( $buffer );
			foreach ( $parsed['statements'] as $stmt ) {
				$statements[] = $stmt;
			}
			$buffer    = substr( $buffer, $parsed['consumed'] );
			$consumed += $parsed['consumed'];

			if ( $read_bytes >= $max_bytes && $statements ) {
				break;
			}
			if ( $eof ) {
				break;
			}
			$chunk = fread( $fh, 1048576 );
			if ( false === $chunk || '' === $chunk ) {
				$eof = true;
				// A final statement without a trailing semicolon.
				$tail = trim( self::strip_comments_only( $buffer ) );
				if ( '' !== $tail ) {
					$statements[] = $tail;
				}
				$consumed += strlen( $buffer );
				$buffer    = '';
				break;
			}
			$buffer     .= $chunk;
			$read_bytes += strlen( $chunk );
		}
		fclose( $fh );

		$new_offset = $offset + $consumed;
		return array(
			'statements' => $statements,
			'offset'     => $new_offset,
			'done'       => $new_offset >= $size,
		);
	}

	private static function strip_comments_only( $text ) {
		return preg_replace( '/^\s*(--[^\n]*|#[^\n]*)$/m', '', $text );
	}

	/**
	 * Split a buffer into complete statements. Only statements terminated by ";" are returned;
	 * "consumed" tells how many bytes of the buffer they used.
	 *
	 * @return array{statements:string[],consumed:int}
	 */
	public static function split( $buffer ) {
		$statements = array();
		$len        = strlen( $buffer );
		$i          = 0;
		$start      = 0;

		while ( $i < $len ) {
			$i += strcspn( $buffer, ";'\"`-#/", $i );
			if ( $i >= $len ) {
				break;
			}
			$ch = $buffer[ $i ];

			if ( ';' === $ch ) {
				$stmt = trim( self::strip_leading_comments( substr( $buffer, $start, $i - $start ) ) );
				if ( '' !== $stmt ) {
					$statements[] = $stmt;
				}
				$i++;
				$start = $i;
				continue;
			}

			if ( "'" === $ch || '"' === $ch || '`' === $ch ) {
				$j = $i + 1;
				while ( true ) {
					$j += strcspn( $buffer, $ch . ( '`' === $ch ? '' : '\\' ), $j );
					if ( $j >= $len ) {
						// Unterminated in this buffer: wait for more data.
						return array( 'statements' => $statements, 'consumed' => $start );
					}
					if ( '\\' === $buffer[ $j ] ) {
						$j += 2;
						continue;
					}
					if ( $j + 1 < $len && $buffer[ $j + 1 ] === $ch ) { // doubled quote escape
						$j += 2;
						continue;
					}
					if ( $j + 1 >= $len ) {
						return array( 'statements' => $statements, 'consumed' => $start );
					}
					break;
				}
				$i = $j + 1;
				continue;
			}

			if ( '-' === $ch || '#' === $ch ) {
				$is_comment = '#' === $ch || ( $i + 1 < $len && '-' === $buffer[ $i + 1 ] && ( $i + 2 >= $len || ctype_space( $buffer[ $i + 2 ] ) ) );
				if ( $is_comment ) {
					$nl = strpos( $buffer, "\n", $i );
					if ( false === $nl ) {
						return array( 'statements' => $statements, 'consumed' => $start );
					}
					$i = $nl + 1;
					continue;
				}
				$i++;
				continue;
			}

			if ( '/' === $ch && $i + 1 < $len && '*' === $buffer[ $i + 1 ] ) {
				$end = strpos( $buffer, '*/', $i + 2 );
				if ( false === $end ) {
					return array( 'statements' => $statements, 'consumed' => $start );
				}
				$i = $end + 2;
				continue;
			}
			$i++;
		}

		return array( 'statements' => $statements, 'consumed' => $start );
	}

	private static function strip_leading_comments( $sql ) {
		while ( true ) {
			$sql = ltrim( $sql );
			if ( preg_match( '/^(--[ \t][^\n]*|--\n|#[^\n]*)(\n|$)/', $sql, $m ) ) {
				$sql = substr( $sql, strlen( $m[0] ) );
				continue;
			}
			if ( 0 === strpos( $sql, '/*' ) && 0 !== strpos( $sql, '/*!' ) ) {
				$end = strpos( $sql, '*/' );
				if ( false === $end ) {
					return $sql;
				}
				$sql = substr( $sql, $end + 2 );
				continue;
			}
			return $sql;
		}
	}

	/**
	 * Rewrite the table name of an importable statement. Returns null for statements to skip.
	 *
	 * @param string   $sql
	 * @param callable $map Receives the original table name, returns the new one.
	 * @param string   $table Set to the original table name.
	 *
	 * @return string|null
	 */
	public static function rewrite_statement( $sql, callable $map, &$table = null ) {
		$patterns = array(
			'/^(DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?)`?([^`\s;,]+)`?/i',
			'/^(CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?)`?([^`\s(]+)`?/i',
			'/^((?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+)`?([^`\s(]+)`?/i',
		);
		foreach ( $patterns as $i => $pattern ) {
			if ( preg_match( $pattern, $sql, $m ) ) {
				$table = $m[2];
				$head  = 0 === $i ? 'DROP TABLE IF EXISTS ' : ( 1 === $i ? 'CREATE TABLE ' : null );
				if ( null === $head ) {
					$head = preg_replace( '/\s+/', ' ', strtoupper( trim( $m[1] ) ) ) . ' ';
					$head = str_replace( 'REPLACE INTO', 'INSERT INTO', $head ); // fresh table: same effect
				}
				return $head . Db::ident( $map( $table ) ) . substr( $sql, strlen( $m[0] ) );
			}
		}
		return null;
	}
}
