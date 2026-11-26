<?php
/**
 * Find & replace engine that is safe for PHP-serialized and JSON data.
 *
 * The overall approach (recursing into nested serialized data, replacing only
 * values and never array keys, also handling JSON-escaped URLs) follows the
 * GPL-licensed WP Migrate Lite plugin by Delicious Brains / WP Engine, itself
 * derived from interconnect/it's Search-Replace-DB.
 *
 * Unlike that implementation, serialized data is never unserialize()'d here:
 * it is rewritten token by token, so objects of unknown classes, references
 * (r:/R:) and enums survive untouched and no object is ever instantiated.
 *
 * @package RelayMigrate
 */

namespace RelayMigrate;

defined( 'ABSPATH' ) || defined( 'RELAY_MIGRATE_TESTING' ) || exit;

class Replacer {

	const MAX_DEPTH = 512;

	/** @var array<int,array{find:string,replace:string,regex:bool,ci:bool}> */
	private $pairs = array();

	/** @var array<int,string> Plain (non-regex) needles used to skip work quickly. */
	private $needles = array();

	/** @var array<string,string>|null Case-sensitive plain pairs, applied in one pass. */
	private $strtr_map = null;

	/** @var bool Whether a regex pair exists (disables the quick precheck). */
	private $has_regex = false;

	/**
	 * @param array $pairs List of arrays with keys find, replace, and optional regex (bool), case_insensitive (bool).
	 *
	 * @throws \InvalidArgumentException On an invalid regular expression.
	 */
	public function __construct( array $pairs ) {
		foreach ( $pairs as $pair ) {
			$find    = isset( $pair['find'] ) ? (string) $pair['find'] : '';
			$replace = isset( $pair['replace'] ) ? (string) $pair['replace'] : '';
			$regex   = ! empty( $pair['regex'] );
			$ci      = ! empty( $pair['case_insensitive'] );

			if ( '' === $find || ( ! $regex && $find === $replace ) ) {
				continue;
			}

			if ( $regex ) {
				if ( false === @preg_match( $find, '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					throw new \InvalidArgumentException( sprintf( 'Invalid regular expression: %s', $find ) );
				}
				$this->has_regex = true;
				$this->pairs[]   = array( 'find' => $find, 'replace' => $replace, 'regex' => true, 'ci' => false );
				continue;
			}

			$this->add_plain( $find, $replace, $ci );

			// URLs stored inside JSON usually have their slashes escaped ("http:\/\/example.com").
			$json_find    = self::json_escape( $find );
			$json_replace = self::json_escape( $replace );
			if ( $json_find !== $find ) {
				$this->add_plain( $json_find, $json_replace, $ci );
			}
		}
	}

	private function add_plain( $find, $replace, $ci ) {
		$this->pairs[]   = array( 'find' => $find, 'replace' => $replace, 'regex' => false, 'ci' => $ci );
		$this->needles[] = $ci ? strtolower( $find ) : $find;
	}

	private static function json_escape( $value ) {
		$encoded = json_encode( $value, JSON_UNESCAPED_UNICODE );
		return false === $encoded ? $value : substr( $encoded, 1, -1 );
	}

	public function has_pairs() {
		return ! empty( $this->pairs );
	}

	/**
	 * Replace inside a database value. Non-strings are returned untouched.
	 *
	 * @param mixed $value
	 *
	 * @return mixed
	 */
	public function replace( $value ) {
		if ( ! is_string( $value ) || '' === $value || empty( $this->pairs ) ) {
			return $value;
		}
		if ( ! $this->might_match( $value ) ) {
			return $value;
		}
		return $this->replace_string( $value, 0 );
	}

	/**
	 * Cheap test: can any pair possibly match this string?
	 */
	private function might_match( $value ) {
		if ( $this->has_regex ) {
			return true;
		}
		$lower = null;
		foreach ( $this->pairs as $i => $pair ) {
			if ( $pair['ci'] ) {
				if ( null === $lower ) {
					$lower = strtolower( $value );
				}
				if ( false !== strpos( $lower, $this->needles[ $i ] ) ) {
					return true;
				}
			} elseif ( false !== strpos( $value, $pair['find'] ) ) {
				return true;
			}
		}
		return false;
	}

	private function replace_string( $value, $depth ) {
		if ( self::looks_serialized( $value ) ) {
			$rewritten = $this->rewrite_serialized( $value, $depth );
			// Serialized but unparseable: leave untouched rather than corrupt it.
			return null === $rewritten ? $value : $rewritten;
		}
		return $this->apply_pairs( $value );
	}

	/**
	 * Apply every pair to a plain string.
	 *
	 * Case-sensitive plain pairs are applied together with strtr(): the longest
	 * match wins and replaced text is never scanned again, so replacing
	 * "http://site.test" with "https://site.test/sub" next to a "//site.test"
	 * pair cannot produce "/sub/sub".
	 */
	public function apply_pairs( $subject ) {
		if ( null === $this->strtr_map ) {
			$this->strtr_map = array();
			foreach ( $this->pairs as $pair ) {
				if ( ! $pair['regex'] && ! $pair['ci'] && ! isset( $this->strtr_map[ $pair['find'] ] ) ) {
					$this->strtr_map[ $pair['find'] ] = $pair['replace'];
				}
			}
		}
		if ( $this->strtr_map ) {
			$subject = strtr( $subject, $this->strtr_map );
		}
		foreach ( $this->pairs as $pair ) {
			if ( $pair['regex'] ) {
				$result = preg_replace( $pair['find'], $pair['replace'], $subject );
				if ( null !== $result ) {
					$subject = $result;
				}
			} elseif ( $pair['ci'] ) {
				$subject = str_ireplace( $pair['find'], $pair['replace'], $subject );
			}
		}
		return $subject;
	}

	/**
	 * Same idea as WordPress' is_serialized(), without depending on WordPress.
	 */
	public static function looks_serialized( $data ) {
		if ( ! is_string( $data ) ) {
			return false;
		}
		$data = trim( $data );
		if ( 'N;' === $data ) {
			return true;
		}
		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return false;
		}
		$last = substr( $data, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return false;
		}
		return (bool) preg_match( '/^(?:s:\d+:"|a:\d+:\{|O:\d+:"|C:\d+:"|E:\d+:"|[bid]:[^;]+;$)/', $data );
	}

