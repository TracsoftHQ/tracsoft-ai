<?php
/**
 * Resource-server side: turns "Authorization: Bearer mcpo_at_…" into a logged-in WordPress user on the
 * MCP REST routes, and answers unauthenticated MCP requests with the 401 + WWW-Authenticate challenge
 * that starts the OAuth flow in Claude / Codex / etc.
 *
 * @package MCPOB
 */

namespace MCPOB;

defined( 'ABSPATH' ) || exit;

class Resource {

	/** @var bool */
	private static $checked = false;
	/** @var int */
	private static $user_id = 0;
	/** @var \WP_Error|null */
	private static $error = null;

	public static function init() {
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 30 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'authentication_errors' ), 90 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'require_auth' ), 5, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'add_challenge' ), 99, 3 );
		add_filter( 'rest_allowed_cors_headers', array( __CLASS__, 'cors_allowed' ) );
		add_filter( 'rest_exposed_cors_headers', array( __CLASS__, 'cors_exposed' ) );
	}

	/* ------------------------------------------------------------------
	 * Authentication
	 * ---------------------------------------------------------------- */

	public static function determine_current_user( $user_id ) {
		$token = Util::bearer_token();
		if ( '' === $token || 0 !== strpos( $token, Util::TOKEN_PREFIX ) ) {
			return $user_id; // Not ours (could be a JWT or another plugin's token).
		}
		if ( self::$checked ) {
			return self::$user_id ? self::$user_id : $user_id;
		}
		$route = Util::current_rest_route();
		if ( null === $route ) {
			return $user_id; // Tokens only ever authenticate REST requests.
		}
		self::$checked = true;

		if ( ! Util::is_protected_route( $route ) ) {
			self::$error = new \WP_Error( 'insufficient_scope', __( 'This token can only be used on the MCP endpoint.', 'mcp-oauth-bridge' ), array( 'status' => 403 ) );
			return $user_id;
		}

		$row = 0 === strpos( $token, Util::ACCESS_PREFIX ) ? Store::token_lookup( $token ) : null;
		if ( ! $row || 'access' !== $row->token_type || (int) $row->revoked || $row->grant_revoked_at || Store::expired( $row->expires_at ) ) {
			self::$error = new \WP_Error( 'invalid_token', __( 'The access token is invalid or expired.', 'mcp-oauth-bridge' ), array( 'status' => 401 ) );
			return $user_id;
		}

		// Audience restriction (RFC 8707): the token only works under the resource it was issued for.
		if ( $row->resource ) {
			$res_path = wp_parse_url( $row->resource, PHP_URL_PATH );
			$res_path = trailingslashit( $res_path ? $res_path : '/' );
			$req_path = trailingslashit( Util::rest_route_path( $route ) );
			if ( '/' !== $res_path && 0 !== strpos( $req_path, $res_path ) && $res_path !== trailingslashit( Util::home_path() ) ) {
				self::$error = new \WP_Error( 'invalid_token', __( 'The access token was issued for a different resource.', 'mcp-oauth-bridge' ), array( 'status' => 401 ) );
				return $user_id;
			}
		}

		$user = get_userdata( (int) $row->user_id );
		if ( ! Util::user_allowed( $user ) ) {
			self::$error = new \WP_Error( 'invalid_token', __( 'This user is no longer allowed to use MCP.', 'mcp-oauth-bridge' ), array( 'status' => 401 ) );
			return $user_id;
		}

		// Record activity at most once a minute per connection.
		if ( ! $row->grant_last_used_at || strtotime( $row->grant_last_used_at . ' UTC' ) < time() - MINUTE_IN_SECONDS ) {
			Store::grant_touch( $row->grant_id );
		}

		self::$user_id = (int) $user->ID;
		return self::$user_id;
	}

	public static function authentication_errors( $result ) {
		if ( ! empty( $result ) && true !== $result ) {
			return $result;
		}
		if ( self::$error ) {
			return self::$error;
		}
		return self::$user_id ? true : $result;
	}

	/* ------------------------------------------------------------------
	 * Enforcement + challenge
	 * ---------------------------------------------------------------- */

	/** Make sure anonymous MCP calls always get a clean 401 (whatever the MCP server's own permission logic does). */
	public static function require_auth( $result, $server, $request ) {
		if ( null !== $result || ! Util::get( 'require_auth' ) || 'OPTIONS' === $request->get_method() ) {
			return $result;
		}
		if ( Util::is_protected_route( $request->get_route() ) && ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_not_logged_in', __( 'Authentication required. Connect this site with OAuth.', 'mcp-oauth-bridge' ), array( 'status' => 401 ) );
		}
		return $result;
	}

	public static function add_challenge( $response, $server, $request ) {
		if ( ! $response instanceof \WP_HTTP_Response || ! Util::is_protected_route( $request->get_route() ) ) {
			return $response;
		}
		$status = (int) $response->get_status();
		if ( 403 === $status && ! is_user_logged_in() ) {
			$status = 401; // An anonymous caller needs to log in, not to be told "forbidden".
			$response->set_status( 401 );
		}
		if ( 401 !== $status && ! ( 403 === $status && self::$error && 'insufficient_scope' === self::$error->get_error_code() ) ) {
			return $response;
		}

		$path = Util::current_rest_route() !== null && isset( $_SERVER['REQUEST_URI'] ) && false === strpos( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), 'rest_route=' ) // phpcs:ignore
			? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) // phpcs:ignore
			: Util::rest_route_path( $request->get_route() );

		$parts = array( 'resource_metadata="' . Discovery::resource_metadata_url( $path ) . '"', 'scope="' . Util::SCOPE . '"' );
		if ( self::$error ) {
			$parts[] = 'error="' . self::$error->get_error_code() . '"';
			$parts[] = 'error_description="' . str_replace( '"', "'", self::$error->get_error_message() ) . '"';
		}
		$response->header( 'WWW-Authenticate', 'Bearer ' . implode( ', ', $parts ) );
		return $response;
	}

	public static function cors_allowed( $headers ) {
		return array_merge( (array) $headers, array( 'Mcp-Session-Id', 'MCP-Protocol-Version', 'Last-Event-ID' ) );
	}

	public static function cors_exposed( $headers ) {
		return array_merge( (array) $headers, array( 'WWW-Authenticate', 'Mcp-Session-Id' ) );
	}
}
