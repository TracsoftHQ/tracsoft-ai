<?php
defined( 'ABSPATH' ) || exit;
define( 'KADENCE_MCP_VERSION', '1.27.1.4' );
define( 'KADENCE_MCP_PATH', plugin_dir_path( __FILE__ ) );

/**
 * De namespace waaronder alle abilities van deze plugin vallen.
 *
 * Staat als constante vast: de dedicated server filtert hierop, de
 * instellingen groeperen hierop, en de capability-controle leest hem.
 */
define( 'KADENCE_MCP_NAMESPACE', 'kadence' );

/**
 * Tracsoft: show the plugin in English.
 *
 * Upstream writes its source strings in Dutch. Tracsoft ships an English
 * translation of every string in languages/mcp-abilities-kadence-en_US.mo
 * and loads it on every site whose language is not Dutch, so the settings
 * screen, the tool descriptions Claude reads and the error messages are all
 * English. Keeping the translation in a .mo file instead of rewriting the
 * source keeps upstream merges simple.
 *
 * Regenerate after a merge: see "Translations" in TRACSOFT.md.
 */
function kadence_mcp_load_english() {
	$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();

	if ( 0 === strpos( (string) $locale, 'nl' ) ) {
		return; // Dutch sites keep upstream's original strings.
	}

	load_textdomain( 'mcp-abilities-kadence', KADENCE_MCP_PATH . 'languages/mcp-abilities-kadence-en_US.mo', $locale );
}
add_action( 'plugins_loaded', 'kadence_mcp_load_english', -100 );

require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp-capabilities.php';
require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp-settings.php';
require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp-skill.php';
require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp-inventory.php';
require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp-profielen.php';
require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp-sjablonen.php';
require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp-query.php';
require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp-registry.php';
require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp-server.php';
require_once KADENCE_MCP_PATH . 'includes/class-kadence-mcp.php';
add_action( 'plugins_loaded', array( 'Kadence_MCP', 'boot' ) );

// Runs on existing Tracsoft AI installations too, where updating skips activation.
function tracsoft_ai_install_kadence(): void {
	if ( get_option( 'tracsoft_ai_kadence_installed' ) ) {
		return;
	}
	Kadence_MCP_Capabilities::on_activate();

	// Respect any additional restrictions set when Kadence was a third-party plugin.
	$selected = Kadence_MCP_Settings::get_enabled_tools();
	$allowed  = array_values( array_diff( $selected, ewpa_tp_get_disabled() ) );
	if ( $allowed !== $selected ) {
		update_option( Kadence_MCP_Settings::OPTION_ENABLED_TOOLS, $allowed );
	}
	update_option( 'tracsoft_ai_kadence_installed', 1 );
}
register_activation_hook( EWPA_PLUGIN_FILE, 'tracsoft_ai_install_kadence' );
add_action( 'plugins_loaded', 'tracsoft_ai_install_kadence', 1 );
