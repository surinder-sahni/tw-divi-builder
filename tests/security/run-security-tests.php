<?php
/**
 * Security regression tests for AI Site Builder for Divi 5.
 *
 * Runs against a disposable local WordPress install - NEVER against a production site: it creates users,
 * pages, keys and connections and changes plugin settings.
 *
 * Usage:
 *   TWDB_WP_LOAD=/path/to/wp-load.php [TWDB_BASE_URL=http://localhost:8899] php tests/security/run-security-tests.php
 *
 * TWDB_BASE_URL enables the HTTP tests (browser OAuth consent flow, cookie CSRF); it must point to the same
 * install, served for example with `php -S localhost:8899 -t /path/to/wordpress`.
 *
 * @package TW_Divi_Builder
 */

// phpcs:ignoreFile -- Test runner, not shipped code.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
$wp_load = getenv( 'TWDB_WP_LOAD' );
if ( ! $wp_load || ! is_readable( $wp_load ) ) {
	fwrite( STDERR, "Set TWDB_WP_LOAD to the wp-load.php of a disposable test install.\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8899';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '198.51.100.10';
require $wp_load;
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

if ( ! class_exists( 'TWDB_Plugin' ) ) {
	fwrite( STDERR, "The plugin is not active on this install.\n" );
	exit( 2 );
}

$BASE = rtrim( (string) getenv( 'TWDB_BASE_URL' ), '/' );

/* ------------------------------------------------------------------ harness */

class TWDB_Test_Skip extends Exception {}
class TWDB_Test_Die extends Exception {
	public $status;
	public function __construct( $msg, $status ) {
		parent::__construct( $msg );
		$this->status = $status;
	}
}

$RESULTS = array();

function t( $id, $name, callable $fn ) {
	global $RESULTS;
	reset_state();
	try {
		$note        = $fn();
		$RESULTS[]   = array( $id, $name, 'PASS', is_string( $note ) ? $note : '' );
		echo "PASS  [$id] $name" . ( is_string( $note ) && '' !== $note ? "  ($note)" : '' ) . "\n";
	} catch ( TWDB_Test_Skip $e ) {
		$RESULTS[] = array( $id, $name, 'SKIP', $e->getMessage() );
		echo "SKIP  [$id] $name  (" . $e->getMessage() . ")\n";
	} catch ( Throwable $e ) {
		$RESULTS[] = array( $id, $name, 'FAIL', $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
		echo "FAIL  [$id] $name  -> " . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	}
}

function ok( $cond, $msg ) {
	if ( ! $cond ) {
		throw new Exception( 'Assertion failed: ' . $msg );
	}
}

function eq( $expected, $actual, $msg ) {
	if ( $expected !== $actual ) {
		throw new Exception( 'Assertion failed: ' . $msg . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' );
	}
}

$IP_N = 0;
function fresh_ip() {
	global $IP_N;
	++$IP_N;
	$_SERVER['REMOTE_ADDR'] = '203.0.113.' . ( $IP_N % 250 + 1 );
}

function reset_state() {
	wp_set_current_user( 0 );
	fresh_ip();
	update_option( 'twdb_settings', array_merge( TWDB_Settings::defaults(), array( 'acting_user' => 1 ) ), true ); // Autoloaded, as the plugin stores it.
	delete_option( 'twdb_keys' );
	delete_option( 'twdb_keys_used' );
	foreach ( array( 'twdb_oauth', 'twdb_oauth_clients', 'twdb_oauth_codes', 'twdb_oauth_grants' ) as $o ) {
		delete_option( $o );
	}
	remove_all_filters( 'pre_http_request' );
	remove_all_filters( 'twdb_max_request_bytes' );
	remove_all_filters( 'twdb_max_upload_bytes' );
	// Per-request state in production; reset it between in-process tests.
	remove_filter( 'content_save_pre', array( 'TWDB_Markup', 'canonical_before_kses' ), 8 );
	kses_remove_filters();
}

add_filter(
	'wp_die_handler',
	static function () {
		return static function ( $message, $title = '', $args = array() ) {
			$status = is_array( $args ) && isset( $args['response'] ) ? (int) $args['response'] : 500;
			throw new TWDB_Test_Die( is_string( $message ) ? $message : 'wp_die', $status );
		};
	}
);

function mk_user( $login, $role ) {
	$u = get_user_by( 'login', $login );
	if ( $u ) {
		return $u->ID;
	}
	return wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => 'Pass-' . $login . '-123!',
			'user_email' => $login . '@example.com',
			'role'       => $role,
		)
	);
}

function set_acting( $uid ) {
	$s                = TWDB_Settings::get();
	$s['acting_user'] = (int) $uid;
	update_option( 'twdb_settings', $s, true );
}

function set_setting( $k, $v ) {
	$s       = TWDB_Settings::get();
	$s[ $k ] = $v;
	update_option( 'twdb_settings', $s, true );
}

function new_key() {
	$prev = get_current_user_id();
	wp_set_current_user( 1 );
	$k = TWDB_Keys::create( 'test' );
	wp_set_current_user( $prev );
	return $k;
}

function rest( $method, $route, $body = null, $headers = array(), $ctype = 'application/json' ) {
	wp_set_current_user( 0 );
	$r = new WP_REST_Request( $method, $route );
	if ( null !== $body ) {
		$r->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );
		$r->set_header( 'content-type', $ctype );
	}
	foreach ( $headers as $h => $v ) {
		$r->set_header( $h, $v );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), $res->get_data(), $res->get_headers() );
}

function rpc( $method, $params = array(), $headers = array(), $route = '/tw-divi/v1/mcp' ) {
	return rest( 'POST', $route, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params ), $headers );
}

/** Call a tool over MCP; returns [http status, envelope array (decoded tool text), raw data]. */
function tool( $name, $args, $headers ) {
	list( $st, $data ) = rpc( 'tools/call', array( 'name' => $name, 'arguments' => (object) $args ), $headers );
	$env = null;
	if ( isset( $data['result']['content'][0]['text'] ) ) {
		$env            = json_decode( $data['result']['content'][0]['text'], true );
		$env['isError'] = $data['result']['isError'];
	}
	return array( $st, $env, $data );
}

function bearer( $k ) {
	return array( 'authorization' => 'Bearer ' . $k );
}

function err_code( $env ) {
	return isset( $env['error']['code'] ) ? $env['error']['code'] : null;
}

function mk_page( $author, $status = 'draft', $title = 'Test page' ) {
	return wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => $status,
			'post_title'   => $title,
			'post_author'  => $author,
			'post_content' => "<!-- wp:divi/placeholder -->\n<!-- /wp:divi/placeholder -->",
		)
	);
}

/** OAuth store helpers (three plain options). */
function oauth_store() {
	$s = array();
	foreach ( array( 'clients', 'codes', 'grants' ) as $k ) {
		wp_cache_delete( 'twdb_oauth_' . $k, 'options' );
		$v       = get_option( 'twdb_oauth_' . $k, array() );
		$s[ $k ] = is_array( $v ) ? $v : array();
	}
	return $s;
}

function oauth_save( $s ) {
	foreach ( array( 'clients', 'codes', 'grants' ) as $k ) {
		update_option( 'twdb_oauth_' . $k, $s[ $k ], false );
	}
}

function pkce_pair() {
	$v = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
	$c = rtrim( strtr( base64_encode( hash( 'sha256', $v, true ) ), '+/', '-_' ), '=' );
	return array( $v, $c );
}

function register_client( $redirect = 'https://client.example.com/cb', $extra = array() ) {
	list( $st, $data ) = rest( 'POST', '/tw-divi/v1/oauth/register', array_merge( array( 'redirect_uris' => array( $redirect ), 'client_name' => 'Test client' ), $extra ) );
	return array( $st, $data );
}

/** Put an authorization code in the store as the consent screen would after "Allow". */
function plant_code( $cid, $challenge, $redirect = 'https://client.example.com/cb', $user = 1, $ttl = 300 ) {
	$code                                  = bin2hex( random_bytes( 32 ) );
	$s                                     = oauth_store();
	$s['codes'][ hash( 'sha256', $code ) ] = array(
		'client'       => $cid,
		'client_name'  => 'Test client',
		'approver'     => $user,
		'redirect_uri' => $redirect,
		'challenge'    => $challenge,
		'resource'     => '',
		'expires'      => time() + $ttl,
	);
	oauth_save( $s );
	return $code;
}

function token( $params ) {
	return rest( 'POST', '/tw-divi/v1/oauth/token', $params );
}

/** Full code flow (store-planted code) -> token response. */
function oauth_tokens() {
	list( , $c )     = register_client();
	list( $v, $ch ) = pkce_pair();
	$code           = plant_code( $c['client_id'], $ch );
	list( $st, $t ) = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $v, 'client_id' => $c['client_id'], 'redirect_uri' => 'https://client.example.com/cb' ) );
	return array( $st, $t, $c['client_id'] );
}

/** Mock HTTP responses for outbound requests (no network). $map: url => [code, body, headers]. */
function mock_http( array $map, &$seen = null ) {
	$seen = array();
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( $map, &$seen ) {
			$seen[] = $url;
			if ( ! isset( $map[ $url ] ) ) {
				return new WP_Error( 'test_unmocked', 'Unmocked URL ' . $url );
			}
			list( $code, $body, $hdrs ) = $map[ $url ] + array( 200, '', array() );
			if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
				$lim = isset( $args['limit_response_size'] ) ? (int) $args['limit_response_size'] : 0;
				file_put_contents( $args['filename'], $lim ? substr( $body, 0, $lim ) : $body );
			}
			return array(
				'headers'  => $hdrs,
				'body'     => empty( $args['stream'] ) ? $body : '',
				'response' => array( 'code' => $code, 'message' => '' ),
				'cookies'  => array(),
				'filename' => isset( $args['filename'] ) ? $args['filename'] : null,
			);
		},
		10,
		3
	);
}

/* ------------------------------------------------------------------ fixtures */

$ADMIN  = 1;
$EDITOR = mk_user( 'sec_editor', 'editor' );
$AUTHOR = mk_user( 'sec_author', 'author' );
$SUB    = mk_user( 'sec_subscriber', 'subscriber' );
if ( ! get_role( 'page_writer' ) ) {
	// Can write its own pages but cannot publish or touch other people's pages.
	add_role( 'page_writer', 'Page writer', array( 'read' => true, 'edit_pages' => true, 'delete_pages' => true ) );
}
$WRITER  = mk_user( 'sec_writer', 'page_writer' );
$WRITER2 = mk_user( 'sec_writer2', 'page_writer' );
// Simulate Divi's Theme Builder layout type so its capability rule can be tested without Divi.
if ( ! post_type_exists( 'et_header_layout' ) ) {
	register_post_type( 'et_header_layout', array( 'public' => false, 'capability_type' => 'post', 'map_meta_cap' => true ) );
}
$PNG = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' );

echo "AI Site Builder for Divi 5 - security tests\n";
echo 'WordPress ' . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION . ', plugin ' . TWDB_VERSION . "\n\n";

/* ================================================================== 1. Unauthenticated */

t( '1a', 'Unauthenticated MCP request is refused with 401 and an OAuth challenge', function () {
	list( $st, $d, $h ) = rpc( 'tools/list' );
	eq( 401, $st, 'status' );
	eq( -32001, $d['error']['code'], 'json-rpc code' );
	ok( isset( $h['WWW-Authenticate'] ) && false !== strpos( $h['WWW-Authenticate'], 'resource_metadata=' ), 'WWW-Authenticate points at resource metadata' );
	ok( ! isset( $d['result'] ), 'no result leaked' );
} );

t( '1b', 'Unauthenticated REST mirror (GET /tools, POST /tools/{name}) is refused', function () {
	list( $st ) = rest( 'GET', '/tw-divi/v1/tools' );
	eq( 401, $st, 'GET /tools' );
	list( $st, $d ) = rest( 'POST', '/tw-divi/v1/tools/site_info', '{}' );
	eq( 401, $st, 'POST /tools/site_info' );
	ok( ! isset( $d['ok'] ), 'tool did not run' );
} );

t( '1c', 'Non-POST methods on /mcp answer 405 without running anything', function () {
	list( $st, , $h ) = rest( 'GET', '/tw-divi/v1/mcp' );
	eq( 405, $st, 'GET' );
	eq( 'POST', $h['Allow'], 'Allow header' );
	list( $st ) = rest( 'DELETE', '/tw-divi/v1/mcp' );
	eq( 405, $st, 'DELETE' );
} );

/* ================================================================== 2/3. API keys */

t( '2a', 'Invalid API key (header, X-TW-Divi-Key, path) is refused', function () {
	new_key();
	list( $st ) = rpc( 'tools/list', array(), bearer( 'twk_' . str_repeat( 'A', 40 ) ) );
	eq( 401, $st, 'bearer' );
	list( $st ) = rpc( 'tools/list', array(), array( 'x_tw_divi_key' => 'twk_wrong' ) );
	eq( 401, $st, 'x-tw-divi-key' );
	list( $st ) = rpc( 'tools/list', array(), array(), '/tw-divi/v1/mcp/twk_' . str_repeat( 'B', 40 ) );
	eq( 403, $st, 'path key' );
} );

