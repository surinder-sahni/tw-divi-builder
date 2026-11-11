<?php
/**
 * OAuth 2.1 for the MCP endpoint: "Sign in with WordPress".
 *
 * Developed by Deepak Juneja, Tech Webers (https://www.techwebers.com/). Licensed GPL-2.0-or-later.
 * Contains GPL-2.0-or-later code from a third party; see THIRD-PARTY-NOTICES.txt.
 *
 * What an MCP client (claude.ai, Claude Code, ChatGPT, Codex, Gemini CLI, Cursor) expects, and where each lives:
 *   1. Protected-resource metadata (RFC 9728): /.well-known/oauth-protected-resource and REST /oauth/resource,
 *      named in the WWW-Authenticate header of the 401 the MCP endpoint answers with when nothing is presented.
 *   2. Authorization-server metadata (RFC 8414 / OpenID): /.well-known/... forms and REST /oauth/metadata.
 *   3. Dynamic client registration (RFC 7591): REST /oauth/register.
 *   3b. Client ID metadata documents: a client_id that is an https URL is fetched, validated and cached.
 *   4. Authorize: admin-post.php?action=twdb_oauth_authorize. Not a REST route, because a REST request with
 *      cookies but no nonce is treated as logged out, and the whole point is the WordPress login. PKCE S256 required.
 *   5. Token: REST /oauth/token. code -> access (1 h) + refresh (30 d, rotated on use).
 *   6. Bearer on the MCP endpoint: TWDB_Auth calls resolve_bearer() for a token with the access prefix.
 *   7. Revocation: REST /oauth/revoke (RFC 7009) and the Connected people list.
 *
 * Who may approve: a user with manage_options. What the connection acts as: the "AI acts as user" setting.
 * Storage: one option (autoload off) holding clients, codes and grants. Tokens are stored as sha256 hashes.
 *
 * @package TW_Divi_Builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OAuth server.
 */
class TWDB_OAuth {

	const OPTION           = 'twdb_oauth';
	const PREFIX_ACCESS    = 'twoa_';
	const PREFIX_REFRESH   = 'twor_';
	const SCOPE            = 'tw-divi';
	const ACCESS_TTL       = 3600;
	const REFRESH_TTL      = 2592000; // 30 days.
	const CODE_TTL         = 300;
	const MAX_CLIENTS      = 200;
	const ACTION_AUTHORIZE = 'twdb_oauth_authorize';
	const ACTION_REVOKE    = 'twdb_oauth_revoke';
	const CIMD_MAX_BYTES   = 16384;
	const CIMD_TIMEOUT     = 8;
	const CIMD_TTL         = 3600;
	const CIMD_TTL_MIN     = 300;
	const CIMD_TTL_MAX     = 86400;
	const REUSE_GRACE      = 10;

	/**
	 * The grant the current request was authenticated by.
	 *
	 * @var array|null
	 */
	private static $current = null;

	/**
	 * Hook everything. Called once from the plugin bootstrap.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'serve_well_known' ), 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION_AUTHORIZE, array( __CLASS__, 'authorize_nopriv' ) );
		add_action( 'admin_post_' . self::ACTION_AUTHORIZE, array( __CLASS__, 'authorize' ) );
		add_action( 'admin_post_' . self::ACTION_REVOKE, array( __CLASS__, 'handle_revoke' ) );
	}

	/**
	 * Is "Sign in with WordPress" switched on?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return ! empty( TWDB_Settings::value( 'allow_oauth' ) );
	}

	/* ------------------------------------------------------------------
	 * Store
	 * ---------------------------------------------------------------- */

	/**
	 * Load the store.
	 *
	 * @return array
	 */
	private static function store() {
		$s = self::$locked ? TWDB_Security::fresh_option( self::OPTION, array() ) : get_option( self::OPTION, array() );
		if ( ! is_array( $s ) ) {
			$s = array();
		}
		return $s + array(
			'clients' => array(),
			'codes'   => array(),
			'grants'  => array(),
		);
	}

