<?php
/**
 * Front-end router. Matches the raw request path, so it needs no rewrite rules, no permalink flush
 * and no physical files — /.well-known/* URLs are answered by PHP whenever the host lets them reach
 * WordPress, and every endpoint also has a dot-free twin under /mcp-oauth/ for hosts that don't.
 *
 * @package MCPOB
 */

namespace MCPOB;

defined( 'ABSPATH' ) || exit;

class Router {

	public static function route() {
		$path   = Util::request_path();
		$method = Clients::method();
		$base   = '/' . Util::BASE;

		$ours = 0 === strpos( $path . '/', $base . '/' ) || 0 === strpos( $path, '/.well-known/' );
		if ( $ours && 'OPTIONS' === $method ) {
			Util::no_cache();
			Util::cors_headers();
			status_header( 204 );
			exit;
		}

		// --- Authorization server metadata (every discovery spelling clients try). ---
		$as_paths = array(
			$base . '/.well-known/oauth-authorization-server' => false, // RFC 8414 path-appended (legacy clients).
			'/.well-known/oauth-authorization-server' . $base => false, // RFC 8414 path-inserted.
			'/.well-known/oauth-authorization-server'         => false, // Root (older clients).
			$base . '/.well-known/openid-configuration'       => true,  // OIDC path-appended — no root /.well-known needed.
			'/.well-known/openid-configuration' . $base       => true,
			'/.well-known/openid-configuration'               => true,
			$base . '/metadata'                               => false, // Dot-free alias for humans / diagnostics.
		);
		if ( isset( $as_paths[ $path ] ) ) {
			Util::send_json( Discovery::authorization_server( $as_paths[ $path ] ) );
		}

		// --- Protected resource metadata (RFC 9728). ---
		foreach ( array( '/.well-known/oauth-protected-resource', $base . '/protected-resource', $base . '/.well-known/oauth-protected-resource' ) as $prm ) {
			if ( $path === $prm || 0 === strpos( $path, $prm . '/' ) ) {
				Util::send_json( Discovery::protected_resource( substr( $path, strlen( $prm ) ) ) );
			}
		}

		switch ( $path ) {
			case $base . '/authorize':
				Authorize::handle();
				break;
			case $base . '/token':
				Token::handle();
				break;
			case $base . '/register':
				Clients::register();
				break;
			case $base . '/revoke':
				Token::revoke();
				break;
			case $base . '/jwks':
				Util::send_json( array( 'keys' => array() ) );
				break;
			case $base . '/diag/auth-echo':
				// Lets the diagnostics page confirm the web server passes the Authorization header to PHP.
				Util::send_json(
					array(
						'authorization_header_received' => '' !== Util::authorization_header(),
						'bearer_parsed'                 => 0 === strpos( Util::bearer_token(), 'mcpo_diag' ),
					)
				);
				break;
		}

		// --- Root fallbacks: MCP clients that cannot load any metadata at all fall back to
		// /authorize, /token and /register on the site origin (MCP spec 2025-03-26 behaviour).
		if ( Util::get( 'root_fallback' ) && '/' === Util::home_path() ) {
			// phpcs:disable WordPress.Security.NonceVerification
			if ( '/authorize' === $path && isset( $_GET['client_id'], $_GET['response_type'] ) ) {
				Authorize::handle();
			}
			if ( '/token' === $path && 'POST' === $method ) {
				$p = Util::body_params();
				if ( isset( $p['grant_type'] ) ) {
					Token::handle();
				}
			}
			if ( '/register' === $path && 'POST' === $method && false !== stripos( isset( $_SERVER['CONTENT_TYPE'] ) ? (string) $_SERVER['CONTENT_TYPE'] : '', 'json' ) ) { // phpcs:ignore
				Clients::register();
			}
			// phpcs:enable
		}
	}
}
