<?php
/**
 * Bootstrap: wires every component to WordPress.
 *
 * @package MCPOB
 */

namespace MCPOB;

defined( 'ABSPATH' ) || exit;

class Plugin {

	const CRON_HOOK = 'mcpob_cleanup';

	public static function boot() {
		// Network sites and file deployments may not run the activation hook.
		add_action( 'plugins_loaded', static function () {
			Store::maybe_install();
			if ( ! Store::require_reconnect() ) {
				add_action( 'admin_notices', static function () {
					echo '<div class="notice notice-error"><p>Tracsoft AI OAuth is offline. Check database permissions and reactivate the plugin.</p></div>';
				} );
				return;
			}
			add_action( 'parse_request', array( Router::class, 'route' ), 0 );
			Resource::init();
		}, -1 );

		// Housekeeping.
		add_action( self::CRON_HOOK, array( Store::class, 'cleanup' ) );

		if ( is_admin() ) {
			Admin::init();
		}
		// Profile "My MCP connections" handler must be reachable from admin-post.php.
		add_action( 'admin_post_mcpob_revoke_grant', array( Admin::class, 'handle_revoke_grant' ) );
		add_action( 'admin_post_mcpob_delete_client', array( Admin::class, 'handle_delete_client' ) );

	}

	public static function activate() {
		Store::install();
		if ( ! Store::require_reconnect() ) {
			wp_die( 'Tracsoft AI could not reset existing OAuth connections. Check database permissions and retry activation.' );
		}
		if ( false === get_option( Util::OPTION ) ) {
			add_option( Util::OPTION, Util::defaults() );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}
}