	/**
	 * Rewrite a serialized string, applying replacements to string values and fixing their lengths.
	 *
	 * @return string|null Null when the input cannot be parsed.
	 */
	public function rewrite_serialized( $value, $depth = 0 ) {
		$trimmed = trim( $value );
		$start   = strpos( $value, $trimmed );
		$lead    = substr( $value, 0, $start );
		$trail   = substr( $value, $start + strlen( $trimmed ) );

		$pos = 0;
		$out = $this->parse_value( $trimmed, $pos, $depth, false );
		if ( null === $out || strlen( $trimmed ) !== $pos ) {
			return null;
		}
		return $lead . $out . $trail;
	}

	/**
	 * @return string|null
	 */
	private function parse_value( $s, &$pos, $depth, $is_key ) {
		if ( $depth > self::MAX_DEPTH || ! isset( $s[ $pos ] ) ) {
			return null;
		}
		$type = $s[ $pos ];

		switch ( $type ) {
			case 'N':
				if ( 'N;' !== substr( $s, $pos, 2 ) ) {
					return null;
				}
				$pos += 2;
				return 'N;';

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				if ( ! preg_match( '/\G[bidrR]:([^;:"{}]*);/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$pos += strlen( $m[0] );
				return $m[0];

			case 's':
				if ( ! preg_match( '/\Gs:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$len   = (int) $m[1];
				$begin = $pos + strlen( $m[0] );
				if ( '";' !== substr( $s, $begin + $len, 2 ) ) {
					return null;
				}
				$str = (string) substr( $s, $begin, $len );
				$pos = $begin + $len + 2;
				if ( ! $is_key ) {
					$str = $this->replace_string( $str, $depth + 1 );
				}
				return 's:' . strlen( $str ) . ':"' . $str . '";';

			case 'E':
				if ( ! preg_match( '/\GE:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$len   = (int) $m[1];
				$begin = $pos + strlen( $m[0] );
				if ( '";' !== substr( $s, $begin + $len, 2 ) ) {
					return null;
				}
				$pos = $begin + $len + 2;
				return substr( $s, $begin - strlen( $m[0] ), strlen( $m[0] ) + $len + 2 );

			case 'a':
				if ( $is_key || ! preg_match( '/\Ga:(\d+):\{/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$pos += strlen( $m[0] );
				$body = $this->parse_members( $s, $pos, (int) $m[1], $depth );
				return null === $body ? null : $m[0] . $body;

			case 'O':
				if ( $is_key || ! preg_match( '/\GO:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$len   = (int) $m[1];
				$begin = $pos + strlen( $m[0] );
				$class = substr( $s, $begin, $len );
				if ( ! preg_match( '/\G":(\d+):\{/', $s, $m2, 0, $begin + $len ) ) {
					return null;
				}
				$pos  = $begin + $len + strlen( $m2[0] );
				$body = $this->parse_members( $s, $pos, (int) $m2[1], $depth );
				return null === $body ? null : 'O:' . $len . ':"' . $class . $m2[0] . $body;

			case 'C':
				// Custom-serialized object: its payload is opaque, so copy it verbatim.
				if ( $is_key || ! preg_match( '/\GC:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$len   = (int) $m[1];
				$begin = $pos + strlen( $m[0] );
				if ( ! preg_match( '/\G":(\d+):\{/', $s, $m2, 0, $begin + $len ) ) {
					return null;
				}
				$data_start = $begin + $len + strlen( $m2[0] );
				$data_len   = (int) $m2[1];
				if ( '}' !== substr( $s, $data_start + $data_len, 1 ) ) {
					return null;
				}
				$end = $data_start + $data_len + 1;
				$out = substr( $s, $pos, $end - $pos );
				$pos = $end;
				return $out;
		}

		return null;
	}

	private function parse_members( $s, &$pos, $count, $depth ) {
		$out = '';
		for ( $i = 0; $i < $count; $i++ ) {
			$key = $this->parse_value( $s, $pos, $depth + 1, true );
			if ( null === $key || ( 'i' !== $key[0] && 's' !== $key[0] ) ) {
				return null;
			}
			$val = $this->parse_value( $s, $pos, $depth + 1, false );
			if ( null === $val ) {
				return null;
			}
			$out .= $key . $val;
		}
		if ( ! isset( $s[ $pos ] ) || '}' !== $s[ $pos ] ) {
			return null;
		}
		$pos++;
		return $out . '}';
	}
}
