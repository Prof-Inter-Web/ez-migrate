<?php
// Standalone tests for the serialized-safe replacer. Run: php tests/replacer-test.php
define( 'RELAY_MIGRATE_TESTING', true );
require __DIR__ . '/../src/Replacer.php';

use RelayMigrate\Replacer;

class Relay_Test_Thing {
	public $url;
	protected $prot = 'http://old.test/p';
	private $priv   = 'x http://old.test y';
	public $nested;
}

$fails = 0;
function check( $cond, $label ) {
	global $fails;
	if ( ! $cond ) {
		$fails++;
		echo "FAIL: $label\n";
	}
}

$find = 'http://old.test';
$repl = 'https://new.example.org/sub';
$r    = new Replacer( array( array( 'find' => $find, 'replace' => $repl ) ) );

function deep_replace( $v, $find, $repl ) {
	if ( is_string( $v ) ) {
		$u = @unserialize( $v );
		if ( false !== $u || 'b:0;' === $v ) {
			return serialize( deep_replace( $u, $find, $repl ) );
		}
		return str_replace( array( $find, substr( json_encode( $find ), 1, -1 ) ), array( $repl, substr( json_encode( $repl ), 1, -1 ) ), $v );
	}
	if ( is_array( $v ) ) {
		$o = array();
		foreach ( $v as $k => $x ) {
			$o[ $k ] = deep_replace( $x, $find, $repl );
		}
		return $o;
	}
	if ( is_object( $v ) ) {
		$c = clone $v;
		foreach ( ( new ReflectionObject( $c ) )->getProperties() as $p ) {
			$p->setAccessible( true );
			$p->setValue( $c, deep_replace( $p->getValue( $c ), $find, $repl ) );
		}
		return $c;
	}
	return $v;
}

function rand_value( $depth ) {
	global $find;
	$pick = mt_rand( 0, $depth > 3 ? 5 : 9 );
	switch ( $pick ) {
		case 0: return null;
		case 1: return (bool) mt_rand( 0, 1 );
		case 2: return mt_rand( -1000, 1000 );
		case 3: return mt_rand() / 7;
		case 4: return str_repeat( 'é', mt_rand( 0, 3 ) ) . ( mt_rand( 0, 1 ) ? $find . '/a";b:1;}' : 'plain' ) . "\0\n";
		case 5: return json_encode( array( 'u' => $find . '/x', 'n' => 3 ) );
		case 6:
			$a = array();
			for ( $i = mt_rand( 0, 4 ); $i > 0; $i-- ) {
				$k       = mt_rand( 0, 1 ) ? mt_rand( 0, 9 ) : $find . $i; // keys must not change
				$a[ $k ] = rand_value( $depth + 1 );
			}
			return $a;
		case 7:
			$o         = new Relay_Test_Thing();
			$o->url    = $find . '/obj';
			$o->nested = rand_value( $depth + 1 );
			return $o;
		case 8:
			return serialize( rand_value( $depth + 1 ) ); // doubly serialized
		default:
			$s       = new stdClass();
			$s->{'k'} = rand_value( $depth + 1 );
			return $s;
	}
}

mt_srand( 42 );
for ( $n = 0; $n < 3000; $n++ ) {
	$value    = rand_value( 0 );
	$input    = serialize( $value );
	$out      = $r->replace( $input );
	$expected = serialize( deep_replace( $value, $find, $repl ) );
	check( $out === $expected, "fuzz #$n\n  in:  $input\n  out: $out\n  exp: $expected" );
	if ( $fails > 5 ) {
		break;
	}
}

// Objects of classes unknown at runtime must survive byte-for-byte except replaced strings.
$unknown = 'O:12:"Missing_Clss":2:{s:1:"a";s:15:"http://old.test";s:1:"b";i:5;}';
check( 'O:12:"Missing_Clss":2:{s:1:"a";s:27:"https://new.example.org/sub";s:1:"b";i:5;}' === $r->replace( $unknown ), 'unknown class' );

// References are preserved.
$arr      = array( 'x' => $find );
$arr['y'] = &$arr['x'];
$ref      = serialize( array( $arr, new ArrayObject( array( $find ) ) ) );
$out      = $r->replace( $ref );
$u        = unserialize( $out );
check( is_array( $u ) && $u[0]['x'] === $repl, 'references: value replaced' );
check( false !== strpos( $out, 'R:' ), 'references: R token kept' );
check( false !== strpos( $out, 'C:11:"ArrayObject"' ) || false !== strpos( $out, 'O:11:"ArrayObject"' ), 'custom serialized kept' );

// Broken serialized data is left untouched.
$broken = 's:99:"http://old.test";';
check( $broken === $r->replace( $broken ), 'broken serialized untouched' );

// JSON with escaped slashes.
check( '{"u":"https:\/\/new.example.org\/sub\/a"}' === $r->replace( '{"u":"http:\/\/old.test\/a"}' ), 'json escaped' );

// Whitespace around serialized data.
check( "  s:27:\"https://new.example.org/sub\";\n" === $r->replace( "  s:15:\"http://old.test\";\n" ), 'whitespace' );

// Case-insensitive and regex pairs.
$ci = new Replacer( array( array( 'find' => 'OLD.test', 'replace' => 'new.test', 'case_insensitive' => true ) ) );
check( 'http://new.test' === $ci->replace( 'http://old.TEST' ), 'case insensitive' );
$rx = new Replacer( array( array( 'find' => '#/wp-content/uploads/(\d{4})/#', 'replace' => '/media/$1/', 'regex' => true ) ) );
check( serialize( '/media/2024/a.jpg' ) === $rx->replace( serialize( '/wp-content/uploads/2024/a.jpg' ) ), 'regex in serialized' );

// No double replacement when the new URL contains the old one.
$sub = new Replacer( array(
	array( 'find' => 'http://site.test', 'replace' => 'https://site.test/sub' ),
	array( 'find' => '//site.test', 'replace' => '//site.test/sub' ),
) );
check( 'a https://site.test/sub/x b //site.test/sub/y' === $sub->replace( 'a http://site.test/x b //site.test/y' ), 'no double replace' );

// Non strings untouched.
check( null === $r->replace( null ) && 5 === $r->replace( 5 ), 'non-strings' );

try {
	new Replacer( array( array( 'find' => '#unclosed(', 'replace' => '', 'regex' => true ) ) );
	check( false, 'invalid regex should throw' );
} catch ( InvalidArgumentException $e ) {
	check( true, '' );
}

echo $fails ? "$fails failure(s)\n" : "All replacer tests passed\n";
exit( $fails ? 1 : 0 );