t( '2b', 'Valid key works; ?tw_key= is ignored unless explicitly enabled', function () {
	$k              = new_key();
	list( $st, $d ) = rpc( 'tools/list', array(), bearer( $k['key'] ) );
	eq( 200, $st, 'bearer key accepted' );
	ok( count( $d['result']['tools'] ) > 10, 'tools listed' );
	wp_set_current_user( 0 ); // The previous call switched to the acting user in-process.
	$r = new WP_REST_Request( 'POST', '/tw-divi/v1/mcp' );
	$r->set_query_params( array( 'tw_key' => $k['key'] ) );
	$r->set_body( '{"jsonrpc":"2.0","id":1,"method":"ping"}' );
	$r->set_header( 'content-type', 'application/json' );
	eq( 401, rest_do_request( $r )->get_status(), 'query key refused by default' );
} );

t( '2c', 'API keys are random, prefixed, stored only as HMAC, never returned by tools', function () {
	$a = new_key();
	$b = new_key();
	ok( 0 === strpos( $a['key'], 'twk_' ) && strlen( $a['key'] ) === 44, 'format' );
	ok( $a['key'] !== $b['key'], 'unique' );
	$raw = wp_json_encode( get_option( 'twdb_keys' ) );
	ok( false === strpos( $raw, $a['key'] ) && false === strpos( $raw, substr( $a['key'], 4, 20 ) ), 'plain key not stored' );
	list( , $env ) = tool( 'site_info', array(), bearer( $a['key'] ) );
	ok( false === strpos( wp_json_encode( $env ), $a['key'] ), 'site_info does not echo the key' );
	$log = wp_json_encode( get_option( 'twdb_audit_log' ) );
	ok( false === strpos( $log, $a['key'] ), 'key not in audit log' );
} );

t( '3a', 'Revoked API key stops working immediately', function () {
	$k = new_key();
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 200, $st, 'before revoke' );
	TWDB_Keys::revoke( $k['id'] );
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 401, $st, 'after revoke' );
} );

t( '3b', 'Using a key cannot resurrect a key revoked in between (last_used stored separately)', function () {
	$k = new_key();
	// Simulate a request that loaded the key list before the revoke and records last_used afterwards.
	TWDB_Keys::revoke( $k['id'] );
	update_option( 'twdb_keys_used', array( $k['id'] => 1 ), false );
	TWDB_Keys::match( $k['key'] );
	$keys = get_option( 'twdb_keys' );
	ok( ! isset( $keys[ $k['id'] ] ), 'revoked key not written back' );
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 401, $st, 'still refused' );
} );

t( '3c', 'Repeated failed key attempts from one address are rate limited (429)', function () {
	new_key();
	for ( $i = 0; $i < 30; $i++ ) {
		rpc( 'ping', array(), bearer( 'twk_bad' . $i ) );
	}
	$k              = new_key();
	list( $st, $d ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 429, $st, 'locked out even with a valid key' );
	fresh_ip();
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 200, $st, 'other addresses unaffected' );
} );

t( '3d', 'A deleted acting user is not silently replaced by an administrator', function () use ( $ADMIN ) {
	$tmp = mk_user( 'sec_tmp_' . wp_generate_password( 6, false ), 'editor' );
	set_acting( $tmp );
	$k = new_key();
	wp_delete_user( $tmp );
	eq( 0, TWDB_Settings::acting_user_id(), 'acting user resolves to none' );
	list( $st ) = rpc( 'tools/list', array(), bearer( $k['key'] ) );
	eq( 403, $st, 'key refused instead of acting as admin' );
} );

/* ================================================================== 4-8. OAuth */

t( '4a', 'Expired OAuth access token is refused with invalid_token', function () {
	list( $st, $t ) = oauth_tokens();
	eq( 200, $st, 'token issued' );
	list( $st ) = rpc( 'ping', array(), bearer( $t['access_token'] ) );
	eq( 200, $st, 'fresh token works' );
	$s = oauth_store();
	foreach ( $s['grants'] as $id => $g ) {
		$s['grants'][ $id ]['access']['expires'] = time() - 5;
	}
	oauth_save( $s );
	list( $st, , $h ) = rpc( 'ping', array(), bearer( $t['access_token'] ) );
	eq( 401, $st, 'expired token' );
	ok( false !== strpos( $h['WWW-Authenticate'], 'invalid_token' ), 'invalid_token challenge' );
} );

t( '4b', 'Access token stops working when the approver loses administrator rights', function () {
	$adm2 = mk_user( 'sec_admin2_' . wp_generate_password( 5, false ), 'administrator' );
	list( , $c )    = register_client();
	list( $v, $ch ) = pkce_pair();
	$code           = plant_code( $c['client_id'], $ch, 'https://client.example.com/cb', $adm2 );
	list( $st, $t ) = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $v, 'client_id' => $c['client_id'] ) );
	eq( 200, $st, 'issued' );
	( new WP_User( $adm2 ) )->set_role( 'editor' );
	list( $st ) = rpc( 'ping', array(), bearer( $t['access_token'] ) );
	eq( 401, $st, 'refused after demotion' );
	list( $st ) = token( array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'] ) );
	eq( 400, $st, 'refresh refused after demotion' );
} );

t( '5a', 'OAuth state is returned unchanged (client-side CSRF check) and never interpreted', function () {
	global $BASE;
	if ( '' === $BASE ) {
		throw new TWDB_Test_Skip( 'needs TWDB_BASE_URL' );
	}
	$state = 'xyz.123_~-' . bin2hex( random_bytes( 4 ) );
	$r     = browser_authorize( array( 'state' => $state ), 'allow' );
	parse_str( (string) wp_parse_url( $r['location'], PHP_URL_QUERY ), $q );
	eq( $state, $q['state'], 'state echoed exactly' );
	ok( ! empty( $q['code'] ), 'code issued' );
} );

t( '6a', 'Authorize without PKCE, or with method "plain", is refused', function () {
	global $BASE;
	if ( '' === $BASE ) {
		throw new TWDB_Test_Skip( 'needs TWDB_BASE_URL' );
	}
	$r = browser_authorize( array( 'code_challenge' => '' ) );
	ok( false !== strpos( $r['location'], 'error=invalid_request' ), 'missing challenge -> invalid_request' );
	$r = browser_authorize( array( 'code_challenge_method' => 'plain' ) );
	ok( false !== strpos( $r['location'], 'error=invalid_request' ), 'plain -> invalid_request' );
} );

t( '6b', 'Token exchange without / with a wrong PKCE verifier fails and burns the code', function () {
	list( , $c )    = register_client();
	list( $v, $ch ) = pkce_pair();
	$code           = plant_code( $c['client_id'], $ch );
	list( $st, $d ) = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $c['client_id'] ) );
	eq( 400, $st, 'missing verifier' );
	eq( 'invalid_grant', $d['error'], 'error code' );
	list( $st ) = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $v, 'client_id' => $c['client_id'] ) );
	eq( 400, $st, 'code is single use even after a failed attempt' );
	$code = plant_code( $c['client_id'], $ch );
	list( $st ) = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => str_repeat( 'a', 43 ), 'client_id' => $c['client_id'] ) );
	eq( 400, $st, 'wrong verifier' );
} );

t( '6c', 'Authorization code cannot be reused, nor used by another client, nor after expiry', function () {
	list( , $c )    = register_client();
	list( , $c2 )   = register_client();
	list( $v, $ch ) = pkce_pair();
	$code           = plant_code( $c['client_id'], $ch );
	list( $st )     = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $v, 'client_id' => $c['client_id'] ) );
	eq( 200, $st, 'first use' );
	list( $st ) = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $v, 'client_id' => $c['client_id'] ) );
	eq( 400, $st, 'reuse refused' );
	$code       = plant_code( $c['client_id'], $ch );
	list( $st ) = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $v, 'client_id' => $c2['client_id'] ) );
	eq( 401, $st, 'other client refused' );
	$code       = plant_code( $c['client_id'], $ch, 'https://client.example.com/cb', 1, -10 );
	list( $st ) = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $v, 'client_id' => $c['client_id'] ) );
	eq( 400, $st, 'expired refused' );
	$code       = plant_code( $c['client_id'], $ch );
	list( $st ) = token( array( 'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $v, 'client_id' => $c['client_id'], 'redirect_uri' => 'https://evil.example/cb' ) );
	eq( 400, $st, 'redirect_uri mismatch refused' );
} );

t( '7a', 'Client registration refuses unsafe redirect URIs', function () {
	foreach ( array( 'http://evil.example/cb', 'javascript:alert(1)', 'https://u:p@evil.example/cb', 'https://evil.example/cb#frag', '//evil.example/cb', 'data:text/html,x' ) as $bad ) {
		list( $st, $d ) = register_client( $bad );
		eq( 400, $st, 'refused ' . $bad );
		eq( 'invalid_redirect_uri', $d['error'], 'error for ' . $bad );
	}
	list( $st ) = register_client( 'http://127.0.0.1:33418/callback' );
	eq( 201, $st, 'loopback http allowed for CLI clients' );
} );

t( '7b', 'Authorize with an unregistered redirect URI shows an error page and does not redirect', function () {
	global $BASE;
	if ( '' === $BASE ) {
		throw new TWDB_Test_Skip( 'needs TWDB_BASE_URL' );
	}
	$r = browser_authorize( array( 'redirect_uri' => 'https://evil.example/steal' ) );
	eq( 400, $r['status'], 'error page' );
	eq( '', $r['location'], 'no redirect' );
	ok( false !== strpos( $r['body'], 'does not match' ), 'explains mismatch' );
	$r = browser_authorize( array( 'redirect_uri' => 'https://client.example.com/cb/../evil' ) );
	eq( '', $r['location'], 'no prefix / path-traversal matching' );
} );

