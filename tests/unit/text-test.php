<?php
/**
 * Standalone tests for TWDB_Text (UTF-8 safe truncation). No WordPress, no PHPUnit, no mbstring needed.
 *
 *   php tests/unit/text-test.php
 *   php -d disable_functions=mb_strcut,mb_substr,mb_strlen,mb_check_encoding tests/unit/text-test.php
 *   PHP_INI_SCAN_DIR=/dir/without/mbstring.ini php tests/unit/text-test.php   (mbstring extension not loaded)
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

echo 'PHP ' . PHP_VERSION . ', mbstring extension ' . ( extension_loaded( 'mbstring' ) ? 'loaded (not used by TWDB_Text)' : 'NOT loaded' ) . "\n\n";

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

// --- Character-based substr()/length() (replacement for mb_substr / mb_strlen) ------------------------
$de = "Gr\xC3\xBC\xC3\x9Fe";                                 // Grüße (5 chars, 7 bytes)
$hi = "\xE0\xA4\xA8\xE0\xA4\xAE\xE0\xA4\xB8\xE0\xA5\x8D\xE0\xA4\xA4\xE0\xA5\x87"; // नमस्ते (6 code points)
$ja = "\xE6\x97\xA5\xE6\x9C\xAC\xE8\xAA\x9E";                 // 日本語
$ar = "\xD9\x85\xD8\xB1\xD8\xAD\xD8\xA8\xD8\xA7";             // مرحبا
same( 'substr ASCII', 'bcd', TWDB_Text::substr( 'abcdef', 1, 3 ) );
same( 'substr ASCII to end (null length)', 'def', TWDB_Text::substr( 'abcdef', 3 ) );
same( 'substr 2-byte counts characters, not bytes', "Gr\xC3\xBC", TWDB_Text::substr( $de, 0, 3 ) );
same( 'substr 3-byte', "\xE6\x9C\xAC\xE8\xAA\x9E", TWDB_Text::substr( $ja, 1, 2 ) );
same( 'substr 4-byte / emoji', "a$e4", TWDB_Text::substr( "a{$e4}b", 0, 2 ) );
same( 'substr emoji alone', $e4, TWDB_Text::substr( "a{$e4}b", 1, 1 ) );
same( 'substr mixed languages', "{$ja} {$ar}", TWDB_Text::substr( "x {$ja} {$ar} {$hi}", 2, 9 ) );
same( 'substr negative start', "\xE6\x9C\xAC\xE8\xAA\x9E", TWDB_Text::substr( $ja, -2 ) );
same( 'substr negative length', "Gr\xC3\xBC", TWDB_Text::substr( $de, 0, -2 ) );
same( 'substr start beyond end', '', TWDB_Text::substr( $ja, 10, 2 ) );
same( 'substr zero length', '', TWDB_Text::substr( $ja, 0, 0 ) );
same( 'substr empty string', '', TWDB_Text::substr( '', 0, 5 ) );
same( 'substr longer than text returns all', $de, TWDB_Text::substr( $de, 0, 600 ) );
same( 'substr invalid bytes count as one character and are dropped', 'ab', TWDB_Text::substr( "a\xFFb\xFFc", 0, 4 ) );
same( 'substr never splits: 60 chars of 4-byte text are 240 bytes', 240, strlen( TWDB_Text::substr( str_repeat( $e4, 100 ), 0, 60 ) ) );
same( 'length ASCII', 6, TWDB_Text::length( 'abcdef' ) );
same( 'length multibyte', 5, TWDB_Text::length( $de ) );
same( 'length emoji', 3, TWDB_Text::length( "a{$e4}b" ) );
same( 'length invalid byte counts as one', 3, TWDB_Text::length( "a\xFFb" ) );
same( 'character truncation differs from byte truncation (not a cut() alias)', true, TWDB_Text::substr( $ja, 0, 2 ) !== TWDB_Text::cut( $ja, 0, 2 ) );

// --- Small byte budgets and termination ------------------------------------------------------------
same( 'MIN_PAGE_BYTES is 4 (longest UTF-8 character)', 4, TWDB_Text::MIN_PAGE_BYTES );
same( 'budget smaller than the next character: empty, no split', '', TWDB_Text::cut( "{$e4}x", 0, 3 ) );
same( 'budget smaller than the next character: range does not advance', array( 0, 0 ), TWDB_Text::range( "{$e4}x", 0, 3 ) );
same( 'next_offset() is null when no progress is possible', null, TWDB_Text::next_offset( "{$e4}x", 0, 3 ) );
same( 'next_offset() is null at the end', null, TWDB_Text::next_offset( 'abc', 0, 10 ) );
same( 'next_offset() advances', 4, TWDB_Text::next_offset( "{$e4}x", 0, 4 ) );
$loops_ok = true;
$tiles_ok = true;
$sample   = "a{$e2}{$e3}{$e4} {$ja}{$ar}{$hi}\xFF{$de}";
for ( $size = 0; $size <= 12; $size++ ) {
	$pos = 0; $steps = 0; $joined = '';
	while ( null !== $pos && $steps++ <= strlen( $sample ) + 1 ) {
		$joined .= TWDB_Text::cut( $sample, $pos, $size );
		$pos     = TWDB_Text::next_offset( $sample, $pos, $size );
	}
	if ( $steps > strlen( $sample ) + 1 ) { $loops_ok = false; }
	if ( $size >= TWDB_Text::MIN_PAGE_BYTES && $joined !== TWDB_Text::valid_only( $sample ) ) { $tiles_ok = false; }
}
same( 'paging on next_offset() always terminates, for every budget 0-12 bytes', true, $loops_ok );
same( 'with budget >= MIN_PAGE_BYTES pages join to the whole text (no skip, no split)', true, $tiles_ok );

// --- Differential check against mbstring when it is loaded -----------------------------------------
if ( function_exists( 'mb_substr' ) && extension_loaded( 'mbstring' ) ) {
	$valid = array( 'a', 'Z', ' ', $e2, $e3, $e4, $cjk, "\xD9\x85", "\xE0\xA4\xA8" );
	$diff  = 0;
	$cases = 0;
	mt_srand( 4501 );
	for ( $n = 0; $n < 400; $n++ ) {
		$s = '';
		for ( $k = 0, $m = mt_rand( 0, 18 ); $k < $m; $k++ ) {
			$s .= $valid[ mt_rand( 0, count( $valid ) - 1 ) ];
		}
		foreach ( array( -20, -3, -1, 0, 1, 2, 5, 19 ) as $st ) {
			foreach ( array( null, -4, -1, 0, 1, 3, 60 ) as $l ) {
				++$cases;
				if ( mb_substr( $s, $st, $l, 'UTF-8' ) !== TWDB_Text::substr( $s, $st, $l ) ) { ++$diff; }
			}
		}
		++$cases;
		if ( mb_strlen( $s, 'UTF-8' ) !== TWDB_Text::length( $s ) ) { ++$diff; }
	}
	same( "substr()/length() equal mb_substr()/mb_strlen() on valid UTF-8 ($cases cases)", 0, $diff );
} else {
	echo "INFO  mbstring not loaded: differential check against mb_substr() not run (the other tests prove the no-mbstring path)\n";
}

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
