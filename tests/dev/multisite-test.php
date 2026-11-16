<?php
// phpcs:ignoreFile -- Development test, not shipped.
// Run with: wp eval-file tests/dev/multisite-test.php --url=<network URL>  (disposable multisite with a site at /site2/ and a user "siteadmin" who administers it)
global $R; $R = array();
function chk( $name, $cond, $detail = '' ) { global $R; $R[] = array( $name, $cond ? 'PASS' : 'FAIL', $detail ); echo ( $cond ? 'PASS' : 'FAIL' ) . "  $name" . ( $detail ? "  ($detail)" : '' ) . "\n"; }
function mcp_ping( $key ) { $_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand( 2, 250 ); wp_set_current_user( 0 ); $r = new WP_REST_Request( 'POST', '/tw-divi/v1/mcp' ); $r->set_header( 'authorization', 'Bearer ' . $key ); $r->set_header( 'content-type', 'application/json' ); $r->set_body( '{"jsonrpc":"2.0","id":1,"method":"ping"}' ); return rest_do_request( $r ); }
$site2 = get_site_by_path( 'localhost:8898', '/site2/' );
$sa    = get_user_by( 'login', 'siteadmin' );
chk( 'multisite active', is_multisite() );
chk( 'plugin network-active', is_plugin_active_for_network( 'tw-divi-builder/tw-divi-builder.php' ) );

switch_to_blog( $site2->blog_id );

TWDB_Plugin::maybe_upgrade();
chk( 'sub-site: upgrade routine stored the version', TWDB_VERSION === get_option( 'twdb_version' ) );
chk( 'sub-site: fallback acting user is the site admin, never the Super Admin', (int) $sa->ID === TWDB_Settings::acting_user_id(), 'acting=' . TWDB_Settings::acting_user_id() );
add_user_to_blog( $site2->blog_id, 1, 'administrator' ); // Super Admin (ID 1) is also a site administrator here.
chk( 'sub-site: Super Admin as site member is still skipped by the fallback', (int) $sa->ID === TWDB_Settings::acting_user_id() );
chk( 'may_delegate(site admin -> Super Admin) is false', false === TWDB_Settings::may_delegate( $sa->ID, 1 ) );
chk( 'may_delegate(Super Admin -> site admin) is true', true === TWDB_Settings::may_delegate( 1, $sa->ID ) );

// Key created by the site admin while the acting user is (forced to) the Super Admin.
wp_set_current_user( $sa->ID );
$k = TWDB_Keys::create( 'ms' );
$s = TWDB_Settings::get(); $s['acting_user'] = 1; TWDB_Plugin::save_settings( $s );
$res = mcp_ping( $k['key'] );
chk( 'key made by a site admin cannot act as the Super Admin', 403 === $res->get_status(), 'status ' . $res->get_status() );
$s['acting_user'] = $sa->ID; TWDB_Plugin::save_settings( $s );
$res = mcp_ping( $k['key'] );
chk( 'same key works with the site admin as acting user', 200 === $res->get_status() );
chk( 'site admin has no unfiltered_html on a network', ! user_can( $sa->ID, 'unfiltered_html' ) );
restore_current_blog();

// Data isolation: site 1 does not see site 2's keys.
chk( 'keys are per site', ! isset( TWDB_Keys::all()[ $k['id'] ] ) );

// Network uninstall cleans every site.
switch_to_blog( $site2->blog_id ); $before2 = false !== get_option( 'twdb_settings' ) && false !== get_option( 'twdb_keys' ); restore_current_blog();
chk( 'site 2 has plugin data before uninstall', $before2 );
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { define( 'WP_UNINSTALL_PLUGIN', 'tw-divi-builder/tw-divi-builder.php' ); }
include WP_PLUGIN_DIR . '/tw-divi-builder/uninstall.php';
$left = array();
foreach ( get_sites( array( 'fields' => 'ids' ) ) as $bid ) {
	switch_to_blog( $bid );
	foreach ( array( 'twdb_settings', 'twdb_keys', 'twdb_version', 'twdb_oauth_grants' ) as $o ) { wp_cache_delete( $o, 'options' ); if ( false !== get_option( $o ) ) { $left[] = "$bid:$o"; } }
	restore_current_blog();
}
chk( 'network uninstall removed data on every site', ! $left, implode( ',', $left ) );
$f = array_filter( $R, function ( $r ) { return 'FAIL' === $r[1]; } );
echo "\n" . ( count( $R ) - count( $f ) ) . ' passed, ' . count( $f ) . " failed\n";
if ( getenv( 'TWDB_RESULTS_JSON' ) ) { file_put_contents( getenv( 'TWDB_RESULTS_JSON' ), wp_json_encode( $R ) ); }
if ( count( $f ) ) { exit( 1 ); }