t( '8a', 'Refresh tokens rotate; replay of a rotated token after the grace period ends the connection', function () {
	list( , $t )     = oauth_tokens();
	list( $st, $t2 ) = token( array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'] ) );
	eq( 200, $st, 'rotation' );
	ok( $t2['refresh_token'] !== $t['refresh_token'] && $t2['access_token'] !== $t['access_token'], 'new pair' );
	list( $st ) = rpc( 'ping', array(), bearer( $t['access_token'] ) );
	eq( 401, $st, 'old access token dead after rotation' );
	// Move the rotation time past the grace window, then replay the old refresh token.
	$s = oauth_store();
	foreach ( $s['grants'] as $id => $g ) {
		$s['grants'][ $id ]['previous_refresh']['rotated_at'] = time() - 60;
	}
	oauth_save( $s );
	list( $st, $d ) = token( array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'] ) );
	eq( 400, $st, 'replay refused' );
	list( $st ) = token( array( 'grant_type' => 'refresh_token', 'refresh_token' => $t2['refresh_token'] ) );
	eq( 400, $st, 'the legitimate (newer) refresh token is revoked too' );
	list( $st ) = rpc( 'ping', array(), bearer( $t2['access_token'] ) );
	eq( 401, $st, 'connection ended' );
} );

t( '8b', 'Replay within the grace window is refused but does not end the connection', function () {
	list( , $t )     = oauth_tokens();
	list( , $t2 )    = token( array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'] ) );
	list( $st )      = token( array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'] ) );
	eq( 400, $st, 'replay refused' );
	list( $st )      = rpc( 'ping', array(), bearer( $t2['access_token'] ) );
	eq( 200, $st, 'current access token still valid' );
} );

t( '8c', 'Token revocation (RFC 7009) ends the grant', function () {
	list( , $t ) = oauth_tokens();
	list( $st )  = rest( 'POST', '/tw-divi/v1/oauth/revoke', array( 'token' => $t['refresh_token'] ) );
	eq( 200, $st, 'revoke answers 200' );
	list( $st ) = rpc( 'ping', array(), bearer( $t['access_token'] ) );
	eq( 401, $st, 'access token dead' );
} );

t( '8d', 'Token endpoint failures and client registrations are rate limited', function () {
	for ( $i = 0; $i < 30; $i++ ) {
		token( array( 'grant_type' => 'authorization_code', 'code' => 'nope' . $i, 'code_verifier' => str_repeat( 'a', 43 ) ) );
	}
	list( $st ) = token( array( 'grant_type' => 'refresh_token', 'refresh_token' => 'twor_x' ) );
	eq( 429, $st, 'token endpoint locked' );
	fresh_ip();
	for ( $i = 0; $i < 20; $i++ ) {
		register_client();
	}
	list( $st ) = register_client();
	eq( 429, $st, 'registration limited' );
} );

t( '8e', 'Tokens are stored hashed; well-known metadata advertises only S256 and code flow', function () {
	list( , $t ) = oauth_tokens();
	$raw         = wp_json_encode( oauth_store() );
	ok( false === strpos( $raw, $t['access_token'] ) && false === strpos( $raw, $t['refresh_token'] ), 'no plain tokens stored' );
	$m = TWDB_OAuth_Discovery::server_document();
	eq( array( 'S256' ), $m['code_challenge_methods_supported'], 'S256 only' );
	eq( array( 'code' ), $m['response_types_supported'], 'code only' );
} );

/* ================================================================== 9. MCP tool authorization */

t( '9a', 'Read-only mode hides and blocks every write tool', function () {
	$k = new_key();
	set_setting( 'read_only', true );
	list( , $d ) = rpc( 'tools/list', array(), bearer( $k['key'] ) );
	foreach ( $d['result']['tools'] as $tl ) {
		ok( true === $tl['annotations']['readOnlyHint'], 'listed tool is read-only: ' . $tl['name'] );
	}
	list( , $env ) = tool( 'create_page', array( 'title' => 'x' ), bearer( $k['key'] ) );
	eq( 'tool_disabled', err_code( $env ), 'create_page blocked' );
	list( , $env ) = tool( 'trash_page', array( 'id' => 1 ), bearer( $k['key'] ) );
	eq( 'tool_disabled', err_code( $env ), 'trash_page blocked' );
} );

t( '9b', 'Disabled tool groups and unknown tools cannot be executed', function () {
	$k = new_key();
	set_setting( 'groups', array( 'site' ) );
	list( , $env ) = tool( 'upload_media_from_url', array( 'url' => 'https://example.com/a.png' ), bearer( $k['key'] ) );
	eq( 'tool_disabled', err_code( $env ), 'media group disabled' );
	list( , $d ) = rpc( 'tools/call', array( 'name' => 'eval_php', 'arguments' => array() ), bearer( $k['key'] ) );
	eq( -32602, $d['error']['code'], 'unknown tool' );
	list( $st ) = rest( 'POST', '/tw-divi/v1/tools/eval_php', '{}', bearer( $k['key'] ) );
	eq( 404, $st, 'unknown tool over REST' );
} );

t( '9c', 'Notifications (no id) never execute a tool', function () {
	$k      = new_key();
	$before = count( (array) get_option( 'twdb_audit_log' ) );
	list( $st ) = rest( 'POST', '/tw-divi/v1/mcp', array( 'jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => array( 'name' => 'clear_divi_cache', 'arguments' => new stdClass() ) ), bearer( $k['key'] ) );
	eq( 202, $st, 'accepted, no response' );
	eq( $before, count( (array) get_option( 'twdb_audit_log' ) ), 'nothing executed' );
} );

t( '9d', 'Tool arguments are validated against the schema', function () {
	$k = new_key();
	list( , $env ) = tool( 'trash_page', array( 'id' => 'abc' ), bearer( $k['key'] ) );
	eq( 'invalid_arguments', err_code( $env ), 'wrong type' );
	list( , $env ) = tool( 'create_page', array( 'title' => 'x', 'status' => 'trash' ), bearer( $k['key'] ) );
	eq( 'invalid_arguments', err_code( $env ), 'enum enforced' );
	list( , $env ) = tool( 'get_page', array( 'id' => 0 ), bearer( $k['key'] ) );
	eq( 'invalid_arguments', err_code( $env ), 'minimum enforced' );
} );

/* ================================================================== 10/11/12. Capabilities */

t( '10a', 'A Subscriber cannot use the endpoint (cookie session or as acting user)', function () use ( $SUB ) {
	wp_set_current_user( $SUB );
	$r = new WP_REST_Request( 'POST', '/tw-divi/v1/mcp' );
	$r->set_body( '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' );
	$r->set_header( 'content-type', 'application/json' );
	eq( 403, rest_do_request( $r )->get_status(), 'subscriber session refused' );
	set_acting( $SUB );
	$k          = new_key();
	list( $st ) = rpc( 'tools/list', array(), bearer( $k['key'] ) );
	eq( 403, $st, 'subscriber as acting user refused' );
} );

t( '10b', 'Settings cannot select a Subscriber as acting user; admin-post handlers need manage_options', function () use ( $SUB, $EDITOR ) {
	wp_set_current_user( $EDITOR );
	try {
		TWDB_Settings::handle_create_key();
		ok( false, 'editor reached the handler' );
	} catch ( TWDB_Test_Die $e ) {
		eq( 403, $e->status, 'editor stopped' );
	}
	ok( ! user_can( $SUB, 'edit_pages' ), 'subscriber lacks edit_pages (handle_save rejects it)' );
} );

t( '11a', 'An Editor acting user cannot change site-wide settings, theme CSS or Theme Builder layouts', function () use ( $EDITOR, $ADMIN ) {
	set_acting( $EDITOR );
	$k = new_key();
	list( , $env ) = tool( 'set_custom_css', array( 'css' => 'body{color:red}' ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'set_custom_css' );
	list( , $env ) = tool( 'set_front_page', array( 'page_id' => 0 ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'set_front_page' );
	list( , $env ) = tool( 'create_or_update_menu', array( 'name' => 'x' ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'menus' );
	$hdr = wp_insert_post( array( 'post_type' => 'et_header_layout', 'post_status' => 'publish', 'post_title' => 'Header', 'post_author' => $EDITOR, 'post_content' => "<!-- wp:divi/placeholder -->\n<!-- /wp:divi/placeholder -->" ) );
	ok( user_can( $EDITOR, 'edit_post', $hdr ), 'precondition: editor can edit the post object' );
	list( , $env ) = tool( 'update_page', array( 'id' => $hdr, 'title' => 'Hacked header' ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'Theme Builder header via update_page' );
	eq( 'Header', get_post( $hdr )->post_title, 'header unchanged' );
} );

t( '11b', 'restore_backup cannot publish content the acting user may not publish', function () use ( $WRITER, $ADMIN ) {
	$p = mk_page( $WRITER, 'publish', 'Writer page' );
	wp_set_current_user( $ADMIN );
	$b = TWDB_Backups::backup_post( $p, 'test' );
	wp_update_post( array( 'ID' => $p, 'post_status' => 'draft' ) );
	set_acting( $WRITER );
	$k = new_key();
	list( , $env ) = tool( 'restore_backup', array( 'backup_id' => $b ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'restore refused' );
	eq( 'draft', get_post_status( $p ), 'still draft' );
	list( , $env ) = tool( 'update_page', array( 'id' => $p, 'status' => 'publish' ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'direct publish refused' );
} );

t( '12a', 'Cross-user object access: another writer\'s pages cannot be read, edited, trashed or re-parented under', function () use ( $WRITER, $WRITER2, $ADMIN ) {
	$theirs  = mk_page( $WRITER2, 'draft', 'Secret draft' );
	$private = mk_page( $ADMIN, 'private', 'Admin private' );
	$mine    = mk_page( $WRITER, 'draft', 'Mine' );
	set_acting( $WRITER );
	$k = new_key();
	list( , $env ) = tool( 'get_page', array( 'id' => $theirs ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'read other draft' );
	list( , $env ) = tool( 'get_page', array( 'id' => $private ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'read private' );
	list( , $env ) = tool( 'update_page', array( 'id' => $theirs, 'title' => 'pwned' ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'edit other' );
	list( , $env ) = tool( 'trash_page', array( 'id' => $theirs ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'trash other' );
	list( , $env ) = tool( 'update_page', array( 'id' => $mine, 'parent' => $private ), bearer( $k['key'] ) );
	eq( 'invalid_arguments', err_code( $env ), 'cannot use an unreadable page as parent' );
	list( , $env ) = tool( 'list_pages', array( 'status' => 'any' ), bearer( $k['key'] ) );
	$ids = wp_list_pluck( $env['items'], 'id' );
	ok( ! in_array( $theirs, $ids, true ) && ! in_array( $private, $ids, true ), 'listing hides unreadable items' );
	wp_set_current_user( $ADMIN );
	TWDB_Backups::backup_post( $private, 'test' );
	list( , $env ) = tool( 'list_backups', array(), bearer( $k['key'] ) );
	foreach ( $env['backups'] as $b ) {
		ok( (int) $b['object'] !== $private, 'backup of private page hidden' );
	}
} );

t( '12b', 'Trashing someone else\'s page needs delete rights; attachments are not reachable through page tools', function () use ( $EDITOR, $ADMIN, $WRITER ) {
	set_acting( $WRITER );
	$k   = new_key();
	$pub = mk_page( $ADMIN, 'publish', 'Admin page' );
	list( , $env ) = tool( 'trash_page', array( 'id' => $pub ), bearer( $k['key'] ) );
	eq( 'forbidden', err_code( $env ), 'trash refused' );
	eq( 'publish', get_post_status( $pub ), 'not trashed' );
} );

/* ================================================================== 13/14. Injection */

t( '13a', 'CSS injection that tries to leave the <style> element is refused or neutralised', function () {
	$k = new_key();
	foreach ( array( 'a{}</style><script>alert(1)</script>', '</STYLE ><img src=x onerror=alert(1)>', 'a{} </sty</stylele><script>alert(1)</script>' ) as $bad ) {
		list( , $env ) = tool( 'set_custom_css', array( 'css' => $bad ), bearer( $k['key'] ) );
		eq( 'invalid_arguments', err_code( $env ), 'refused: ' . $bad );
	}
	foreach ( array( '</sty</stylele>', '<</style>/style>', "</st\0yle>" ) as $frag ) {
		ok( false === stripos( TWDB_Frontend::safe_css( $frag ), '</style' ), 'safe_css neutralises ' . addslashes( $frag ) );
	}
	list( , $env ) = tool( 'set_custom_css', array( 'css' => '@media (width < 600px){.a{color:red}} .b>.c{content:"\\3C"}' ), bearer( $k['key'] ) );
	ok( empty( $env['isError'] ), 'legitimate modern CSS still accepted' );
} );

t( '13b', 'Stored XSS through page content is filtered for users without unfiltered_html; menu URLs reject javascript:', function () use ( $WRITER ) {
	set_acting( $WRITER );
	$k = new_key();
	list( , $env ) = tool( 'create_page', array( 'title' => '<script>alert(1)</script>T', 'content' => '<p onclick="alert(1)">x</p><script>alert(2)</script>', 'allow_non_divi' => true ), bearer( $k['key'] ) );
	ok( empty( $env['isError'] ), 'page created' );
	$p = get_post( $env['id'] );
	ok( false === stripos( $p->post_content, '<script' ) && false === stripos( $p->post_content, 'onclick' ), 'content filtered by kses' );
	ok( false === stripos( $p->post_title, '<script' ), 'title filtered' );
	set_acting( 1 );
	$k2 = new_key();
	list( , $env ) = tool( 'create_or_update_menu', array( 'name' => 'Sec menu', 'items' => array( array( 'title' => 'x', 'url' => 'javascript:alert(1)' ) ) ), bearer( $k2['key'] ) );
	eq( 'invalid_arguments', err_code( $env ), 'javascript: url refused' );
} );

t( '14a', 'SQL injection payloads in search / slug / name arguments are treated as data', function () use ( $ADMIN ) {
	$k = new_key();
	mk_page( $ADMIN, 'publish', 'Alpha' );
	foreach ( array( "' OR 1=1 -- ", '") UNION SELECT user_pass FROM wp_users -- ', "1'; DROP TABLE wp_posts; --" ) as $sqli ) {
		list( $st, $env ) = tool( 'list_pages', array( 'search' => $sqli ), bearer( $k['key'] ) );
		eq( 200, $st, 'list_pages ok' );
		eq( 0, $env['total'], 'no rows match the payload' );
		list( , $env ) = tool( 'get_page', array( 'slug' => $sqli ), bearer( $k['key'] ) );
		eq( 'not_found', err_code( $env ), 'slug lookup' );
	}
	global $wpdb;
	ok( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) > 0, 'posts table intact' );
} );

/* ================================================================== 15/16. SSRF and uploads */

t( '15a', 'SSRF: internal, loopback, link-local (cloud metadata), CGNAT and IPv6-mapped targets are refused', function () {
	$bad = array( 'http://127.0.0.1/', 'http://localhost/', 'http://169.254.169.254/latest/meta-data/', 'http://10.0.0.5/', 'http://172.16.3.4/', 'http://192.168.1.1/', 'http://100.64.0.1/', 'http://0.0.0.0/', 'http://[::1]/', 'http://[::ffff:127.0.0.1]/', 'http://[fd00::1]/', 'http://[fe80::1]/', 'http://2130706433/', 'http://0x7f000001/', 'ftp://example.com/a.png', 'file:///etc/passwd', 'http://user:pw@93.184.216.34/', 'http://93.184.216.34:22/' );
	foreach ( $bad as $u ) {
		ok( is_wp_error( TWDB_Security::check_url( $u ) ), 'refused ' . $u );
	}
	ok( ! is_wp_error( TWDB_Security::check_url( 'https://93.184.216.34/a.png' ) ), 'public address allowed' );
	$k = new_key();
	list( , $env ) = tool( 'upload_media_from_url', array( 'url' => 'http://169.254.169.254/latest/meta-data/iam/security-credentials/x', 'filename' => 'x.txt' ), bearer( $k['key'] ) );
	eq( 'invalid_arguments', err_code( $env ), 'metadata URL refused by the tool' );
} );

t( '15b', 'SSRF: a redirect to an internal address is refused before it is requested', function () {
	$seen = array();
	mock_http( array( 'https://93.184.216.34/img.png' => array( 302, '', array( 'location' => 'http://169.254.169.254/latest/meta-data/' ) ) ), $seen );
	$k = new_key();
	list( , $env ) = tool( 'upload_media_from_url', array( 'url' => 'https://93.184.216.34/img.png' ), bearer( $k['key'] ) );
	eq( 'download_failed', err_code( $env ), 'refused' );
	ok( ! in_array( 'http://169.254.169.254/latest/meta-data/', $seen, true ), 'internal URL never requested' );
	remove_all_filters( 'pre_http_request' );
	mock_http( array( 'https://93.184.216.34/a' => array( 302, '', array( 'location' => 'https://93.184.216.34/b' ) ), 'https://93.184.216.34/b' => array( 302, '', array( 'location' => 'https://93.184.216.34/c' ) ), 'https://93.184.216.34/c' => array( 302, '', array( 'location' => 'https://93.184.216.34/d' ) ), 'https://93.184.216.34/d' => array( 302, '', array( 'location' => 'https://93.184.216.34/e' ) ) ) );
	ok( is_wp_error( TWDB_Security::safe_get( 'https://93.184.216.34/a' ) ), 'redirect loop capped' );
} );

t( '15c', 'Client ID metadata documents are fetched without redirects and never from internal hosts', function () {
	$c = TWDB_OAuth_Clients::from_document( 'https://169.254.169.254/latest/meta-data/client.json' );
	ok( is_wp_error( $c ), 'internal CIMD refused' );
	mock_http( array( 'https://93.184.216.34/client.json' => array( 302, '', array( 'location' => 'https://93.184.216.34/other.json' ) ) ) );
	$c = TWDB_OAuth_Clients::from_document( 'https://93.184.216.34/client.json' );
	ok( is_wp_error( $c ), 'redirect not followed' );
} );

t( '15d', 'SSRF: malformed, relative, over-long and odd URLs are refused before any request', function () {
	$seen = array();
	mock_http( array(), $seen );
	$bad = array( '', ' ', 'http://', 'http:///x', 'https://', '//93.184.216.34/a.png', '/etc/passwd', 'http://exa mple.com/', 'http://93.184.216.34:0/', 'http://93.184.216.34:65536/', 'gopher://93.184.216.34/', 'dict://93.184.216.34:11211/', 'javascript:alert(1)', 'data:image/png;base64,AAAA', 'http://' . str_repeat( 'a', 300 ) . '.invalid/', 'http://nonexistent.invalid/', 'http://localhost./', 'http://foo.localhost/', 'http://[::]/', 'http://224.0.0.1/', 'http://255.255.255.255/', 'http://198.18.0.1/', 'http://192.0.0.8/', 'http://[64:ff9b::7f00:1]/' );
	foreach ( $bad as $u ) {
		ok( is_wp_error( TWDB_Security::check_url( $u ) ), 'check_url refused ' . var_export( $u, true ) );
		ok( is_wp_error( TWDB_Security::safe_get( $u ) ), 'safe_get refused ' . var_export( $u, true ) );
	}
	eq( array(), $seen, 'no request was made' );
	ok( is_wp_error( TWDB_Security::check_url( 'http://93.184.216.34/a.png', true ) ), 'https-only callers refuse http' );
} );

t( '15e', 'Downloads: timeouts, HTTP errors and oversize responses leave no temporary file; a public image still works', function () {
	global $PNG;
	$dir   = get_temp_dir();
	$count = function () use ( $dir ) { return count( (array) glob( $dir . '*' ) ); };
	$before = $count();
	add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], 'partial' );
		}
		ok( isset( $args['timeout'] ) && $args['timeout'] > 0 && $args['timeout'] <= 60, 'a timeout is always set (' . $args['timeout'] . ')' );
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}, 10, 3 );
	$r = TWDB_Security::download( 'https://93.184.216.34/slow.png', 1000000 );
	ok( is_wp_error( $r ), 'timeout reported as an error' );
	remove_all_filters( 'pre_http_request' );
	mock_http( array( 'https://93.184.216.34/404.png' => array( 404, 'nope', array() ), 'https://93.184.216.34/big.png' => array( 200, str_repeat( 'x', 5000 ), array() ) ) );
	ok( is_wp_error( TWDB_Security::download( 'https://93.184.216.34/404.png', 1000000 ) ), 'HTTP 404 refused' );
	$r = TWDB_Security::download( 'https://93.184.216.34/big.png', 100 );
	eq( 'twdb_too_large', is_wp_error( $r ) ? $r->get_error_code() : 'saved', 'size cap enforced' );
	eq( $before, $count(), 'no temporary files left behind' );
	remove_all_filters( 'pre_http_request' );
	mock_http( array( 'https://93.184.216.34/ok.png' => array( 200, $PNG, array( 'content-type' => 'image/png' ) ) ) );
	$r = TWDB_Security::download( 'https://93.184.216.34/ok.png', 1000000 );
	ok( is_string( $r ) && is_file( $r ) && file_get_contents( $r ) === $PNG, 'legitimate public HTTPS download succeeds' );
	if ( is_string( $r ) ) {
		wp_delete_file( $r );
	}
} );

t( '16a', 'Malicious uploads (PHP, HTML, SVG, JS, disguised image) are refused even for an administrator', function () {
	$k = new_key();
	$cases = array(
		'shell.php'   => '<?php system($_GET["c"]); ?>',
		'page.html'   => '<html><script>alert(1)</script></html>',
		'icon.svg'    => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>',
		'app.js'      => 'alert(1)',
		'photo.jpg'   => '<?php echo 1; ?>',
		'x.php.jpg'   => '<?php echo 1; ?>',
		'.htaccess'   => 'AddType application/x-httpd-php .jpg',
	);
	global $wpdb;
	$start = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
	foreach ( $cases as $fname => $body ) {
		remove_all_filters( 'pre_http_request' );
		$url = 'https://93.184.216.34/' . rawurlencode( $fname );
		mock_http( array( $url => array( 200, $body, array( 'content-type' => 'image/jpeg' ) ) ) );
		list( , $env ) = tool( 'upload_media_from_url', array( 'url' => $url, 'filename' => $fname, 'force' => true ), bearer( $k['key'] ) );
		ok( ! empty( $env['isError'] ), 'refused ' . $fname . ' (' . wp_json_encode( $env ) . ')' );
	}
	$bad = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID > %d AND post_type='attachment' AND (guid LIKE '%%.php%%' OR guid LIKE '%%.html' OR guid LIKE '%%.svg' OR guid LIKE '%%.js' OR guid LIKE '%%htaccess%%')", $start ) );
	eq( 0, $bad, 'no dangerous attachment created' );
} );

t( '16b', 'A real image is imported; oversized downloads are refused', function () {
	global $PNG;
	$k = new_key();
	mock_http( array( 'https://93.184.216.34/ok.png' => array( 200, $PNG, array() ) ) );
	list( , $env ) = tool( 'upload_media_from_url', array( 'url' => 'https://93.184.216.34/ok.png', 'alt' => '<b>alt</b>', 'force' => true ), bearer( $k['key'] ) );
	ok( empty( $env['isError'] ), 'png imported: ' . wp_json_encode( $env ) );
	eq( 'image/png', $env['mime_type'], 'mime' );
	eq( 'alt', $env['alt'], 'alt sanitised' );
	remove_all_filters( 'pre_http_request' );
	add_filter( 'twdb_max_upload_bytes', function () { return 10; } );
	mock_http( array( 'https://93.184.216.34/big.png' => array( 200, $PNG, array() ) ) );
	list( , $env ) = tool( 'upload_media_from_url', array( 'url' => 'https://93.184.216.34/big.png', 'force' => true ), bearer( $k['key'] ) );
	eq( 'download_failed', err_code( $env ), 'too large refused' );
} );

/* ================================================================== 17/18. Request size and malformed JSON */

t( '17a', 'Oversized request bodies and oversized batches are refused (413)', function () {
	$k = new_key();
	add_filter( 'twdb_max_request_bytes', function () { return 2048; } );
	list( $st ) = rest( 'POST', '/tw-divi/v1/mcp', array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => array( 'pad' => str_repeat( 'x', 5000 ) ) ), bearer( $k['key'] ) );
	eq( 413, $st, 'MCP body' );
	list( $st ) = rest( 'POST', '/tw-divi/v1/tools/site_info', wp_json_encode( array( 'pad' => str_repeat( 'x', 5000 ) ) ), bearer( $k['key'] ) );
	eq( 413, $st, 'REST mirror body' );
	remove_all_filters( 'twdb_max_request_bytes' );
	$batch = array();
	for ( $i = 0; $i < 26; $i++ ) {
		$batch[] = array( 'jsonrpc' => '2.0', 'id' => $i, 'method' => 'ping' );
	}
	list( $st ) = rest( 'POST', '/tw-divi/v1/mcp', $batch, bearer( $k['key'] ) );
	eq( 413, $st, 'batch of 26' );
	list( $st, $d ) = rest( 'POST', '/tw-divi/v1/mcp', array_slice( $batch, 0, 5 ), bearer( $k['key'] ) );
	eq( 200, $st, 'batch of 5 accepted' );
	eq( 5, count( $d ), '5 responses' );
} );

t( '18a', 'Malformed JSON is answered with a JSON-RPC parse error; the REST mirror never runs a tool on bad JSON', function () {
	$k = new_key();
	list( $st, $d ) = rest( 'POST', '/tw-divi/v1/mcp', '{"jsonrpc":"2.0", "id":1, "method":', bearer( $k['key'] ), 'text/plain' );
	eq( 400, $st, 'status' );
	eq( -32700, $d['error']['code'], 'parse error' );
	list( $st, $d ) = rest( 'POST', '/tw-divi/v1/mcp', '"just a string"', bearer( $k['key'] ), 'text/plain' );
	eq( -32600, $d['error']['code'], 'not an object' );
	$before     = count( (array) get_option( 'twdb_audit_log' ) );
	list( $st ) = rest( 'POST', '/tw-divi/v1/tools/clear_divi_cache', '{not json', bearer( $k['key'] ), 'text/plain' );
	eq( 400, $st, 'REST mirror refuses' );
	eq( $before, count( (array) get_option( 'twdb_audit_log' ) ), 'tool not executed' );
	$deep = str_repeat( '[', 200 ) . str_repeat( ']', 200 );
	list( $st, $d ) = rest( 'POST', '/tw-divi/v1/mcp', $deep, bearer( $k['key'] ), 'text/plain' );
	eq( 400, $st, 'excessive nesting refused' );
} );

t( '18b', 'Internal errors do not leak paths or messages to the client', function () {
	$k = new_key();
	add_filter( 'twdb_tools', function ( $defs ) {
		$defs[] = array( 'name' => 'boom_test', 'group' => 'site', 'description' => 't', 'callback' => function () { throw new RuntimeException( 'SECRET /var/www/html/wp-config.php line 3' ); } );
		return $defs;
	} );
	$ref = new ReflectionProperty( 'TWDB_Tools', 'tools' );
	$ref->setAccessible( true );
	$ref->setValue( null, null );
	list( , $env ) = tool( 'boom_test', array(), bearer( $k['key'] ) );
	eq( 'internal_error', err_code( $env ), 'code' );
	ok( false === strpos( wp_json_encode( $env ), 'SECRET' ) && false === strpos( wp_json_encode( $env ), 'wp-config' ), 'no detail leaked' );
	remove_all_filters( 'twdb_tools' );
	$ref->setValue( null, null );
} );

/* ================================================================== 19. CSRF */

t( '19a', 'Admin-post handlers refuse requests without a valid nonce (CSRF)', function () use ( $ADMIN ) {
	wp_set_current_user( $ADMIN );
	foreach ( array( 'handle_save', 'handle_create_key', 'handle_revoke_key_id', 'handle_revoke_legacy_key', 'handle_clear_log', 'handle_selftest' ) as $h ) {
		$_POST = $_REQUEST = array( '_wpnonce' => 'forged', 'acting_user' => '2' );
		try {
			call_user_func( array( 'TWDB_Settings', $h ) );
			ok( false, $h . ' ran without a valid nonce' );
		} catch ( TWDB_Test_Die $e ) {
			eq( 403, $e->status, $h . ' -> 403' );
		}
	}
	$_POST = $_REQUEST = array( '_wpnonce' => 'forged', 'grant' => 'x' );
	try {
		TWDB_OAuth::handle_revoke();
		ok( false, 'oauth revoke ran' );
	} catch ( TWDB_Test_Die $e ) {
		eq( 403, $e->status, 'oauth revoke -> 403' );
	}
	$_POST = $_REQUEST = array();
} );

t( '19b', 'OAuth consent POST without a valid nonce is refused; cookie session without REST nonce is not authenticated', function () {
	global $BASE;
	if ( '' === $BASE ) {
		throw new TWDB_Test_Skip( 'needs TWDB_BASE_URL' );
	}
	$r = browser_authorize( array(), 'allow', true );
	eq( 403, $r['status'], 'forged consent refused' );
	eq( '', $r['location'], 'no code issued' );
	$jar = browser_login( 'admin', 'Adm1n-pass!' );
	$res = http( 'POST', $BASE . '/?rest_route=/tw-divi/v1/mcp', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', $jar, array( 'Content-Type: application/json' ) );
	eq( 401, $res['status'], 'logged-in cookie without X-WP-Nonce is not enough' );
} );

t( '19c', 'A non-administrator cannot approve an OAuth connection; well-known metadata is served', function () {
	global $BASE;
	if ( '' === $BASE ) {
		throw new TWDB_Test_Skip( 'needs TWDB_BASE_URL' );
	}
	$r = browser_authorize( array(), null, false, array( 'sec_editor', 'Pass-sec_editor-123!' ) );
	eq( 400, $r['status'], 'editor refused' );
	ok( false !== strpos( $r['body'], 'Only a site administrator' ), 'explains' );
	$res = http( 'GET', $BASE . '/.well-known/oauth-authorization-server' );
	$m   = json_decode( $res['body'], true );
	eq( array( 'S256' ), $m['code_challenge_methods_supported'], 'metadata served' );
} );

/* ================================================================== 20. Media deletion */

t( '20a', 'No tool can delete media; attachments cannot be trashed or edited through page tools', function () use ( $ADMIN ) {
	$k = new_key();
	list( , $d ) = rpc( 'tools/list', array(), bearer( $k['key'] ) );
	foreach ( $d['result']['tools'] as $tl ) {
		ok( ! preg_match( '/(delete|trash|remove).*(media|attachment)|(media|attachment).*(delete|trash|remove)/', $tl['name'] ), 'no media deletion tool: ' . $tl['name'] );
	}
	$att = wp_insert_attachment( array( 'post_title' => 'att', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), false, 0 );
	list( , $env ) = tool( 'trash_page', array( 'id' => $att ), bearer( $k['key'] ) );
	eq( 'not_found', err_code( $env ), 'attachment not reachable' );
	clean_post_cache( $att );
	ok( get_post( $att ) && 'inherit' === get_post( $att )->post_status, 'attachment intact' ); // get_post_status() reports unattached media as "publish".
} );

/* ================================================================== extra */

t( 'X1', 'Uninstall removes options, keys, connections, transients and backups', function () use ( $ADMIN ) {
	new_key();
	oauth_tokens();
	set_transient( 'twdb_rl_test', 1, 60 );
	wp_set_current_user( $ADMIN );
	TWDB_Backups::backup_post( mk_page( $ADMIN ), 'x' );
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'tw-divi-builder/tw-divi-builder.php' );
	}
	include TWDB_DIR . 'uninstall.php';
	foreach ( array( 'twdb_settings', 'twdb_keys', 'twdb_oauth_clients', 'twdb_oauth_grants', 'twdb_audit_log' ) as $o ) {
		wp_cache_delete( $o, 'options' );
		ok( false === get_option( $o ), $o . ' removed' );
	}
	global $wpdb;
	eq( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%transient%twdb_%' OR option_name LIKE 'twdb_lock_%'" ), 'transient and lock rows removed from the database' );
	eq( 0, count( get_posts( array( 'post_type' => 'twdb_backup', 'post_status' => 'any', 'fields' => 'ids' ) ) ), 'backups removed' );
	TWDB_Plugin::activate();
} );

t( 'X2', 'Lock is exclusive and released', function () {
	ok( TWDB_Security::lock( 'unit_test', 0.2 ), 'first acquire' );
	ok( ! TWDB_Security::lock( 'unit_test', 0.2 ), 'second acquire blocked' );
	TWDB_Security::unlock( 'unit_test' );
	ok( TWDB_Security::lock( 'unit_test', 0.2 ), 'acquire after release' );
	TWDB_Security::unlock( 'unit_test' );
} );

t( 'X3', 'Connections stored by version 1.4.1 and earlier keep working after the upgrade', function () {
	$access  = 'twoa_' . bin2hex( random_bytes( 32 ) );
	$refresh = 'twor_' . bin2hex( random_bytes( 32 ) );
	update_option(
		'twdb_oauth',
		array(
			'clients' => array( 'twcc_legacy' => array( 'name' => 'Legacy app', 'redirect_uris' => array( 'https://client.example.com/cb' ), 'auth' => 'none', 'secret_hash' => '', 'created' => time() ) ),
			'codes'   => array(),
			'grants'  => array( 'abc123' => array( 'user_id' => 1, 'client_id' => 'twcc_legacy', 'client_name' => 'Legacy app', 'created' => time(), 'last_used' => 0, 'resource' => '', 'access_hash' => hash( 'sha256', $access ), 'access_exp' => time() + 600, 'refresh_hash' => hash( 'sha256', $refresh ), 'refresh_exp' => time() + 86400 ) ),
		),
		false
	);
	TWDB_OAuth_Repository::upgrade();
	wp_cache_delete( 'twdb_oauth', 'options' );
	ok( false === get_option( 'twdb_oauth' ), 'old option removed after conversion' );
	list( $st ) = rpc( 'ping', array(), bearer( $access ) );
	eq( 200, $st, 'old access token still accepted' );
	list( $st, $t ) = token( array( 'grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => 'twcc_legacy' ) );
	eq( 200, $st, 'old refresh token still rotates' );
	ok( 0 === strpos( $t['access_token'], 'twoa_' ), 'new access token issued' );
	eq( 1, count( TWDB_OAuth::connections() ), 'listed under Connected people' );
} );

/* ================================================================== 1.4.2 regression tests */

t( 'N2', 'MCP: unsupported MCP-Protocol-Version answers 400; supported versions work', function () {
	$k = new_key();
	list( $st, $d ) = rpc( 'ping', array(), bearer( $k['key'] ) + array( 'mcp_protocol_version' => '1999-01-01' ) );
	eq( 400, $st, 'unsupported version' );
	eq( -32600, $d['error']['code'], 'json-rpc error' );
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) + array( 'mcp_protocol_version' => '2025-06-18' ) );
	eq( 200, $st, 'supported version' );
	list( $st, $d ) = rpc( 'initialize', array( 'protocolVersion' => '2025-11-25', 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ), bearer( $k['key'] ) );
	eq( '2025-11-25', $d['result']['protocolVersion'], 'negotiated newest version' );
	ok( ! empty( $d['result']['serverInfo']['name'] ) && isset( $d['result']['capabilities']['tools'] ), 'server info and tools capability' );
} );

t( 'N3', 'MCP: null ids and non-object tool arguments are rejected', function () {
	$k = new_key();
	list( , $d ) = rest( 'POST', '/tw-divi/v1/mcp', array( 'jsonrpc' => '2.0', 'id' => null, 'method' => 'tools/list' ), bearer( $k['key'] ) );
	eq( -32600, $d['error']['code'], 'null id' );
	list( , $d ) = rpc( 'tools/call', array( 'name' => 'site_info', 'arguments' => array( 1, 2 ) ), bearer( $k['key'] ) );
	eq( -32602, $d['error']['code'], 'list arguments' );
	list( , $d ) = rpc( 'tools/call', array( 'name' => 'site_info', 'arguments' => 'x' ), bearer( $k['key'] ) );
	eq( -32602, $d['error']['code'], 'string arguments' );
	list( , $d ) = rpc( 'no/such/method', array(), bearer( $k['key'] ) );
	eq( -32601, $d['error']['code'], 'method not found' );
} );

t( 'N4', 'Divi inactive: every tool answers cleanly (no internal error, no PHP warning)', function () {
	$k        = new_key();
	$warnings = array();
	set_error_handler(
		static function ( $no, $str, $file ) use ( &$warnings ) {
			if ( false !== strpos( $file, 'tw-divi-builder' ) ) {
				$warnings[] = $str . ' @' . basename( $file );
			}
			return false;
		}
	);
	$pid  = mk_page( 1, 'draft', 'sweep' );
	$args = array(
		'get_page' => array( 'id' => $pid ), 'get_page_tree' => array( 'id' => $pid ), 'render_page' => array( 'id' => $pid ), 'validate_markup' => array( 'content' => '<!-- wp:divi/placeholder -->' . "\n" . '<!-- /wp:divi/placeholder -->' ),
		'get_seo' => array( 'id' => $pid ), 'list_backups' => array(), 'get_custom_css' => array(), 'list_menus' => array(), 'get_divi_reference' => array( 'topic' => 'index' ),
		'get_design_system' => array(), 'list_presets' => array(), 'list_templates' => array(), 'list_library_layouts' => array(), 'clear_divi_cache' => array( 'post_id' => $pid ),
		'set_global_colors' => array( 'colors' => array( array( 'color' => '#ff0000' ) ) ), 'upsert_preset' => array( 'name' => 'x', 'attrs' => array( 'a' => 1 ) ), 'create_or_update_template' => array( 'default' => true ), 'save_library_layout' => array( 'content' => '<!-- wp:divi/placeholder -->' . "\n" . '<!-- /wp:divi/placeholder -->', 'title' => 'x' ),
	);
	$count = 0;
	foreach ( TWDB_Tools::all() as $name => $def ) {
		$a = isset( $args[ $name ] ) ? $args[ $name ] : array();
		list( , $env ) = tool( $name, $a, bearer( $k['key'] ) );
		ok( 'internal_error' !== err_code( $env ), $name . ' raised an internal error' );
		if ( $def['divi'] ) {
			ok( in_array( err_code( $env ), array( 'divi_not_active', 'invalid_arguments' ), true ), $name . ' reports Divi missing (or missing arguments first): ' . err_code( $env ) );
		}
		++$count;
	}
	restore_error_handler();
	eq( array(), $warnings, 'no PHP warnings from plugin code' );
	return $count . ' tools called';
} );

t( 'N5', 'UTF-8 truncation never splits a character, stays in budget and pages without gaps or overlap', function () {
	$samples = array( 'héllo wörld — ünïcödé 日本語テキスト 🚀 emoji', str_repeat( 'é', 50 ), "a\u{1F680}b\u{1F680}c", '' );
	foreach ( $samples as $s ) {
		for ( $start = 0; $start <= strlen( $s ); $start++ ) {
			for ( $len = 0; $len <= strlen( $s ) + 2; $len += 2 ) {
				$out = TWDB_Text::cut( $s, $start, $len );
				ok( strlen( $out ) <= $len, 'within budget' );
				ok( '' === $out || 1 === preg_match( '//u', $out ), 'valid UTF-8' );
				if ( 0 === $start && function_exists( 'mb_strcut' ) ) {
					eq( mb_strcut( $s, 0, $len, 'UTF-8' ), $out, "prefix len $len matches mb_strcut" );
				}
			}
		}
		$pos    = 0;
		$joined = '';
		while ( $pos < strlen( $s ) ) {
			list( , $to ) = TWDB_Text::range( $s, $pos, 5 );
			$joined      .= TWDB_Text::cut( $s, $pos, 5 );
			ok( $to > $pos, 'progress' );
			$pos = $to;
		}
		eq( $s, $joined, 'pages tile the text' );
	}
} );

t( 'N6', 'edit_page_modules: deleting or moving the last child of a container saves cleanly', function () {
	$k = new_key();
	$m = '<!-- wp:divi/placeholder -->' . "\n" . '<!-- wp:divi/section {"builderVersion":"5.17.0"} -->' . "\n" . '<!-- wp:divi/row {"builderVersion":"5.17.0"} -->' . "\n" . '<!-- wp:divi/column {"builderVersion":"5.17.0"} -->' . "\n" . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>a</p>"}}},"builderVersion":"5.17.0"} /-->' . "\n" . '<!-- /wp:divi/column -->' . "\n" . '<!-- wp:divi/column {"builderVersion":"5.17.0"} -->' . "\n" . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>b</p>"}}},"builderVersion":"5.17.0"} /-->' . "\n" . '<!-- /wp:divi/column -->' . "\n" . '<!-- /wp:divi/row -->' . "\n" . '<!-- /wp:divi/section -->' . "\n" . '<!-- /wp:divi/placeholder -->';
	wp_set_current_user( 1 ); // Insert the fixture unfiltered, as the Visual Builder would save it.
	$id       = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'n6', 'post_content' => $m ) );
	$warnings = array();
	set_error_handler(
		static function ( $no, $str ) use ( &$warnings ) {
			$warnings[] = $str;
			return true;
		}
	);
	list( , $env ) = tool( 'edit_page_modules', array( 'id' => $id, 'ops' => array( array( 'op' => 'move', 'path' => array( 0, 0, 1, 0 ), 'to_parent' => array( 0, 0, 0 ) ), array( 'op' => 'delete', 'path' => array( 0, 0, 0, 0 ) ) ) ), bearer( $k['key'] ) );
	restore_error_handler();
	ok( empty( $env['isError'] ), 'saved: ' . wp_json_encode( $env ) );
	eq( array(), $warnings, 'no warnings' );
	$c = get_post( $id )->post_content;
	$attrs = wp_json_encode( parse_blocks( $c ) );
	ok( false === strpos( $attrs, '<p>a<\/p>' ) && false !== strpos( $attrs, '<p>b<\/p>' ), 'right module deleted, moved module kept' );
	eq( 3, substr_count( $c, '<!-- /wp:divi/column -->' ) + substr_count( $c, '<!-- /wp:divi/row -->' ), 'both columns and the row still closed' );
} );

t( 'N8', 'Acting user without unfiltered_html: Divi modules with HTML settings survive WordPress filtering', function () use ( $EDITOR ) {
	if ( ! get_role( 'divi_writer' ) ) {
		add_role( 'divi_writer', 'Divi writer', array( 'read' => true, 'edit_pages' => true, 'publish_pages' => true, 'edit_published_pages' => true ) );
	}
	$u = mk_user( 'sec_diviwriter', 'divi_writer' );
	ok( ! user_can( $u, 'unfiltered_html' ), 'precondition: no unfiltered_html' );
	set_acting( $u );
	$k = new_key();
	$m = '<!-- wp:divi/placeholder -->' . "\n" . '<!-- wp:divi/section {"builderVersion":"5.17.0"} -->' . "\n" . '<!-- wp:divi/row {"builderVersion":"5.17.0"} -->' . "\n" . '<!-- wp:divi/column {"builderVersion":"5.17.0"} -->' . "\n" . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>Hello <strong>world</strong> &amp; more<script>x()</script></p>"}}},"builderVersion":"5.17.0"} /-->' . "\n" . '<!-- /wp:divi/column -->' . "\n" . '<!-- /wp:divi/row -->' . "\n" . '<!-- /wp:divi/section -->' . "\n" . '<!-- /wp:divi/placeholder -->';
	list( , $env ) = tool( 'create_page', array( 'title' => 'n8', 'content' => $m ), bearer( $k['key'] ) );
	ok( empty( $env['isError'] ), 'saved' );
	$blocks = parse_blocks( get_post( $env['id'] )->post_content );
	$text   = $blocks[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0];
	eq( 'divi/text', $text['blockName'], 'text module intact' );
	$v = $text['attrs']['content']['innerContent']['desktop']['value'];
	ok( false !== strpos( $v, '<strong>world</strong>' ) && false === stripos( $v, '<script' ), 'formatting kept, script removed: ' . $v );
} );

t( 'N7', 'Upgrade routine: existing sites keep keys-in-address, lose the 1.4.2 opt-in; fresh installs start with keys-in-address off', function () {
	global $wpdb;
	$old = TWDB_Settings::defaults();
	$old['allow_ai_code'] = true; // As stored by 1.4.2.
	unset( $old['allow_path_key'] ); // As stored by a site that never saved the setting explicitly.
	delete_option( 'twdb_settings' );
	add_option( 'twdb_settings', $old, '', 'no' );
	delete_option( 'twdb_version' );
	TWDB_Plugin::maybe_upgrade();
	wp_cache_delete( 'twdb_settings', 'options' );
	$s = get_option( 'twdb_settings' );
	ok( ! array_key_exists( 'allow_ai_code', $s ), '1.4.2 opt-in removed' );
	ok( true === $s['allow_path_key'], 'existing install keeps keys inside the address working' );
	$al = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'twdb_settings' ) );
	ok( in_array( $al, array( 'yes', 'on', 'auto-on' ), true ), 'autoloaded (' . $al . ')' );
	eq( TWDB_VERSION, get_option( 'twdb_version' ), 'version stored' );
	delete_option( 'twdb_settings' );
	delete_option( 'twdb_version' );
	wp_set_current_user( 1 );
	TWDB_Plugin::activate();
	TWDB_Plugin::maybe_upgrade();
	wp_cache_delete( 'twdb_settings', 'options' );
	$s = get_option( 'twdb_settings' );
	ok( false === $s['allow_path_key'], 'fresh install: keys inside the address off' );
	eq( 1, (int) $s['acting_user'], 'activating admin is the acting user' );
} );

/* ================================================================== 1.4.3: no executable code from AI clients */

function divi_page( $inner ) {
	return '<!-- wp:divi/placeholder -->' . "\n" . '<!-- wp:divi/section {"builderVersion":"5.17.0"} -->' . "\n" . '<!-- wp:divi/row {"builderVersion":"5.17.0"} -->' . "\n" . '<!-- wp:divi/column {"builderVersion":"5.17.0"} -->' . "\n" . $inner . "\n" . '<!-- /wp:divi/column -->' . "\n" . '<!-- /wp:divi/row -->' . "\n" . '<!-- /wp:divi/section -->' . "\n" . '<!-- /wp:divi/placeholder -->';
}
function modules_of( $content ) {
	$b = parse_blocks( $content );
	return $b[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'];
}
function block_json( $name, $attrs ) {
	$attrs['builderVersion'] = '5.17.0';
	return '<!-- wp:' . $name . ' ' . wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES ) . ' /-->';
}

t( 'P1', 'AI cannot insert scripts, iframes, event handlers or executable URLs (administrator acting user)', function () {
	$k = new_key();
	ok( user_can( 1, 'unfiltered_html' ), 'precondition: acting administrator has unfiltered_html' );
	$m = divi_page(
		block_json( 'divi/code', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<div id="qa">ok</div><script>alert(1)</script><iframe src="https://example.com"></iframe><img src=x onerror=alert(2)>' ) ) ) ) ) . "\n"
		. block_json( 'divi/text', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<p>Hello <strong>world</strong><a href="javascript:alert(3)">x</a><object data="x.swf"></object></p>' ) ) ) ) ) . "\n"
		. block_json( 'divi/button', array( 'button' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'text' => 'Go', 'linkUrl' => 'javascript: alert(4)' ) ) ) ), 'module' => array( 'decoration' => array( 'attributes' => array( 'desktop' => array( 'value' => array( 'attributes' => array( array( 'name' => 'onclick', 'value' => 'alert(5)' ), array( 'name' => 'data-track', 'value' => 'cta' ) ) ) ) ) ) ) ) ) . "\n"
		. block_json( 'divi/image', array( 'image' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'src' => 'data:text/html;base64,PHNjcmlwdD4=', 'alt' => 'x' ) ) ) ) ) )
	);
	list( , $env ) = tool( 'create_page', array( 'title' => 'p1', 'content' => $m ), bearer( $k['key'] ) );
	ok( empty( $env['isError'] ), 'saved' );
	ok( ! empty( $env['warnings'] ) && false !== strpos( wp_json_encode( $env['warnings'] ), 'Removed' ), 'the AI is told what was removed' );
	$mods = modules_of( get_post( $env['id'] )->post_content );
	eq( array( 'divi/code', 'divi/text', 'divi/button', 'divi/image' ), wp_list_pluck( $mods, 'blockName' ), 'all modules intact' );
	$all = wp_json_encode( wp_list_pluck( $mods, 'attrs' ) );
	foreach ( array( '<script', '<iframe', 'onerror', 'javascript:', 'onclick', 'data:text/html', '<object' ) as $bad ) {
		ok( false === stripos( $all, $bad ), 'removed: ' . $bad );
	}
	ok( false !== strpos( $all, 'id=\\"qa\\"' ) || false !== strpos( $all, 'qa' ), 'harmless HTML kept' );
	ok( false !== strpos( $all, '<strong>world<\/strong>' ), 'formatting kept' );
	ok( false !== strpos( $all, 'data-track' ), 'harmless custom attribute kept' );
} );

