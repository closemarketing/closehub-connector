<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_multisite() ) {
	delete_site_option( 'closehub_api_key' );
	delete_site_option( 'closehub_api_key_user' );
	delete_site_option( 'closehub_mcp_shared_token' );
} else {
	delete_option( 'closehub_api_key' );
	delete_option( 'closehub_api_key_user' );
	delete_option( 'closehub_mcp_shared_token' );
}

require_once __DIR__ . '/includes/class-oauth.php';
if ( is_multisite() ) {
	// Each site's OAuth tables live under its own $wpdb->prefix — this
	// uninstall entry point only runs in one blog's context, so every other
	// site's clients/codes/tokens would otherwise survive plugin deletion.
	$original_blog_id = get_current_blog_id();
	foreach ( get_sites( [ 'number' => 0, 'fields' => 'ids' ] ) as $site_id ) {
		switch_to_blog( (int) $site_id );
		CloseHub_OAuth::uninstall();
	}
	switch_to_blog( $original_blog_id );
} else {
	CloseHub_OAuth::uninstall();
}

// One install-wide table ({$wpdb->base_prefix}closehub_mcp_log), not per site.
require_once __DIR__ . '/includes/class-request-log.php';
CloseHub_Request_Log::uninstall();

// Discovery cache entries are transients that expire on their own.
if ( is_multisite() ) {
	delete_site_option( 'closehub_mcp_discovery_generation' );
} else {
	delete_option( 'closehub_mcp_discovery_generation' );
}
