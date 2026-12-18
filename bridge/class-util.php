<?php
/**
 * Shared helpers: settings, URLs, randomness, HTTP output.
 *
 * @package MCPOB
 */

namespace MCPOB;

defined( 'ABSPATH' ) || exit;

class Util {

	const OPTION        = 'mcpob_settings';
	const SCOPE         = 'mcp';
	const ACCESS_PREFIX = 'mcpo_at_';
	const REFRESH_PREFIX = 'mcpo_rt_';
	const TOKEN_PREFIX  = 'mcpo_';
	const BASE          = 'mcp-oauth';

	/* ------------------------------------------------------------------
	 * Settings
	 * ---------------------------------------------------------------- */

	public static function defaults() {
		return array(
			'allowed_roles'      => array( 'administrator' ),
			'protected_prefixes' => "/mcp/",
			'require_auth'       => 1,
			'access_ttl'         => HOUR_IN_SECONDS,
			'refresh_ttl'        => 30 * DAY_IN_SECONDS,
			'allow_dcr'          => 1,
			'allow_cimd'         => 1,
			'root_fallback'      => 1,
			'redirect_allowlist' => '',
		);
	}

	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( $key ) {
		$s = self::settings();
		return isset( $s[ $key ] ) ? $s[ $key ] : null;
	}