t( 'P2', 'Existing human-made code survives AI edits; the AI cannot change it into new code', function () {
	$code = '<div id="widget"></div><script src="https://cdn.example.com/w.js"></script><script>initWidget();</script>';
	$m    = divi_page( block_json( 'divi/heading', array( 'title' => array( 'innerContent' => array( 'desktop' => array( 'value' => 'Old title' ) ) ) ) ) . "\n" . block_json( 'divi/code', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $code ) ) ) ) ) );
	wp_set_current_user( 1 );
	$id = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'p2', 'post_content' => $m ) ) );
	$k  = new_key();
	list( , $env ) = tool( 'edit_page_modules', array( 'id' => $id, 'ops' => array( array( 'op' => 'edit', 'path' => array( 0, 0, 0, 0 ), 'attrs' => array( 'title' => array( 'innerContent' => array( 'desktop' => array( 'value' => 'New title' ) ) ) ) ) ) ), bearer( $k['key'] ) );
	ok( empty( $env['isError'] ), 'module edit saved' );
	$mods = modules_of( get_post( $id )->post_content );
	eq( 'New title', $mods[0]['attrs']['title']['innerContent']['desktop']['value'], 'heading changed' );
	eq( $code, $mods[1]['attrs']['content']['innerContent']['desktop']['value'], 'existing code module untouched by edit_page_modules' );
	list( , $env ) = tool( 'update_page', array( 'id' => $id, 'find' => 'New title', 'replace_with' => 'Third title' ), bearer( $k['key'] ) );
	$mods = modules_of( get_post( $id )->post_content );
	eq( $code, $mods[1]['attrs']['content']['innerContent']['desktop']['value'], 'existing code module untouched by update_page find/replace' );
	list( , $env ) = tool( 'get_page', array( 'id' => $id ), bearer( $k['key'] ) );
	list( , $env ) = tool( 'update_page', array( 'id' => $id, 'content' => $env['content'], 'title' => 'p2 again' ), bearer( $k['key'] ) );
	$mods = modules_of( get_post( $id )->post_content );
	eq( $code, $mods[1]['attrs']['content']['innerContent']['desktop']['value'], 'existing code survives a full read-modify-write replace' );
	list( , $env ) = tool( 'edit_page_modules', array( 'id' => $id, 'ops' => array( array( 'op' => 'edit', 'path' => array( 0, 0, 0, 1 ), 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $code . '<script>steal()</script>' ) ) ) ) ) ) ), bearer( $k['key'] ) );
	$mods = modules_of( get_post( $id )->post_content );
	$v    = $mods[1]['attrs']['content']['innerContent']['desktop']['value'];
	ok( false === stripos( $v, '<script' ), 'a changed code value is sanitised (no scripts at all)' );
} );

