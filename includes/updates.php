<?php
/**
 * WordPress polls for stable Tracsoft AI releases during its normal update checks.
 */
defined( 'ABSPATH' ) || exit;

function tracsoft_ai_latest_release() {
	$key = 'tracsoft_ai_latest_release_v1';
	$cached = get_site_transient( $key );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$response = wp_safe_remote_get(
		'https://api.github.com/repos/TracsoftHQ/tracsoft-ai/releases/latest',
		array(
			'timeout'             => 8,
			'redirection'         => 0,
			'limit_response_size' => 262144,
			'user-agent'          => 'Tracsoft-AI/' . TRACSOFT_AI_VERSION,
			'headers'             => array( 'Accept' => 'application/vnd.github+json' ),
		)
	);
	if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return false;
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	$tag  = $data['tag_name'] ?? '';
	if ( ! is_string( $tag ) || ! preg_match( '/^v[0-9]+\.[0-9]+\.[0-9]+$/D', $tag )
		|| false !== ( $data['draft'] ?? true ) || false !== ( $data['prerelease'] ?? true )
		|| ! is_array( $data['assets'] ?? null ) ) {
		return false;
	}

	$base = 'https://github.com/TracsoftHQ/tracsoft-ai/releases/';
	$zip  = $base . 'download/' . $tag . '/tracsoft-ai.zip';
	foreach ( $data['assets'] as $asset ) {
		if ( 'uploaded' !== ( $asset['state'] ?? '' ) || $zip !== ( $asset['browser_download_url'] ?? '' ) ) {
			continue;
		}
		$release = array(
			'slug'    => 'tracsoft-ai',
			'version' => substr( $tag, 1 ),
			'url'     => $base . 'tag/' . $tag,
			'package' => $zip,
		);
		set_site_transient( $key, $release, 5 * MINUTE_IN_SECONDS );
		return $release;
	}
	return false;
}

add_filter( 'update_plugins_github.com', static function ( $update, $data, $file ) {
	if ( plugin_basename( EWPA_PLUGIN_FILE ) !== $file ) {
		return $update;
	}
	return tracsoft_ai_latest_release() ?: $update;
}, 10, 3 );

add_filter( 'plugins_api', static function ( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || 'tracsoft-ai' !== ( $args->slug ?? '' ) ) {
		return $result;
	}
	$release = tracsoft_ai_latest_release();
	if ( ! $release ) {
		return $result;
	}
	return (object) array(
		'name'          => 'Tracsoft AI',
		'slug'          => 'tracsoft-ai',
		'author'        => 'Tracsoft',
		'version'       => $release['version'],
		'homepage'      => $release['url'],
		'download_link' => $release['package'],
		'sections'      => array(
			'description' => 'WordPress and Kadence abilities with OAuth connections.',
			'changelog'   => '<a href="' . esc_url( $release['url'] ) . '" target="_blank" rel="noopener">View release notes on GitHub</a>',
		),
	);
}, 10, 3 );