	/**
	 * Save the store, dropping expired codes and dead grants.
	 *
	 * @param array $s Store.
	 */
	private static function save( array $s ) {
		$now = time();
		foreach ( $s['codes'] as $h => $c ) {
			if ( (int) ( isset( $c['expires'] ) ? $c['expires'] : 0 ) < $now ) {
				unset( $s['codes'][ $h ] );
			}
		}
		foreach ( $s['grants'] as $id => $g ) {
			if ( (int) ( isset( $g['refresh_exp'] ) ? $g['refresh_exp'] : 0 ) < $now && (int) ( isset( $g['access_exp'] ) ? $g['access_exp'] : 0 ) < $now ) {
				unset( $s['grants'][ $id ] );
			}
		}
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Is the store lock held by this request?
	 *
	 * @var bool
	 */
	private static $locked = false;

	/**
	 * Take the store lock: every read-modify-write of the store happens under it, so two requests cannot
	 * overwrite each other (a lost update could resurrect a revoked grant or let a code be used twice).
	 *
	 * @return bool
	 */
	private static function begin() {
		if ( self::$locked ) {
			return true;
		}
		self::$locked = TWDB_Security::lock( 'oauth_store' );
		return self::$locked;
	}

	/**
	 * Release the store lock.
	 */
	private static function end() {
		if ( self::$locked ) {
			TWDB_Security::unlock( 'oauth_store' );
			self::$locked = false;
		}
	}

	/**
	 * Answer when the lock could not be taken.
	 *
	 * @return WP_REST_Response
	 */
	private static function busy() {
		$r = self::oauth_error( 'temporarily_unavailable', 'The server is busy; retry in a moment.', 503 );
		$r->header( 'Retry-After', '2' );
		return $r;
	}

	/**
	 * Random hex string.
	 *
	 * @param int $bytes Bytes.
	 * @return string
	 */
	private static function rand( $bytes = 32 ) {
		return bin2hex( random_bytes( $bytes ) );
	}

	/**
	 * Hash for storage.
	 *
	 * @param string $v Value.
	 * @return string
	 */
	private static function h( $v ) {
		return hash( 'sha256', (string) $v );
	}

	/**
	 * Strip control characters from a request value (no other mangling: state and URIs must round-trip).
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private static function clean( $v ) {
		$v = is_scalar( $v ) ? (string) $v : '';
		return (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $v );
	}

	/* ------------------------------------------------------------------
	 * URLs and metadata
	 * ---------------------------------------------------------------- */

	/**
	 * The ROOT issuer: the site address without a trailing slash.
	 *
	 * @return string
	 */
	public static function issuer() {
		return untrailingslashit( home_url( '/' ) );
	}

	/**
	 * The issuer a discovery is sent to: one WITH A REST PATH, .../wp-json/tw-divi/v1/oauth.
	 *
	 * Some hosts answer every /.well-known/ themselves and WordPress never runs. With a path issuer the client's
	 * OpenID "append" form is a /wp-json/ address, which those hosts pass to WordPress. Plain permalinks put the
	 * route in a query string (an issuer may not carry one), so there it stays the root.
	 *
	 * @return string
	 */
	public static function discovery_issuer() {
		$u = rest_url( TWDB_REST_NS . '/oauth' );
		return false === strpos( $u, '?' ) ? untrailingslashit( $u ) : self::issuer();
	}

	/**
	 * A route of ours in its /wp-json/ form.
	 *
	 * @param string $route Route.
	 * @return string
	 */
	public static function pretty_rest( $route ) {
		return home_url( '/' . rest_get_url_prefix() . '/' . ltrim( $route, '/' ) );
	}

	/**
	 * The MCP resource address (no key).
	 *
	 * @return string
	 */
	public static function resource() {
		return rest_url( TWDB_REST_NS . '/mcp' );
	}

	/**
	 * Authorization endpoint.
	 *
	 * @return string
	 */
	public static function authorization_endpoint() {
		return admin_url( 'admin-post.php?action=' . self::ACTION_AUTHORIZE );
	}

	/**
	 * Protected-resource metadata URL.
	 *
	 * @return string
	 */
	public static function resource_metadata_url() {
		return rest_url( TWDB_REST_NS . '/oauth/resource' );
	}

	/**
	 * Protected-resource metadata document.
	 *
	 * @return array
	 */
	public static function metadata_resource() {
		return array(
			'resource'                 => self::resource(),
			'authorization_servers'    => array( self::discovery_issuer() ),
			'bearer_methods_supported' => array( 'header' ),
			'scopes_supported'         => array( self::SCOPE ),
			'resource_name'            => 'Tech Webers MCP Builder for Divi 5 on ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		);
	}

	/**
	 * Authorization-server metadata document.
	 *
	 * @param string $issuer Issuer to state.
	 * @return array
	 */
	public static function metadata_server( $issuer = '' ) {
		return array(
			'issuer'                                     => '' !== $issuer ? $issuer : self::issuer(),
			'authorization_endpoint'                     => self::authorization_endpoint(),
			'token_endpoint'                             => rest_url( TWDB_REST_NS . '/oauth/token' ),
			'registration_endpoint'                      => rest_url( TWDB_REST_NS . '/oauth/register' ),
			'revocation_endpoint'                        => rest_url( TWDB_REST_NS . '/oauth/revoke' ),
			'client_id_metadata_document_supported'      => true,
			'response_types_supported'                   => array( 'code' ),
			'response_modes_supported'                   => array( 'query' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => array( 'none', 'client_secret_post' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none', 'client_secret_post' ),
			'scopes_supported'                           => array( self::SCOPE ),
		);
	}

	/**
	 * OpenID Connect Discovery form of the same document. When WordPress lives in a subfolder, RFC 8414 puts the
	 * document at the domain root, which this install usually does not own; the client's last fallback,
	 * {issuer}/.well-known/openid-configuration, sits under this install and reaches it. We issue no id_tokens, so
	 * the key set is real and empty.
	 *
	 * @param string $issuer Issuer.
	 * @return array
	 */
	public static function metadata_openid( $issuer = '' ) {
		return self::metadata_server( $issuer ) + array(
			'jwks_uri'                              => rest_url( TWDB_REST_NS . '/oauth/jwks' ),
			'subject_types_supported'               => array( 'public' ),
			'id_token_signing_alg_values_supported' => array( 'none' ),
		);
	}

	/**
	 * The header the MCP endpoint answers 401 with when nothing (or a dead token) is presented.
	 *
	 * @param string $error Optional OAuth error code.
	 * @param string $desc  Optional description.
	 * @return string
	 */
	public static function www_authenticate( $error = '', $desc = '' ) {
		$h = 'Bearer resource_metadata="' . self::resource_metadata_url() . '"';
		if ( '' !== $error ) {
			$h .= ', error="' . $error . '"';
			if ( '' !== $desc ) {
				$h .= ', error_description="' . str_replace( '"', "'", $desc ) . '"';
			}
		}
		return $h;
	}

	/**
	 * Every request path a documented client form produces, keyed by the path WordPress sees in REQUEST_URI.
	 * Exact matching, not a prefix: a prefix would answer for resources on this host that are not ours.
	 *
	 * @return array<string,string> path => kind.
	 */
	public static function discovery_forms() {
		$home_path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$res       = self::resource();
		$res_path  = rtrim( (string) wp_parse_url( $res, PHP_URL_PATH ), '/' );
		$f         = array();

		$f[ $home_path . '/.well-known/oauth-protected-resource' ] = 'resource';
		if ( '' === (string) wp_parse_url( $res, PHP_URL_QUERY ) ) {
			$f[ '/.well-known/oauth-protected-resource' . $res_path ] = 'resource';
		}
		$f[ $home_path . '/.well-known/oauth-authorization-server' ] = 'server';
		$f[ $home_path . '/.well-known/openid-configuration' ]       = 'openid';
		$f[ '/.well-known/oauth-authorization-server' . $home_path ] = 'server';
		$f[ '/.well-known/openid-configuration' . $home_path ]       = 'openid';

		// The path issuer's insert forms and the /wp-json/ resource's.
		$ipath = rtrim( (string) wp_parse_url( self::pretty_rest( TWDB_REST_NS . '/oauth' ), PHP_URL_PATH ), '/' );
		$f[ '/.well-known/oauth-authorization-server' . $ipath ] = 'server_rest';
		$f[ '/.well-known/openid-configuration' . $ipath ]       = 'openid_rest';
		$rpath = rtrim( (string) wp_parse_url( self::pretty_rest( TWDB_REST_NS . '/mcp' ), PHP_URL_PATH ), '/' );
		if ( ! isset( $f[ '/.well-known/oauth-protected-resource' . $rpath ] ) ) {
			$f[ '/.well-known/oauth-protected-resource' . $rpath ] = 'resource_rest';
		}
		return $f;
	}

	/**
	 * True when WordPress lives under a path (e.g. /eacare/).
	 *
	 * @return bool
	 */
	public static function in_subfolder() {
		return '' !== rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	}

	/**
	 * Answer /.well-known/... before WordPress routes the request. Only exact documented forms answer.
	 */
	public static function serve_well_known() {
		if ( ! self::enabled() ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( false === strpos( $uri, '/.well-known/' ) ) {
			return; // The cheap exit for every ordinary request.
		}
		$path  = rtrim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		$forms = self::discovery_forms();
		$kind  = isset( $forms[ $path ] ) ? $forms[ $path ] : '';
		if ( 'resource' === $kind ) {
			self::json_out( self::metadata_resource() );
		}
		if ( 'server' === $kind ) {
			self::json_out( self::metadata_server() );
		}
		if ( 'openid' === $kind ) {
			self::json_out( self::metadata_openid() );
		}
		if ( in_array( $kind, array( 'server_rest', 'openid_rest', 'resource_rest' ), true ) ) {
			$iss = untrailingslashit( self::pretty_rest( TWDB_REST_NS . '/oauth' ) );
			if ( 'server_rest' === $kind ) {
				self::json_out( self::metadata_server( $iss ) );
			}
			if ( 'openid_rest' === $kind ) {
				self::json_out( self::metadata_openid( $iss ) );
			}
			self::json_out( self::metadata_resource() );
		}
	}

	/**
	 * Print JSON and stop.
	 *
	 * @param array $data   Data.
	 * @param int   $status HTTP status.
	 */
	private static function json_out( array $data, $status = 200 ) {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		echo wp_json_encode( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON document.
		exit;
	}

	/* ------------------------------------------------------------------
	 * REST routes
	 * ---------------------------------------------------------------- */

	/**
	 * Register the public OAuth routes. Public on purpose (RFC 8414 / 9728 / 7591 / 6749 / 7009): discovery,
	 * registration, token exchange and revocation are called by an app that is not signed in yet. Each checks its
	 * own credential (client id, PKCE verifier, refresh token) inside.
	 */
	public static function register_routes() {
		if ( ! self::enabled() ) {
			return;
		}
		$get = array(
			'/oauth/metadata'                          => 'metadata_server_response',
			'/oauth/resource'                          => 'metadata_resource_response',
			'/oauth/openid'                            => 'metadata_openid_response',
			'/oauth/\.well-known/openid-configuration' => 'metadata_openid_issuer_response',
			'/oauth/\.well-known/oauth-authorization-server' => 'metadata_server_issuer_response',
			'/oauth/jwks'                              => 'jwks_response',
		);
		foreach ( $get as $route => $cb ) {
			register_rest_route(
				TWDB_REST_NS,
				$route,
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, $cb ),
					'permission_callback' => '__return_true',
				)
			);
		}
		$post = array(
			'/oauth/register' => 'rest_register',
			'/oauth/token'    => 'rest_token',
			'/oauth/revoke'   => 'rest_revoke',
		);
		foreach ( $post as $route => $cb ) {
			register_rest_route(
				TWDB_REST_NS,
				$route,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, $cb ),
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/** @return WP_REST_Response */
	public static function metadata_server_response() {
		return self::rest_json( self::metadata_server() );
	}

	/** @return WP_REST_Response */
	public static function metadata_resource_response() {
		return self::rest_json( self::metadata_resource() );
	}

	/** @return WP_REST_Response */
	public static function metadata_openid_response() {
		return self::rest_json( self::metadata_openid() );
	}

	/** @return WP_REST_Response */
	public static function metadata_openid_issuer_response() {
		return self::rest_json( self::metadata_openid( self::discovery_issuer() ) );
	}

	/** @return WP_REST_Response */
	public static function metadata_server_issuer_response() {
		return self::rest_json( self::metadata_server( self::discovery_issuer() ) );
	}

	/** @return WP_REST_Response */
	public static function jwks_response() {
		return self::rest_json( array( 'keys' => array() ) );
	}

	/**
	 * JSON response that must not be cached.
	 *
	 * @param array $data   Data.
	 * @param int   $status Status.
	 * @return WP_REST_Response
	 */
	private static function rest_json( array $data, $status = 200 ) {
		$r = new WP_REST_Response( $data, $status );
		$r->header( 'Cache-Control', 'no-store' );
		$r->header( 'Pragma', 'no-cache' );
		return $r;
	}

	/**
	 * RFC 6749 section 5.2 error shape.
	 *
	 * @param string $code   Error code.
	 * @param string $desc   Description.
	 * @param int    $status Status.
	 * @return WP_REST_Response
	 */
	private static function oauth_error( $code, $desc, $status = 400 ) {
		return self::rest_json(
			array(
				'error'             => $code,
				'error_description' => $desc,
			),
			$status
		);
	}

	/**
	 * A body that may be JSON or form-encoded; both arrive from real clients.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return array
	 */
	private static function params( WP_REST_Request $r ) {
		$p = $r->get_json_params();
		if ( ! is_array( $p ) || ! $p ) {
			$p = $r->get_body_params();
		}
		if ( ! is_array( $p ) || ! $p ) {
			$p = $r->get_query_params();
		}
		return is_array( $p ) ? $p : array();
	}

	/**
	 * Is this a redirect address we will send a code to? https, or http on loopback for command-line clients.
	 *
	 * @param string $u URL.
	 * @return bool
	 */
	public static function redirect_ok( $u ) {
		$p = wp_parse_url( (string) $u );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return false;
		}
		if ( isset( $p['fragment'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return false;
		}
		if ( 'https' === $p['scheme'] ) {
			return true;
		}
		return 'http' === $p['scheme'] && in_array( $p['host'], array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	/* ------------------------------------------------------------------
	 * Client ID metadata documents (draft-ietf-oauth-client-id-metadata-document)
	 *
	 * The client_id IS an https URL; the JSON at that URL is the client's registration. Nothing is stored per
	 * client: the document is fetched when the app reaches authorize, validated, cached, and the code and grant
	 * carry the URL. The fetch is the risk (an outbound request to a URL a stranger chose), so: https only, a real
	 * path, no fragment or userinfo or dot segments, wp_safe_remote_get (refuses private and loopback addresses),
	 * no redirects, a capped body, a short timeout, and nothing cached unless the document validated.
	 * ---------------------------------------------------------------- */

	/**
	 * Does this client_id have the SHAPE of a metadata-document URL?
	 *
	 * @param string $id Client id.
	 * @return bool
	 */
	public static function is_cimd_id( $id ) {
		$id = (string) $id;
		if ( strlen( $id ) > 512 || 0 !== strpos( $id, 'https://' ) ) {
			return false;
		}
		$p = wp_parse_url( $id );
		if ( ! is_array( $p ) || empty( $p['host'] ) || empty( $p['path'] ) || '/' === $p['path'] ) {
			return false;
		}
		if ( isset( $p['fragment'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return false;
		}
		foreach ( explode( '/', (string) $p['path'] ) as $seg ) {
			if ( '.' === $seg || '..' === $seg ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The client a metadata-document URL describes, or a WP_Error whose message is written for the consent screen.
	 *
	 * @param string $id Client id (URL).
	 * @return array|WP_Error
	 */
	public static function cimd_client( $id ) {
		if ( ! self::is_cimd_id( $id ) ) {
			return new WP_Error( 'invalid_client', 'The client identifier is not a valid metadata-document URL (https, with a path, no fragment).' );
		}
		$key = 'twdb_cimd_' . md5( $id );
		$c   = get_transient( $key );
		if ( is_array( $c ) && isset( $c['client'] ) && is_array( $c['client'] ) ) {
			return $c['client'];
		}
		$host = (string) wp_parse_url( $id, PHP_URL_HOST );
		if ( ! TWDB_Security::rate_ok( 'oauth_cimd', 30, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'invalid_client', 'Too many client lookups from this address. Try again later.' );
		}
		// https only, no redirects, private/link-local/metadata addresses refused, connection pinned to the
		// validated address (DNS rebinding), capped body.
		$r = TWDB_Security::safe_get(
			$id,
			array(
				'timeout'             => self::CIMD_TIMEOUT,
				'limit_response_size' => self::CIMD_MAX_BYTES,
				'headers'             => array( 'Accept' => 'application/json' ),
				'user-agent'          => 'TWDivi/' . TWDB_VERSION . ' (client-id-metadata)',
			),
			0,
			true
		);
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'invalid_client', sprintf( 'The metadata document of this client, at %1$s, could not be fetched: %2$s', $host, $r->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 200 !== $code ) {
			return new WP_Error( 'invalid_client', sprintf( 'The metadata document of this client, at %1$s, answered HTTP %2$d (redirects are not followed).', $host, $code ) );
		}
		$doc = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( ! is_array( $doc ) ) {
			return new WP_Error( 'invalid_client', sprintf( 'The metadata document of this client, at %s, is not a JSON object.', $host ) );
		}
		if ( ! isset( $doc['client_id'] ) || $doc['client_id'] !== $id ) {
			return new WP_Error( 'invalid_client', sprintf( 'The metadata document at %s names a different client_id than its own address; refused.', $host ) );
		}
		$uris = isset( $doc['redirect_uris'] ) && is_array( $doc['redirect_uris'] ) ? $doc['redirect_uris'] : array();
		$uris = array_values( array_filter( array_map( 'strval', $uris ), array( __CLASS__, 'redirect_ok' ) ) );
		if ( ! $uris ) {
			return new WP_Error( 'invalid_client', sprintf( 'The metadata document at %s lists no usable redirect URI (https, or http on localhost).', $host ) );
		}
		if ( isset( $doc['client_secret'] ) || isset( $doc['client_secret_expires_at'] ) ) {
			return new WP_Error( 'invalid_client', sprintf( 'The metadata document at %s carries a client secret, which the standard forbids; refused.', $host ) );
		}
		// The list of methods decides, not the preference: a client that prefers private_key_jwt but lists "none" signs in as "none".
		$auth  = isset( $doc['token_endpoint_auth_method'] ) ? (string) $doc['token_endpoint_auth_method'] : 'none';
		$auths = isset( $doc['token_endpoint_auth_methods_supported'] ) ? $doc['token_endpoint_auth_methods_supported'] : null;
		$none  = is_array( $auths ) ? in_array( 'none', array_map( 'strval', $auths ), true ) : ( 'none' === $auth );
		if ( ! $none ) {
			return new WP_Error( 'invalid_client', sprintf( 'The metadata document at %s does not offer the public-client method "none", which is the only one this site accepts for metadata-document clients.', $host ) );
		}
		$name = mb_substr( sanitize_text_field( isset( $doc['client_name'] ) ? (string) $doc['client_name'] : '' ), 0, 80 );
		if ( '' === $name ) {
			$name = $host;
		}
		$client = array(
			'name'          => $name,
			'redirect_uris' => $uris,
			'auth'          => 'none',
			'secret_hash'   => '',
			'created'       => time(),
			'cimd'          => true,
			'host'          => $host,
		);
		$ttl    = self::CIMD_TTL;
		$cc     = (string) wp_remote_retrieve_header( $r, 'cache-control' );
		if ( preg_match( '/max-age=(\d+)/i', $cc, $m ) ) {
			$ttl = (int) $m[1];
		}
		if ( false !== stripos( $cc, 'no-store' ) ) {
			$ttl = self::CIMD_TTL_MIN;
		}
		set_transient( $key, array( 'client' => $client ), max( self::CIMD_TTL_MIN, min( self::CIMD_TTL_MAX, $ttl ) ) );
		return $client;
	}

	/**
	 * A registered client by id, else the client its metadata-document URL describes.
	 *
	 * @param array  $s   Store.
	 * @param string $cid Client id.
	 * @return array|WP_Error|null
	 */
	private static function client_record( array $s, $cid ) {
		if ( isset( $s['clients'][ $cid ] ) ) {
			return $s['clients'][ $cid ];
		}
		if ( self::is_cimd_id( $cid ) ) {
			return self::cimd_client( $cid );
		}
		return null;
	}

	/**
	 * RFC 7591 dynamic client registration.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_REST_Response
	 */
	public static function rest_register( WP_REST_Request $r ) {
		if ( ! TWDB_Security::rate_ok( 'oauth_register', 20, HOUR_IN_SECONDS ) ) {
			return self::oauth_error( 'invalid_client_metadata', 'Too many client registrations from this address. Try again later.', 429 );
		}
		$p    = self::params( $r );
		$uris = isset( $p['redirect_uris'] ) ? $p['redirect_uris'] : array();
		if ( is_string( $uris ) ) {
			$uris = array( $uris );
		}
		$uris = array_values( array_filter( array_map( 'strval', (array) $uris ), array( __CLASS__, 'redirect_ok' ) ) );
		if ( ! $uris ) {
			return self::oauth_error( 'invalid_redirect_uri', 'redirect_uris must list at least one https URL (or an http localhost URL for a command-line client).' );
		}
		$name = sanitize_text_field( isset( $p['client_name'] ) ? (string) $p['client_name'] : '' );
		if ( '' === $name ) {
			$name = 'MCP client';
		}
		$name = mb_substr( $name, 0, 80 );
		$auth = isset( $p['token_endpoint_auth_method'] ) ? (string) $p['token_endpoint_auth_method'] : 'none';
		if ( ! in_array( $auth, array( 'none', 'client_secret_post' ), true ) ) {
			$auth = 'none';
		}

		if ( ! self::begin() ) {
			return self::busy();
		}
		$s = self::store();
		if ( count( $s['clients'] ) >= self::MAX_CLIENTS ) {
			// Drop registrations that never completed a grant, oldest first.
			$used = array();
			foreach ( $s['grants'] as $g ) {
				$used[ $g['client_id'] ] = true;
			}
			uasort(
				$s['clients'],
				static function ( $a, $b ) {
					return (int) $a['created'] <=> (int) $b['created'];
				}
			);
			foreach ( $s['clients'] as $cid => $c ) {
				if ( isset( $used[ $cid ] ) ) {
					continue;
				}
				unset( $s['clients'][ $cid ] );
				if ( count( $s['clients'] ) < self::MAX_CLIENTS ) {
					break;
				}
			}
			if ( count( $s['clients'] ) >= self::MAX_CLIENTS ) {
				self::end();
				return self::oauth_error( 'invalid_client_metadata', 'This site holds as many registered clients as it allows; revoke a connection first.', 429 );
			}
		}
		$cid    = 'twcc_' . self::rand( 12 );
		$secret = 'client_secret_post' === $auth ? 'twcs_' . self::rand( 24 ) : '';

		$s['clients'][ $cid ] = array(
			'name'          => $name,
			'redirect_uris' => array_slice( $uris, 0, 10 ),
			'auth'          => $auth,
			'secret_hash'   => '' !== $secret ? self::h( $secret ) : '',
			'created'       => time(),
		);
		self::save( $s );
		self::end();
		$uris = $s['clients'][ $cid ]['redirect_uris'];

		$out = array(
			'client_id'                  => $cid,
			'client_id_issued_at'        => time(),
			'client_name'                => $name,
			'redirect_uris'              => $uris,
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => $auth,
			'scope'                      => self::SCOPE,
		);
		if ( '' !== $secret ) {
			$out['client_secret']            = $secret;
			$out['client_secret_expires_at'] = 0;
		}
		return self::rest_json( $out, 201 );
	}

	/* ------------------------------------------------------------------
	 * Authorize (admin-post)
	 * ---------------------------------------------------------------- */

	/**
	 * Logged out: send the person to wp-login and come straight back here.
	 */
	public static function authorize_nopriv() {
		$args = array();
		foreach ( $_GET as $k => $v ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the authorize request carries no WordPress nonce; it is checked on the POST.
			$args[ sanitize_key( $k ) ] = self::clean( wp_unslash( $v ) );
		}
		$back = add_query_arg( $args, admin_url( 'admin-post.php' ) );
		wp_safe_redirect( wp_login_url( $back ) );
		exit;
	}

	/**
	 * The consent step. Logged in: validate the request, show Allow / Deny, and on Allow send a one-time code.
	 */
	public static function authorize() {
		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
		$raw     = $is_post ? $_POST : $_GET; // phpcs:ignore WordPress.Security.NonceVerification -- nonce is checked below on POST; the GET only renders the consent screen.
		$q       = array();
		foreach ( (array) $raw as $k => $v ) {
			$q[ sanitize_key( $k ) ] = self::clean( wp_unslash( $v ) );
		}
		$client_id    = isset( $q['client_id'] ) ? $q['client_id'] : '';
		$redirect_uri = isset( $q['redirect_uri'] ) ? $q['redirect_uri'] : '';
		$state        = isset( $q['state'] ) ? $q['state'] : '';
		$challenge    = isset( $q['code_challenge'] ) ? $q['code_challenge'] : '';
		$method       = isset( $q['code_challenge_method'] ) ? $q['code_challenge_method'] : '';
		$resource     = isset( $q['resource'] ) ? $q['resource'] : '';

		if ( ! self::enabled() ) {
			self::screen_error( 'Sign in with WordPress is switched off.', 'An administrator can switch it on under Settings > TW Divi Builder > Access settings.' );
		}

		// Who may approve is decided before anything else, so a signed-in non-administrator cannot make this
		// site fetch a client metadata URL of their choice.
		if ( ! current_user_can( 'manage_options' ) ) {
			self::screen_error(
				'Only a site administrator can connect an AI to this site.',
				sprintf( 'You are signed in as %s, which does not have the administrator role here. Sign in with an administrator account.', wp_get_current_user()->display_name ),
				true
			);
		}
		$acting = TWDB_Settings::acting_user_id();
		if ( ! $acting ) {
			self::screen_error( 'No user is chosen for the AI yet.', 'Choose one under Settings > TW Divi Builder > Access settings > "AI acts as user".' );
		}
		if ( ! TWDB_Settings::may_delegate( get_current_user_id(), $acting ) ) {
			self::screen_error( 'You cannot approve this connection.', 'The AI acts as a user with more privileges (a network Super Admin) than your account has. Ask a Super Admin to approve it, or choose another "AI acts as user".' );
		}

		$s      = self::store();
		$client = self::client_record( $s, $client_id );
		// Errors the client cannot be trusted with go to the SCREEN, never to its redirect URI.
		if ( is_wp_error( $client ) ) {
			self::screen_error( 'This client could not be identified.', $client->get_error_message() );
		}
		if ( ! $client ) {
			self::screen_error( 'This client is not registered with this site.', 'Ask the app to connect again; it registers itself the first time.' );
		}
		if ( '' === $redirect_uri || ! in_array( $redirect_uri, $client['redirect_uris'], true ) ) {
			self::screen_error( 'The return address does not match the one this client registered.', 'A mismatched redirect is refused rather than followed.' );
		}
		$fail = static function ( $code, $desc ) use ( $redirect_uri, $state ) {
			// Not wp_safe_redirect(): in OAuth the destination is the client's redirect_uri, matched exactly against the one it registered (RFC 6749 3.1.2).
			wp_redirect( // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
				add_query_arg(
					array_filter(
						array(
							'error'             => $code,
							'error_description' => $desc,
							'state'             => $state,
						)
					),
					$redirect_uri
				)
			);
			exit;
		};
		if ( ! isset( $q['response_type'] ) || 'code' !== $q['response_type'] ) {
			$fail( 'unsupported_response_type', 'Only response_type=code is supported.' );
		}
		if ( '' === $challenge || 'S256' !== $method || ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $challenge ) ) {
			$fail( 'invalid_request', 'PKCE with code_challenge_method=S256 is required.' );
		}
		// Requested scopes are not widened: whatever is asked, only self::SCOPE is granted and the token
		// response says so (RFC 6749 section 3.3).

		$user = wp_get_current_user();

		if ( $is_post ) {
			check_admin_referer( 'twdb_oauth_consent' );
			if ( ! isset( $q['decision'] ) || 'allow' !== $q['decision'] ) {
				$fail( 'access_denied', 'The site administrator did not allow this connection.' );
			}
			if ( ! self::begin() ) {
				self::screen_error( 'The server is busy.', 'Please go back and press Allow again.' );
			}
			$s                              = self::store();
			$code                           = self::rand( 32 );
			$s['codes'][ self::h( $code ) ] = array(
				'client_id'    => $client_id,
				'client_name'  => (string) $client['name'],
				'user_id'      => (int) $user->ID,
				'redirect_uri' => $redirect_uri,
				'challenge'    => $challenge,
				'resource'     => $resource,
				'expires'      => time() + self::CODE_TTL,
			);
			self::save( $s );
			self::end();
			// Not wp_safe_redirect(): in OAuth the destination is the client's registered redirect_uri, matched exactly above.
			wp_redirect( // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
				add_query_arg(
					array_filter(
						array(
							'code'  => $code,
							'state' => $state,
						)
					),
					$redirect_uri
				)
			);
			exit;
		}

		self::consent_screen( $client, $user, $q );
	}

	/**
	 * The Allow / Deny screen.
	 *
	 * @param array   $client Client.
	 * @param WP_User $user   Approving administrator.
	 * @param array   $q      Authorize request values.
	 */
	private static function consent_screen( array $client, WP_User $user, array $q ) {
		$site   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$fields = '';
		foreach ( array( 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'resource', 'response_type', 'scope' ) as $k ) {
			if ( isset( $q[ $k ] ) ) {
				$fields .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $q[ $k ] ) . '">';
			}
		}
		$host  = (string) wp_parse_url( isset( $q['redirect_uri'] ) ? $q['redirect_uri'] : '', PHP_URL_HOST );
		$local = in_array( $host, array( 'localhost', '127.0.0.1', '[::1]', '::1' ), true );
		$as    = get_userdata( TWDB_Settings::acting_user_id() );
		$read  = ! empty( TWDB_Settings::value( 'read_only' ) );

		$reach = 'It will act on this site as <b>' . esc_html( $as ? $as->display_name : '' ) . '</b>'
			. ( $as ? ' (' . esc_html( implode( ', ', $as->roles ) ) . ')' : '' )
			. ', with that user\'s permissions' . ( $read ? ', and this site is in <b>read-only mode</b>, so it can look but not change anything' : '' ) . '.';

		$body = '<div class="card">'
			. '<h1>' . esc_html( $client['name'] ) . ' wants to connect to ' . esc_html( $site ) . '</h1>'
			. '<p class="sub">' . $reach . '</p>'
			. '<ul class="facts">'
			. '<li><span>Returns to</span><b>' . esc_html( $local ? 'a program on this computer (' . $host . ')' : ( $host ? $host : 'the app' ) ) . '</b></li>'
			. ( ! empty( $client['cimd'] ) ? '<li><span>Identified by</span><b>' . esc_html( (string) $client['host'] ) . '</b></li>' : '' )
			. '<li><span>You are signed in as</span><b>' . esc_html( $user->user_login ) . '</b></li>'
			. '<li><span>Can be ended</span><b>any time, under Connected people</b></li>'
			. '</ul>'
			. ( $local ? '<p class="sub">The return address is a program on this computer. Press Allow only if you started this connection yourself, from an app running here right now.</p>' : '' )
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_AUTHORIZE ) . '">'
			. wp_nonce_field( 'twdb_oauth_consent', '_wpnonce', true, false )
			. $fields
			. '<div class="row"><button class="btn primary" name="decision" value="allow">Allow</button>'
			. '<button class="btn" name="decision" value="deny">Deny</button></div>'
			. '</form>'
			. '<p class="foot">Not you? <a href="' . esc_url( wp_logout_url( self::authorization_endpoint() ) ) . '">Sign in as someone else</a>.</p>'
			. '</div>';
		self::page( 'Connect ' . $client['name'], $body );
	}

	/**
	 * A refusal shown on screen.
	 *
	 * @param string $title        Title.
	 * @param string $detail       Detail.
	 * @param bool   $offer_switch Offer "sign in as someone else".
	 */
	private static function screen_error( $title, $detail, $offer_switch = false ) {
		$body = '<div class="card"><h1>' . esc_html( $title ) . '</h1><p class="sub">' . esc_html( $detail ) . '</p>';
		if ( $offer_switch ) {
			$back  = add_query_arg( array_map( array( __CLASS__, 'clean' ), array_map( 'wp_unslash', (array) $_GET ) ), self::authorization_endpoint() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- building a return link only.
			$body .= '<p class="foot"><a class="btn" href="' . esc_url( wp_logout_url( $back ) ) . '">Sign in as someone else</a></p>';
		}
		$body .= '</div>';
		self::page( $title, $body, 400 );
	}

	/**
	 * A standalone page: no admin chrome and no theme, so a broken theme or a WAF cannot blank it.
	 *
	 * @param string $title  Title.
	 * @param string $body   Body HTML (already escaped by the callers).
	 * @param int    $status HTTP status.
	 */
	private static function page( $title, $body, $status = 200 ) {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Frame-Options: DENY' );
		$css = 'body{margin:0;background:#f0f0f1;color:#1d2327;font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px}'
			. '.card{background:#fff;border:1px solid #c3c4c7;border-radius:10px;max-width:460px;width:100%;padding:32px 32px 24px;box-shadow:0 8px 30px rgba(0,0,0,.08)}'
			. 'h1{font-size:21px;line-height:1.3;margin:0 0 10px}.sub{margin:0 0 18px;color:#50575e}'
			. '.facts{list-style:none;margin:0 0 22px;padding:0;border-top:1px solid #dcdcde}.facts li{display:flex;justify-content:space-between;gap:16px;padding:9px 0;border-bottom:1px solid #dcdcde;font-size:14px}.facts span{color:#646970}'
			. '.row{display:flex;gap:10px}.btn{appearance:none;border:1px solid #8c8f94;background:#fff;color:#1d2327;border-radius:6px;padding:10px 18px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none;display:inline-block}'
			. '.btn.primary{background:#2271b1;border-color:#2271b1;color:#fff}.btn.primary:hover{background:#135e96}.foot{margin:18px 0 0;font-size:13px;color:#646970}.foot a{color:#2271b1}';
		wp_register_style( 'twdb-oauth', false, array(), TWDB_VERSION );
		wp_add_inline_style( 'twdb-oauth', $css );
		ob_start();
		wp_print_styles( 'twdb-oauth' );
		$style_tag = (string) ob_get_clean();
		$html      = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
			. '<title>' . esc_html( $title ) . ' - Tech Webers MCP Builder for Divi 5</title>' . $style_tag . '</head><body>'
			. $body
			. '</body></html>';
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- assembled from esc_html / esc_url / esc_attr parts and wp_nonce_field; nothing raw reaches it.
		exit;
	}

	/* ------------------------------------------------------------------
	 * Token
	 * ---------------------------------------------------------------- */

	/**
	 * May this client authenticate? A metadata-document client is public; the code or grant already binds the id.
	 *
	 * @param array  $s      Store.
	 * @param string $cid    Client id.
	 * @param string $secret Presented secret.
	 * @return bool
	 */
	private static function client_ok( array $s, $cid, $secret ) {
		if ( ! isset( $s['clients'][ $cid ] ) ) {
			return self::is_cimd_id( $cid );
		}
		$c = $s['clients'][ $cid ];
		if ( isset( $c['auth'] ) && 'client_secret_post' === $c['auth'] ) {
			return '' !== $secret && hash_equals( (string) $c['secret_hash'], self::h( $secret ) );
		}
		return true;
	}

	/**
	 * Token endpoint.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_REST_Response
	 */
	public static function rest_token( WP_REST_Request $r ) {
		if ( ! TWDB_Security::rate_ok( 'oauth_token_fail', 30, 900, false ) ) {
			$res = self::oauth_error( 'invalid_request', 'Too many failed token requests from this address. Try again in 15 minutes.', 429 );
			$res->header( 'Retry-After', '900' );
			return $res;
		}
		if ( ! self::begin() ) {
			return self::busy();
		}
		try {
			$res = self::token_locked( $r );
		} finally {
			self::end();
		}
		if ( $res->get_status() >= 400 && 503 !== $res->get_status() ) {
			TWDB_Security::rate_ok( 'oauth_token_fail', 30, 900 );
		}
		return $res;
	}

	/**
	 * Token endpoint body; runs while the store lock is held.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_REST_Response
	 */
	private static function token_locked( WP_REST_Request $r ) {
		$p      = self::params( $r );
		$grant  = isset( $p['grant_type'] ) ? (string) $p['grant_type'] : '';
		$cid    = isset( $p['client_id'] ) ? (string) $p['client_id'] : '';
		$secret = isset( $p['client_secret'] ) ? (string) $p['client_secret'] : '';
		$s      = self::store();

		if ( 'authorization_code' === $grant ) {
			$code     = isset( $p['code'] ) ? (string) $p['code'] : '';
			$verifier = isset( $p['code_verifier'] ) ? (string) $p['code_verifier'] : '';
			$rec      = ( '' !== $code && isset( $s['codes'][ self::h( $code ) ] ) ) ? $s['codes'][ self::h( $code ) ] : null;
			if ( ! $rec ) {
				return self::oauth_error( 'invalid_grant', 'This code is unknown, already used, or expired.' );
			}
			unset( $s['codes'][ self::h( $code ) ] ); // Single use, even on failure below.
			self::save( $s ); // Consumed before anything else is checked (the lock makes this atomic).
			if ( '' === $cid ) {
				$cid = (string) $rec['client_id'];
			}
			if ( $cid !== $rec['client_id'] || ! self::client_ok( $s, $cid, $secret ) ) {
				return self::oauth_error( 'invalid_client', 'The client does not match the one this code was issued to.', 401 );
			}
			if ( (int) $rec['expires'] < time() ) {
				return self::oauth_error( 'invalid_grant', 'This code has expired; start the connection again.' );
			}
			$ru = isset( $p['redirect_uri'] ) ? (string) $p['redirect_uri'] : '';
			if ( '' !== $ru && $ru !== $rec['redirect_uri'] ) {
				return self::oauth_error( 'invalid_grant', 'redirect_uri does not match the authorization request.' );
			}
			// RFC 7636: the verifier is 43-128 unreserved characters; S256 only.
			if ( ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier ) ) {
				return self::oauth_error( 'invalid_grant', 'PKCE verification failed: a valid code_verifier is required.' );
			}
			$expect = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE S256 (RFC 7636).
			if ( ! hash_equals( (string) $rec['challenge'], $expect ) ) {
				return self::oauth_error( 'invalid_grant', 'PKCE verification failed.' );
			}
			$user = get_user_by( 'id', (int) $rec['user_id'] );
			if ( ! $user || ! user_can( $user, 'manage_options' ) || ! TWDB_Settings::may_delegate( $user->ID, TWDB_Settings::acting_user_id() ) ) {
				return self::oauth_error( 'invalid_grant', 'The approving user is no longer allowed to grant this access.' );
			}
			$id                       = self::rand( 8 );
			list( $access, $refresh ) = self::mint(
				$s,
				$id,
				array(
					'user_id'     => (int) $user->ID,
					'client_id'   => $cid,
					'client_name' => isset( $rec['client_name'] ) ? (string) $rec['client_name'] : 'MCP client',
					'created'     => time(),
					'last_used'   => 0,
					'resource'    => isset( $rec['resource'] ) ? (string) $rec['resource'] : '',
				)
			);
			self::save( $s );
			TWDB_Audit_Log::$via   = 'oauth';
			TWDB_Audit_Log::$actor = $user->display_name . ' (approved the connection)';
			TWDB_Audit_Log::add( 'oauth.connect', array( 'client' => isset( $rec['client_name'] ) ? $rec['client_name'] : '' ), true, sprintf( '%1$s connected (approved by %2$s)', isset( $rec['client_name'] ) ? $rec['client_name'] : 'An app', $user->display_name ) );
			return self::token_response( $access, $refresh );
		}

		if ( 'refresh_token' === $grant ) {
			$rt    = isset( $p['refresh_token'] ) ? (string) $p['refresh_token'] : '';
			$hit   = null;
			$reuse = null;
			if ( 0 === strpos( $rt, self::PREFIX_REFRESH ) ) {
				$hh = self::h( $rt );
				foreach ( $s['grants'] as $id => $g ) {
					if ( hash_equals( (string) $g['refresh_hash'], $hh ) ) {
						$hit = $id;
						break;
					}
					if ( ! empty( $g['prev_refresh_hash'] ) && hash_equals( (string) $g['prev_refresh_hash'], $hh ) ) {
						$reuse = $id;
					}
				}
			}
			if ( null === $hit && null !== $reuse ) {
				// A refresh token that was already rotated is presented again (RFC 9700 4.14.2). A replay a few
				// seconds after rotation is most likely the same client retrying; anything later means the old
				// token leaked, so the whole connection is ended.
				$g = $s['grants'][ $reuse ];
				if ( time() - (int) ( isset( $g['rotated'] ) ? $g['rotated'] : 0 ) > self::REUSE_GRACE ) {
					unset( $s['grants'][ $reuse ] );
					self::save( $s );
					TWDB_Audit_Log::$via   = 'oauth';
					TWDB_Audit_Log::$actor = isset( $g['client_name'] ) ? (string) $g['client_name'] : 'OAuth app';
					TWDB_Audit_Log::add( 'oauth.refresh_reuse', array( 'client' => TWDB_Audit_Log::$actor ), false, 'A used refresh token was presented again; the connection was ended as a precaution.' );
				}
				return self::oauth_error( 'invalid_grant', 'This refresh token has already been used.' );
			}
			if ( null === $hit ) {
				return self::oauth_error( 'invalid_grant', 'This refresh token is unknown or has been revoked.' );
			}
			$g = $s['grants'][ $hit ];
			if ( (int) $g['refresh_exp'] < time() ) {
				unset( $s['grants'][ $hit ] );
				self::save( $s );
				return self::oauth_error( 'invalid_grant', 'This refresh token has expired; connect again.' );
			}
			if ( '' !== $cid && $cid !== $g['client_id'] ) {
				return self::oauth_error( 'invalid_client', 'The client does not match this token.', 401 );
			}
			if ( ! self::client_ok( $s, (string) $g['client_id'], $secret ) ) {
				return self::oauth_error( 'invalid_client', 'Client authentication failed.', 401 );
			}
			$user = get_user_by( 'id', (int) $g['user_id'] );
			if ( ! $user || ! user_can( $user, 'manage_options' ) || ! TWDB_Settings::may_delegate( $user->ID, TWDB_Settings::acting_user_id() ) ) {
				unset( $s['grants'][ $hit ] );
				self::save( $s );
				return self::oauth_error( 'invalid_grant', 'The approving user is no longer allowed to grant this access.' );
			}
			$g['prev_refresh_hash']   = $g['refresh_hash'];
			$g['rotated']             = time();
			list( $access, $refresh ) = self::mint( $s, $hit, $g ); // Rotates both tokens, keeps the grant id.
			self::save( $s );
			return self::token_response( $access, $refresh );
		}

		return self::oauth_error( 'unsupported_grant_type', 'grant_type must be authorization_code or refresh_token.' );
	}

	/**
	 * Token success body.
	 *
	 * @param string $access  Access token.
	 * @param string $refresh Refresh token.
	 * @return WP_REST_Response
	 */
	private static function token_response( $access, $refresh ) {
		return self::rest_json(
			array(
				'access_token'  => $access,
				'token_type'    => 'Bearer',
				'expires_in'    => self::ACCESS_TTL,
				'refresh_token' => $refresh,
				'scope'         => self::SCOPE,
			)
		);
	}

	/**
	 * Write a fresh access + refresh pair onto grant $id. Returns the plain tokens.
	 *
	 * @param array  $s    Store (by reference).
	 * @param string $id   Grant id.
	 * @param array  $base Grant fields to keep.
	 * @return array [ access, refresh ]
	 */
	private static function mint( array &$s, $id, array $base ) {
		$access  = self::PREFIX_ACCESS . self::rand( 32 );
		$refresh = self::PREFIX_REFRESH . self::rand( 32 );

		$s['grants'][ $id ] = array_merge(
			$base,
			array(
				'access_hash'  => self::h( $access ),
				'access_exp'   => time() + self::ACCESS_TTL,
				'refresh_hash' => self::h( $refresh ),
				'refresh_exp'  => time() + self::REFRESH_TTL,
			)
		);
		return array( $access, $refresh );
	}

	/**
	 * RFC 7009: a client giving a token back. Always 200.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_REST_Response
	 */
	public static function rest_revoke( WP_REST_Request $r ) {
		$p = self::params( $r );
		$t = isset( $p['token'] ) ? (string) $p['token'] : '';
		if ( '' === $t || ( 0 !== strpos( $t, self::PREFIX_ACCESS ) && 0 !== strpos( $t, self::PREFIX_REFRESH ) ) ) {
			return self::rest_json( array( 'revoked' => true ) ); // RFC 7009 2.2: unknown tokens answer 200.
		}
		if ( ! self::begin() ) {
			return self::busy();
		}
		$s  = self::store();
		$hh = self::h( $t );
		foreach ( $s['grants'] as $id => $g ) {
			if ( hash_equals( (string) $g['access_hash'], $hh ) || hash_equals( (string) $g['refresh_hash'], $hh ) ) {
				unset( $s['grants'][ $id ] );
				self::save( $s );
				break;
			}
		}
		self::end();
		return self::rest_json( array( 'revoked' => true ) );
	}

	/* ------------------------------------------------------------------
	 * The bearer lookup TWDB_Auth calls
	 * ---------------------------------------------------------------- */

	/**
	 * Does this value look like one of our access tokens?
	 *
	 * @param string $v Value.
	 * @return bool
	 */
	public static function looks_like_token( $v ) {
		return 0 === strpos( (string) $v, self::PREFIX_ACCESS );
	}

	/**
	 * A live grant for this access token, or null. Does not change the current user: TWDB_Auth does that.
	 *
	 * @param string $token Access token.
	 * @return array|null Grant plus 'id' and 'approver'.
	 */
	public static function resolve_bearer( $token ) {
		if ( ! self::enabled() || ! self::looks_like_token( $token ) ) {
			return null;
		}
		$s  = self::store();
		$hh = self::h( $token );
		foreach ( $s['grants'] as $id => $g ) {
			if ( ! hash_equals( (string) $g['access_hash'], $hh ) ) {
				continue;
			}
			if ( (int) $g['access_exp'] < time() ) {
				return null;
			}
			// Valid while the administrator who approved it still is one and may delegate to the acting user.
			$user = get_user_by( 'id', (int) $g['user_id'] );
			if ( ! $user || ! user_can( $user, 'manage_options' ) || ! TWDB_Settings::may_delegate( $user->ID, TWDB_Settings::acting_user_id() ) ) {
				return null;
			}
			if ( time() - (int) ( isset( $g['last_used'] ) ? $g['last_used'] : 0 ) > 60 && self::begin() ) {
				// Re-read under the lock: writing back the copy read above could undo a revocation or a
				// rotation that happened in between.
				$fresh = self::store();
				if ( isset( $fresh['grants'][ $id ] ) ) {
					$fresh['grants'][ $id ]['last_used'] = time();
					update_option( self::OPTION, $fresh, false );
				}
				self::end();
			}
			self::$current = $g + array(
				'id'       => $id,
				'approver' => $user->display_name,
			);
			return self::$current;
		}
		return null;
	}

	/**
	 * The grant the current request was authenticated by.
	 *
	 * @return array|null
	 */
	public static function current() {
		return self::$current;
	}

	/* ------------------------------------------------------------------
	 * Connected people
	 * ---------------------------------------------------------------- */

	/**
	 * Every live connection, newest first.
	 *
	 * @return array
	 */
	public static function connections() {
		$out = array();
		$s   = self::store();
		foreach ( $s['grants'] as $id => $g ) {
			if ( (int) ( isset( $g['refresh_exp'] ) ? $g['refresh_exp'] : 0 ) < time() ) {
				continue;
			}
			$u     = get_user_by( 'id', (int) $g['user_id'] );
			$out[] = array(
				'id'        => $id,
				'client'    => isset( $g['client_name'] ) ? (string) $g['client_name'] : 'MCP client',
				'user'      => $u ? $u->display_name : 'user #' . (int) $g['user_id'],
				'created'   => (int) $g['created'],
				'last_used' => (int) ( isset( $g['last_used'] ) ? $g['last_used'] : 0 ),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['created'] <=> $a['created'];
			}
		);
		return $out;
	}

	/**
	 * Revoke one connection by id. Returns the client name, or null if it was not found.
	 *
	 * @param string $id Grant id.
	 * @return string|null
	 */
	public static function revoke_grant( $id ) {
		$held = self::begin(); // Best effort: an administrator's revoke is never refused for a busy lock.
		$s    = self::store();
		if ( ! isset( $s['grants'][ $id ] ) ) {
			self::end();
			return null;
		}
		$name = isset( $s['grants'][ $id ]['client_name'] ) ? (string) $s['grants'][ $id ]['client_name'] : 'MCP client';
		unset( $s['grants'][ $id ] );
		self::save( $s );
		if ( $held ) {
			self::end();
		}
		return $name;
	}

	/**
	 * admin-post: the Revoke button beside one connection.
	 */
	public static function handle_revoke() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'tw-divi-builder' ), 403 );
		}
		check_admin_referer( self::ACTION_REVOKE );
		$id   = isset( $_POST['grant'] ) ? sanitize_key( wp_unslash( $_POST['grant'] ) ) : '';
		$name = self::revoke_grant( $id );
		if ( null !== $name ) {
			TWDB_Audit_Log::$via   = 'admin';
			TWDB_Audit_Log::$actor = wp_get_current_user()->display_name . ' (WP Admin)';
			TWDB_Audit_Log::add( 'oauth.revoke', array( 'client' => $name ), true, $name . ' connection ended in WP Admin' );
		}
		wp_safe_redirect( TWDB_Settings::page_url( 'people', array( 'twdb_msg' => 'conn_revoked' ) ) );
		exit;
	}
}
