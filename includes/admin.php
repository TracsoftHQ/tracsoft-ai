<?php
/**
 * Admin settings page for Tracsoft AI.
 *
 * @package EnableAbilitiesForMCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ─── Register admin menu ─────────────────────────────────────────────────────
add_action(
	'admin_menu',
	function () {
		add_options_page(
			__( 'Tracsoft AI', 'enable-abilities-for-mcp' ),
			__( 'Tracsoft AI', 'enable-abilities-for-mcp' ),
			'manage_options',
			'ewpa-settings',
			'ewpa_render_settings_page'
		);
	}
);

// ─── Links on the Plugins screen ────────────────────────────────────────────

add_filter( 'plugin_action_links_' . plugin_basename( EWPA_PLUGIN_FILE ), 'ewpa_plugin_action_links' );

/**
 * Adds a Settings link to this plugin's row on the Plugins screen.
 *
 * The settings page lives under Settings rather than in its own top-level menu,
 * which makes it easy to lose. This is the shortcut to it.
 *
 * @param array $links Action links for this plugin.
 * @return array
 */
function ewpa_plugin_action_links( $links ) {
	$links[] = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'options-general.php?page=ewpa-settings' ) ),
		esc_html__( 'Settings', 'enable-abilities-for-mcp' )
	);

	return $links;
}

// ─── MCP Adapter dependency notice ──────────────────────────────────────────
add_action( 'admin_notices', 'ewpa_admin_notice_mcp_adapter' );

/**
 * Shows a dismissible admin notice when the MCP Adapter runtime is unavailable.
 *
 * There are three states, not two. The MCP Adapter plugin defines WP_MCP_VERSION when
 * it boots, whatever folder it was installed in. Since 0.7.0 it refuses to boot at all
 * when another copy of WP\MCP\Core\McpAdapter is already registered by a different
 * autoloader, which is exactly what a plugin bundling its own copy does. The constant
 * is then missing even though the plugin is installed and active, so telling the
 * administrator to download it is both wrong and useless: the real fix is to find the
 * plugin shipping the stale copy.
 */
function ewpa_admin_notice_mcp_adapter(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	if ( defined( 'WP_MCP_VERSION' ) ) {
		return;
	}

	// The class existing is not enough: another plugin may simply ship a copy while
	// MCP Adapter is not installed at all. Only an active MCP Adapter that still did not
	// define its constant is the stand-down case.
	$adapter_active = ewpa_mcp_adapter_plugin_is_active();

	// Three outcomes, kept apart on purpose: null is no copy loaded at all, the empty
	// string is a copy whose location could not be resolved, and anything else names it.
	// Casting null to a string would blame an imaginary plugin whenever the adapter
	// failed to boot for some reason other than a conflicting copy.
	$conflict = $adapter_active ? ewpa_mcp_adapter_conflict_source() : null;
	$mcp_url  = 'https://wordpress.org/plugins/mcp-adapter/';
	?>
	<div class="notice notice-warning is-dismissible">
		<p>
			<?php
			if ( ! $adapter_active ) {
				printf(
					/* translators: %1$s: opening <a> tag, %2$s: closing </a> tag */
					esc_html__( 'Tracsoft AI requires the MCP Adapter plugin to work. %1$sDownload MCP Adapter%2$s', 'enable-abilities-for-mcp' ),
					'<a href="' . esc_url( $mcp_url ) . '" target="_blank" rel="noopener noreferrer">',
					'</a>'
				);
			} elseif ( null === $conflict ) {
				esc_html_e( 'MCP Adapter is installed and active but did not start, so Tracsoft AI has nothing to register its abilities with. Check whether it meets its own PHP and WordPress requirements, and whether another plugin interferes with it.', 'enable-abilities-for-mcp' );
			} elseif ( '' === $conflict ) {
				esc_html_e( 'MCP Adapter did not start because another copy of it is already loaded on this site, bundled by a different plugin. Update or deactivate that plugin; MCP Adapter stands down while an older bundled copy is registered first.', 'enable-abilities-for-mcp' );
			} else {
				printf(
					/* translators: %s: plugin folder or file path shipping the conflicting copy */
					esc_html__( 'MCP Adapter did not start because another copy of it is already loaded from %s. Update or deactivate that plugin; MCP Adapter stands down while an older bundled copy is registered first.', 'enable-abilities-for-mcp' ),
					'<code>' . esc_html( $conflict ) . '</code>'
				);
			}
			?>
		</p>
	</div>
	<?php
}

