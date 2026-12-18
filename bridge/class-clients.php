<?php
/**
 * OAuth clients: Dynamic Client Registration (RFC 7591), Client ID Metadata Documents, client authentication.
 *
 * @package MCPOB
 */

namespace MCPOB;

defined( 'ABSPATH' ) || exit;

class Clients {

	const LOOPBACK_HOSTS = array( 'localhost', '127.0.0.1', '[::1]', '::1' );
	const BLOCKED_SCHEMES = array( 'javascript', 'data', 'vbscript', 'file', 'about', 'blob', 'ftp', 'ws', 'wss' );

	/* ------------------------------------------------------------------
	 * POST /mcp-oauth/register
	 * ---------------------------------------------------------------- */

	public static function register() {
		if ( ! Util::get( 'allow_dcr' ) ) {
			Util::oauth_error( 'access_denied', 'Dynamic client registration is disabled on this site.', 403 );
		}
		if ( 'POST' !== self::method() ) {
			Util::oauth_error( 'invalid_request', 'Use POST.', 405 );
		}
		self::rate_limit( 'register', 30, HOUR_IN_SECONDS );

		$raw  = (string) file_get_contents( 'php://input' );
		$meta = json_decode( $raw, true );
		if ( ! is_array( $meta ) ) {
			$meta = Util::body_params();
		}

		$uris = isset( $meta['redirect_uris'] ) ? $meta['redirect_uris'] : null;
		if ( ! is_array( $uris ) || ! $uris || count( $uris ) > 20 ) {
			Util::oauth_error( 'invalid_redirect_uri', 'redirect_uris must be a non-empty array.' );
		}
		$uris = array_values( array_unique( array_map( 'strval', $uris ) ) );
		foreach ( $uris as $u ) {
			if ( ! self::valid_redirect_uri( $u ) ) {
				Util::oauth_error( 'invalid_redirect_uri', 'Redirect URI not allowed: ' . $u );
			}
		}

		$method = Util::str( $meta, 'token_endpoint_auth_method' );
		if ( '' === $method ) {
			$method = 'client_secret_basic'; // RFC 7591 default.
		}
		if ( ! in_array( $method, array( 'none', 'client_secret_post', 'client_secret_basic' ), true ) ) {
			Util::oauth_error( 'invalid_client_metadata', 'Unsupported token_endpoint_auth_method.' );
		}

		$grant_types = isset( $meta['grant_types'] ) && is_array( $meta['grant_types'] ) ? $meta['grant_types'] : array( 'authorization_code', 'refresh_token' );
		if ( ! in_array( 'authorization_code', $grant_types, true ) ) {
			Util::oauth_error( 'invalid_client_metadata', 'Only the authorization_code grant is supported.' );
		}
		$grant_types = array_values( array_intersect( $grant_types, array( 'authorization_code', 'refresh_token' ) ) );

		$client = array(
			'client_id'     => 'mcpc_' . Util::random( 18 ),
			'client_name'   => sanitize_text_field( Util::str( $meta, 'client_name' ) ),
			'client_uri'    => esc_url_raw( Util::str( $meta, 'client_uri' ), array( 'https', 'http' ) ),
			'logo_uri'      => esc_url_raw( Util::str( $meta, 'logo_uri' ), array( 'https' ) ),
			'redirect_uris' => $uris,
			'token_endpoint_auth_method' => $method,
			'source'        => 'dcr',
		);
		if ( '' === $client['client_name'] ) {
			$client['client_name'] = self::name_from_uris( $uris );
		}

		$secret = null;
		if ( 'none' !== $method ) {
			$secret                = 'mcps_' . Util::random( 32 );
			$client['secret_hash'] = Util::hash( $secret );
		}

		if ( ! Store::client_insert( $client ) ) {
			Util::oauth_error( 'server_error', 'Could not store client.', 500 );
		}

		$response = array(
			'client_id'                  => $client['client_id'],
			'client_id_issued_at'        => time(),
			'client_name'                => $client['client_name'],
			'redirect_uris'              => $uris,
			'grant_types'                => $grant_types,
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => $method,
			'scope'                      => Util::SCOPE,
		);
		if ( $client['client_uri'] ) {
			$response['client_uri'] = $client['client_uri'];
		}
		if ( $secret ) {
			$response['client_secret']            = $secret;
			$response['client_secret_expires_at'] = 0;
		}
		Util::send_json( $response, 201 );
	}

