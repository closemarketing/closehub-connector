<?php
/**
 * Plugin Name:       CloseHub Connector
 * Plugin URI:        https://github.com/closemarketing/closehub-connector
 * Description:       Connect your WordPress site to CloseHub with a single API key and MCP content abilities.
 * Version:           1.4.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Close Marketing
 * Author URI:        https://close.marketing
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       closehub-connector
 */

defined( 'ABSPATH' ) || exit;

define( 'CLOSEHUB_VERSION', '1.4.0' );
define( 'CLOSEHUB_PLUGIN_FILE', __FILE__ );
define( 'CLOSEHUB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

register_activation_hook( __FILE__, 'closehub_activate' );
register_deactivation_hook( __FILE__, 'closehub_deactivate' );

function closehub_activate(): void {
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-api-key.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-oauth.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-request-log.php';
	CloseHub_API_Key::maybe_generate();
	CloseHub_OAuth::install();
	CloseHub_Request_Log::install();
	CloseHub_OAuth::ensure_well_known_files();
	flush_rewrite_rules();
}

function closehub_deactivate(): void {
	wp_clear_scheduled_hook( 'closehub_mcp_log_prune' );
	flush_rewrite_rules();
}

add_action( 'plugins_loaded', 'closehub_init' );

function closehub_init(): void {
	$autoload = CLOSEHUB_PLUGIN_DIR . 'vendor/autoload.php';
	if ( file_exists( $autoload ) ) {
		require_once $autoload;
	}

	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-api-key.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-oauth.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-translatepress.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-wpml.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-woocommerce-stats.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-rest-api.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-admin.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-request-log.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-request-log-admin.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-discovery-cache.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-network.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-content-abilities.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-pattern-abilities.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-site-abilities.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-language-abilities.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-package-installer.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-deploy-ticket.php';
	require_once CLOSEHUB_PLUGIN_DIR . 'includes/class-package-rest.php';

	( new CloseHub_REST_API() )->register();
	( new CloseHub_Package_REST() )->register();
	( new CloseHub_Admin() )->register();
	( new CloseHub_Request_Log_Admin() )->register();
	CloseHub_OAuth::init();
	CloseHub_Request_Log::register();
	CloseHub_Discovery_Cache::register();

	if ( class_exists( '\\WP\\MCP\\Plugin' ) ) {
		\WP\MCP\Plugin::instance();
	}

	CloseHub_Content_Abilities::register();
	CloseHub_Pattern_Abilities::register();
	CloseHub_Site_Abilities::register();
	CloseHub_Language_Abilities::register();
	CloseHub_TranslatePress::register();
	CloseHub_Network::register();
}
