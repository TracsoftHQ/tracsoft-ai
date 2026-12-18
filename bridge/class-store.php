<?php
/**
 * Database layer. Every secret (client secret, auth code, token) is stored only as a SHA-256 hash.
 *
 * @package MCPOB
 */

namespace MCPOB;

defined( 'ABSPATH' ) || exit;

class Store {

	const DB_VERSION = '1';

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'mcpob_' . $name;
	}

	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	public static function at( $seconds_from_now ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $seconds_from_now );
	}

	public static function expired( $mysql_gmt ) {
		return strtotime( $mysql_gmt . ' UTC' ) < time();
	}

	/* ------------------------------------------------------------------
	 * Schema
	 * ---------------------------------------------------------------- */

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$clients = self::t( 'clients' );
		$codes   = self::t( 'codes' );
		$grants  = self::t( 'grants' );
		$tokens  = self::t( 'tokens' );

		dbDelta(
			"CREATE TABLE {$clients} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id varchar(255) NOT NULL,
  secret_hash char(64) DEFAULT NULL,
  client_name varchar(255) NOT NULL DEFAULT '',
  client_uri varchar(500) NOT NULL DEFAULT '',
  logo_uri varchar(500) NOT NULL DEFAULT '',
  redirect_uris longtext NOT NULL,
  auth_method varchar(40) NOT NULL DEFAULT 'none',
  source varchar(10) NOT NULL DEFAULT 'dcr',
  registered_ip varchar(45) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  last_used_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY client_id (client_id(191))
) {$c};"
		);

		dbDelta(
			"CREATE TABLE {$codes} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code_hash char(64) NOT NULL,
  client_id varchar(255) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  redirect_uri text NOT NULL,
  code_challenge varchar(128) NOT NULL,
  scope varchar(255) NOT NULL DEFAULT '',
  resource varchar(500) NOT NULL DEFAULT '',
  expires_at datetime NOT NULL,
  used tinyint(1) NOT NULL DEFAULT 0,
  grant_id varchar(32) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY code_hash (code_hash)
) {$c};"
		);

		dbDelta(
			"CREATE TABLE {$grants} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  grant_id varchar(32) NOT NULL,
  client_id varchar(255) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  scope varchar(255) NOT NULL DEFAULT '',
  resource varchar(500) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  last_used_at datetime DEFAULT NULL,
  last_ip varchar(45) NOT NULL DEFAULT '',
  revoked_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY grant_id (grant_id),
  KEY user_id (user_id),
  KEY client_id (client_id(191))
) {$c};"
		);

		dbDelta(
			"CREATE TABLE {$tokens} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  token_hash char(64) NOT NULL,
  token_type varchar(10) NOT NULL,
  grant_id varchar(32) NOT NULL,
  created_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  revoked tinyint(1) NOT NULL DEFAULT 0,
  revoked_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY grant_id (grant_id)
) {$c};"
		);

		update_option( 'mcpob_db_version', self::DB_VERSION, false );
	}

	public static function maybe_install() {
		if ( get_option( 'mcpob_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/* ------------------------------------------------------------------
	 * Clients
	 * ---------------------------------------------------------------- */

	public static function client_get( $client_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'clients' ) . ' WHERE client_id = %s', $client_id ) ); // phpcs:ignore
		return $row ? self::client_to_array( $row ) : null;
	}

	public static function client_to_array( $row ) {
		$uris = json_decode( $row->redirect_uris, true );
		return array(
			'client_id'   => $row->client_id,
			'secret_hash' => $row->secret_hash,
			'client_name' => $row->client_name,
			'client_uri'  => $row->client_uri,
			'logo_uri'    => $row->logo_uri,
			'redirect_uris' => is_array( $uris ) ? $uris : array(),
			'token_endpoint_auth_method' => $row->auth_method,
			'source'      => $row->source,
			'created_at'  => $row->created_at,
			'last_used_at' => $row->last_used_at,
		);
	}

	public static function client_insert( array $c ) {
		global $wpdb;
		return (bool) $wpdb->insert(
			self::t( 'clients' ),
			array(
				'client_id'     => $c['client_id'],
				'secret_hash'   => isset( $c['secret_hash'] ) ? $c['secret_hash'] : null,
				'client_name'   => substr( (string) $c['client_name'], 0, 255 ),
				'client_uri'    => substr( (string) $c['client_uri'], 0, 500 ),
				'logo_uri'      => substr( (string) $c['logo_uri'], 0, 500 ),
				'redirect_uris' => wp_json_encode( array_values( $c['redirect_uris'] ), JSON_UNESCAPED_SLASHES ),
				'auth_method'   => $c['token_endpoint_auth_method'],
				'source'        => isset( $c['source'] ) ? $c['source'] : 'dcr',
				'registered_ip' => Util::client_ip(),
				'created_at'    => self::now(),
			)
		);
	}

	/** Upsert a URL-based (CIMD) client so it shows in the admin list. */
	public static function client_upsert_cimd( array $c ) {
		global $wpdb;
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'clients' ) . ' WHERE client_id = %s', $c['client_id'] ) ); // phpcs:ignore
		$data   = array(
			'client_name'   => substr( (string) $c['client_name'], 0, 255 ),
			'client_uri'    => substr( (string) $c['client_uri'], 0, 500 ),
			'logo_uri'      => substr( (string) $c['logo_uri'], 0, 500 ),
			'redirect_uris' => wp_json_encode( array_values( $c['redirect_uris'] ), JSON_UNESCAPED_SLASHES ),
		);
		if ( $exists ) {
			$wpdb->update( self::t( 'clients' ), $data, array( 'id' => $exists ) );
		} else {
			$c['source'] = 'cimd';
			self::client_insert( $c );
		}
	}

	public static function client_touch( $client_id ) {
		global $wpdb;
		$wpdb->update( self::t( 'clients' ), array( 'last_used_at' => self::now() ), array( 'client_id' => $client_id ) );
	}

	public static function client_delete( $client_id ) {
		global $wpdb;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT grant_id FROM ' . self::t( 'grants' ) . ' WHERE client_id = %s', $client_id ) ) as $g ) { // phpcs:ignore
			self::grant_revoke( $g );
		}
		$wpdb->delete( self::t( 'codes' ), array( 'client_id' => $client_id ) );
		$wpdb->delete( self::t( 'clients' ), array( 'client_id' => $client_id ) );
	}

	public static function clients_all() {
		global $wpdb;
		$g = self::t( 'grants' );
		return $wpdb->get_results( // phpcs:ignore
			'SELECT c.*, (SELECT COUNT(*) FROM ' . $g . ' g WHERE g.client_id = c.client_id AND g.revoked_at IS NULL) AS active_grants FROM ' . self::t( 'clients' ) . ' c ORDER BY c.created_at DESC LIMIT 500'
		);
	}

	/* ------------------------------------------------------------------
	 * Authorization codes
	 * ---------------------------------------------------------------- */

	public static function code_insert( $code, array $d ) {
		global $wpdb;
		return (bool) $wpdb->insert(
			self::t( 'codes' ),
			array(
				'code_hash'      => Util::hash( $code ),
				'client_id'      => $d['client_id'],
				'user_id'        => (int) $d['user_id'],
				'redirect_uri'   => $d['redirect_uri'],
				'code_challenge' => $d['code_challenge'],
				'scope'          => $d['scope'],
				'resource'       => $d['resource'],
				'expires_at'     => self::at( 120 ),
			)
		);
	}

	public static function code_get( $code ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'codes' ) . ' WHERE code_hash = %s', Util::hash( $code ) ) ); // phpcs:ignore
	}

	/** Atomically consume a code. Returns false if someone else already used it. */
	public static function code_consume( $id ) {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'codes' ) . ' SET used = 1 WHERE id = %d AND used = 0', $id ) ); // phpcs:ignore
	}

	public static function code_set_grant( $id, $grant_id ) {
		global $wpdb;
		$wpdb->update( self::t( 'codes' ), array( 'grant_id' => $grant_id ), array( 'id' => (int) $id ) );
	}

	/* ------------------------------------------------------------------
	 * Grants (one per "connection": client + user)
	 * ---------------------------------------------------------------- */

	public static function grant_create( $client_id, $user_id, $scope, $resource ) {
		global $wpdb;
		$grant_id = bin2hex( random_bytes( 16 ) );
		$wpdb->insert(
			self::t( 'grants' ),
			array(
				'grant_id'   => $grant_id,
				'client_id'  => $client_id,
				'user_id'    => (int) $user_id,
				'scope'      => $scope,
				'resource'   => $resource,
				'created_at' => self::now(),
				'last_ip'    => Util::client_ip(),
			)
		);
		return $grant_id;
	}

	public static function grant_get( $grant_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'grants' ) . ' WHERE grant_id = %s', $grant_id ) ); // phpcs:ignore
	}

	public static function grant_touch( $grant_id ) {
		global $wpdb;
		$wpdb->update(
			self::t( 'grants' ),
			array(
				'last_used_at' => self::now(),
				'last_ip'      => Util::client_ip(),
			),
			array( 'grant_id' => $grant_id )
		);
	}

	public static function grant_revoke( $grant_id ) {
		global $wpdb;
		$now = self::now();
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'grants' ) . ' SET revoked_at = %s WHERE grant_id = %s AND revoked_at IS NULL', $now, $grant_id ) ); // phpcs:ignore
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'tokens' ) . ' SET revoked = 1, revoked_at = %s WHERE grant_id = %s AND revoked = 0', $now, $grant_id ) ); // phpcs:ignore
	}

	public static function grants_list( $user_id = 0 ) {
		global $wpdb;
		$g     = self::t( 'grants' );
		$c     = self::t( 'clients' );
		$where = 'g.revoked_at IS NULL';
		if ( $user_id ) {
			$where .= $wpdb->prepare( ' AND g.user_id = %d', $user_id );
		}
		return $wpdb->get_results( "SELECT g.*, c.client_name, c.client_uri FROM {$g} g LEFT JOIN {$c} c ON c.client_id = g.client_id WHERE {$where} ORDER BY COALESCE(g.last_used_at, g.created_at) DESC LIMIT 500" ); // phpcs:ignore
	}

	/* ------------------------------------------------------------------
	 * Tokens
	 * ---------------------------------------------------------------- */

	public static function token_insert( $grant_id, $type, $ttl ) {
		global $wpdb;
		$raw = ( 'refresh' === $type ? Util::REFRESH_PREFIX : Util::ACCESS_PREFIX ) . Util::random( 32 );
		$wpdb->insert(
			self::t( 'tokens' ),
			array(
				'token_hash' => Util::hash( $raw ),
				'token_type' => $type,
				'grant_id'   => $grant_id,
				'created_at' => self::now(),
				'expires_at' => self::at( $ttl ),
			)
		);
		return $raw;
	}

	/** Token row joined with its grant (client_id, user_id, scope, resource, revoked_at, last_used_at). */
	public static function token_lookup( $raw ) {
		global $wpdb;
		$t = self::t( 'tokens' );
		$g = self::t( 'grants' );
		return $wpdb->get_row( // phpcs:ignore
			$wpdb->prepare(
				"SELECT t.*, g.client_id, g.user_id, g.scope, g.resource, g.revoked_at AS grant_revoked_at, g.last_used_at AS grant_last_used_at
				 FROM {$t} t INNER JOIN {$g} g ON g.grant_id = t.grant_id WHERE t.token_hash = %s", // phpcs:ignore
				Util::hash( $raw )
			)
		);
	}

	public static function token_revoke( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'tokens' ) . ' SET revoked = 1, revoked_at = %s WHERE id = %d AND revoked = 0', self::now(), $id ) ); // phpcs:ignore
	}

	/* ------------------------------------------------------------------
	 * Housekeeping (daily cron)
	 * ---------------------------------------------------------------- */

	public static function cleanup() {
		global $wpdb;
		$day_ago   = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$month_ago = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$week_ago  = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$t         = self::t( 'tokens' );
		$g         = self::t( 'grants' );
		$c         = self::t( 'clients' );

		// phpcs:disable WordPress.DB.PreparedSQL
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'codes' ) . ' WHERE expires_at < %s', $day_ago ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE expires_at < %s", $day_ago ) );
		// Grants whose refresh tokens are all gone are dead connections.
		$wpdb->query( $wpdb->prepare( "UPDATE {$g} SET revoked_at = %s WHERE revoked_at IS NULL AND created_at < %s AND NOT EXISTS (SELECT 1 FROM {$t} t WHERE t.grant_id = {$g}.grant_id AND t.token_type = 'refresh')", self::now(), $day_ago ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$g} WHERE revoked_at IS NOT NULL AND revoked_at < %s", $month_ago ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE NOT EXISTS (SELECT 1 FROM {$g} g WHERE g.grant_id = {$t}.grant_id) AND created_at < %s", $day_ago ) );
		// Dynamic registrations that were never used for a week are abandoned.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$c} WHERE last_used_at IS NULL AND created_at < %s AND NOT EXISTS (SELECT 1 FROM {$g} g WHERE g.client_id = {$c}.client_id)", $week_ago ) );
		// phpcs:enable
	}

	// Keep client registrations and settings, but require fresh user consent once per site.
	public static function require_reconnect(): bool {
		global $wpdb;
		if ( get_option( 'tracsoft_ai_reconnected_v1' ) ) {
			return true;
		}
		foreach ( array( 'codes', 'tokens', 'grants' ) as $name ) {
			if ( false === $wpdb->query( 'DELETE FROM ' . self::t( $name ) ) ) {
				return false;
			}
		}
		return add_option( 'tracsoft_ai_reconnected_v1', 1 ) || get_option( 'tracsoft_ai_reconnected_v1' );
	}

	public static function uninstall() {
		delete_option( 'tracsoft_ai_reconnected_v1' );
		global $wpdb;
		foreach ( array( 'clients', 'codes', 'grants', 'tokens' ) as $n ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::t( $n ) ); // phpcs:ignore
		}
		delete_option( 'mcpob_db_version' );
		delete_option( Util::OPTION );
	}
}