/**
 * Tells whether the MCP Adapter plugin itself is active.
 *
 * The folder can be renamed, so the entry file name is what identifies it.
 *
 * @return bool
 */
function ewpa_mcp_adapter_plugin_is_active(): bool {
	$active = (array) get_option( 'active_plugins', array() );

	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}

	foreach ( $active as $plugin ) {
		// Listed is not the same as present: a folder removed by hand stays in the
		// option until WordPress notices, and then it is not active in any useful sense.
		if ( 'mcp-adapter.php' === basename( (string) $plugin ) && file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Tells where a conflicting copy of MCP Adapter was loaded from.
 *
 * Autoloading is deliberately not triggered: in the conflicting case the other copy is
 * already loaded, because the adapter's own guard resolved the class before standing
 * down. Asking for it again would only risk loading a copy nobody had loaded yet.
 *
 * @return string|null Plugin folder or path, an empty string when the location cannot
 *                     be resolved, or null when no copy is loaded at all.
 */
function ewpa_mcp_adapter_conflict_source(): ?string {
	if ( ! class_exists( '\WP\MCP\Core\McpAdapter', false ) ) {
		return null;
	}

	try {
		$file = ( new ReflectionClass( '\WP\MCP\Core\McpAdapter' ) )->getFileName();
	} catch ( ReflectionException $e ) {
		return '';
	}

	if ( ! is_string( $file ) || '' === $file ) {
		return '';
	}

	$file       = wp_normalize_path( $file );
	$plugin_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );

	if ( str_starts_with( $file, $plugin_dir ) ) {
		$relative = substr( $file, strlen( $plugin_dir ) );
		$folder   = strtok( $relative, '/' );

		return false === $folder ? $relative : $folder;
	}

	$content_dir = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );

	if ( str_starts_with( $file, $content_dir ) ) {
		return substr( $file, strlen( $content_dir ) );
	}

	return $file;
}

// ─── Migration notice ───────────────────────────────────────────────────────
add_action( 'admin_notices', 'ewpa_admin_notice_migration' );

/**
 * Shows a one-time dismissible notice after key migration from v1.7 to v1.8.
 */
