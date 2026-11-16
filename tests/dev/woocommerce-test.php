<?php
/**
 * Divi 5 WooCommerce module compatibility test (development only, not shipped).
 *
 * Runs every documented divi/woocommerce-* module (plus divi/shop) through the plugin's own code paths:
 * markup validation, the code policy, create_page, get_page, get_page_tree, edit_page_modules, library
 * layouts and Theme Builder WooCommerce conditions. It does NOT render the modules: rendering needs Divi 5 and
 * WooCommerce with products, so that part must be checked on a staging site.
 *
 *   TWDB_WP_LOAD=/path/to/wp-load.php php tests/dev/woocommerce-test.php
 *
 * @package TW_Divi_Builder
 */

// phpcs:ignoreFile -- Development test, not shipped.

$_SERVER['HTTP_HOST']   = 'localhost:8899';
$_SERVER['REQUEST_URI'] = '/';
require getenv( 'TWDB_WP_LOAD' );
wp_set_current_user( 1 );

$pass = 0;
$fail = 0;
function ok( $cond, $name ) {
	global $pass, $fail;
	$cond ? ++$pass : ++$fail;
	echo ( $cond ? 'PASS  ' : 'FAIL  ' ) . $name . "\n";
}

$bv   = '5.17.0';
$font = array( 'font' => array( 'desktop' => array( 'value' => array( 'family' => 'Poppins', 'size' => '16px', 'color' => '#111111', 'letterSpacing' => '0px' ), 'hover' => array( 'color' => '#2ea3f2', 'letterSpacing' => '0px' ) ) ) );
$prod = array( 'advanced' => array( 'product' => array( 'desktop' => array( 'value' => 'dynamic' ) ) ) );
$btn  = array( 'decoration' => array(
	'button'     => array( 'desktop' => array( 'value' => array( 'enable' => 'on', 'icon' => array( 'enable' => 'on', 'settings' => array( 'unicode' => '&#x24;', 'type' => 'divi', 'weight' => '400' ) ) ) ) ),
	'background' => array( 'desktop' => array( 'value' => array( 'color' => '#000000' ), 'hover' => array( 'color' => '#2ea3f2' ) ) ),
	'font'       => $font,
) );
$modules = array(
	'divi/shop' => array( 'content' => array( 'advanced' => array( 'type' => array( 'desktop' => array( 'value' => 'product_category' ) ), 'postsNumber' => array( 'desktop' => array( 'value' => '12' ) ), 'columnsNumber' => array( 'desktop' => array( 'value' => '3' ) ), 'offsetNumber' => array( 'desktop' => array( 'value' => '0' ) ), 'orderby' => array( 'desktop' => array( 'value' => 'price-desc' ) ), 'useCurrentLoop' => array( 'desktop' => array( 'value' => 'off' ) ), 'includeCategories' => array( 'desktop' => array( 'value' => array( 'all' ) ) ) ) ), 'elements' => array( 'advanced' => array( 'showPagination' => array( 'desktop' => array( 'value' => 'on' ) ) ) ), 'pagination' => array( 'decoration' => array( 'font' => $font ) ) ),
	'divi/woocommerce-related-products' => array( 'content' => array( 'advanced' => array( 'product' => array( 'desktop' => array( 'value' => 'dynamic' ) ), 'postsNumber' => array( 'desktop' => array( 'value' => 'dynamic' ) ), 'columnsNumber' => array( 'desktop' => array( 'value' => 'dynamic' ) ), 'orderby' => array( 'desktop' => array( 'value' => 'default' ) ) ) ) ),
	'divi/woocommerce-cross-sells' => array(),
	'divi/woocommerce-product-upsell' => array( 'content' => $prod ),
	'divi/woocommerce-product-title' => array( 'content' => $prod, 'title' => array( 'decoration' => array( 'font' => array( 'font' => array( 'desktop' => array( 'value' => array( 'headingLevel' => 'h1', 'size' => '40px' ) ) ) ) ) ) ),
	'divi/woocommerce-product-price' => array( 'content' => array( 'advanced' => array( 'product' => array( 'desktop' => array( 'value' => '42' ) ) ) ) ),
	'divi/woocommerce-product-images' => array( 'content' => $prod, 'elements' => array( 'advanced' => array( 'showProductImage' => array( 'desktop' => array( 'value' => 'on' ) ), 'showSaleBadge' => array( 'desktop' => array( 'value' => 'on' ) ) ) ) ),
	'divi/woocommerce-product-gallery' => array( 'content' => $prod ),
	'divi/woocommerce-product-description' => array( 'content' => array( 'advanced' => array( 'product' => array( 'desktop' => array( 'value' => 'dynamic' ) ), 'descriptionType' => array( 'desktop' => array( 'value' => 'description' ) ) ) ) ),
	'divi/woocommerce-product-add-to-cart' => array( 'content' => $prod, 'elements' => array( 'advanced' => array( 'showQuantity' => array( 'desktop' => array( 'value' => 'on' ) ), 'showStock' => array( 'desktop' => array( 'value' => 'on' ) ) ) ), 'button' => $btn ),
	'divi/woocommerce-product-meta' => array( 'content' => $prod ),
	'divi/woocommerce-product-rating' => array( 'content' => $prod ),
	'divi/woocommerce-product-reviews' => array( 'content' => $prod, 'button' => $btn ),
	'divi/woocommerce-product-stock' => array( 'content' => $prod ),
	'divi/woocommerce-product-tabs' => array( 'content' => $prod ),
	'divi/woocommerce-product-additional-info' => array( 'content' => $prod ),
	'divi/woocommerce-breadcrumb' => array( 'content' => array( 'advanced' => array( 'product' => array( 'desktop' => array( 'value' => 'current' ) ), 'homeText' => array( 'desktop' => array( 'value' => 'Shop home' ) ), 'homeUrl' => array( 'desktop' => array( 'value' => 'https://example.com/shop/' ) ), 'separator' => array( 'desktop' => array( 'value' => '/' ) ) ) ) ),
	'divi/woocommerce-cart-notice' => array( 'content' => $prod, 'button' => $btn ),
	'divi/woocommerce-cart-products' => array( 'button' => $btn ),
	'divi/woocommerce-cart-totals' => array( 'button' => $btn ),
	'divi/woocommerce-checkout-billing' => array( 'field' => array( 'decoration' => array( 'font' => $font, 'background' => array( 'desktop' => array( 'value' => array( 'color' => '#f5f6f1' ), 'focus' => array( 'color' => '#ffffff' ) ) ) ) ) ),
	'divi/woocommerce-checkout-shipping' => array(),
	'divi/woocommerce-checkout-additional-info' => array(),
	'divi/woocommerce-checkout-order-details' => array(),
	'divi/woocommerce-checkout-payment-info' => array( 'button' => $btn ),
);
$blocks = '';
foreach ( $modules as $name => $attrs ) {
	$attrs['builderVersion'] = $bv;
	$blocks .= '<!-- wp:' . $name . ' ' . wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . ' /-->' . "\n";
}
$markup = "<!-- wp:divi/placeholder -->\n<!-- wp:divi/section {\"builderVersion\":\"$bv\"} -->\n<!-- wp:divi/row {\"module\":{\"advanced\":{\"flexColumnStructure\":{\"desktop\":{\"value\":\"equal-columns_1\"}}}},\"builderVersion\":\"$bv\"} -->\n<!-- wp:divi/column {\"builderVersion\":\"$bv\"} -->\n" . $blocks . "<!-- /wp:divi/column -->\n<!-- /wp:divi/row -->\n<!-- /wp:divi/section -->\n<!-- /wp:divi/placeholder -->";