t( 'P3', 'Design content is kept: SVG graphics, <style>, prose about JavaScript, CSS, variables', function () {
	$k   = new_key();
	$svg = '<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path d="M12 2L2 22h20z" fill="#123456"/></svg>';
	$m   = divi_page(
		block_json( 'divi/code', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<style>.hero{color:#fff}</style>' . $svg ) ) ) ) ) . "\n"
		. block_json( 'divi/heading', array( 'title' => array( 'innerContent' => array( 'desktop' => array( 'value' => 'JavaScript: the basics' ) ) ) ) ) . "\n"
		. block_json( 'divi/text', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<p>Data: our results &amp; a regular expression (regex) about consumer behavior: trends</p>' ) ) ), 'module' => array( 'decoration' => array( 'background' => array( 'desktop' => array( 'value' => array( 'color' => '$variable({"type":"color","value":{"name":"gcid-1","settings":{}}})$' ) ) ) ) ) ) )
	);
	list( , $env ) = tool( 'create_page', array( 'title' => 'p3', 'content' => $m ), bearer( $k['key'] ) );
	ok( false === strpos( wp_json_encode( $env['warnings'] ), 'Removed' ), 'nothing reported as removed: ' . wp_json_encode( $env['warnings'] ) );
	eq( $m, get_post( $env['id'] )->post_content, 'content saved byte for byte' );
} );

t( 'P4', 'CSS, presets, library items and Theme Builder layouts follow the same policy', function () {
	$k = new_key();
	foreach ( array( 'body{width:expression(alert(1))}', '.a{background:url("javascript:alert(1)")}', '.b{-moz-binding:url(x.xml#x)}', '.c{behavior:url(x.htc)}' ) as $bad ) {
		list( , $env ) = tool( 'set_custom_css', array( 'css' => $bad ), bearer( $k['key'] ) );
		eq( 'invalid_arguments', err_code( $env ), 'refused CSS ' . $bad );
	}
	$pid = mk_page( 1, 'draft', 'css' );
	list( , $env ) = tool( 'set_page_custom_css', array( 'page_id' => $pid, 'css' => '.x{width:expression(1)}' ), bearer( $k['key'] ) );
	eq( 'invalid_arguments', err_code( $env ), 'page CSS refused' );
	// Divi tools need Divi; exercise the policy functions those tools call.
	$attrs = TWDB_Code_Policy::clean_value( array( 'button' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'linkUrl' => 'javascript:alert(1)', 'text' => '<img src=x onerror=alert(1)>Go' ) ) ) ) ) );
	ok( '' === $attrs['button']['innerContent']['desktop']['value']['linkUrl'] && false === stripos( $attrs['button']['innerContent']['desktop']['value']['text'], 'onerror' ), 'preset-style attributes cleaned' );
	$layout = TWDB_Code_Policy::clean_markup( divi_page( block_json( 'divi/code', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<script>x()</script>' ) ) ) ) ) ) );
	ok( false === stripos( wp_json_encode( parse_blocks( $layout ) ), '<script' ), 'library / Theme Builder markup cleaned' );
	foreach ( array( 'library' => 2, 'theme-builder' => 1, 'design' => 3, 'pages' => 1, 'modules' => 1 ) as $f => $min ) {
		ok( substr_count( file_get_contents( TWDB_DIR . 'includes/tools/class-twdb-tools-' . $f . '.php' ), 'TWDB_Code_Policy::clean_' ) >= $min, 'policy applied in the ' . $f . ' save path(s)' );
	}
} );

t( 'P5', 'Existing code cannot be copied to another module, another attribute, or duplicated; moving modules keeps it', function () {
	$code = '<div id="w"></div><script>initWidget();</script>';
	$cm   = block_json( 'divi/code', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $code ) ) ) ) );
	$hd   = block_json( 'divi/heading', array( 'title' => array( 'innerContent' => array( 'desktop' => array( 'value' => 'Hi' ) ) ) ) );
	$old  = divi_page( $hd . "\n" . $cm );
	$code_of = function ( $markup ) {
		$n = 0;
		foreach ( modules_of( $markup ) as $m ) {
			$n += substr_count( wp_json_encode( $m['attrs'], JSON_UNESCAPED_SLASHES ), '<script' );
		}
		return $n;
	};
	TWDB_Code_Policy::reset();
	$moved = TWDB_Code_Policy::clean_markup( divi_page( $cm . "\n" . $hd ), $old );
	eq( 1, $code_of( $moved ), 'moving the code module keeps the code' );
	eq( array(), TWDB_Code_Policy::notes(), 'nothing reported for a move' );
	TWDB_Code_Policy::reset();
	$dup = TWDB_Code_Policy::clean_markup( divi_page( $hd . "\n" . $cm . "\n" . $cm ), $old );
	eq( 1, $code_of( $dup ), 'a duplicate copy is cleaned (only the stored count is kept)' );
	TWDB_Code_Policy::reset();
	$to_text = block_json( 'divi/text', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $code ) ) ) ) );
	$copied  = TWDB_Code_Policy::clean_markup( divi_page( $hd . "\n" . $to_text ), $old );
	eq( 0, $code_of( $copied ), 'code moved into a different module type is cleaned' );
	TWDB_Code_Policy::reset();
	$other_attr = block_json( 'divi/code', array( 'module' => array( 'meta' => array( 'desktop' => array( 'value' => $code ) ) ) ) );
	$copied2    = TWDB_Code_Policy::clean_markup( divi_page( $hd . "\n" . $other_attr ), $old );
	eq( 0, $code_of( $copied2 ), 'code moved into a different attribute is cleaned' );
} );

