<?php
/**
 * Settings → Tracsoft AI → Connections: connect instructions, connections, clients, settings, host diagnostics.
 *
 * @package MCPOB
 */

namespace MCPOB;

defined( 'ABSPATH' ) || exit;

class Admin {

	const SLUG = 'ewpa-settings';

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_section' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_section' ) );
	}

	public static function url( $tab = '', $args = array() ) {
		$base = array( 'page' => self::SLUG );
		if ( $tab ) {
			$base['tab'] = $tab;
		}
		return add_query_arg( array_merge( $base, $args ), admin_url( 'options-general.php' ) );
	}


	/* ------------------------------------------------------------------
	 * Settings
	 * ---------------------------------------------------------------- */

	public static function register_settings() {
		register_setting(
			'mcpob',
			Util::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => Util::defaults(),
			)
		);
	}

	public static function sanitize( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$out = Util::defaults();

		$roles                = array_keys( wp_roles()->get_names() );
		$out['allowed_roles'] = array_values( array_intersect( isset( $in['allowed_roles'] ) ? (array) $in['allowed_roles'] : array(), $roles ) );
		if ( ! $out['allowed_roles'] ) {
			$out['allowed_roles'] = array( 'administrator' );
			add_settings_error( Util::OPTION, 'roles', __( 'At least one role is required; kept Administrator.', 'mcp-oauth-bridge' ) );
		}

		$prefixes = array();
		foreach ( preg_split( '/[\r\n,]+/', isset( $in['protected_prefixes'] ) ? (string) $in['protected_prefixes'] : '' ) as $l ) {
			$l = trim( sanitize_text_field( $l ) );
			if ( '' !== $l && '/' !== trim( $l ) ) {
				$prefixes[] = '/' . trim( $l, '/' ) . '/';
			}
		}
		$out['protected_prefixes'] = $prefixes ? implode( "\n", array_unique( $prefixes ) ) : '/mcp/';

		foreach ( array( 'require_auth', 'allow_dcr', 'allow_cimd', 'root_fallback' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$out['access_ttl']  = min( DAY_IN_SECONDS, max( 300, (int) ( isset( $in['access_ttl'] ) ? $in['access_ttl'] : 0 ) * MINUTE_IN_SECONDS ) );
		$out['refresh_ttl'] = min( 365 * DAY_IN_SECONDS, max( DAY_IN_SECONDS, (int) ( isset( $in['refresh_ttl'] ) ? $in['refresh_ttl'] : 0 ) * DAY_IN_SECONDS ) );

		$allow = array();
		foreach ( preg_split( '/[\r\n,]+/', isset( $in['redirect_allowlist'] ) ? strtolower( (string) $in['redirect_allowlist'] ) : '' ) as $l ) {
			$l = trim( preg_replace( '/[^a-z0-9.*:\-+]/', '', $l ) );
			if ( '' !== $l ) {
				$allow[] = $l;
			}
		}
		$out['redirect_allowlist'] = implode( "\n", array_unique( $allow ) );
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Page
	 * ---------------------------------------------------------------- */

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'connect'; // phpcs:ignore
		$tabs = array(
			'connect'     => __( 'Connect', 'mcp-oauth-bridge' ),
			'connections' => __( 'Active grants', 'mcp-oauth-bridge' ),
			'clients'     => __( 'Applications', 'mcp-oauth-bridge' ),
			'settings'    => __( 'OAuth settings', 'mcp-oauth-bridge' ),
			'diagnostics' => __( 'Host check', 'mcp-oauth-bridge' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'connect';
		}
		?>
		<div class="mcpob">
			<?php self::styles(); ?>
			<?php if ( isset( $_GET['mcpob_msg'] ) ) : // phpcs:ignore ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['mcpob_msg'] ) ) ); // phpcs:ignore ?></p></div>
			<?php endif; ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $k ) ); ?>" class="nav-tab <?php echo $k === $tab ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div class="mcpob-body">
				<?php call_user_func( array( __CLASS__, 'tab_' . $tab ) ); ?>
			</div>
		</div>
		<?php
	}

	private static function styles() {
		?>
		<style>
			.mcpob-body{max-width:1100px;margin-top:18px}
			.mcpob .card{max-width:none;padding:16px 20px;margin:0 0 16px}
			.mcpob .card h2{margin-top:4px}
			.mcpob .urlbox{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
			.mcpob .urlbox input{flex:1;min-width:260px;font-family:monospace}
			.mcpob ol li{margin-bottom:6px}
			.mcpob pre{background:#f6f7f7;padding:10px 12px;overflow:auto;border:1px solid #dcdcde}
			.mcpob .pill{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;font-weight:600}
			.mcpob .ok{background:#d1e7dd;color:#0a3622}.mcpob .bad{background:#f8d7da;color:#58151c}.mcpob .warn{background:#fff3cd;color:#664d03}.mcpob .na{background:#e9ecef;color:#495057}
			.mcpob table.widefat td{vertical-align:top}
			.mcpob .muted{color:#646970}
		</style>
		<?php
	}

	/** MCP endpoints currently registered under the protected prefixes (e.g. the MCP Adapter's default server). */
	public static function mcp_endpoints() {
		$out = array();
		foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
			if ( false === strpos( $route, '(?P' ) && Util::is_protected_route( $route ) && '/' !== $route && substr_count( trim( $route, '/' ), '/' ) >= 1 ) {
				$out[] = Util::home( '/' . trim( rest_get_url_prefix(), '/' ) . $route );
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function tab_connect() {
		$endpoints = self::mcp_endpoints();
		$primary   = $endpoints ? $endpoints[0] : '';
		?>
		<?php if ( ! $endpoints ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'No MCP endpoint found under the protected route prefixes. Install and activate the WordPress MCP Adapter (or check the "Protected REST routes" setting).', 'mcp-oauth-bridge' ); ?>
			</p></div>
		<?php endif; ?>

		<div class="card">
			<h2><?php esc_html_e( 'MCP server URLs', 'mcp-oauth-bridge' ); ?></h2>
			<?php foreach ( $endpoints as $e ) : ?>
				<?php if ( str_ends_with( $e, '/mcp/kadence' ) ) : ?>
					<strong>Kadence</strong>
				<?php elseif ( str_ends_with( $e, '/mcp/mcp-adapter-default-server' ) ) : ?>
					<strong>WordPress</strong>
				<?php endif; ?>
				<p class="urlbox"><input type="text" readonly value="<?php echo esc_attr( $e ); ?>" onclick="this.select()"><button type="button" class="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value);this.textContent='<?php echo esc_js( __( 'Copied', 'mcp-oauth-bridge' ) ); ?>'"><?php esc_html_e( 'Copy', 'mcp-oauth-bridge' ); ?></button></p>
			<?php endforeach; ?>
			<p class="muted"><?php esc_html_e( 'Paste this URL into the AI app. It will send you to this site’s normal WordPress login, then to an Approve screen. No Jetpack, no WordPress.com account, no Application Passwords.', 'mcp-oauth-bridge' ); ?></p>
		</div>

		<div class="card">
			<h2>Claude (claude.ai, Desktop, mobile)</h2>
			<ol>
				<li><?php esc_html_e( 'Settings → Connectors → Add custom connector.', 'mcp-oauth-bridge' ); ?></li>
				<li><?php esc_html_e( 'Name it (e.g. the client’s site name) and paste the MCP server URL. Leave the advanced OAuth Client ID / Secret fields empty.', 'mcp-oauth-bridge' ); ?></li>
				<li><?php esc_html_e( 'Click Connect, log in to WordPress, click Approve.', 'mcp-oauth-bridge' ); ?></li>
			</ol>
			<p class="muted"><?php esc_html_e( 'On Team/Enterprise plans an Owner adds the connector once in organization settings; each person then connects with their own WordPress login.', 'mcp-oauth-bridge' ); ?></p>
			<h2>Claude Code</h2>
			<pre>claude mcp add --transport http <?php echo esc_html( sanitize_title( get_bloginfo( 'name' ) ) ?: 'wordpress' ); ?> <?php echo esc_html( $primary ? $primary : 'https://example.com/wp-json/mcp/mcp-adapter-default-server' ); ?></pre>
			<p class="muted"><?php esc_html_e( 'Then run /mcp inside Claude Code and choose Authenticate.', 'mcp-oauth-bridge' ); ?></p>
			<h2>OpenAI Codex CLI</h2>
			<pre>codex mcp add <?php echo esc_html( str_replace( '-', '_', sanitize_title( get_bloginfo( 'name' ) ) ) ?: 'wordpress' ); ?> --url <?php echo esc_html( $primary ? $primary : 'https://example.com/wp-json/mcp/mcp-adapter-default-server' ); ?>

codex mcp login <?php echo esc_html( str_replace( '-', '_', sanitize_title( get_bloginfo( 'name' ) ) ) ?: 'wordpress' ); ?></pre>
			<h2>ChatGPT</h2>
			<p class="muted"><?php esc_html_e( 'Settings → Apps & Connectors → Advanced → Developer mode, then Create connector with the same URL and Authentication: OAuth.', 'mcp-oauth-bridge' ); ?></p>
		</div>

		<div class="card">
			<h2><?php esc_html_e( 'Who can connect', 'mcp-oauth-bridge' ); ?></h2>
			<p>
				<?php
				$names = wp_roles()->get_names();
				$roles = array_map(
					function ( $r ) use ( $names ) {
						return isset( $names[ $r ] ) ? translate_user_role( $names[ $r ] ) : $r;
					},
					(array) Util::get( 'allowed_roles' )
				);
				/* translators: %s: role list */
				printf( esc_html__( 'Users with these roles: %s. The AI acts as the person who approved the connection and can only do what their WordPress account can do.', 'mcp-oauth-bridge' ), '<strong>' . esc_html( implode( ', ', $roles ) ) . '</strong>' );
				?>
			</p>
			<p><a href="<?php echo esc_url( self::url( 'diagnostics' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Run host check', 'mcp-oauth-bridge' ); ?></a>
				<span class="muted"><?php esc_html_e( 'Confirms this server (e.g. Nexcess) lets the OAuth handshake through.', 'mcp-oauth-bridge' ); ?></span></p>
		</div>
		<?php
	}

	private static function tab_connections() {
		self::grants_table( Store::grants_list(), true );
	}

	public static function grants_table( $rows, $show_user ) {
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No active connections.', 'mcp-oauth-bridge' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Application', 'mcp-oauth-bridge' ); ?></th>
				<?php if ( $show_user ) : ?><th><?php esc_html_e( 'User', 'mcp-oauth-bridge' ); ?></th><?php endif; ?>
				<th><?php esc_html_e( 'Connected', 'mcp-oauth-bridge' ); ?></th>
				<th><?php esc_html_e( 'Last used', 'mcp-oauth-bridge' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $g ) : ?>
				<?php $u = get_userdata( (int) $g->user_id ); ?>
				<tr>
					<td><strong><?php echo esc_html( $g->client_name ? $g->client_name : $g->client_id ); ?></strong></td>
					<?php if ( $show_user ) : ?><td><?php echo $u ? esc_html( $u->display_name . ' (' . $u->user_login . ')' ) : '—'; ?></td><?php endif; ?>
					<td><?php echo esc_html( self::ago( $g->created_at ) ); ?></td>
					<td><?php echo $g->last_used_at ? esc_html( self::ago( $g->last_used_at ) . ( $g->last_ip ? ' · ' . $g->last_ip : '' ) ) : '—'; ?></td>
					<td><a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mcpob_revoke_grant&grant=' . rawurlencode( $g->grant_id ) ), 'mcpob_revoke_' . $g->grant_id ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Disconnect this application? It will have to be approved again.', 'mcp-oauth-bridge' ) ); ?>')"><?php esc_html_e( 'Disconnect', 'mcp-oauth-bridge' ); ?></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function tab_clients() {
		$rows = Store::clients_all();
		echo '<p class="muted">' . esc_html__( 'AI applications register themselves automatically the first time someone connects. Deleting one disconnects everyone using it; it will re-register on the next connection attempt.', 'mcp-oauth-bridge' ) . '</p>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No applications registered yet.', 'mcp-oauth-bridge' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Name', 'mcp-oauth-bridge' ); ?></th>
				<th><?php esc_html_e( 'Redirect URIs', 'mcp-oauth-bridge' ); ?></th>
				<th><?php esc_html_e( 'Type', 'mcp-oauth-bridge' ); ?></th>
				<th><?php esc_html_e( 'Active connections', 'mcp-oauth-bridge' ); ?></th>
				<th><?php esc_html_e( 'Registered', 'mcp-oauth-bridge' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $c ) : ?>
				<?php $uris = json_decode( $c->redirect_uris, true ); ?>
				<tr>
					<td><strong><?php echo esc_html( $c->client_name ); ?></strong><br><code class="muted" style="font-size:11px"><?php echo esc_html( $c->client_id ); ?></code></td>
					<td><?php echo esc_html( implode( "\n", is_array( $uris ) ? $uris : array() ) ); ?></td>
					<td><?php echo esc_html( 'cimd' === $c->source ? __( 'URL client', 'mcp-oauth-bridge' ) : ( 'none' === $c->auth_method ? __( 'Public (PKCE)', 'mcp-oauth-bridge' ) : __( 'Confidential', 'mcp-oauth-bridge' ) ) ); ?></td>
					<td><?php echo (int) $c->active_grants; ?></td>
					<td><?php echo esc_html( self::ago( $c->created_at ) ); ?><?php echo $c->registered_ip ? '<br><span class="muted">' . esc_html( $c->registered_ip ) . '</span>' : ''; ?></td>
					<td><a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mcpob_delete_client&client=' . rawurlencode( $c->client_id ) ), 'mcpob_delete_client' ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this application and disconnect all its users?', 'mcp-oauth-bridge' ) ); ?>')"><?php esc_html_e( 'Delete', 'mcp-oauth-bridge' ); ?></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function tab_settings() {
		$s     = Util::settings();
		$name  = Util::OPTION;
		$roles = wp_roles()->get_names();
		settings_errors( Util::OPTION );
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'mcpob' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Roles that can connect', 'mcp-oauth-bridge' ); ?></th>
					<td><fieldset>
						<?php foreach ( $roles as $key => $label ) : ?>
							<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[allowed_roles][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $s['allowed_roles'], true ) ); ?>> <?php echo esc_html( translate_user_role( $label ) ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Removing a role immediately cuts off existing connections for users who only had that role.', 'mcp-oauth-bridge' ); ?></p>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><label for="mcpob-prefixes"><?php esc_html_e( 'Protected REST routes', 'mcp-oauth-bridge' ); ?></label></th>
					<td><textarea id="mcpob-prefixes" name="<?php echo esc_attr( $name ); ?>[protected_prefixes]" rows="3" cols="40" class="code"><?php echo esc_textarea( $s['protected_prefixes'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One REST route prefix per line. OAuth tokens work only on these routes. "/mcp/" covers the WordPress MCP Adapter. Add "/wp/v2/" only if you deliberately want tokens to work against the full core REST API too.', 'mcp-oauth-bridge' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Require OAuth on MCP routes', 'mcp-oauth-bridge' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[require_auth]" value="1" <?php checked( $s['require_auth'] ); ?>> <?php esc_html_e( 'Answer anonymous requests with 401 + OAuth challenge (recommended; this is what makes the AI app start the login).', 'mcp-oauth-bridge' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="mcpob-access"><?php esc_html_e( 'Access token lifetime', 'mcp-oauth-bridge' ); ?></label></th>
					<td><input id="mcpob-access" type="number" min="5" max="1440" name="<?php echo esc_attr( $name ); ?>[access_ttl]" value="<?php echo esc_attr( (int) round( $s['access_ttl'] / MINUTE_IN_SECONDS ) ); ?>" class="small-text"> <?php esc_html_e( 'minutes', 'mcp-oauth-bridge' ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="mcpob-refresh"><?php esc_html_e( 'Stay connected for', 'mcp-oauth-bridge' ); ?></label></th>
					<td><input id="mcpob-refresh" type="number" min="1" max="365" name="<?php echo esc_attr( $name ); ?>[refresh_ttl]" value="<?php echo esc_attr( (int) round( $s['refresh_ttl'] / DAY_IN_SECONDS ) ); ?>" class="small-text"> <?php esc_html_e( 'days of inactivity (refresh tokens rotate on every use)', 'mcp-oauth-bridge' ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Client registration', 'mcp-oauth-bridge' ); ?></th>
					<td>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[allow_dcr]" value="1" <?php checked( $s['allow_dcr'] ); ?>> <?php esc_html_e( 'Dynamic Client Registration (required by Claude, Claude Code, Codex, ChatGPT)', 'mcp-oauth-bridge' ); ?></label>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[allow_cimd]" value="1" <?php checked( $s['allow_cimd'] ); ?>> <?php esc_html_e( 'URL-based client IDs (Client ID Metadata Documents, newer MCP clients)', 'mcp-oauth-bridge' ); ?></label>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[root_fallback]" value="1" <?php checked( $s['root_fallback'] ); ?>> <?php esc_html_e( 'Answer /authorize, /token and /register on the site root for clients that cannot read any discovery metadata', 'mcp-oauth-bridge' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mcpob-allow"><?php esc_html_e( 'Allowed redirect hosts', 'mcp-oauth-bridge' ); ?></label></th>
					<td><textarea id="mcpob-allow" name="<?php echo esc_attr( $name ); ?>[redirect_allowlist]" rows="4" cols="40" class="code" placeholder="claude.ai&#10;claude.com&#10;chatgpt.com&#10;*.example.com&#10;cursor:"><?php echo esc_textarea( $s['redirect_allowlist'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Optional lock-down. Empty = any HTTPS app may ask (users still have to log in and click Approve). One host per line, "*.domain" wildcards, or "scheme:" for desktop apps. Localhost callbacks (Claude Code, Codex CLI) are always allowed.', 'mcp-oauth-bridge' ); ?></p></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Diagnostics
	 * ---------------------------------------------------------------- */

	private static function tab_diagnostics() {
		$run = isset( $_GET['run'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( isset( $_GET['_wpnonce'] ) ? $_GET['_wpnonce'] : '' ) ), 'mcpob_diag' ); // phpcs:ignore
		?>
		<p><?php esc_html_e( 'Calls this site from the server itself to see which parts of the OAuth handshake your host lets through. Nothing is changed.', 'mcp-oauth-bridge' ); ?></p>
		<p><a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( self::url( 'diagnostics', array( 'run' => 1 ) ), 'mcpob_diag' ) ); ?>"><?php echo $run ? esc_html__( 'Run again', 'mcp-oauth-bridge' ) : esc_html__( 'Run host check', 'mcp-oauth-bridge' ); ?></a></p>
		<?php
		if ( ! $run ) {
			return;
		}
		$results = self::run_diagnostics();
		?>
		<table class="widefat striped">
			<thead><tr><th style="width:90px"><?php esc_html_e( 'Result', 'mcp-oauth-bridge' ); ?></th><th><?php esc_html_e( 'Check', 'mcp-oauth-bridge' ); ?></th><th><?php esc_html_e( 'Details', 'mcp-oauth-bridge' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $results['checks'] as $c ) : ?>
				<tr>
					<td><span class="pill <?php echo esc_attr( $c['status'] ); ?>"><?php echo esc_html( array( 'ok' => 'PASS', 'bad' => 'FAIL', 'warn' => 'BLOCKED', 'na' => 'N/A' )[ $c['status'] ] ); ?></span></td>
					<td><strong><?php echo esc_html( $c['label'] ); ?></strong><?php echo $c['required'] ? '' : ' <span class="muted">(' . esc_html__( 'optional', 'mcp-oauth-bridge' ) . ')</span>'; ?><br><code style="font-size:11px"><?php echo esc_html( $c['url'] ); ?></code></td>
					<td><?php echo esc_html( $c['detail'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<div class="card" style="margin-top:16px">
			<h2><?php echo esc_html( $results['verdict_title'] ); ?></h2>
			<p><?php echo esc_html( $results['verdict'] ); ?></p>
			<?php if ( $results['blocked_well_known'] ) : ?>
				<p class="muted"><?php esc_html_e( 'Root /.well-known/ requests never reach WordPress on this host. That is fine — the plugin routes discovery around it. If you want belt-and-braces, ask the host to pass these two paths to PHP (nginx):', 'mcp-oauth-bridge' ); ?></p>
				<pre>location ^~ /.well-known/oauth-protected-resource { try_files $uri /index.php?$args; }
location ^~ /.well-known/oauth-authorization-server { try_files $uri /index.php?$args; }
location ^~ /.well-known/openid-configuration { try_files $uri /index.php?$args; }</pre>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function http( $url, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'timeout'     => 12,
				'redirection' => 0,
				'sslverify'   => false, // Loopback; many hosts can't verify their own cert from inside.
				'headers'     => array(),
			)
		);
		$args['headers']['Cache-Control'] = 'no-cache';
		$res                              = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return array( 'code' => 0, 'json' => null, 'headers' => array(), 'error' => $res->get_error_message() );
		}
		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $res ),
			'json'    => json_decode( wp_remote_retrieve_body( $res ), true ),
			'headers' => wp_remote_retrieve_headers( $res ),
			'error'   => '',
		);
	}

	public static function run_diagnostics() {
		$checks    = array();
		$issuer    = Util::issuer();
		$origin    = Util::origin();
		$endpoints = self::mcp_endpoints();
		$mcp       = $endpoints ? $endpoints[0] : '';
		$mcp_path  = $mcp ? (string) wp_parse_url( $mcp, PHP_URL_PATH ) : '';
		$root_site = '/' === Util::home_path();

		$add = function ( $key, $label, $url, $ok, $detail, $required, $blocked_status = 'bad' ) use ( &$checks ) {
			$checks[ $key ] = array(
				'label'    => $label,
				'url'      => $url,
				'status'   => $ok ? 'ok' : $blocked_status,
				'detail'   => $detail,
				'required' => $required,
			);
		};
		$describe = function ( $r ) {
			if ( $r['error'] ) {
				return 'Request failed: ' . $r['error'];
			}
			return 'HTTP ' . $r['code'] . ( is_array( $r['json'] ) ? '' : ' (not JSON — the host answered instead of WordPress)' );
		};

		// 1. MCP endpoint present.
		$add( 'mcp', __( 'MCP endpoint registered', 'mcp-oauth-bridge' ), $mcp ? $mcp : '—', (bool) $mcp, $mcp ? __( 'Found.', 'mcp-oauth-bridge' ) : __( 'Install/activate the WordPress MCP Adapter.', 'mcp-oauth-bridge' ), true );

		// 2. Unauthenticated MCP call returns the OAuth challenge.
		if ( $mcp ) {
			$r      = self::http(
				$mcp,
				array(
					'method'  => 'POST',
					'headers' => array(
						'Content-Type' => 'application/json',
						'Accept'       => 'application/json, text/event-stream',
					),
					'body'    => '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"mcpob-diag","version":"1"}}}',
				)
			);
			$www    = isset( $r['headers']['www-authenticate'] ) ? (string) ( is_array( $r['headers']['www-authenticate'] ) ? implode( ', ', $r['headers']['www-authenticate'] ) : $r['headers']['www-authenticate'] ) : '';
			$ok     = 401 === $r['code'] && false !== strpos( $www, 'resource_metadata=' );
			$detail = $ok ? __( '401 with WWW-Authenticate resource_metadata — clients will find the OAuth server.', 'mcp-oauth-bridge' ) : $describe( $r ) . ( $www ? ' · ' . $www : ' · no WWW-Authenticate header' );
			$add( 'challenge', __( 'MCP endpoint asks for OAuth (401 challenge)', 'mcp-oauth-bridge' ), $mcp, $ok, $detail, true );
		}

		// 3. Challenge target (dot-free path).
		$prm_url = Discovery::resource_metadata_url( $mcp_path ? $mcp_path : '/' );
		$r       = self::http( $prm_url );
		$add( 'prm', __( 'Protected-resource metadata (via challenge link)', 'mcp-oauth-bridge' ), $prm_url, 200 === $r['code'] && ! empty( $r['json']['authorization_servers'] ), $describe( $r ), true );

		// 4. Auth server metadata — the dot-free alias proves the endpoints are reachable at all.
		$r = self::http( Util::endpoint( 'metadata' ) );
		$add( 'as_alias', __( 'OAuth endpoints reachable', 'mcp-oauth-bridge' ), Util::endpoint( 'metadata' ), 200 === $r['code'] && isset( $r['json']['issuer'] ), $describe( $r ), true );

		// 5. Spec discovery paths for the auth-server metadata.
		$as_paths = array(
			'as_oidc_append' => array( __( 'Auth-server discovery: OpenID path-appended', 'mcp-oauth-bridge' ), $issuer . '/.well-known/openid-configuration' ),
			'as_insert'      => array( __( 'Auth-server discovery: RFC 8414 path-inserted', 'mcp-oauth-bridge' ), $origin . '/.well-known/oauth-authorization-server' . wp_parse_url( $issuer, PHP_URL_PATH ) ),
			'as_oidc_insert' => array( __( 'Auth-server discovery: OpenID path-inserted', 'mcp-oauth-bridge' ), $origin . '/.well-known/openid-configuration' . wp_parse_url( $issuer, PHP_URL_PATH ) ),
		);
		$any_as   = false;
		foreach ( $as_paths as $k => $def ) {
			$r  = self::http( $def[1] );
			$ok = 200 === $r['code'] && isset( $r['json']['issuer'] ) && $r['json']['issuer'] === $issuer;
			$any_as = $any_as || $ok;
			$add( $k, $def[0], $def[1], $ok, $describe( $r ), false, 'warn' );
		}

		// 6. Root /.well-known protected-resource (what the Nexcess block usually breaks).
		$root_prm = $origin . '/.well-known/oauth-protected-resource' . $mcp_path;
		$r        = self::http( $root_prm );
		$wk_ok    = 200 === $r['code'] && is_array( $r['json'] );
		$add( 'wk_prm', __( 'Root /.well-known/oauth-protected-resource', 'mcp-oauth-bridge' ), $root_prm, $wk_ok, $describe( $r ) . ( $wk_ok ? '' : ' — not needed: the 401 challenge link above covers this.' ), false, 'warn' );

		// 7. Root fallback endpoints.
		$fallback_ok = false;
		if ( $root_site && Util::get( 'root_fallback' ) ) {
			$r           = self::http( $origin . '/token', array( 'method' => 'POST', 'body' => array( 'grant_type' => 'mcpob_diag' ) ) );
			$fallback_ok = 400 === $r['code'] && isset( $r['json']['error'] ) && 'unsupported_grant_type' === $r['json']['error'];
			$add( 'fallback', __( 'Root fallback endpoints (/authorize, /token, /register)', 'mcp-oauth-bridge' ), $origin . '/token', $fallback_ok, $describe( $r ), false, 'warn' );
		}

		// 8. Authorization header reaches PHP.
		$echo = Util::endpoint( 'diag/auth-echo' );
		$r    = self::http( $echo, array( 'headers' => array( 'Authorization' => 'Bearer mcpo_diag_test' ) ) );
		$ok   = ! empty( $r['json']['bearer_parsed'] );
		$add( 'auth_header', __( 'Authorization header reaches WordPress', 'mcp-oauth-bridge' ), $echo, $ok, $ok ? __( 'Bearer tokens get through.', 'mcp-oauth-bridge' ) : $describe( $r ) . ' — the web server strips the Authorization header. On Apache add to .htaccess: SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1', true );

		// 9. HTTPS.
		$https = 'https' === wp_parse_url( $issuer, PHP_URL_SCHEME );
		$add( 'https', __( 'Site uses HTTPS', 'mcp-oauth-bridge' ), $issuer, $https, $https ? 'OK' : __( 'Claude and ChatGPT require HTTPS for remote MCP servers.', 'mcp-oauth-bridge' ), true );

		// Verdict.
		$required_ok = true;
		foreach ( $checks as $c ) {
			if ( $c['required'] && 'ok' !== $c['status'] ) {
				$required_ok = false;
			}
		}
		$discovery_ok = $any_as || $fallback_ok;
		if ( $required_ok && $any_as ) {
			$title   = __( 'Ready to connect', 'mcp-oauth-bridge' );
			$verdict = __( 'Every piece of the OAuth handshake works on this host. Paste the MCP URL into Claude / Codex / ChatGPT.', 'mcp-oauth-bridge' );
		} elseif ( $required_ok && $discovery_ok ) {
			$title   = __( 'Ready to connect (fallback mode)', 'mcp-oauth-bridge' );
			$verdict = __( 'The host blocks every /.well-known/ URL, but clients that follow the MCP spec fall back to /authorize, /token and /register on the site root, which work here.', 'mcp-oauth-bridge' );
		} else {
			$title   = __( 'Needs attention', 'mcp-oauth-bridge' );
			$verdict = __( 'Fix the FAIL rows above. If the loopback requests themselves fail (timeouts / connection refused), the host may block the server from calling itself — try connecting from Claude anyway, the real client calls from outside.', 'mcp-oauth-bridge' );
		}

		return array(
			'checks'             => $checks,
			'verdict_title'      => $title,
			'verdict'            => $verdict,
			'blocked_well_known' => ! $wk_ok,
		);
	}

	/* ------------------------------------------------------------------
	 * Profile section + actions
	 * ---------------------------------------------------------------- */

	public static function profile_section( $user ) {
		if ( ! Util::user_allowed( $user ) && ! Store::grants_list( $user->ID ) ) {
			return;
		}
		if ( get_current_user_id() !== $user->ID && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<h2 id="mcp-connections">' . esc_html__( 'AI app connections (MCP)', 'mcp-oauth-bridge' ) . '</h2>';
		self::grants_table( Store::grants_list( $user->ID ), false );
	}

	public static function handle_revoke_grant() {
		$grant_id = isset( $_GET['grant'] ) ? sanitize_text_field( wp_unslash( $_GET['grant'] ) ) : '';
		check_admin_referer( 'mcpob_revoke_' . $grant_id );
		$g = Store::grant_get( $grant_id );
		if ( ! $g || ( (int) $g->user_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) ) {
			wp_die( esc_html__( 'Not allowed.', 'mcp-oauth-bridge' ), 403 );
		}
		Store::grant_revoke( $grant_id );
		$back = wp_get_referer() ? wp_get_referer() : self::url( 'connections' );
		wp_safe_redirect( add_query_arg( 'mcpob_msg', rawurlencode( __( 'Application disconnected.', 'mcp-oauth-bridge' ) ), $back ) );
		exit;
	}

	public static function handle_delete_client() {
		check_admin_referer( 'mcpob_delete_client' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'mcp-oauth-bridge' ), 403 );
		}
		$client_id = isset( $_GET['client'] ) ? sanitize_text_field( wp_unslash( $_GET['client'] ) ) : '';
		Store::client_delete( $client_id );
		delete_transient( 'mcpob_cimd_' . md5( $client_id ) );
		wp_safe_redirect( self::url( 'clients', array( 'mcpob_msg' => rawurlencode( __( 'Application deleted.', 'mcp-oauth-bridge' ) ) ) ) );
		exit;
	}

	private static function ago( $mysql_gmt ) {
		$ts = strtotime( $mysql_gmt . ' UTC' );
		/* translators: %s: human time diff */
		return $ts ? sprintf( __( '%s ago', 'mcp-oauth-bridge' ), human_time_diff( $ts ) ) : '—';
	}
}