function ewpa_admin_notice_migration(): void {
	if ( ! get_transient( 'ewpa_migration_notice' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	delete_transient( 'ewpa_migration_notice' );
	?>
	<div class="notice notice-info is-dismissible">
		<p>
			<?php esc_html_e( 'Ability keys updated to English for internationalization. Your settings have been preserved.', 'enable-abilities-for-mcp' ); ?>
		</p>
	</div>
	<?php
}

// ─── Enqueue admin assets ───────────────────────────────────────────────────
add_action( 'admin_enqueue_scripts', 'ewpa_enqueue_admin_assets' );

/**
 * Enqueue CSS and JS only on the plugin settings page.
 *
 * @param string $hook_suffix The current admin page hook suffix.
 */
function ewpa_enqueue_admin_assets( $hook_suffix ) {
	if ( 'settings_page_ewpa-settings' !== $hook_suffix ) {
		return;
	}

	wp_enqueue_style(
		'ewpa-admin',
		EWPA_PLUGIN_URL . 'assets/css/admin.css',
		array(),
		TRACSOFT_AI_VERSION
	);

	wp_enqueue_script(
		'ewpa-admin',
		EWPA_PLUGIN_URL . 'assets/js/admin.js',
		array(),
		TRACSOFT_AI_VERSION,
		true
	);

	wp_localize_script(
		'ewpa-admin',
		'ewpaAdmin',
		array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'logsNonce' => wp_create_nonce( 'ewpa_logs_nonce' ),
			'i18n'      => array(
				'confirmClearAll'   => __( 'Clear all activity logs? This cannot be undone.', 'enable-abilities-for-mcp' ),
				'confirmClearUser'  => __( 'Clear logs for this user? This cannot be undone.', 'enable-abilities-for-mcp' ),
				'cleared'           => __( 'Logs cleared.', 'enable-abilities-for-mcp' ),
				'sectionCount'      => ewpa_section_count_label(),
			),
		)
	);
}

// ─── Handle form submission ──────────────────────────────────────────────────
add_action(
	'admin_init',
	function () {
		if (
		! isset( $_POST['ewpa_save_nonce'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ewpa_save_nonce'] ) ), 'ewpa_save_settings' )
		) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$all_keys = ewpa_get_all_ability_keys();
		$enabled  = array();

		if ( isset( $_POST['ewpa_abilities'] ) && is_array( $_POST['ewpa_abilities'] ) ) {
			$raw_abilities = array_map( 'sanitize_text_field', wp_unslash( $_POST['ewpa_abilities'] ) );
			foreach ( $raw_abilities as $key ) {
				if ( in_array( $key, $all_keys, true ) ) {
					$enabled[] = $key;
				}
			}
		}

		update_option( EWPA_OPTION_KEY, $enabled );

		// Third-party abilities: the submission only decides the abilities the form offered;
		// a disabled ability that was not offered keeps its denylist entry. The form marker
		// separates an empty offered list, meaning no third-party plugin was active when the
		// page rendered so the submission decides nothing, from a form rendered before the
		// field existed, which did offer every ability it knew about.
		$ewpa_tp_offered = null;
		if ( isset( $_POST['ewpa_tp_form'] ) ) {
			$ewpa_tp_offered = array();
			if ( isset( $_POST['ewpa_tp_offered'] ) && is_array( $_POST['ewpa_tp_offered'] ) ) {
				$ewpa_tp_offered = array_map( 'sanitize_text_field', wp_unslash( $_POST['ewpa_tp_offered'] ) );
			}
		}
		$ewpa_tp_posted = array();
		if ( isset( $_POST['ewpa_tp_abilities'] ) && is_array( $_POST['ewpa_tp_abilities'] ) ) {
			$ewpa_tp_posted = array_map( 'sanitize_text_field', wp_unslash( $_POST['ewpa_tp_abilities'] ) );
		}
		ewpa_tp_save_submission( $ewpa_tp_offered, $ewpa_tp_posted );

		add_settings_error(
			'ewpa_settings',
			'ewpa_saved',
			__( 'Settings saved successfully.', 'enable-abilities-for-mcp' ),
			'success'
		);
	}
);

function ewpa_render_settings_page(): void {
	$registry     = ewpa_get_abilities_registry();
	?>
	<div class="wrap ewpa-wrap">
		<h1>
			<?php esc_html_e( 'Tracsoft AI', 'enable-abilities-for-mcp' ); ?>
		</h1>
		<p class="ewpa-subtitle">
			<?php esc_html_e( 'Connect an AI app, review its activity, and choose which WordPress abilities it can use.', 'enable-abilities-for-mcp' ); ?>
		</p>

		<?php settings_errors( 'ewpa_settings' ); ?>

		<?php ewpa_snippets_render_activation_screen(); ?>

		<?php /* ── Tab navigation ──────────────────────────────────────────── */ ?>
		<nav class="ewpa-tabs-nav nav-tab-wrapper" role="tablist">
			<button class="ewpa-tab-btn nav-tab" data-tab="connection" role="tab">
				<span class="dashicons dashicons-admin-network"></span>
				<?php esc_html_e( 'Connections', 'enable-abilities-for-mcp' ); ?>
			</button>
			<button class="ewpa-tab-btn nav-tab" data-tab="logs" role="tab">
				<span class="dashicons dashicons-chart-bar"></span>
				<?php esc_html_e( 'Activity Log', 'enable-abilities-for-mcp' ); ?>
			</button>
			<button class="ewpa-tab-btn nav-tab" data-tab="abilities" role="tab">
				<span class="dashicons dashicons-superhero-alt"></span>
				<?php esc_html_e( 'Abilities', 'enable-abilities-for-mcp' ); ?>
			</button>
		</nav>

		<?php /* ══ TAB: Connection ══════════════════════════════════════════ */ ?>
		<div class="ewpa-tab-panel" id="ewpa-tab-connection" role="tabpanel">
			<?php MCPOB\Admin::page(); ?>
		</div><?php /* /ewpa-tab-panel connection */ ?>

		<?php /* ══ TAB: Activity Log ═══════════════════════════════════════ */ ?>
		<div class="ewpa-tab-panel" id="ewpa-tab-logs" role="tabpanel">
		<?php ewpa_render_activity_log_section(); ?>
		</div><?php /* /ewpa-tab-panel logs */ ?>

		<?php /* ══ TAB: Abilities ══════════════════════════════════════════ */ ?>
		<div class="ewpa-tab-panel" id="ewpa-tab-abilities" role="tabpanel">
		<?php
		if ( defined( 'TRACSOFT_AI_KADENCE' ) && Kadence_MCP_Capabilities::current_user_can( Kadence_MCP_Capabilities::MANAGE ) ) {
			Kadence_MCP_Settings::render_page();
		}
		?>
		<h2>WordPress abilities</h2>
		<form method="post" action="">
			<?php wp_nonce_field( 'ewpa_save_settings', 'ewpa_save_nonce' ); ?>
			<?php // Marks a form that reports which third-party abilities it offered, even when it offered none. ?>
			<input type="hidden" name="ewpa_tp_form" value="1">

			<div class="ewpa-toolbar">
				<div class="ewpa-toolbar-left">
					<span class="ewpa-counter">
						<strong id="ewpa-enabled-count">0</strong> / <strong id="ewpa-total-count">0</strong>
						<?php esc_html_e( 'abilities enabled', 'enable-abilities-for-mcp' ); ?>
					</span>
				</div>
				<div class="ewpa-toolbar-right">
					<button type="button" class="button" id="ewpa-enable-all">
						<?php esc_html_e( 'Enable All', 'enable-abilities-for-mcp' ); ?>
					</button>
					<button type="button" class="button" id="ewpa-disable-all">
						<?php esc_html_e( 'Disable All', 'enable-abilities-for-mcp' ); ?>
					</button>
				</div>
			</div>

			<?php foreach ( $registry as $section_key => $section ) : ?>
				<?php
				$ewpa_section_enabled = count( array_filter( array_keys( $section['abilities'] ), 'ewpa_is_ability_enabled' ) );
				?>
				<div class="ewpa-section ewpa-collapsible" data-section="<?php echo esc_attr( $section_key ); ?>">
					<div class="ewpa-section-header">
						<?php ewpa_render_section_expand_button( $section_key, $section['section_label'] ); ?>
						<div class="ewpa-section-title">
							<span class="dashicons <?php echo esc_attr( $section['section_icon'] ); ?>"></span>
							<div>
								<h2>
									<?php echo esc_html( $section['section_label'] ); ?>
									<?php if ( ! empty( $section['section_badge'] ) ) : ?>
										<span class="ewpa-badge ewpa-badge-<?php echo esc_attr( $section['section_badge'] ); ?>">
											<?php esc_html_e( 'Caution', 'enable-abilities-for-mcp' ); ?>
										</span>
									<?php endif; ?>
								</h2>
								<p class="ewpa-section-desc"><?php echo esc_html( $section['section_desc'] ); ?></p>
							</div>
						</div>
						<?php ewpa_render_section_count( $section_key, $ewpa_section_enabled, count( $section['abilities'] ) ); ?>
						<label class="ewpa-section-toggle">
							<input type="checkbox" class="ewpa-section-check" data-section="<?php echo esc_attr( $section_key ); ?>">
							<span><?php esc_html_e( 'All', 'enable-abilities-for-mcp' ); ?></span>
						</label>
					</div>
					<div class="ewpa-section-body" id="ewpa-section-body-<?php echo esc_attr( $section_key ); ?>">
						<?php
						if ( ! empty( $section['section_notice'] ) && is_callable( $section['section_notice'] ) ) {
							$notice_html = call_user_func( $section['section_notice'] );
							if ( $notice_html ) {
								echo wp_kses_post( $notice_html );
							}
						}
						?>
						<?php foreach ( $section['abilities'] as $ability_key => $ability ) : ?>
							<div class="ewpa-ability">
								<label class="ewpa-switch">
									<input
										type="checkbox"
										name="ewpa_abilities[]"
										value="<?php echo esc_attr( $ability_key ); ?>"
										class="ewpa-ability-check"
										data-section="<?php echo esc_attr( $section_key ); ?>"
										<?php checked( ewpa_is_ability_enabled( $ability_key ) ); ?>
									>
									<span class="ewpa-slider"></span>
								</label>
								<div class="ewpa-ability-info">
									<strong><?php echo esc_html( $ability['label'] ); ?></strong>
									<code class="ewpa-ability-key"><?php echo esc_html( $ability_key ); ?></code>
									<p><?php echo esc_html( $ability['desc'] ); ?></p>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endforeach; ?>

			<?php /* ── Third-party abilities (registered by other plugins) ── */ ?>
			<?php
			if ( function_exists( 'wp_get_abilities' ) ) {
				wp_get_abilities(); // Initializes the registry so the snapshot below is fresh.
			}
			$ewpa_tp_sections = ewpa_tp_get_sections();
			$ewpa_tp_disabled = ewpa_tp_get_disabled();
			?>
			<?php foreach ( $ewpa_tp_sections as $tp_ns => $tp_abilities ) : ?>
				<?php
				$ewpa_tp_enabled = count( array_diff( array_keys( $tp_abilities ), $ewpa_tp_disabled ) );
				?>
				<div class="ewpa-section ewpa-collapsible" data-section="tp-<?php echo esc_attr( $tp_ns ); ?>">
					<div class="ewpa-section-header">
						<?php ewpa_render_section_expand_button( 'tp-' . $tp_ns, ucfirst( $tp_ns ) ); ?>
						<div class="ewpa-section-title">
							<span class="dashicons dashicons-admin-plugins"></span>
							<div>
								<h2>
									<?php echo esc_html( ucfirst( $tp_ns ) ); ?>
									<span class="ewpa-badge" style="background: #2271b1; color: #fff;">
										<?php esc_html_e( 'Third-party', 'enable-abilities-for-mcp' ); ?>
									</span>
								</h2>
								<p class="ewpa-section-desc">
									<?php
									printf(
										/* translators: %s: ability namespace */
										esc_html__( 'Abilities registered by another plugin (namespace "%s"). Disabling one removes it from every MCP server on this site.', 'enable-abilities-for-mcp' ),
										esc_html( $tp_ns )
									);
									?>
								</p>
							</div>
						</div>
						<?php ewpa_render_section_count( 'tp-' . $tp_ns, $ewpa_tp_enabled, count( $tp_abilities ) ); ?>
						<label class="ewpa-section-toggle">
							<input type="checkbox" class="ewpa-section-check" data-section="tp-<?php echo esc_attr( $tp_ns ); ?>">
							<span><?php esc_html_e( 'All', 'enable-abilities-for-mcp' ); ?></span>
						</label>
					</div>
					<div class="ewpa-section-body" id="ewpa-section-body-tp-<?php echo esc_attr( $tp_ns ); ?>">
						<?php foreach ( $tp_abilities as $tp_key => $tp_info ) : ?>
							<div class="ewpa-ability">
								<label class="ewpa-switch">
									<input type="hidden" name="ewpa_tp_offered[]" value="<?php echo esc_attr( $tp_key ); ?>">
									<input
										type="checkbox"
										name="ewpa_tp_abilities[]"
										value="<?php echo esc_attr( $tp_key ); ?>"
										class="ewpa-ability-check"
										data-section="tp-<?php echo esc_attr( $tp_ns ); ?>"
										<?php checked( ! in_array( $tp_key, $ewpa_tp_disabled, true ) ); ?>
									>
									<span class="ewpa-slider"></span>
								</label>
								<div class="ewpa-ability-info">
									<strong><?php echo esc_html( $tp_info['label'] ); ?></strong>
									<code class="ewpa-ability-key"><?php echo esc_html( $tp_key ); ?></code>
									<p><?php echo esc_html( $tp_info['desc'] ); ?></p>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endforeach; ?>

			<?php submit_button( __( 'Save Changes', 'enable-abilities-for-mcp' ), 'primary large', 'submit', true, array( 'id' => 'ewpa-save-btn' ) ); ?>
		</form>
		</div><?php /* /ewpa-tab-panel abilities */ ?>

	</div><?php /* /wrap */ ?>

	<?php
}

/**
 * Renders the button that expands or collapses an abilities section.
 *
 * @param string $section_key   Section key, used to reference the section body.
 * @param string $section_label Section label, used in the accessible name.
 */
function ewpa_render_section_expand_button( string $section_key, string $section_label ): void {
	?>
	<button type="button" class="ewpa-section-expand" aria-expanded="true" aria-controls="ewpa-section-body-<?php echo esc_attr( $section_key ); ?>">
		<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
		<span class="screen-reader-text">
			<?php
			/* translators: %s: abilities section name */
			echo esc_html( sprintf( __( 'Show or hide the %s abilities', 'enable-abilities-for-mcp' ), $section_label ) );
			?>
		</span>
	</button>
	<?php
}

/**
 * Renders the enabled/total counter of an abilities section.
 *
 * @param string $section_key Section key.
 * @param int    $enabled     Abilities enabled in the section.
 * @param int    $total       Abilities in the section.
 */
function ewpa_render_section_count( string $section_key, int $enabled, int $total ): void {
	?>
	<span
		class="ewpa-section-count"
		data-section="<?php echo esc_attr( $section_key ); ?>"
		title="<?php echo esc_attr( sprintf( ewpa_section_count_label(), $enabled, $total ) ); ?>"
	><?php echo esc_html( $enabled . '/' . $total ); ?></span>
	<?php
}

/**
 * Returns the translatable description of a section counter.
 *
 * @return string Format with the enabled count (%1$d) and the total (%2$d).
 */
function ewpa_section_count_label(): string {
	/* translators: 1: abilities enabled in the section, 2: abilities in the section */
	return __( '%1$d of %2$d abilities enabled', 'enable-abilities-for-mcp' );
}

/**
 * Renders the Activity Log section inside the settings page.
 */
function ewpa_render_activity_log_section(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination on admin page, no state change.
	$current_page = isset( $_GET['ewpa_log_page'] ) ? max( 1, absint( $_GET['ewpa_log_page'] ) ) : 1;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter on admin page, no state change.
	$filter_user = isset( $_GET['ewpa_log_user'] ) ? absint( $_GET['ewpa_log_user'] ) : 0;

	$data        = ewpa_get_activity_logs(
		array(
			'page'    => $current_page,
			'user_id' => $filter_user,
		)
	);
	$logs        = $data['logs'];
	$total       = $data['total'];
	$per_page    = 20;
	$total_pages = (int) ceil( $total / $per_page );

	$log_users = ewpa_get_log_users();
	$base_url  = admin_url( 'options-general.php?page=ewpa-settings&ewpa_tab=logs' );
	?>
	<div class="ewpa-section ewpa-log-section">
		<div class="ewpa-section-header">
			<div class="ewpa-section-title">
				<span class="dashicons dashicons-chart-bar"></span>
				<div>
					<h2><?php esc_html_e( 'Activity Log', 'enable-abilities-for-mcp' ); ?></h2>
					<p class="ewpa-section-desc">
						<?php esc_html_e( 'MCP ability executions per user — last 30 days.', 'enable-abilities-for-mcp' ); ?>
					</p>
				</div>
			</div>
		</div>
		<div class="ewpa-section-body" style="padding: 20px;">

			<?php /* Toolbar: filter + clear */ ?>
			<div style="display: flex; align-items: center; gap: 12px; margin-bottom: 16px; flex-wrap: wrap;">
				<form method="get" action="<?php echo esc_url( $base_url ); ?>" style="display: flex; align-items: center; gap: 8px;">
					<input type="hidden" name="page" value="ewpa-settings">
					<label for="ewpa-log-user-filter" style="font-weight: 600; white-space: nowrap;">
						<?php esc_html_e( 'User:', 'enable-abilities-for-mcp' ); ?>
					</label>
					<select id="ewpa-log-user-filter" name="ewpa_log_user" onchange="this.form.submit()">
						<option value="0" <?php selected( 0, $filter_user ); ?>>
							<?php esc_html_e( 'All users', 'enable-abilities-for-mcp' ); ?>
						</option>
						<?php foreach ( $log_users as $lu ) : ?>
							<option value="<?php echo esc_attr( $lu->user_id ); ?>" <?php selected( (int) $lu->user_id, $filter_user ); ?>>
								<?php echo esc_html( $lu->user_login ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</form>

				<div style="margin-left: auto; display: flex; gap: 8px;">
					<?php if ( $filter_user ) : ?>
						<button type="button" class="button ewpa-clear-logs" data-user="<?php echo esc_attr( $filter_user ); ?>">
							<?php esc_html_e( 'Clear logs for this user', 'enable-abilities-for-mcp' ); ?>
						</button>
					<?php endif; ?>
					<?php if ( $total > 0 ) : ?>
						<button type="button" class="button button-link-delete ewpa-clear-logs" data-user="0">
							<?php esc_html_e( 'Clear all logs', 'enable-abilities-for-mcp' ); ?>
						</button>
					<?php endif; ?>
				</div>
			</div>

			<?php /* Log table */ ?>
			<?php if ( empty( $logs ) ) : ?>
				<p class="description">
					<?php esc_html_e( 'No activity recorded yet. Logs will appear here once users start calling abilities via MCP.', 'enable-abilities-for-mcp' ); ?>
				</p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped" style="border-radius: 4px; overflow: hidden;">
					<thead>
						<tr>
							<th style="width: 160px;"><?php esc_html_e( 'Date / Time', 'enable-abilities-for-mcp' ); ?></th>
							<th style="width: 130px;"><?php esc_html_e( 'User', 'enable-abilities-for-mcp' ); ?></th>
							<th><?php esc_html_e( 'Ability', 'enable-abilities-for-mcp' ); ?></th>
							<th style="width: 90px;"><?php esc_html_e( 'Status', 'enable-abilities-for-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td style="white-space: nowrap;">
									<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $log->created_at ) ) ); ?>
								</td>
								<td>
									<?php if ( $log->user_id && $log->user_login ) : ?>
										<a href="<?php echo esc_url( get_edit_user_link( $log->user_id ) ); ?>">
											<?php echo esc_html( $log->user_login ); ?>
										</a>
									<?php else : ?>
										<span class="description"><?php esc_html_e( 'Unknown', 'enable-abilities-for-mcp' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<code style="font-size: 12px;"><?php echo esc_html( $log->ability ); ?></code>
								</td>
								<td>
									<?php if ( 'success' === $log->status ) : ?>
										<span style="color: #00a32a; font-weight: 600;">&#10003; <?php esc_html_e( 'Success', 'enable-abilities-for-mcp' ); ?></span>
									<?php else : ?>
										<span style="color: #d63638; font-weight: 600;">&#10007; <?php esc_html_e( 'Error', 'enable-abilities-for-mcp' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php /* Pagination */ ?>
				<?php if ( $total_pages > 1 ) : ?>
					<div class="tablenav bottom" style="margin-top: 8px;">
						<div class="tablenav-pages" style="display: flex; align-items: center; gap: 6px; float: right;">
							<span class="displaying-num">
								<?php
								printf(
									/* translators: %d: total entries */
									esc_html( _n( '%d entry', '%d entries', $total, 'enable-abilities-for-mcp' ) ),
									(int) $total
								);
								?>
							</span>
							<?php if ( $current_page > 1 ) : ?>
								<a class="button" href="
								<?php
								echo esc_url(
									add_query_arg(
										array(
											'ewpa_log_page' => $current_page - 1,
											'ewpa_log_user' => $filter_user,
										),
										$base_url
									)
								);
								?>
														">
									&lsaquo;
								</a>
							<?php endif; ?>
							<span><?php echo esc_html( $current_page . ' / ' . $total_pages ); ?></span>
							<?php if ( $current_page < $total_pages ) : ?>
								<a class="button" href="
								<?php
								echo esc_url(
									add_query_arg(
										array(
											'ewpa_log_page' => $current_page + 1,
											'ewpa_log_user' => $filter_user,
										),
										$base_url
									)
								);
								?>
														">
									&rsaquo;
								</a>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>

			<?php endif; ?>

		</div>
	</div>
	<?php
}

// The standalone uninstallers remove shared tables and settings. Avoid accidental
// activation or deletion from individual plugin rows during a staged migration.
foreach ( array( 'enable-abilities-for-mcp/enable-abilities-for-mcp.php', 'mcp-oauth-bridge/mcp-oauth-bridge.php', 'tracsoft-kadence-mcp/tracsoft-kadence-mcp.php' ) as $legacy_file ) {
	add_filter( 'plugin_action_links_' . $legacy_file, static function ( $links ) {
		if ( isset( $links['deactivate'] ) ) {
			return $links;
		}
		unset( $links['activate'], $links['delete'] );
		$links[] = 'Replaced by Tracsoft AI. Remove the inactive plugin folder through your host to preserve shared data.';
		return $links;
	} );
}
unset( $legacy_file );