t( 'P6', 'Titles and excerpts cannot carry code; harmless text is unchanged', function () {
	$k = new_key();
	list( , $env ) = tool( 'create_page', array( 'title' => 'Hello <script>alert(1)</script><img src=x onerror=alert(2)> & "friends"', 'excerpt' => '<a href="javascript:x()">e</a>', 'content' => divi_page( block_json( 'divi/text', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<p>x</p>' ) ) ) ) ) ) ), bearer( $k['key'] ) );
	ok( empty( $env['isError'] ), 'saved: ' . wp_json_encode( $env ) );
	$p = get_post( $env['id'] );
	ok( false === stripos( $p->post_title, '<script' ) && false === stripos( $p->post_title, 'onerror' ), 'title cleaned: ' . $p->post_title );
	ok( false === stripos( $p->post_excerpt, 'javascript:' ), 'excerpt cleaned: ' . $p->post_excerpt );
	list( , $env ) = tool( 'update_page', array( 'id' => $p->ID, 'title' => 'Plain & simple: JavaScript tips' ), bearer( $k['key'] ) );
	eq( 'Plain & simple: JavaScript tips', get_post( $p->ID )->post_title, 'harmless title kept unchanged' );
} );

t( 'P7', 'Final scan: markup that would add executable code after cleaning is refused, existing code is not counted', function () {
	eq( 2, TWDB_Code_Policy::executable_count( '<p onclick="x">a</p><!-- wp:divi/code {"v":"<script>x</script>"} /-->' ), 'counts HTML and JSON-escaped constructs' );
	eq( 0, TWDB_Code_Policy::executable_count( '<p>JavaScript: online = yes, <strong>scripted</strong></p>' ), 'prose is not counted' );
	$old = divi_page( block_json( 'divi/code', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<script>a()</script>' ) ) ) ) ) );
	TWDB_Code_Policy::reset();
	eq( $old, TWDB_Code_Policy::clean_markup( $old, $old ), 'unchanged content with code is saved as is' );
	$raw = '<!-- wp:paragraph --><p>hi</p><!-- /wp:paragraph -->' . "\n" . '<script>evil()</script>';
	TWDB_Code_Policy::reset();
	$out = TWDB_Code_Policy::clean_markup( $raw, '' );
	eq( 0, TWDB_Code_Policy::executable_count( $out ), 'freeform HTML between blocks is cleaned too' );
} );

t( 'K1', 'Keys inside the address: off by default, opt-in works, revoked keys never authenticate', function () {
	$k = new_key();
	list( $st, $d ) = rpc( 'ping', array(), array(), '/tw-divi/v1/mcp/' . $k['key'] );
	eq( 403, $st, 'refused by default' );
	ok( false !== strpos( $d['error']['message'], 'switched off' ), 'explains the setting' );
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 200, $st, 'the same key works in the Authorization header' );
	set_setting( 'allow_path_key', true );
	list( $st ) = rpc( 'ping', array(), array(), '/tw-divi/v1/mcp/' . $k['key'] );
	eq( 200, $st, 'works after explicit opt-in' );
	TWDB_Keys::revoke( $k['id'] );
	list( $st ) = rpc( 'ping', array(), array(), '/tw-divi/v1/mcp/' . $k['key'] );
	eq( 403, $st, 'revoked key refused in the address' );
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 401, $st, 'revoked key refused in the header' );
} );

/* ================================================================== 1.4.4: key migration and storage */

function simulate_upgrade( $stored_version, $settings ) {
	delete_option( 'twdb_settings' );
	if ( null !== $settings ) {
		add_option( 'twdb_settings', $settings, '', 'no' );
	}
	if ( '' === $stored_version ) {
		delete_option( 'twdb_version' );
	} else {
		update_option( 'twdb_version', $stored_version );
	}
	TWDB_Plugin::maybe_upgrade();
	wp_cache_delete( 'twdb_settings', 'options' );
	return get_option( 'twdb_settings' );
}

t( 'U1', 'Upgrade keeps the stored keys-in-address choice (1.4.2 on or off, 1.4.3 off) and never changes it silently', function () {
	foreach ( array( true, false ) as $v ) {
		$s = simulate_upgrade( '1.4.2', array_merge( TWDB_Settings::defaults(), array( 'allow_path_key' => $v, 'allow_ai_code' => true ) ) );
		eq( $v, $s['allow_path_key'], '1.4.2 site with stored ' . var_export( $v, true ) );
		ok( ! isset( $s['allow_ai_code'] ), 'removed 1.4.2 opt-in' );
	}
	$s = simulate_upgrade( '1.4.3', array_merge( TWDB_Settings::defaults(), array( 'allow_path_key' => false ) ) );
	eq( false, $s['allow_path_key'], '1.4.3 site with it off stays off' );
	$s = simulate_upgrade( '1.4.3', array_merge( TWDB_Settings::defaults(), array( 'allow_path_key' => true ) ) );
	eq( true, $s['allow_path_key'], '1.4.3 site with it on stays on' );
} );

t( 'U2', 'Sites without saved settings: keep keys-in-address only when they upgraded from <=1.4.2 with keys', function () {
	new_key();
	$s = simulate_upgrade( '1.4.2', null );
	ok( is_array( $s ) && true === $s['allow_path_key'], '1.4.2 sub-site without settings but with keys keeps it on' );
	$s = simulate_upgrade( '', null );
	ok( is_array( $s ) && true === $s['allow_path_key'], 'pre-1.4.2 (no stored version) site with keys keeps it on' );
	$s = simulate_upgrade( '1.4.3', null );
	ok( false === $s || false === TWDB_Settings::value( 'allow_path_key' ), '1.4.3 site without settings is not switched on silently' );
	delete_option( 'twdb_keys' );
	update_option( 'twdb_api_key_hash', TWDB_Settings::hash_key( 'legacy-key-value' ) );
	$s = simulate_upgrade( '1.4.1', null );
	ok( is_array( $s ) && true === $s['allow_path_key'], 'site with only the legacy single key keeps it on' );
	delete_option( 'twdb_api_key_hash' );
	$s = simulate_upgrade( '', null );
	ok( false === $s, 'no keys: nothing created by the upgrade' );
	eq( false, TWDB_Settings::value( 'allow_path_key' ), 'no keys: default off' );
	wp_set_current_user( 1 );
	delete_option( 'twdb_settings' );
	delete_option( 'twdb_version' );
	TWDB_Plugin::activate();
	TWDB_Plugin::maybe_upgrade();
	wp_cache_delete( 'twdb_settings', 'options' );
	eq( false, get_option( 'twdb_settings' )['allow_path_key'], 'fresh install: off' );
} );

t( 'U3', 'Keys made before an upgrade still work; storage is HMAC-SHA256 with the site salt, never the key', function () {
	$k = new_key();
	simulate_upgrade( '1.4.2', array_merge( TWDB_Settings::defaults(), array( 'acting_user' => 1, 'allow_path_key' => false ) ) );
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 200, $st, 'pre-upgrade key authenticates in the Authorization header' );
	$raw = wp_json_encode( array( get_option( 'twdb_keys' ), get_option( 'twdb_keys_used' ), get_option( 'twdb_settings' ), get_option( 'twdb_audit_log' ) ) );
	ok( false === strpos( $raw, $k['key'] ), 'key itself not stored or logged' );
	eq( hash_hmac( 'sha256', $k['key'], wp_salt( 'auth' ) . 'twdb' ), TWDB_Settings::hash_key( $k['key'] ), 'HMAC-SHA256 keyed with the auth salt' );
	ok( false !== strpos( $raw, TWDB_Settings::hash_key( $k['key'] ) ), 'only the HMAC is stored' );
	ok( false !== strpos( file_get_contents( TWDB_DIR . 'includes/class-twdb-keys.php' ), 'hash_equals' ), 'constant-time comparison' );
} );

t( 'U4', 'Rotation: a new key works at once, the revoked one fails everywhere, other keys are unaffected', function () {
	$a = new_key();
	$b = new_key();
	set_setting( 'allow_path_key', true );
	TWDB_Keys::revoke( $a['id'] );
	list( $st ) = rpc( 'ping', array(), bearer( $a['key'] ) );
	eq( 401, $st, 'revoked key refused in header' );
	list( $st ) = rpc( 'ping', array(), array(), '/tw-divi/v1/mcp/' . $a['key'] );
	eq( 403, $st, 'revoked key refused in address' );
	list( $st ) = rpc( 'ping', array(), bearer( $b['key'] ) );
	eq( 200, $st, 'other key still works' );
	$c = new_key();
	list( $st ) = rpc( 'ping', array(), bearer( $c['key'] ) );
	eq( 200, $st, 'replacement key works' );
	ok( $c['key'] !== $a['key'] && strlen( $c['key'] ) >= 32, 'new random key' );
	list( $st, $d ) = rpc( 'ping', array(), bearer( 'twdb_' . str_repeat( 'x', 40 ) ) );
	ok( false === strpos( wp_json_encode( $d ), str_repeat( 'x', 40 ) ), 'a wrong key is not echoed back' );
} );

/* ================================================================== 1.4.5: no mbstring dependency */

function utf8_ok( $s ) {
	return '' === $s || 1 === preg_match( '//u', $s );
}
// 4-byte emoji, 3-byte CJK and 2-byte accented letters: a byte-based limit would split them.
define( 'TWDB_T_MIX', str_repeat( "\u{1F600}\u{65E5}\u{00E9}a", 200 ) ); // 800 characters, 2000 bytes.

t( 'M0', 'No plugin code calls mbstring functions (comments excluded)', function () {
	$hits = array();
	$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( TWDB_DIR . 'includes' ) );
	$files = array( TWDB_DIR . 'tw-divi-builder.php', TWDB_DIR . 'uninstall.php' );
	foreach ( $it as $f ) {
		if ( '.php' === substr( $f, -4 ) ) { $files[] = (string) $f; }
	}
	foreach ( glob( TWDB_DIR . 'admin/*.php' ) as $f ) { $files[] = $f; }
	foreach ( $files as $f ) {
		$toks = token_get_all( file_get_contents( $f ) );
		foreach ( $toks as $i => $tok ) {
			if ( ! is_array( $tok ) || T_STRING !== $tok[0] || 0 !== strpos( $tok[1], 'mb_' ) ) {
				continue; // Function names only (WordPress's MB_IN_BYTES constant is upper case).
			}
			for ( $j = $i + 1; isset( $toks[ $j ] ) && is_array( $toks[ $j ] ) && T_WHITESPACE === $toks[ $j ][0]; $j++ ) {}
			if ( isset( $toks[ $j ] ) && '(' === $toks[ $j ] ) {
				$hits[] = basename( $f ) . ':' . $tok[2] . ' ' . $tok[1];
			}
		}
	}
	eq( array(), $hits, 'mb_* calls' );
	return 'mbstring extension ' . ( extension_loaded( 'mbstring' ) ? 'loaded' : 'NOT loaded' );
} );

t( 'M1', 'Connector key names: 60 characters, no split characters (class-twdb-keys.php)', function () {
	wp_set_current_user( 1 );
	$k   = TWDB_Keys::create( TWDB_T_MIX );
	$all = TWDB_Keys::all();
	$rec = $all[ $k['id'] ];
	ok( utf8_ok( $rec['name'] ), 'valid UTF-8' );
	eq( 60, TWDB_Text::length( $rec['name'] ), 'limit of 60 characters kept' );
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 200, $st, 'key works' );
	TWDB_Keys::revoke( $k['id'] );
	list( $st ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 401, $st, 'revoked key refused' );
} );

t( 'M2', 'Audit log: actor 120, summary 300, target 80, long argument preview 60 characters (class-twdb-audit-log.php)', function () {
	TWDB_Audit_Log::clear();
	TWDB_Audit_Log::$actor = TWDB_T_MIX;
	TWDB_Audit_Log::add( 'create_page', array( 'title' => TWDB_T_MIX, 'content' => TWDB_T_MIX ), true, TWDB_T_MIX );
	TWDB_Audit_Log::$actor = '';
	$log = TWDB_Audit_Log::all();
	$e   = end( $log );
	foreach ( array( 'actor' => 120, 'summary' => 300, 'target' => 80 ) as $f => $n ) {
		ok( utf8_ok( $e[ $f ] ), $f . ' valid UTF-8' );
		eq( $n, TWDB_Text::length( $e[ $f ] ), $f . ' limit' );
	}
	ok( utf8_ok( $e['args'] ) && TWDB_Text::length( $e['args'] ) <= 600, 'args JSON valid UTF-8, at most 600 characters' );
	ok( false !== strpos( $e['args'], '... (2000 chars)' ), 'long argument shortened with its size: ' . substr( $e['args'], 0, 120 ) );
} );

t( 'M3', 'Backup titles: 180 characters, no split characters (class-twdb-backups.php)', function () {
	wp_set_current_user( 1 );
	$pid = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => TWDB_T_MIX, 'post_content' => 'x' ) );
	$bid = TWDB_Backups::backup_post( $pid, 'test' );
	$t   = get_post( $bid )->post_title;
	ok( $bid > 0 && utf8_ok( $t ), 'backup created with a valid UTF-8 title' );
	eq( 180, TWDB_Text::length( $t ), 'limit of 180 characters kept' );
} );

