<?php
/**
 * UTF-8 safe string helpers that work with or without the mbstring extension.
 *
 * WordPress core provides mb_substr() / mb_strlen() fallbacks (wp-includes/compat.php) but not mb_strcut(),
 * which this plugin uses to truncate large responses on a byte budget without splitting a character.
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
	 * Up to $bytes bytes of $text starting at byte $start, never cutting a UTF-8 character in half
	 * (the behaviour of mb_strcut( $text, $start, $bytes, 'UTF-8' )).
	 *
	 * @param string $text     Text.
	 * @param int    $start    Byte offset.
	 * @param int    $bytes    Maximum bytes.
	 * @param bool   $no_mb    Ignore mbstring (tests).
	 * @return string
	 */
	public static function cut( $text, $start, $bytes, $no_mb = false ) {
		$text  = (string) $text;
		$start = max( 0, (int) $start );
		$bytes = max( 0, (int) $bytes );
		if ( ! $no_mb && function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $text, $start, $bytes, 'UTF-8' );
		}
		$len = strlen( $text );
		if ( $start >= $len ) {
			return '';
		}
		// Move the start back to the first byte of a character (continuation bytes are 10xxxxxx).
		while ( $start > 0 && 0x80 === ( ord( $text[ $start ] ) & 0xC0 ) ) {
			--$start;
		}
		$end = min( $len, $start + $bytes );
		// Move the end back so the last character is complete.
		if ( $end < $len ) {
			while ( $end > $start && 0x80 === ( ord( $text[ $end ] ) & 0xC0 ) ) {
				--$end;
			}
		}
		return substr( $text, $start, $end - $start );
	}
}
