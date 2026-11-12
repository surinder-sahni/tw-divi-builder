<?php
/**
 * DNS-rebinding test for TWDB_Security::safe_get() on both WordPress HTTP transports.
 *
 * Needs root on a disposable machine: it rewrites /etc/hosts (restored afterwards) and runs a local
 * "internal" HTTP server on 127.0.0.1:8080 that records every request it receives.
 *
 *   php tests/dev/ssrf-transport-test.php                       # cURL transport
 *   php -d disable_functions=curl_init,curl_exec,curl_multi_init,curl_version tests/dev/ssrf-transport-test.php   # streams
 *
 * Env: TWDB_WP_LOAD=/path/to/wp-load.php
 *
 * @package TW_Divi_Builder
 */

// phpcs:ignoreFile -- Development test, not shipped.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
foreach ( array( 'http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'all_proxy' ) as $v ) {
	putenv( $v );
}
$hosts_file = '/etc/hosts';
$original   = file_get_contents( $hosts_file );
$public_ip  = '93.184.216.34'; // Public address: passes validation.
$log        = sys_get_temp_dir() . '/twdb-internal-hits.log';
@unlink( $log );
file_put_contents( sys_get_temp_dir() . '/twdb-internal.php', '<?php file_put_contents( ' . var_export( $log, true ) . ', $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND ); echo "INTERNAL SECRET";' );
$srv = proc_open( array( PHP_BINARY, '-n', '-S', '127.0.0.1:8080', sys_get_temp_dir() . '/twdb-internal.php' ), array( array( 'pipe', 'r' ), array( 'file', '/dev/null', 'w' ), array( 'file', '/dev/null', 'w' ) ), $pipes );
usleep( 500000 );

function set_hosts( $ip ) {
	global $hosts_file, $original;
	file_put_contents( $hosts_file, $original . "\n" . $ip . " pin.test\n" );
}
function hits() {
	global $log;
	return file_exists( $log ) ? count( file( $log ) ) : 0;
}

if ( getenv( 'TWDB_TEST_PROXY' ) ) {
	define( 'WP_PROXY_HOST', '127.0.0.1' );
	define( 'WP_PROXY_PORT', '3128' );
}
$_SERVER['HTTP_HOST']   = 'localhost:8899';
$_SERVER['REQUEST_URI'] = '/';
require getenv( 'TWDB_WP_LOAD' );

$transport = TWDB_Security::curl_transport( false ) ? 'curl' : 'streams';
$results   = array();
function check( $name, $ok, $detail = '' ) {
	global $results, $transport;
	$results[] = array( $transport, $name, $ok ? 'PASS' : 'FAIL', $detail );
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  [$transport] $name" . ( $detail ? "  ($detail)" : '' ) . "\n";
}

// Rebind right before the socket is opened: after every validation step, before the connection.
$rebind = static function () {
	set_hosts( '127.0.0.1' );
};
add_action( 'http_api_curl', $rebind, 1 );
add_action( 'requests-fsockopen.before_request', $rebind, 1 );

try {
	if ( getenv( 'TWDB_TEST_PROXY' ) ) {
		set_hosts( $public_ip );
		$r = TWDB_Security::safe_get( 'https://pin.test/x', array( 'timeout' => 3 ) );
		check( 'with an HTTP proxy configured (WP_PROXY_HOST), fetches are refused unless explicitly allowed', is_wp_error( $r ) && 'twdb_unpinnable' === $r->get_error_code(), is_wp_error( $r ) ? $r->get_error_code() : '' );
		throw new Exception( 'proxy-only run' );
	}
	// Control: WordPress's own wp_safe_remote_get() validates the name, but the transport resolves it again.
	set_hosts( $public_ip );
	$before = hits();
	$r      = wp_safe_remote_get( 'http://pin.test:8080/control', array( 'timeout' => 3 ) );
	check( 'control: without pinning, the rebinding reaches the internal server (proves the test works)', hits() > $before, is_wp_error( $r ) ? $r->get_error_message() : wp_remote_retrieve_body( $r ) );

	// Protected: safe_get() pins the connection to the validated address.
	set_hosts( $public_ip );
	$before = hits();
	$r      = TWDB_Security::safe_get( 'http://pin.test:8080/protected', array( 'timeout' => 3 ) );
	check( 'safe_get(): rebinding does not reach the internal server', hits() === $before, is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $r ) );
	check( 'safe_get(): no internal content returned', is_wp_error( $r ) || false === strpos( wp_remote_retrieve_body( $r ), 'INTERNAL SECRET' ) );

	// HTTPS: pinned on cURL; refused on streams.
	set_hosts( $public_ip );
	$before = hits();
	$r      = TWDB_Security::safe_get( 'https://pin.test/x', array( 'timeout' => 3 ) );
	if ( 'streams' === $transport ) {
		check( 'HTTPS without cURL is refused (cannot be pinned)', is_wp_error( $r ) && 'twdb_unpinnable' === $r->get_error_code(), is_wp_error( $r ) ? $r->get_error_code() : '' );
	} else {
		check( 'HTTPS on cURL runs pinned (not refused, not discarded, internal server untouched)', hits() === $before && ! ( is_wp_error( $r ) && in_array( $r->get_error_code(), array( 'twdb_unpinnable', 'twdb_unpinned' ), true ) ), is_wp_error( $r ) ? $r->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $r ) . ' from the public address' );
	}

	// Direct private targets, redirects and metadata stay refused on this transport too.
	foreach ( array( 'http://127.0.0.1:8080/', 'http://169.254.169.254/latest/meta-data/', 'http://[::1]:8080/', 'http://10.1.2.3/', 'http://100.64.0.1/' ) as $u ) {
		$before = hits();
		$r      = TWDB_Security::safe_get( $u, array( 'timeout' => 3 ) );
		check( 'refused ' . $u, is_wp_error( $r ) && hits() === $before, is_wp_error( $r ) ? $r->get_error_code() : 'fetched!' );
	}

	// A transport that ignores the pin: simulate with a pre-connection check that removes our hooks.
	set_hosts( $public_ip );
	$strip = static function () {
		remove_action( 'http_api_curl', array( 'TWDB_Security', 'pin_curl' ), 10 );
		remove_action( 'requests-fsockopen.remote_socket', array( 'TWDB_Security', 'pin_socket' ), 10 );
	};
	add_action( 'http_api_curl', $strip, 0 );
	add_action( 'requests-fsockopen.before_request', $strip, 0 );
	$r = TWDB_Security::safe_get( 'http://pin.test:8080/unpinned', array( 'timeout' => 3 ) );
	check( 'a transport that did not apply the pin: response discarded', is_wp_error( $r ) && 'twdb_unpinned' === $r->get_error_code(), is_wp_error( $r ) ? $r->get_error_code() : 'HTTP ' . wp_remote_retrieve_response_code( $r ) );
	remove_action( 'http_api_curl', $strip, 0 );
	remove_action( 'requests-fsockopen.before_request', $strip, 0 );
} catch ( Exception $e ) {
	// Proxy-only run ends here.
} finally {
	file_put_contents( $hosts_file, $original );
	proc_terminate( $srv );
}

$failed = count( array_filter( $results, static function ( $r ) { return 'FAIL' === $r[2]; } ) );
echo "\n" . ( count( $results ) - $failed ) . " passed, $failed failed\n";
if ( getenv( 'TWDB_RESULTS_JSON' ) ) {
	file_put_contents( getenv( 'TWDB_RESULTS_JSON' ), wp_json_encode( $results, JSON_PRETTY_PRINT ) );
}
exit( $failed ? 1 : 0 );
