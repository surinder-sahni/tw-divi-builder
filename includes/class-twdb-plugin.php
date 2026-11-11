<?php
/**
 * Plugin bootstrap.
 *
 * @package TW_Divi_Builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once TWDB_DIR . 'includes/class-twdb-security.php';
require_once TWDB_DIR . 'includes/class-twdb-settings.php';
require_once TWDB_DIR . 'includes/class-twdb-audit-log.php';
require_once TWDB_DIR . 'includes/class-twdb-diagnostics.php';
require_once TWDB_DIR . 'includes/class-twdb-divi.php';
require_once TWDB_DIR . 'includes/class-twdb-markup.php';
require_once TWDB_DIR . 'includes/class-twdb-backups.php';
require_once TWDB_DIR . 'includes/class-twdb-keys.php';
require_once TWDB_DIR . 'includes/class-twdb-oauth.php';
require_once TWDB_DIR . 'includes/class-twdb-auth.php';
require_once TWDB_DIR . 'includes/class-twdb-tool-error.php';
require_once TWDB_DIR . 'includes/class-twdb-tools.php';
require_once TWDB_DIR . 'includes/class-twdb-mcp-server.php';
require_once TWDB_DIR . 'includes/class-twdb-frontend.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-site.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-pages.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-modules.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-design.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-theme-builder.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-library.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-css.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-menus.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-media.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-seo.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-reference.php';
require_once TWDB_DIR . 'includes/tools/class-twdb-tools-cache.php';

/**
 * Main plugin class.
 */
final class TWDB_Plugin {

	/**
	 * Singleton.
	 *
	 * @var TWDB_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return TWDB_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'init', array( 'TWDB_Backups', 'register_post_type' ) );
		add_action( 'rest_api_init', array( 'TWDB_MCP_Server', 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( 'TWDB_MCP_Server', 'maybe_serve_empty' ), 10, 4 );
		add_filter( 'rest_post_dispatch', array( 'TWDB_MCP_Server', 'post_dispatch' ), 10, 3 );
		TWDB_OAuth::init();
		TWDB_Frontend::init();
		if ( is_admin() ) {
			TWDB_Settings::init();
		}
	}

	/**
	 * Activation: seed defaults. The acting user defaults to the activating admin.
	 */
	public static function activate() {
		$settings = get_option( 'twdb_settings' );
		if ( ! is_array( $settings ) ) {
			$settings = TWDB_Settings::defaults();
		}
		if ( empty( $settings['acting_user'] ) ) {
			$settings['acting_user'] = get_current_user_id();
		}
		update_option( 'twdb_settings', $settings, false );
		if ( false === get_option( 'twdb_audit_log' ) ) {
			add_option( 'twdb_audit_log', array(), '', 'no' );
		}
	}

	/**
	 * Deactivation: nothing destructive.
	 */
	public static function deactivate() {
	}
}