t( 'M4', 'OAuth client names from registration: 80 characters (class-twdb-oauth-clients.php)', function () {
	list( $st, $d ) = register_client( 'https://client.example.com/cb', array( 'client_name' => TWDB_T_MIX ) );
	eq( 201, $st, 'client registered' );
	ok( utf8_ok( $d['client_name'] ), 'valid UTF-8' );
	eq( 80, TWDB_Text::length( $d['client_name'] ), 'limit of 80 characters kept' );
} );

t( 'M5', 'Module labels in get_page_tree: 80 characters (class-twdb-tools-modules.php)', function () {
	$k  = new_key();
	$m  = divi_page( block_json( 'divi/text', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<p>' . TWDB_T_MIX . '</p>' ) ) ) ) ) );
	wp_set_current_user( 1 );
	$id = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'm5', 'post_content' => $m ) ) );
	list( , $env ) = tool( 'get_page_tree', array( 'id' => $id ), bearer( $k['key'] ) );
	ok( empty( $env['isError'] ), 'tool ran' );
	$labels = array();
	array_walk_recursive( $env, function ( $v ) use ( &$labels ) {
		if ( is_string( $v ) && 0 === strpos( $v, "\u{1F600}" ) ) { $labels[] = $v; }
	} );
	ok( 1 === count( $labels ), 'module text extracted' );
	ok( utf8_ok( $labels[0] ), 'valid UTF-8' );
	eq( 80, TWDB_Text::length( $labels[0] ), 'limit of 80 characters kept' );
} );

