<?php
/**
 * GET/POST /mcp-oauth/authorize — WordPress login + consent screen, then an authorization code.
 *
 * @package MCPOB
 */

namespace MCPOB;

defined( 'ABSPATH' ) || exit;

class Authorize {

	public static function handle() {
		Util::no_cache();
		$q = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification

		// 1. Client + redirect URI. Until both are verified, errors are shown here, never redirected.
		$client = Clients::get( Util::str( $q, 'client_id' ) );
		if ( is_wp_error( $client ) ) {
			self::error_page( __( 'Unknown application', 'mcp-oauth-bridge' ), $client->get_error_message() );
		}
		$redirect_uri = Util::str( $q, 'redirect_uri' );
		if ( '' === $redirect_uri && 1 === count( $client['redirect_uris'] ) ) {
			$redirect_uri = $client['redirect_uris'][0];
		}
		if ( '' === $redirect_uri || ! Clients::redirect_matches( $client, $redirect_uri ) ) {
			self::error_page( __( 'Invalid redirect', 'mcp-oauth-bridge' ), __( 'The redirect_uri does not match what this application registered.', 'mcp-oauth-bridge' ) );
		}

		$state = Util::str( $q, 'state' );
		$fail  = function ( $error, $desc ) use ( $redirect_uri, $state ) {
			Util::redirect_raw(
				Util::add_query(
					$redirect_uri,
					array(
						'error'             => $error,
						'error_description' => $desc,
						'state'             => $state,
						'iss'               => Util::issuer(),
					)
				)
			);
		};

		// 2. Protocol checks (errors go back to the client).
		if ( 'code' !== Util::str( $q, 'response_type' ) ) {
			$fail( 'unsupported_response_type', 'Only response_type=code is supported.' );
		}
		$challenge = Util::str( $q, 'code_challenge' );
		if ( 'S256' !== Util::str( $q, 'code_challenge_method' ) || ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $challenge ) ) {
			$fail( 'invalid_request', 'PKCE with code_challenge_method=S256 is required.' );
		}
		$resource = Util::str( $q, 'resource' );
		if ( '' !== $resource ) {
			if ( ! Util::valid_resource( $resource ) ) {
				$fail( 'invalid_target', 'The requested resource is not served by this site.' );
			}
			$resource = Util::normalize_resource( $resource );
		}

