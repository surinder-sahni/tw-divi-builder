<?php
/**
 * Standalone tests for TWDB_Text (UTF-8 safe truncation). No WordPress, no PHPUnit, no mbstring needed.
 *
 *   php tests/unit/text-test.php
 *   php -d disable_functions=mb_strcut,mb_substr,mb_strlen,mb_check_encoding tests/unit/text-test.php
 *
 * Exit code 0 when every test passes.
 *
 * @package TW_Divi_Builder
 */

// phpcs:ignoreFile -- Development test, not shipped.

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__, 2 ) . '/includes/class-twdb-text.php';

$pass = 0;
$fail = 0;
function same( $name, $expected, $actual ) {
	global $pass, $fail;
	if ( $expected === $actual ) {
		++$pass;
		echo "PASS  $name\n";
	} else {
		++$fail;
		echo "FAIL  $name\n      expected " . var_export( $expected, true ) . "\n      actual   " . var_export( $actual, true ) . "\n";
	}
}
function valid_utf8( $s ) {
	return '' === $s || 1 === preg_match( '//u', $s );
}

$e2  = "\xC3\xA9";         // é (2 bytes)
$e3  = "\xE2\x82\xAC";     // € (3 bytes)
$e4  = "\xF0\x9F\x98\x80"; // 😀 (4 bytes)
$cjk = "\xE6\x97\xA5";     // 日 (3 bytes)

echo 'PHP ' . PHP_VERSION . ', mb_strcut ' . ( function_exists( 'mb_strcut' ) ? 'available (not used)' : 'NOT available' ) . "\n\n";

// --- Positive cases with hand-written expected results ---------------------------------------------
same( 'ASCII: middle slice', 'cde', TWDB_Text::cut( 'abcdefg', 2, 3 ) );
same( 'ASCII: limit beyond end', 'efg', TWDB_Text::cut( 'abcdefg', 4, 100 ) );
same( '2-byte: whole characters only', "a$e2", TWDB_Text::cut( "a{$e2}{$e2}", 0, 4 ) );
same( '2-byte: limit lands mid-character', 'a', TWDB_Text::cut( "a$e2", 0, 2 ) );
same( '3-byte: two whole characters', "$e3$e3", TWDB_Text::cut( "$e3$e3$e3", 0, 7 ) );
same( '4-byte: emoji kept whole', "$e4", TWDB_Text::cut( "{$e4}{$e4}", 0, 7 ) );
same( 'emoji: limit 3 < 4-byte character -> empty', '', TWDB_Text::cut( $e4, 0, 3 ) );
same( 'mixed ASCII/Unicode', "b{$e2}c{$e3}", TWDB_Text::cut( "ab{$e2}c{$e3}d{$e4}", 1, 7 ) );
same( 'offset at a boundary', "$e3$cjk", TWDB_Text::cut( "x{$e3}{$cjk}", 1, 6 ) );
same( 'offset inside 2-byte char advances forward', 'b', TWDB_Text::cut( "a{$e2}b", 2, 5 ) );
same( 'offset inside 3-byte char (2nd byte) advances forward', "z$e2", TWDB_Text::cut( "{$e3}z{$e2}", 1, 10 ) );
same( 'offset inside 3-byte char (3rd byte) advances forward', 'z', TWDB_Text::cut( "{$e3}z", 2, 10 ) );
same( 'offset inside 4-byte char advances forward', 'end', TWDB_Text::cut( "{$e4}end", 3, 10 ) );
same( 'never returns text before the requested offset', false, strpos( TWDB_Text::cut( "{$e4}end", 1, 99 ), $e4 ) !== false );
same( 'offset at end of string', '', TWDB_Text::cut( "abc$e2", 5, 10 ) );
same( 'offset beyond string length', '', TWDB_Text::cut( 'abc', 50, 10 ) );
same( 'empty string', '', TWDB_Text::cut( '', 0, 10 ) );
same( 'zero-length limit', '', TWDB_Text::cut( "abc$e2", 0, 0 ) );
same( 'negative offset treated as 0', 'ab', TWDB_Text::cut( 'abc', -5, 2 ) );
same( 'negative limit treated as 0', '', TWDB_Text::cut( 'abc', 0, -1 ) );
same( 'non-string input is cast', '123', TWDB_Text::cut( 12345, 0, 3 ) );
same( 'backward-compatible 4th argument accepted', 'ab', TWDB_Text::cut( 'abc', 0, 2, true ) );
same( 'range(): start inside a character moves forward', array( 4, 7 ), TWDB_Text::range( "{$e4}abc", 2, 3 ) );
same( 'range(): end inside a character moves back', array( 0, 1 ), TWDB_Text::range( "a$e3", 0, 3 ) );
same( 'range(): beyond end', array( 3, 3 ), TWDB_Text::range( 'abc', 9, 3 ) );