	/** REST route prefixes (e.g. "/mcp/") that require / accept OAuth bearer tokens. */
	public static function protected_prefixes() {
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) self::get( 'protected_prefixes' ) ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$out[] = '/' . trim( $line, '/' ) . '/';
		}
		return array_values( array_unique( apply_filters( 'mcpob_protected_prefixes', $out ) ) );
	}

	public static function is_protected_route( $route ) {
		if ( ! is_string( $route ) || '' === $route ) {
			return false;
		}
		$r = '/' . trim( $route, '/' ) . '/';
		foreach ( self::protected_prefixes() as $p ) {
			if ( 0 === strpos( $r, $p ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------
	 * URLs
	 * ---------------------------------------------------------------- */

	/** home_url() pinned to the scheme stored in the "home" option, so the issuer never flips between http/https. */
	public static function home( $path = '/' ) {
		$scheme = wp_parse_url( get_option( 'home' ), PHP_URL_SCHEME );
		return set_url_scheme( home_url( $path ), $scheme ? $scheme : null );
	}

	public static function origin() {
		$p = wp_parse_url( self::home( '/' ) );
		return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/** Path WordPress lives under, always with leading and trailing slash ("/" or "/blog/"). */
	public static function home_path() {
		$p = wp_parse_url( self::home( '/' ), PHP_URL_PATH );
		return '/' . ltrim( trailingslashit( $p ? $p : '/' ), '/' );
	}

	public static function issuer() {
		return untrailingslashit( self::home( '/' . self::BASE ) );
	}

	public static function endpoint( $name ) {
		return self::issuer() . '/' . ltrim( $name, '/' );
	}

	/** Absolute URL of the current request (used for login round-trips). */
	public static function current_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore
		return self::origin() . '/' . ltrim( $uri, '/' );
	}

	/** Request path relative to the WordPress home path, e.g. "/mcp-oauth/token" (no trailing slash). */
	public static function request_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		$path = rawurldecode( is_string( $path ) ? $path : '/' );
		$home = self::home_path();
		if ( '/' !== $home && 0 === strpos( $path . '/', $home ) ) {
			$path = '/' . substr( $path, strlen( $home ) );
		}
		$path = '/' . trim( preg_replace( '#/+#', '/', $path ), '/' );
		return $path;
	}

	/**
	 * The REST route of the current request, worked out from the raw URL so it is
	 * usable very early (determine_current_user can fire before parse_request).
	 * Returns null when this is not a REST request.
	 */
	public static function current_rest_route() {
		if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) { // phpcs:ignore
			return '/' . ltrim( wp_unslash( $_GET['rest_route'] ), '/' ); // phpcs:ignore
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore
		$path = rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		$base = rtrim( self::home_path(), '/' ) . '/' . trim( rest_get_url_prefix(), '/' );
		if ( $path === $base || $path === $base . '/' ) {
			return '/';
		}
		if ( 0 === strpos( $path, $base . '/' ) ) {
			return '/' . ltrim( substr( $path, strlen( $base ) ), '/' );
		}
		return null;
	}

	/** URL path a REST route is served under, e.g. "/wp-json/mcp/mcp-adapter-default-server". */
	public static function rest_route_path( $route ) {
		return rtrim( self::home_path(), '/' ) . '/' . trim( rest_get_url_prefix(), '/' ) . '/' . ltrim( $route, '/' );
	}

	/**
	 * A "resource" (RFC 8707) is acceptable when it lives on this site's origin under the WordPress home path.
	 */
	public static function valid_resource( $resource ) {
		if ( ! is_string( $resource ) || '' === $resource || strlen( $resource ) > 500 ) {
			return false;
		}
		$p = wp_parse_url( $resource );
		if ( empty( $p['scheme'] ) || empty( $p['host'] ) || ! empty( $p['fragment'] ) ) {
			return false;
		}
		$o = wp_parse_url( self::home( '/' ) );
		if ( strtolower( $p['host'] ) !== strtolower( $o['host'] ) ) {
			return false;
		}
		if ( ( isset( $p['port'] ) ? (int) $p['port'] : null ) !== ( isset( $o['port'] ) ? (int) $o['port'] : null ) ) {
			return false;
		}
		$path = isset( $p['path'] ) ? $p['path'] : '/';
		return 0 === strpos( trailingslashit( $path ), self::home_path() ) || trailingslashit( $path ) === self::home_path();
	}

	/** Canonical form for storing a resource: lower-case origin, no query, no trailing slash (except root). */
	public static function normalize_resource( $resource ) {
		$p    = wp_parse_url( $resource );
		$path = isset( $p['path'] ) ? $p['path'] : '/';
		$path = '/' === $path ? '/' : untrailingslashit( $path );
		return strtolower( $p['scheme'] ) . '://' . strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . $path;
	}

	/* ------------------------------------------------------------------
	 * Crypto helpers
	 * ---------------------------------------------------------------- */

	public static function b64url( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}

	public static function random( $bytes = 32 ) {
		return self::b64url( random_bytes( $bytes ) );
	}

	public static function hash( $value ) {
		return hash( 'sha256', (string) $value );
	}

	/* ------------------------------------------------------------------
	 * Users
	 * ---------------------------------------------------------------- */

	public static function user_allowed( $user ) {
		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			return false;
		}
		$allowed = false;
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			$allowed = true;
		} else {
			$roles   = (array) self::get( 'allowed_roles' );
			$allowed = (bool) array_intersect( $roles, (array) $user->roles );
		}
		/**
		 * Filter whether a user may authorize MCP clients / use MCP tokens.
		 *
		 * @param bool     $allowed
		 * @param \WP_User $user
		 */
		return (bool) apply_filters( 'mcpob_user_can_connect', $allowed, $user );
	}

	/* ------------------------------------------------------------------
	 * HTTP helpers
	 * ---------------------------------------------------------------- */

	public static function no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // WP Rocket, W3TC, LiteSpeed, Nexcess cache plugins honour this.
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'X-Accel-Expires: 0' ); // nginx fastcgi/proxy cache.
		}
	}

	public static function cors_headers() {
		if ( headers_sent() ) {
			return;
		}
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
		header( 'Access-Control-Allow-Headers: Authorization, Content-Type, MCP-Protocol-Version, Mcp-Session-Id' );
		header( 'Access-Control-Max-Age: 600' );
	}

	public static function send_json( $data, $status = 200, $headers = array() ) {
		self::no_cache();
		if ( ! headers_sent() ) {
			status_header( $status );
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Pragma: no-cache' );
			header( 'X-Content-Type-Options: nosniff' );
			self::cors_headers();
			foreach ( $headers as $k => $v ) {
				header( $k . ': ' . $v );
			}
		}
		echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore
		exit;
	}

	public static function oauth_error( $error, $description = '', $status = 400, $headers = array() ) {
		$body = array( 'error' => $error );
		if ( '' !== $description ) {
			$body['error_description'] = $description;
		}
		self::send_json( $body, $status, $headers );
	}

	/** Redirect to an already-validated client redirect URI (may be a custom scheme, so wp_redirect() is not used). */
	public static function redirect_raw( $url ) {
		self::no_cache();
		header( 'Location: ' . str_replace( array( "\r", "\n", "\0" ), '', $url ), true, 302 );
		exit;
	}

	public static function add_query( $url, array $args ) {
		$args = array_filter(
			$args,
			function ( $v ) {
				return null !== $v && '' !== $v;
			}
		);
		if ( ! $args ) {
			return $url;
		}
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/** Parameters from a POST body, whether form-encoded (spec) or JSON (some clients). */
	public static function body_params() {
		$ct = isset( $_SERVER['CONTENT_TYPE'] ) ? (string) $_SERVER['CONTENT_TYPE'] : ''; // phpcs:ignore
		if ( false !== stripos( $ct, 'application/json' ) ) {
			$data = json_decode( (string) file_get_contents( 'php://input' ), true );
			return is_array( $data ) ? $data : array();
		}
		return wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function str( $arr, $key ) {
		return ( isset( $arr[ $key ] ) && is_scalar( $arr[ $key ] ) ) ? trim( (string) $arr[ $key ] ) : '';
	}

	/** Authorization header, including the places Apache/FastCGI hide it. */
	public static function authorization_header() {
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $k ) {
			if ( ! empty( $_SERVER[ $k ] ) ) {
				return trim( wp_unslash( $_SERVER[ $k ] ) ); // phpcs:ignore
			}
		}
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $k => $v ) {
				if ( 'authorization' === strtolower( $k ) ) {
					return trim( $v );
				}
			}
		}
		return '';
	}

	public static function bearer_token() {
		if ( preg_match( '/^Bearer\s+([A-Za-z0-9\-._~+\/]+=*)$/i', self::authorization_header(), $m ) ) {
			return $m[1];
		}
		return '';
	}

	public static function client_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ), 0, 45 ) : ''; // phpcs:ignore
	}
}