		// 3. WordPress login (2FA, SSO and login-URL plugins all apply as usual).
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( Util::current_url() ) );
			exit;
		}
		$user = wp_get_current_user();
		if ( ! Util::user_allowed( $user ) ) {
			self::error_page(
				__( 'Not allowed', 'mcp-oauth-bridge' ),
				sprintf(
					/* translators: %s: user display name */
					__( '%s is not allowed to connect AI applications to this site. Ask a site administrator, or sign in with a different account.', 'mcp-oauth-bridge' ),
					$user->display_name
				),
				wp_logout_url( Util::current_url() )
			);
		}

		$nonce_action = 'mcpob_consent|' . md5( $client['client_id'] . '|' . $redirect_uri . '|' . $challenge . '|' . $state );
		$notice       = '';

		// 4. Consent decision.
		if ( 'POST' === Clients::method() ) {
			$nonce = isset( $_POST['_mcpob_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_mcpob_nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
				$notice = __( 'Your session expired. Please try again.', 'mcp-oauth-bridge' );
			} elseif ( isset( $_POST['mcpob_decision'] ) && 'approve' === $_POST['mcpob_decision'] ) {
				$code = Util::random( 32 );
				Store::code_insert(
					$code,
					array(
						'client_id'      => $client['client_id'],
						'user_id'        => $user->ID,
						'redirect_uri'   => $redirect_uri,
						'code_challenge' => $challenge,
						'scope'          => Util::SCOPE,
						'resource'       => $resource,
					)
				);
				do_action( 'mcpob_authorized', $user, $client );
				Util::redirect_raw(
					Util::add_query(
						$redirect_uri,
						array(
							'code'  => $code,
							'state' => $state,
							'iss'   => Util::issuer(),
						)
					)
				);
			} else {
				$fail( 'access_denied', 'The user denied the request.' );
			}
		}

		self::consent_page( $client, $redirect_uri, $user, $nonce_action, $notice );
	}

	/* ------------------------------------------------------------------
	 * Pages
	 * ---------------------------------------------------------------- */

	private static function consent_page( array $client, $redirect_uri, \WP_User $user, $nonce_action, $notice ) {
		$site      = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$redir     = wp_parse_url( $redirect_uri );
		$dest      = isset( $redir['host'] ) ? $redir['host'] : $redir['scheme'] . ':';
		$role_name = '';
		if ( $user->roles ) {
			$roles     = wp_roles()->get_names();
			$role_name = isset( $roles[ $user->roles[0] ] ) ? translate_user_role( $roles[ $user->roles[0] ] ) : $user->roles[0];
		}
		$client_host = $client['client_uri'] ? wp_parse_url( $client['client_uri'], PHP_URL_HOST ) : '';
		$is_new      = 'dcr' === $client['source'] && empty( $client['last_used_at'] );

		ob_start();
		?>
		<div class="card">
			<?php if ( has_site_icon() ) : ?>
				<img class="icon" src="<?php echo esc_url( get_site_icon_url( 96 ) ); ?>" alt="" width="48" height="48">
			<?php endif; ?>
			<h1>
				<?php
				printf(
					/* translators: 1: app name, 2: site name */
					esc_html__( '%1$s wants to connect to %2$s', 'mcp-oauth-bridge' ),
					'<strong>' . esc_html( $client['client_name'] ) . '</strong>',
					'<strong>' . esc_html( $site ) . '</strong>'
				);
				?>
			</h1>
			<?php if ( $notice ) : ?>
				<p class="notice"><?php echo esc_html( $notice ); ?></p>
			<?php endif; ?>
			<p><?php esc_html_e( 'If you approve, this AI application can use the site’s MCP tools as you — reading and changing content with the same permissions your account has.', 'mcp-oauth-bridge' ); ?></p>
			<dl>
				<dt><?php esc_html_e( 'Signed in as', 'mcp-oauth-bridge' ); ?></dt>
				<dd><?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' . ( $role_name ? ' · ' . $role_name : '' ) ); ?>
					<a href="<?php echo esc_url( wp_logout_url( Util::current_url() ) ); ?>"><?php esc_html_e( 'Switch account', 'mcp-oauth-bridge' ); ?></a></dd>
				<dt><?php esc_html_e( 'Application', 'mcp-oauth-bridge' ); ?></dt>
				<dd><?php echo esc_html( $client['client_name'] ); ?><?php echo $client_host ? ' · ' . esc_html( $client_host ) : ''; ?></dd>
				<dt><?php esc_html_e( 'Will return you to', 'mcp-oauth-bridge' ); ?></dt>
				<dd><code><?php echo esc_html( $dest ); ?></code></dd>
			</dl>
			<?php if ( $is_new ) : ?>
				<p class="hint"><?php esc_html_e( 'Only approve if you started this connection yourself just now (for example by adding a connector in Claude or Codex).', 'mcp-oauth-bridge' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( Util::current_url() ); ?>">
				<?php wp_nonce_field( $nonce_action, '_mcpob_nonce', false ); ?>
				<button type="submit" name="mcpob_decision" value="deny" class="secondary"><?php esc_html_e( 'Deny', 'mcp-oauth-bridge' ); ?></button>
				<button type="submit" name="mcpob_decision" value="approve" class="primary" autofocus><?php esc_html_e( 'Approve', 'mcp-oauth-bridge' ); ?></button>
			</form>
		</div>
		<?php
		self::render( __( 'Authorize application', 'mcp-oauth-bridge' ), ob_get_clean() );
	}

	public static function error_page( $title, $message, $switch_url = '' ) {
		ob_start();
		?>
		<div class="card">
			<h1><?php echo esc_html( $title ); ?></h1>
			<p><?php echo esc_html( $message ); ?></p>
			<?php if ( $switch_url ) : ?>
				<p><a class="button" href="<?php echo esc_url( $switch_url ); ?>"><?php esc_html_e( 'Sign in as someone else', 'mcp-oauth-bridge' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
		self::render( $title, ob_get_clean(), 400 );
	}

	private static function render( $title, $body, $status = 200 ) {
		Util::no_cache();
		if ( ! headers_sent() ) {
			status_header( $status );
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'X-Frame-Options: DENY' );
			header( "Content-Security-Policy: frame-ancestors 'none'" );
			header( 'Referrer-Policy: no-referrer' );
		}
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $title . ' · ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ); ?></title>
<style>
:root{--bg:#f3f4f6;--card:#fff;--text:#1d2327;--muted:#646970;--line:#dcdcde;--accent:#2271b1;--accent-text:#fff}
@media (prefers-color-scheme:dark){:root{--bg:#16181b;--card:#202327;--text:#e8eaed;--muted:#a0a5aa;--line:#33373c;--accent:#4f94d4}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:var(--bg);color:var(--text);font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen,Ubuntu,sans-serif;padding:16px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;max-width:460px;width:100%;padding:28px}
.icon{border-radius:10px;display:block;margin-bottom:12px}
h1{font-size:19px;font-weight:500;margin:0 0 12px;line-height:1.35}
p{margin:0 0 14px;color:var(--muted)}
dl{margin:18px 0;border-top:1px solid var(--line)}
dt{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);margin-top:12px}
dd{margin:2px 0 0;word-break:break-word}
dd a{margin-left:6px;font-size:13px;color:var(--accent)}
code{font-size:13px}
.hint{font-size:13px;border-left:3px solid #dba617;padding-left:10px}
.notice{color:#d63638}
form{display:flex;gap:10px;justify-content:flex-end;margin-top:22px}
button,.button{font:inherit;padding:9px 18px;border-radius:8px;cursor:pointer;border:1px solid var(--line);background:transparent;color:var(--text);text-decoration:none;display:inline-block}
button.primary{background:var(--accent);border-color:var(--accent);color:var(--accent-text)}
button:focus-visible,.button:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
</style>
</head>
<body>
		<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above. ?>
</body>
</html>
		<?php
		exit;
	}
}