// --- Invalid UTF-8 ---------------------------------------------------------------------------------
same( 'invalid: stray continuation bytes are dropped', 'ab', TWDB_Text::cut( "a\x80\x80b", 0, 10 ) );
same( 'invalid: overlong 0xC0 0xAF dropped', 'xy', TWDB_Text::cut( "x\xC0\xAFy", 0, 10 ) );
same( 'invalid: truncated 3-byte sequence at end dropped', 'ok', TWDB_Text::cut( "ok\xE2\x82", 0, 10 ) );
same( 'invalid: UTF-16 surrogate (ED A0 80) dropped', 'ab', TWDB_Text::cut( "a\xED\xA0\x80b", 0, 10 ) );
same( 'invalid: above U+10FFFF (F4 90 80 80) dropped', 'ab', TWDB_Text::cut( "a\xF4\x90\x80\x80b", 0, 10 ) );
same( 'invalid: 0xFF dropped', "a$e2", TWDB_Text::cut( "a\xFF$e2", 0, 10 ) );
same( 'invalid bytes still count toward the byte budget', 'a', TWDB_Text::cut( "a\xFF\xFFb", 0, 3 ) );
same( 'valid_only() keeps valid text unchanged', "h{$e4}i", TWDB_Text::valid_only( "h{$e4}i" ) );

// --- Properties over generated strings -------------------------------------------------------------
$alphabet = array( 'a', 'Z', ' ', $e2, $e3, $e4, $cjk, "\xC3\xBC", "\xF0\x9F\x9A\x80", "\x80", "\xFF", "\xE2\x82" );
mt_srand( 20261112 );
$checks = 0;
$bad    = array();
for ( $n = 0; $n < 300; $n++ ) {
	$s = '';
	for ( $k = 0, $m = mt_rand( 0, 25 ); $k < $m; $k++ ) {
		$s .= $alphabet[ mt_rand( 0, $n % 2 ? count( $alphabet ) - 1 : 8 ) ]; // Even n: valid UTF-8 only.
	}
	$len = strlen( $s );
	for ( $start = 0; $start <= $len + 1; $start++ ) {
		for ( $bytes = 0; $bytes <= $len + 1; $bytes++ ) {
			++$checks;
			list( $from, $to ) = TWDB_Text::range( $s, $start, $bytes );
			$out = TWDB_Text::cut( $s, $start, $bytes );
			if ( ! valid_utf8( $out ) ) { $bad[] = "invalid UTF-8 out for start $start bytes $bytes"; }
			if ( strlen( $out ) > $bytes ) { $bad[] = "over budget for start $start bytes $bytes"; }
			if ( $from < min( $start, $len ) ) { $bad[] = "from before start ($from < $start)"; }
			if ( $to - $from > $bytes ) { $bad[] = 'range over budget'; }
			if ( $out !== TWDB_Text::valid_only( substr( $s, $from, $to - $from ) ) ) { $bad[] = 'cut != range'; }
			if ( $from < $len && $from > 0 && $from !== $start ) {
				// Moved forward: it must have skipped only the rest of ONE character.
				if ( $from - $start > 3 ) { $bad[] = 'skipped more than one character'; }
			}
		}
	}
	// Pagination: chunks taken with next = to tile the string exactly (no overlap, no gap).
	foreach ( array( 4, 5, 7, 16 ) as $size ) {
		$pos    = 0;
		$joined = '';
		$guard  = 0;
		while ( $pos < $len && $guard++ < 1000 ) {
			list( $from, $to ) = TWDB_Text::range( $s, $pos, $size );
			if ( $from !== $pos ) { $bad[] = "pagination chunk did not start where the last ended ($from vs $pos)"; break; }
			if ( $to <= $from ) { $bad[] = 'pagination made no progress'; break; }
			$joined .= TWDB_Text::cut( $s, $pos, $size );
			$pos     = $to;
		}
		++$checks;
		if ( $joined !== TWDB_Text::valid_only( $s ) ) { $bad[] = "pagination (size $size) lost or duplicated characters"; }
	}
	// Cross-check with mbstring where available, for valid input and boundary-aligned starts.
	if ( function_exists( 'mb_strcut' ) && valid_utf8( $s ) ) {
		for ( $bytes = 0; $bytes <= $len; $bytes++ ) {
			++$checks;
			if ( TWDB_Text::cut( $s, 0, $bytes ) !== mb_strcut( $s, 0, $bytes, 'UTF-8' ) ) { $bad[] = "differs from mb_strcut at bytes $bytes"; }
		}
	}
}
same( "properties over 300 generated strings ($checks checks): valid UTF-8, within budget, never before offset, pagination tiles exactly", array(), array_slice( array_unique( $bad ), 0, 5 ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