	/* ------------------------------------------------------------------
	 * Lookup
	 * ---------------------------------------------------------------- */

	/** @return array|\WP_Error */
	public static function get( $client_id ) {
		if ( ! is_string( $client_id ) || '' === $client_id || strlen( $client_id ) > 255 ) {
			return new \WP_Error( 'invalid_client', 'Missing or malformed client_id.' );
		}
		if ( 0 === strpos( $client_id, 'https://' ) ) {
			return self::from_metadata_document( $client_id );
		}
		$c = Store::client_get( $client_id );
		if ( ! $c ) {
			return new \WP_Error( 'invalid_client', 'Unknown client. Remove the connector in your AI app and add it again so it can re-register.' );
		}
		return $c;
	}

	/**
	 * Client ID Metadata Document: the client_id is an HTTPS URL that serves the client's metadata.
	 *
	 * @return array|\WP_Error
	 */
	public static function from_metadata_document( $url ) {
		if ( ! Util::get( 'allow_cimd' ) ) {
			return new \WP_Error( 'invalid_client', 'URL-based client IDs are disabled on this site.' );
		}
		$p = wp_parse_url( $url );
		if ( empty( $p['host'] ) || empty( $p['path'] ) || '/' === $p['path'] || ! empty( $p['fragment'] ) ) {
			return new \WP_Error( 'invalid_client', 'Invalid client metadata URL.' );
		}
		$key    = 'mcpob_cimd_' . md5( $url );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		// wp_safe_remote_get refuses private/loopback addresses (SSRF protection).
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 6,
				'redirection'         => 0,
				'limit_response_size' => 16384,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return new \WP_Error( 'invalid_client', 'Could not fetch client metadata document.' );
		}
		$doc = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $doc ) || ! isset( $doc['client_id'] ) || $doc['client_id'] !== $url ) {
			return new \WP_Error( 'invalid_client', 'Client metadata document is invalid (client_id mismatch).' );
		}
		$uris = isset( $doc['redirect_uris'] ) && is_array( $doc['redirect_uris'] ) ? array_values( array_map( 'strval', $doc['redirect_uris'] ) ) : array();
		if ( ! $uris ) {
			return new \WP_Error( 'invalid_client', 'Client metadata document has no redirect_uris.' );
		}
		foreach ( $uris as $u ) {
			if ( ! self::valid_redirect_uri( $u ) ) {
				return new \WP_Error( 'invalid_client', 'Client metadata document contains a disallowed redirect URI.' );
			}
		}
		$client = array(
			'client_id'     => $url,
			'secret_hash'   => null,
			'client_name'   => sanitize_text_field( Util::str( $doc, 'client_name' ) ),
			'client_uri'    => esc_url_raw( Util::str( $doc, 'client_uri' ), array( 'https' ) ),
			'logo_uri'      => esc_url_raw( Util::str( $doc, 'logo_uri' ), array( 'https' ) ),
			'redirect_uris' => $uris,
			'token_endpoint_auth_method' => 'none', // Public client; PKCE protects the code.
			'source'        => 'cimd',
		);
		if ( '' === $client['client_name'] ) {
			$client['client_name'] = $p['host'];
		}
		Store::client_upsert_cimd( $client );
		set_transient( $key, $client, HOUR_IN_SECONDS );
		return $client;
	}

	/* ------------------------------------------------------------------
	 * Redirect URIs
	 * ---------------------------------------------------------------- */

	public static function is_loopback_host( $host ) {
		return in_array( strtolower( (string) $host ), self::LOOPBACK_HOSTS, true );
	}

	public static function valid_redirect_uri( $uri ) {
		if ( ! is_string( $uri ) || strlen( $uri ) > 2000 || preg_match( '/[\s<>"]/', $uri ) ) {
			return false;
		}
		$p = wp_parse_url( $uri );
		if ( ! $p || empty( $p['scheme'] ) || ! empty( $p['fragment'] ) ) {
			return false;
		}
		$scheme = strtolower( $p['scheme'] );
		$host   = isset( $p['host'] ) ? strtolower( $p['host'] ) : '';

		if ( 'http' === $scheme ) {
			return self::is_loopback_host( $host ); // Native apps / CLIs (Claude Code, Codex) on localhost.
		}
		if ( in_array( $scheme, self::BLOCKED_SCHEMES, true ) || ! preg_match( '/^[a-z][a-z0-9+.\-]*$/', $scheme ) ) {
			return false;
		}
		if ( 'https' === $scheme && '' === $host ) {
			return false;
		}

		$allow = self::allowlist();
		if ( ! $allow ) {
			return true;
		}
		foreach ( $allow as $entry ) {
			if ( substr( $entry, -1 ) === ':' ) { // "cursor:" style scheme entry.
				if ( $scheme . ':' === $entry ) {
					return true;
				}
				continue;
			}
			if ( 'https' !== $scheme ) {
				continue;
			}
			if ( $host === $entry || ( 0 === strpos( $entry, '*.' ) && substr( $host, -strlen( $entry ) + 1 ) === substr( $entry, 1 ) ) ) {
				return true;
			}
		}
		return false;
	}

	public static function allowlist() {
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', strtolower( (string) Util::get( 'redirect_allowlist' ) ) ) as $l ) {
			$l = trim( $l );
			if ( '' !== $l ) {
				$out[] = $l;
			}
		}
		return $out;
	}

	/** Exact match, except loopback redirect URIs may use any port (RFC 8252 §7.3). */
	public static function redirect_matches( array $client, $uri ) {
		foreach ( $client['redirect_uris'] as $registered ) {
			if ( hash_equals( (string) $registered, (string) $uri ) ) {
				return true;
			}
			$a = wp_parse_url( $registered );
			$b = wp_parse_url( $uri );
			if ( $a && $b && isset( $a['host'], $b['host'] ) && self::is_loopback_host( $a['host'] ) && 'http' === strtolower( (string) $a['scheme'] ) ) {
				unset( $a['port'], $b['port'] );
				if ( $a == $b ) { // phpcs:ignore Universal.Operators.StrictComparisons
					return true;
				}
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------
	 * Token-endpoint client authentication
	 * ---------------------------------------------------------------- */

	/** Returns the client array or terminates with invalid_client. */
	public static function authenticate( array $params ) {
		$id     = '';
		$secret = '';
		$basic  = false;
		$header = Util::authorization_header();
		if ( preg_match( '/^Basic\s+(.+)$/i', $header, $m ) ) {
			$decoded = base64_decode( $m[1], true );
			if ( false !== $decoded && false !== strpos( $decoded, ':' ) ) {
				list( $id, $secret ) = explode( ':', $decoded, 2 );
				$id     = rawurldecode( $id );
				$secret = rawurldecode( $secret );
				$basic  = true;
			}
		}
		if ( '' === $id ) {
			$id     = Util::str( $params, 'client_id' );
			$secret = Util::str( $params, 'client_secret' );
		}
		$fail_headers = $basic ? array( 'WWW-Authenticate' => 'Basic realm="' . Util::issuer() . '"' ) : array();

		$client = self::get( $id );
		if ( is_wp_error( $client ) ) {
			Util::oauth_error( 'invalid_client', $client->get_error_message(), 401, $fail_headers );
		}
		if ( 'none' !== $client['token_endpoint_auth_method'] ) {
			if ( '' === $secret || empty( $client['secret_hash'] ) || ! hash_equals( $client['secret_hash'], Util::hash( $secret ) ) ) {
				Util::oauth_error( 'invalid_client', 'Client authentication failed.', 401, $fail_headers );
			}
		}
		return $client;
	}

	/* ------------------------------------------------------------------
	 * Misc
	 * ---------------------------------------------------------------- */

	public static function method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET'; // phpcs:ignore
	}

	private static function name_from_uris( array $uris ) {
		$host = wp_parse_url( $uris[0], PHP_URL_HOST );
		return $host ? $host : __( 'MCP client', 'mcp-oauth-bridge' );
	}

	private static function rate_limit( $bucket, $max, $window ) {
		$key   = 'mcpob_rl_' . $bucket . '_' . md5( Util::client_ip() );
		$count = (int) get_transient( $key );
		if ( $count >= $max ) {
			Util::oauth_error( 'temporarily_unavailable', 'Too many requests. Try again later.', 429, array( 'Retry-After' => (string) $window ) );
		}
		set_transient( $key, $count + 1, $window );
	}
}
