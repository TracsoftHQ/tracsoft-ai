<?php
/**
 * POST /mcp-oauth/token and /mcp-oauth/revoke.
 *
 * @package MCPOB
 */

namespace MCPOB;

defined( 'ABSPATH' ) || exit;

class Token {

	/** A rotated refresh token still works for this long, so a client retrying after a dropped response is not locked out. */
	const ROTATION_GRACE = 60;

	public static function handle() {
		if ( 'POST' !== Clients::method() ) {
			Util::oauth_error( 'invalid_request', 'Use POST.', 405 );
		}
		$params = Util::body_params();
		$grant  = Util::str( $params, 'grant_type' );

		if ( 'authorization_code' === $grant ) {
			self::authorization_code( $params );
		} elseif ( 'refresh_token' === $grant ) {
			self::refresh_token( $params );
		}
		Util::oauth_error( 'unsupported_grant_type', 'Supported: authorization_code, refresh_token.' );
	}

	private static function authorization_code( array $params ) {
		$client = Clients::authenticate( $params );
		$code   = Util::str( $params, 'code' );
		$row    = '' !== $code ? Store::code_get( $code ) : null;

		if ( ! $row || ! hash_equals( $row->client_id, $client['client_id'] ) ) {
			Util::oauth_error( 'invalid_grant', 'Invalid authorization code.' );
		}
		if ( (int) $row->used ) {
			// Replay: kill whatever was issued from this code (RFC 6749 §4.1.2).
			if ( $row->grant_id ) {
				Store::grant_revoke( $row->grant_id );
			}
			Util::oauth_error( 'invalid_grant', 'Authorization code already used.' );
		}
		if ( Store::expired( $row->expires_at ) ) {
			Util::oauth_error( 'invalid_grant', 'Authorization code expired.' );
		}
		$redirect_uri = Util::str( $params, 'redirect_uri' );
		if ( '' !== $redirect_uri && ! hash_equals( $row->redirect_uri, $redirect_uri ) ) {
			Util::oauth_error( 'invalid_grant', 'redirect_uri does not match the authorization request.' );
		}
		$verifier = Util::str( $params, 'code_verifier' );
		if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) || ! hash_equals( $row->code_challenge, Util::b64url( hash( 'sha256', $verifier, true ) ) ) ) {
			Util::oauth_error( 'invalid_grant', 'PKCE verification failed.' );
		}

		$resource = $row->resource;
		$req_res  = Util::str( $params, 'resource' );
		if ( '' !== $req_res ) {
			if ( ! Util::valid_resource( $req_res ) ) {
				Util::oauth_error( 'invalid_target', 'The requested resource is not served by this site.' );
			}
			$req_res = Util::normalize_resource( $req_res );
			if ( '' !== $resource && $req_res !== $resource ) {
				Util::oauth_error( 'invalid_target', 'resource does not match the authorization request.' );
			}
			$resource = $req_res;
		}

		if ( ! Store::code_consume( $row->id ) ) {
			Util::oauth_error( 'invalid_grant', 'Authorization code already used.' );
		}
		$user = get_userdata( (int) $row->user_id );
		if ( ! Util::user_allowed( $user ) ) {
			Util::oauth_error( 'invalid_grant', 'This user can no longer connect.' );
		}

		$grant_id = Store::grant_create( $client['client_id'], $user->ID, $row->scope, $resource );
		Store::code_set_grant( $row->id, $grant_id );
		Store::client_touch( $client['client_id'] );
		self::issue( $grant_id, $row->scope );
	}

	private static function refresh_token( array $params ) {
		$client = Clients::authenticate( $params );
		$raw    = Util::str( $params, 'refresh_token' );
		$row    = ( 0 === strpos( $raw, Util::REFRESH_PREFIX ) ) ? Store::token_lookup( $raw ) : null;

		if ( ! $row || 'refresh' !== $row->token_type || ! hash_equals( $row->client_id, $client['client_id'] ) || $row->grant_revoked_at ) {
			Util::oauth_error( 'invalid_grant', 'Invalid refresh token.' );
		}
		if ( Store::expired( $row->expires_at ) ) {
			Util::oauth_error( 'invalid_grant', 'Refresh token expired. Reconnect the application.' );
		}
		if ( (int) $row->revoked ) {
			$rotated = $row->revoked_at ? strtotime( $row->revoked_at . ' UTC' ) : 0;
			if ( time() - $rotated > self::ROTATION_GRACE ) {
				// Refresh-token reuse long after rotation = likely theft. End the whole connection.
				Store::grant_revoke( $row->grant_id );
				Util::oauth_error( 'invalid_grant', 'Refresh token was already used.' );
			}
		}
		$user = get_userdata( (int) $row->user_id );
		if ( ! Util::user_allowed( $user ) ) {
			Store::grant_revoke( $row->grant_id );
			Util::oauth_error( 'invalid_grant', 'This user can no longer connect.' );
		}

		Store::token_revoke( $row->id ); // Rotate.
		Store::grant_touch( $row->grant_id );
		Store::client_touch( $client['client_id'] );
		self::issue( $row->grant_id, $row->scope );
	}

	private static function issue( $grant_id, $scope ) {
		$access_ttl  = max( 300, (int) Util::get( 'access_ttl' ) );
		$refresh_ttl = max( HOUR_IN_SECONDS, (int) Util::get( 'refresh_ttl' ) );
		Util::send_json(
			array(
				'access_token'  => Store::token_insert( $grant_id, 'access', $access_ttl ),
				'token_type'    => 'Bearer',
				'expires_in'    => $access_ttl,
				'refresh_token' => Store::token_insert( $grant_id, 'refresh', $refresh_ttl ),
				'scope'         => $scope ? $scope : Util::SCOPE,
			)
		);
	}

	/** RFC 7009 revocation. Always answers 200 for unknown tokens, per spec. */
	public static function revoke() {
		if ( 'POST' !== Clients::method() ) {
			Util::oauth_error( 'invalid_request', 'Use POST.', 405 );
		}
		$params = Util::body_params();
		$client = Clients::authenticate( $params );
		$raw    = Util::str( $params, 'token' );
		if ( 0 === strpos( $raw, Util::TOKEN_PREFIX ) ) {
			$row = Store::token_lookup( $raw );
			if ( $row && hash_equals( $row->client_id, $client['client_id'] ) ) {
				if ( 'refresh' === $row->token_type ) {
					Store::grant_revoke( $row->grant_id );
				} else {
					Store::token_revoke( $row->id );
				}
			}
		}
		Util::send_json( new \stdClass() );
	}
}