echo 'WordPress ' . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION . ', plugin ' . TWDB_VERSION . ', ' . count( $modules ) . " WooCommerce modules\n\n";

// 1. Validator.
$v = TWDB_Markup::validate( $markup );
ok( $v['valid'] && ! $v['errors'], 'validator accepts all WooCommerce modules (errors: ' . wp_json_encode( $v['errors'] ) . ')' );
ok( ! $v['warnings'], 'validator gives no warnings (' . wp_json_encode( $v['warnings'] ) . ')' );

// 2. Code policy: nothing removed or changed.
TWDB_Code_Policy::reset();
$clean = TWDB_Code_Policy::clean_markup( $markup, '' );
ok( array() === TWDB_Code_Policy::notes(), 'code policy removes nothing (' . wp_json_encode( TWDB_Code_Policy::notes() ) . ')' );
ok( $clean === $markup, 'code policy leaves the markup byte for byte' );

// 3. Tools end to end (internal calls, as an MCP request would make them).
$r = TWDB_Tools::call( 'create_page', array( 'title' => 'Woo test', 'content' => $markup, 'status' => 'draft' ) );
$d = isset( $r['data'] ) ? $r['data'] : array();
ok( ! empty( $d['id'] ), 'create_page saves the page: ' . wp_json_encode( isset( $r['error'] ) ? $r['error'] : '' ) );
$id     = (int) $d['id'];
$stored = get_post( $id )->post_content;
$names  = array();
$walk   = function ( $bs ) use ( &$walk, &$names ) {
	foreach ( $bs as $b ) {
		if ( $b['blockName'] ) {
			$names[ $b['blockName'] ] = $b['attrs'];
		}
		$walk( $b['innerBlocks'] );
	}
};
$walk( parse_blocks( $stored ) );
$missing = array_diff( array_keys( $modules ), array_keys( $names ) );
ok( ! $missing, 'all 25 modules stored (' . implode( ',', $missing ) . ')' );
$diff = array();
foreach ( $modules as $n => $a ) {
	$a['builderVersion'] = $bv;
	if ( isset( $names[ $n ] ) && wp_json_encode( $names[ $n ] ) !== wp_json_encode( $a ) ) {
		$diff[] = $n;
	}
}
ok( ! $diff, 'every module attribute stored unchanged (' . implode( ',', $diff ) . ')' );

