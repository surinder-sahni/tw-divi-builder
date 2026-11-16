<?php
/**
 * Runs the plugin's text-truncation paths with mbstring functions unavailable.
 *
 *   TWDB_WP_LOAD=/path/to/wp-load.php php -d disable_functions=mb_strcut,mb_substr,mb_strlen,mb_check_encoding tests/dev/no-mbstring-test.php
 *
 * @package TW_Divi_Builder
 */

// phpcs:ignoreFile -- Development test, not shipped.

$_SERVER['HTTP_HOST']   = 'localhost:8899';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '198.51.100.203';
require getenv( 'TWDB_WP_LOAD' );
$fails = 0;
function chk( $name, $ok ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $name\n";
}
$warnings = array();
set_error_handler( function ( $n, $s, $f ) use ( &$warnings ) { if ( false !== strpos( $f, 'tw-divi-builder' ) ) { $warnings[] = $s; } return true; } );
chk( 'mb_strcut is unavailable in this run', ! function_exists( 'mb_strcut' ) );
wp_set_current_user( 1 );
$long = str_repeat( 'Ünïcödé 日本語 🚀 ', 400 );
$id   = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'nomb', 'post_content' => "<!-- wp:divi/placeholder -->\n<!-- wp:divi/section {\"builderVersion\":\"5.17.0\"} -->\n<!-- wp:divi/row {\"builderVersion\":\"5.17.0\"} -->\n<!-- wp:divi/column {\"builderVersion\":\"5.17.0\"} -->\n<!-- wp:divi/text {\"content\":{\"innerContent\":{\"desktop\":{\"value\":\"<p>$long</p>\"}}},\"builderVersion\":\"5.17.0\"} /-->\n<!-- /wp:divi/column -->\n<!-- /wp:divi/row -->\n<!-- /wp:divi/section -->\n<!-- /wp:divi/placeholder -->" ) ) );
$r = TWDB_Tools::call( 'get_page', array( 'id' => $id, 'max_chars' => 1001 ) );
chk( 'get_page truncates to valid UTF-8', $r['ok'] && $r['data']['content_truncated'] && preg_match( '//u', $r['data']['content'] ) );
$r = TWDB_Tools::call( 'get_divi_reference', array( 'topic' => 'rules', 'max_chars' => 1001, 'offset' => 777 ) );
chk( 'reference paging returns valid UTF-8', $r['ok'] && preg_match( '//u', $r['data']['content'] ) );
$r = TWDB_Tools::call( 'render_page', array( 'id' => $id, 'max_chars' => 1001 ) );
chk( 'render_page works', $r['ok'] && preg_match( '//u', $r['data']['html'] ) );
$r = TWDB_Tools::call( 'get_page_tree', array( 'id' => $id ) );
chk( 'get_page_tree preview (WordPress mb_substr fallback)', $r['ok'] );
$r = TWDB_Tools::call( 'update_page', array( 'id' => $id, 'title' => 'nomb ü' ) );
chk( 'audit log write', $r['ok'] );
chk( 'no PHP warnings from plugin code', array() === $warnings );
wp_delete_post( $id, true );
echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
