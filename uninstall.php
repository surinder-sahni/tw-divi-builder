<?php
/**
 * Uninstall: remove plugin options, audit log and backups.
 *
 * @package TW_Divi_Builder
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$twdb_options = array( 'twdb_settings', 'twdb_api_key_hash', 'twdb_api_key_hint', 'twdb_audit_log', 'twdb_custom_css', 'twdb_keys', 'twdb_oauth' );
foreach ( $twdb_options as $twdb_option ) {
	delete_option( $twdb_option );
}

$twdb_backups = get_posts(
	array(
		'post_type'      => 'twdb_backup',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
);
foreach ( $twdb_backups as $twdb_backup_id ) {
	wp_delete_post( $twdb_backup_id, true );
}