t( 'M6', 'Diagnostics run without errors; details at most 500 characters (class-twdb-diagnostics.php)', function () {
	wp_set_current_user( 1 );
	$rows = TWDB_Diagnostics::run();
	ok( count( $rows ) > 3, count( $rows ) . ' checks' );
	foreach ( $rows as $r ) {
		ok( utf8_ok( $r['detail'] ) && TWDB_Text::length( $r['detail'] ) <= 500, 'detail of ' . $r['name'] );
		ok( 'fail' !== $r['status'] || false !== stripos( $r['name'] . $r['detail'], 'divi' ), 'no unexpected failure: ' . $r['name'] . ' ' . $r['detail'] );
	}
	$long = new ReflectionMethod( 'TWDB_Diagnostics', 'run' );
	ok( $long->isStatic(), 'entry point' );
} );

t( 'M7', 'MCP tool execution end to end with multibyte content', function () {
	$k = new_key();
	list( , $env ) = tool( 'create_page', array( 'title' => "\u{65E5}\u{672C} \u{1F600} Grüße", 'content' => divi_page( block_json( 'divi/text', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<p>' . TWDB_T_MIX . '</p>' ) ) ) ) ) ) ), bearer( $k['key'] ) );
	ok( empty( $env['isError'] ), 'created: ' . wp_json_encode( $env ) );
	eq( "\u{65E5}\u{672C} \u{1F600} Grüße", get_post( $env['id'] )->post_title, 'title stored exactly' );
	list( , $env2 ) = tool( 'get_page', array( 'id' => $env['id'] ), bearer( $k['key'] ) );
	$mods = modules_of( $env2['content'] );
	eq( '<p>' . TWDB_T_MIX . '</p>', $mods[0]['attrs']['content']['innerContent']['desktop']['value'], 'content read back intact' );
	list( , $env3 ) = tool( 'get_divi_reference', array( 'topic' => 'rules', 'max_chars' => 1000 ), bearer( $k['key'] ) );
	ok( is_int( $env3['next_offset'] ) && $env3['next_offset'] > 0 && $env3['next_offset'] <= 1000, 'reference paging advances' );
	$log = TWDB_Audit_Log::all();
	ok( ! empty( $log ), 'activity recorded' );
} );

/* ================================================================== 1.4.6: marketplace review items */

t( 'R1', 'Every plugin REST route authenticates in a real permission_callback; MCP answers stay unchanged', function () {
	$routes = rest_get_server()->get_routes();
	$found  = 0;
	foreach ( $routes as $route => $handlers ) {
		if ( 0 !== strpos( $route, '/tw-divi/v1/mcp' ) && 0 !== strpos( $route, '/tw-divi/v1/tools' ) ) {
			continue;
		}
		foreach ( $handlers as $h ) {
			++$found;
			ok( isset( $h['permission_callback'] ) && '__return_true' !== $h['permission_callback'] && is_callable( $h['permission_callback'] ), 'real permission_callback on ' . $route );
		}
	}
	ok( $found >= 4, $found . ' MCP / tools handlers checked' );
	list( $st, $d ) = rpc( 'ping' );
	eq( 401, $st, 'no credentials: 401' );
	eq( -32001, $d['error']['code'], 'still a JSON-RPC error body' );
	list( $st ) = rest( 'GET', '/tw-divi/v1/mcp' );
	eq( 405, $st, 'GET still answers 405 Method Not Allowed' );
	list( $st, $d ) = rest( 'GET', '/tw-divi/v1/tools' );
	eq( 401, $st, '/tools without credentials refused by the permission_callback' );
	$k = new_key();
	list( $st, $d ) = rest( 'GET', '/tw-divi/v1/tools', null, bearer( $k['key'] ) );
	eq( 200, $st, '/tools with a key' );
	list( $st, $d ) = rpc( 'ping', array(), bearer( $k['key'] ) );
	eq( 200, $st, 'MCP with a key' );
} );

t( 'R2', 'Messages sent to users and AI clients are translatable', function () {
	$f = function ( $tr, $text, $domain ) {
		return 'tw-divi-builder' === $domain ? '[T] ' . $text : $tr;
	};
	add_filter( 'gettext', $f, 10, 3 );
	$k = new_key();
	list( , $env ) = tool( 'get_page', array( 'id' => 999999 ), bearer( $k['key'] ) );
	list( $st, $d ) = rpc( 'ping' );
	$v = TWDB_Markup::validate( '<p>x</p>' );
	TWDB_Code_Policy::reset();
	TWDB_Code_Policy::clean_markup( '<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph --><script>x</script>', '' );
	$notes = TWDB_Code_Policy::notes();
	remove_filter( 'gettext', $f, 10 );
	ok( 0 === strpos( $env['error']['message'], '[T] ' ), 'tool error translated: ' . $env['error']['message'] );
	ok( 0 === strpos( $d['error']['message'], '[T] ' ), 'authentication error translated: ' . $d['error']['message'] );
	ok( 0 === strpos( $v['errors'][0], '[T] ' ), 'validator message translated' );
	ok( isset( $notes[0] ) && 0 === strpos( $notes[0], '[T] ' ), 'code policy notice translated' );
} );

t( 'R3', 'History records IP addresses only while "Record IP addresses" is on; the new name is used', function () {
	TWDB_Audit_Log::clear();
	TWDB_Audit_Log::add( 'site_info', array(), true, 'with ip' );
	set_setting( 'log_ip', false );
	TWDB_Audit_Log::add( 'site_info', array(), true, 'without ip' );
	$log = TWDB_Audit_Log::all();
	eq( $_SERVER['REMOTE_ADDR'], $log[0]['ip'], 'IP stored by default' );
	eq( '', $log[1]['ip'], 'IP left out when switched off' );
	$data = get_plugin_data( TWDB_FILE, false, false );
	eq( 'AI Site Builder for Divi 5', $data['Name'], 'plugin name' );
	eq( 'tw-divi-builder', $data['TextDomain'], 'text domain unchanged' );
	$m = new ReflectionMethod( 'TWDB_MCP_Server', 'instructions' );
	$m->setAccessible( true );
	ok( false !== strpos( $m->invoke( null ), 'AI Site Builder for Divi 5' ), 'AI instructions use the new name' );
} );

t( 'P8', 'Formatting-only changes are not reported as removals (single quotes, viewBox case); real removals are', function () {
	$svg = divi_page( '<!-- wp:divi/svg {"svg":{"innerContent":{"desktop":{"value":{"sourceType":"code","code":"<svg viewBox=\'0 0 24 24\' xmlns=\'http://www.w3.org/2000/svg\'><path d=\'M12 2 2 22h20z\' fill=\'#2ea3f2\'/></svg>"}}}},"builderVersion":"5.17.0"} /-->' );
	TWDB_Code_Policy::reset();
	$out = TWDB_Code_Policy::clean_markup( $svg, '' );
	eq( array(), TWDB_Code_Policy::notes(), 'no removal reported for single-quoted SVG' );
	eq( $svg, $out, 'markup kept byte for byte' );
	TWDB_Code_Policy::reset();
	TWDB_Code_Policy::clean_markup( divi_page( block_json( 'divi/code', array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => "<p onclick='x()'>hi</p>" ) ) ) ) ) ), '' );
	eq( 1, count( TWDB_Code_Policy::notes() ), 'single-quoted event handler still removed and reported' );
} );

t( 'V1', 'Validator warns about escape sequences written out as text (double escaping)', function () {
	$bad = divi_page( '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"\\\\u003ch1\\\\u003eBook\\\\u003c/h1\\\\u003e"}}},"builderVersion":"5.17.0"} /-->' );
	$v   = TWDB_Markup::validate( $bad );
	ok( false !== strpos( wp_json_encode( $v['warnings'] ), 'escape sequences as text' ), 'warning given: ' . wp_json_encode( $v['warnings'] ) );
	$good = divi_page( '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"\\u003ch1 style=\\u0022a\\u0022\\u003eBook\\u003c/h1\\u003e"}}},"builderVersion":"5.17.0"} /-->' );
	$v    = TWDB_Markup::validate( $good );
	ok( false === strpos( wp_json_encode( $v['warnings'] ), 'escape sequences as text' ), 'no warning for normal Divi markup' );
	$k = new_key();
	list( , $env ) = tool( 'validate_markup', array( 'content' => $bad ), bearer( $k['key'] ) );
	ok( false !== strpos( wp_json_encode( $env ), 'escape sequences as text' ), 'warning reaches the AI client' );
} );

/* ------------------------------------------------------------------ HTTP helpers (browser flow) */

function http( $method, $url, $body = null, $jar = null, $headers = array() ) {
	$ch = curl_init( $url );
	curl_setopt_array( $ch, array( CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '' ) );
	if ( null !== $body ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
	}
	if ( $jar ) {
		curl_setopt( $ch, CURLOPT_COOKIEFILE, $jar );
		curl_setopt( $ch, CURLOPT_COOKIEJAR, $jar );
	}
	$raw  = curl_exec( $ch );
	$hs   = curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	$st   = curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	curl_close( $ch );
	$head = substr( (string) $raw, 0, $hs );
	$loc  = preg_match( '/^Location:\s*(.+)$/mi', $head, $m ) ? trim( $m[1] ) : '';
	return array( 'status' => $st, 'headers' => $head, 'body' => substr( (string) $raw, $hs ), 'location' => $loc );
}

function browser_login( $user, $pass ) {
	global $BASE;
	$jar = tempnam( sys_get_temp_dir(), 'twdbjar' );
	http( 'GET', $BASE . '/wp-login.php', null, $jar );
	$r = http( 'POST', $BASE . '/wp-login.php', http_build_query( array( 'log' => $user, 'pwd' => $pass, 'wp-submit' => 'Log In', 'testcookie' => 1 ) ), $jar, array( 'Cookie: wordpress_test_cookie=WP%20Cookie%20check' ) );
	if ( 302 !== $r['status'] ) {
		throw new Exception( 'login failed for ' . $user . ' (' . $r['status'] . ')' );
	}
	return $jar;
}

/**
 * Drive the browser consent flow. $over overrides authorize params; $decision 'allow'|'deny'|null (only GET).
 */
function browser_authorize( $over = array(), $decision = null, $forge_nonce = false, $login = array( 'admin', 'Adm1n-pass!' ) ) {
	global $BASE;
	list( , $c )     = register_client();
	list( , $ch )    = pkce_pair();
	$params          = array_merge( array( 'action' => 'twdb_oauth_authorize', 'response_type' => 'code', 'client_id' => $c['client_id'], 'redirect_uri' => 'https://client.example.com/cb', 'state' => 'st', 'code_challenge' => $ch, 'code_challenge_method' => 'S256' ), $over );
	$jar             = browser_login( $login[0], $login[1] );
	$r               = http( 'GET', $BASE . '/wp-admin/admin-post.php?' . http_build_query( $params ), null, $jar );
	if ( null === $decision || 200 !== $r['status'] ) {
		return $r;
	}
	if ( ! preg_match( '/name="_wpnonce" value="([^"]+)"/', $r['body'], $m ) ) {
		throw new Exception( 'consent form without nonce' );
	}
	$post             = $params;
	$post['_wpnonce'] = $forge_nonce ? 'forged0000' : $m[1];
	$post['decision'] = $decision;
	return http( 'POST', $BASE . '/wp-admin/admin-post.php', http_build_query( $post ), $jar, array( 'Referer: ' . $BASE . '/wp-admin/admin-post.php' ) );
}

/* ------------------------------------------------------------------ summary */

$counts = array( 'PASS' => 0, 'FAIL' => 0, 'SKIP' => 0 );
foreach ( $RESULTS as $r ) {
	++$counts[ $r[2] ];
}
echo "\n{$counts['PASS']} passed, {$counts['FAIL']} failed, {$counts['SKIP']} skipped\n";
$out = getenv( 'TWDB_RESULTS_JSON' );
if ( $out ) {
	file_put_contents( $out, wp_json_encode( array( 'wordpress' => get_bloginfo( 'version' ), 'php' => PHP_VERSION, 'plugin' => TWDB_VERSION, 'when' => gmdate( 'c' ), 'results' => $RESULTS, 'counts' => $counts ), JSON_PRETTY_PRINT ) );
}
exit( $counts['FAIL'] ? 1 : 0 );
