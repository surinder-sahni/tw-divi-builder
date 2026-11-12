<?php
/**
 * UTF-8 safe byte-offset / byte-length truncation that needs neither mbstring nor intl.
 *
 * Offsets and lengths are counted in bytes of the original string (so pagination by byte offset is exact),
 * but a returned piece never starts or ends inside a character:
 *  - a start offset that falls inside a multibyte character moves FORWARD to the next character, so a chunk
 *    never contains text from before the requested offset;
 *  - the end moves back so the last character is complete and the byte budget is never exceeded.
 *
 * Invalid UTF-8 bytes (stray continuation bytes, truncated or overlong sequences, surrogates, values above
 * U+10FFFF) count as single-byte units for offsets, so consecutive chunks still tile the input exactly, but
 * they are left out of the returned text, which is therefore always valid UTF-8.
 *
 * @package TW_Divi_Builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Text helpers.
 */
class TWDB_Text {

	/**
	 * Length in bytes of the valid UTF-8 character that starts at byte $i, or 0 when no valid character starts
	 * there (a continuation byte, an invalid lead byte, or a malformed / truncated sequence).
	 *
	 * @param string $text Text.
	 * @param int    $i    Byte position (0 <= $i < $len).
	 * @param int    $len  strlen( $text ).
	 * @return int 0-4
	 */
	public static function char_length( $text, $i, $len ) {
		$b = ord( $text[ $i ] );
		if ( $b < 0x80 ) {
			return 1;
		}
		if ( $b >= 0xC2 && $b <= 0xDF ) {
			$n = 2;
		} elseif ( $b >= 0xE0 && $b <= 0xEF ) {
			$n = 3;
		} elseif ( $b >= 0xF0 && $b <= 0xF4 ) {
			$n = 4;
		} else {
			return 0; // Continuation byte (0x80-0xBF), overlong lead (0xC0/0xC1) or 0xF5-0xFF.
		}
		if ( $i + $n > $len ) {
			return 0;
		}
		for ( $k = 1; $k < $n; $k++ ) {
			if ( 0x80 !== ( ord( $text[ $i + $k ] ) & 0xC0 ) ) {
				return 0;
			}
		}
		// Second-byte ranges that rule out overlong forms, UTF-16 surrogates and code points above U+10FFFF.
		$c = ord( $text[ $i + 1 ] );
		if ( ( 0xE0 === $b && $c < 0xA0 ) || ( 0xED === $b && $c > 0x9F ) || ( 0xF0 === $b && $c < 0x90 ) || ( 0xF4 === $b && $c > 0x8F ) ) {
			return 0;
		}
		return $n;
	}

	/**
	 * Is byte position $pos inside (not at the start of) a valid multibyte character? Returns the position
	 * just after that character, or -1 when $pos is a boundary.
	 *
	 * @param string $text Text.
	 * @param int    $pos  Position (0 < $pos < $len).
	 * @param int    $len  strlen( $text ).
	 * @param int    $min Do not look before this position.
	 * @return int
	 */
	private static function inside_char( $text, $pos, $len, $min = 0 ) {
		for ( $back = 1; $back <= 3 && $pos - $back >= $min; $back++ ) {
			$p = $pos - $back;
			$n = self::char_length( $text, $p, $len );
			if ( $n > $back ) {
				return $p + $n; // A valid character starts before $pos and covers it.
			}
			if ( $n > 0 ) {
				return -1; // A complete character ends at or before $pos.
			}
		}
		return -1;
	}

	/**
	 * Byte range [from, to) that cut() returns for these arguments. Use it for pagination: the next chunk
	 * starts at "to", so consecutive chunks neither overlap nor skip anything.
	 *
	 * @param string $text  Text.
	 * @param int    $start Requested byte offset.
	 * @param int    $bytes Maximum bytes.
	 * @return int[] array( from, to )
	 */
	public static function range( $text, $start, $bytes ) {
		$text  = (string) $text;
		$len   = strlen( $text );
		$start = max( 0, (int) $start );
		$bytes = max( 0, (int) $bytes );
		if ( $start >= $len ) {
			return array( $len, $len );
		}
		$from = $start;
		if ( $from > 0 ) {
			$after = self::inside_char( $text, $from, $len );
			if ( $after > $from ) {
				$from = min( $after, $len ); // Inside a character: move forward to the next one.
			}
		}
		$to = min( $len, $from + $bytes );
		if ( $to < $len && $to > $from ) {
			$after = self::inside_char( $text, $to, $len, $from );
			if ( $after > $to ) {
				// The budget ends inside a character: stop before it.
				$to -= self::char_start_offset( $text, $to, $from, $len );
			}
		}
		return array( $from, max( $from, $to ) );
	}

	/**
	 * How many bytes back from $pos the character covering $pos starts.
	 *
	 * @param string $text Text.
	 * @param int    $pos  Position inside a character.
	 * @param int    $min  Lower bound.
	 * @param int    $len  strlen( $text ).
	 * @return int
	 */
	private static function char_start_offset( $text, $pos, $min, $len ) {
		for ( $back = 1; $back <= 3 && $pos - $back >= $min; $back++ ) {
			if ( self::char_length( $text, $pos - $back, $len ) > $back ) {
				return $back;
			}
		}
		return 0;
	}

	/**
	 * Up to $bytes bytes of $text starting at byte $start, never splitting a character, and always valid
	 * UTF-8. A start offset inside a character advances to the next character.
	 *
	 * @param string $text  Text.
	 * @param int    $start Byte offset.
	 * @param int    $bytes Maximum bytes.
	 * @param bool   $no_mb Kept for backward compatibility; the result no longer depends on mbstring.
	 * @return string
	 */
	public static function cut( $text, $start, $bytes, $no_mb = false ) {
		unset( $no_mb );
		$text              = (string) $text;
		list( $from, $to ) = self::range( $text, $start, $bytes );
		if ( $to <= $from ) {
			return '';
		}
		return self::valid_only( substr( $text, $from, $to - $from ) );
	}

	/**
	 * The text with invalid UTF-8 bytes removed.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function valid_only( $text ) {
		$text = (string) $text;
		if ( '' === $text || 1 === preg_match( '//u', $text ) ) {
			return $text; // Already valid (PCRE is part of PHP; no mbstring needed).
		}
		$len = strlen( $text );
		$out = '';
		for ( $i = 0; $i < $len; ) {
			$n = self::char_length( $text, $i, $len );
			if ( $n > 0 ) {
				$out .= substr( $text, $i, $n );
				$i   += $n;
			} else {
				++$i; // Skip one invalid byte.
			}
		}
		return $out;
	}
}
