<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * Cleans up all data stored by the plugin.
 *
 * @package EnableAbilitiesForMCP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/bridge/class-util.php';
require_once __DIR__ . '/bridge/class-store.php';

if ( ! class_exists( 'Kadence_MCP_Capabilities' ) ) {
	require_once __DIR__ . '/kadence/includes/class-kadence-mcp-capabilities.php';
}

// ─── Single site cleanup ─────────────────────────────────────────────────────

/**
 * Deletes all plugin options and drops the activity log table for one site.
 */
function ewpa_uninstall_site(): void {
	global $wpdb;
	MCPOB\Store::uninstall();
	if ( get_option( 'tracsoft_ai_kadence_installed' ) && ! defined( 'KADENCE_MCP_VERSION' ) ) {
		Kadence_MCP_Capabilities::on_uninstall();
		foreach ( array( 'kadence_mcp_enabled', 'kadence_mcp_enabled_tools', 'kadence_mcp_endpoint_mode', 'kadence_mcp_admin_write', 'tracsoft_ai_kadence_installed' ) as $option ) {
			delete_option( $option );
		}
	}

	delete_option( 'ewpa_enabled_abilities' );
	delete_option( 'ewpa_api_key' );
	delete_option( 'ewpa_bearer_enabled' );
	delete_option( 'ewpa_db_version' );
	delete_option( 'ewpa_keys_migrated_v18' );
	delete_option( 'ewpa_keys_migrated_v19' );
	delete_option( 'ewpa_oauth_enabled' );
	delete_option( 'ewpa_oauth_connectors_enabled' );
	delete_option( 'ewpa_oauth_callback_allowlist' );
	delete_option( 'ewpa_oauth_cimd_cache_version' );
	delete_option( 'ewpa_oauth_refused_callbacks' );
	delete_option( 'ewpa_oauth_clients' );
	delete_option( 'ewpa_oauth_connectors_rewrite_version' );

	// Upload links and their results (includes/upload-links.php).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'ewpa_upload_link_' ) . '%', $wpdb->esc_like( 'ewpa_upload_done_' ) . '%' ) );

	// Comment requests waiting for review (includes/comment-requests.php).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ewpa_comment_request_' ) . '%' ) );

	// Order requests waiting for review (includes/order-requests.php).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ewpa_order_request_' ) . '%' ) );

	$table = $wpdb->prefix . 'ewpa_activity_log';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS $table" );
}

ewpa_uninstall_site();

// ─── Multisite: clean each sub-site ──────────────────────────────────────────
if ( is_multisite() ) {
	$ewpa_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $ewpa_sites as $ewpa_site_id ) {
		switch_to_blog( $ewpa_site_id );
		ewpa_uninstall_site();
		restore_current_blog();
	}
}