$r = TWDB_Tools::call( 'get_page_tree', array( 'id' => $id ) );
ok( 25 === count( $r['data']['tree'][0]['children'][0]['children'][0]['children'] ), 'get_page_tree lists the 25 modules' );

$r = TWDB_Tools::call( 'edit_page_modules', array( 'id' => $id, 'ops' => array(
	array( 'op' => 'edit', 'path' => array( 0, 0, 0, 0 ), 'attrs' => array( 'content' => array( 'advanced' => array( 'postsNumber' => array( 'desktop' => array( 'value' => '8' ) ) ) ) ) ),
	array( 'op' => 'move', 'path' => array( 0, 0, 0, 9 ), 'to_parent' => array( 0, 0, 0 ), 'index' => 0 ),
) ) );
ok( empty( $r['error'] ) && empty( $r['data']['warnings'] ), 'edit_page_modules edits and moves Woo modules (' . wp_json_encode( isset( $r['error'] ) ? $r['error'] : $r['data']['warnings'] ) . ')' );
$after = parse_blocks( get_post( $id )->post_content );
$mods  = $after[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'];
ok( 'divi/woocommerce-product-add-to-cart' === $mods[0]['blockName'] && '8' === $mods[1]['attrs']['content']['advanced']['postsNumber']['desktop']['value'], 'edit and move applied' );
ok( '&#x24;' === $mods[0]['attrs']['button']['decoration']['button']['desktop']['value']['icon']['settings']['unicode'], 'button icon setting preserved' );

$r = TWDB_Tools::call( 'update_page', array( 'id' => $id, 'content' => get_post( $id )->post_content ) );
ok( empty( $r['error'] ) && false === strpos( wp_json_encode( $r['data'] ), 'Removed' ), 'update_page read-modify-write keeps everything' );

$r = TWDB_Tools::call( 'save_library_layout', array( 'title' => 'Woo product layout', 'content' => $markup ) );
if ( isset( $r['error']['code'] ) && 'divi_not_active' === $r['error']['code'] ) {
	echo "SKIP  save_library_layout (needs Divi active on this test site)\n";
} else {
	ok( empty( $r['error'] ), 'saved as a library layout: ' . wp_json_encode( isset( $r['error'] ) ? $r['error'] : '' ) );
	if ( ! empty( $r['data']['id'] ) ) {
		wp_delete_post( (int) $r['data']['id'], true );
	}
}

// 4. Theme Builder conditions used for WooCommerce templates.
$conds = array( 'singular:post_type:product:all', 'singular:post_type:product:id:42', 'archive:post_type:product', 'archive:taxonomy:product_cat:all', 'archive:taxonomy:product_cat:term:id:7', 'archive:taxonomy:product_tag:all', 'woocommerce:cart', 'woocommerce:checkout', 'woocommerce:my-account' );
$bad = array();
foreach ( $conds as $c ) {
	try {
		TWDB_Tools_Theme_Builder::clean_condition( $c );
	} catch ( Exception $e ) {
		$bad[] = $c;
	}
}
ok( ! $bad, 'Theme Builder accepts WooCommerce conditions (' . implode( ',', $bad ) . ')' );

// 5. Product post type.
ok( in_array( 'product', TWDB_Tools_Pages::allowed_types(), true ) || ! post_type_exists( 'product' ), 'product post type ' . ( post_type_exists( 'product' ) ? 'editable' : 'not registered here (WooCommerce not installed) - skipped' ) );

wp_delete_post( $id, true );
echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
