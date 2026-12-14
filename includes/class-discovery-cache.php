<?php

defined( 'ABSPATH' ) || exit;

use WP\MCP\Core\McpAdapter;
use WP\MCP\Transport\Infrastructure\HttpRequestContext;
use WP\MCP\Transport\Infrastructure\HttpSessionValidator;
use WP\MCP\Transport\Infrastructure\McpWireOrchestrator;
use WP\MCP\Transport\Infrastructure\SessionManager;

/**
 * Caches the MCP discovery answers (tools/list, server/discover) in a
 * transient, so a repeated discovery skips the MCP Adapter's request
 * decoding, tool projection and response encoding.
 *
 * Safety model: an entry is only ever written from a real, successful
 * adapter response, and only served for a request that is identical to it
 * (method, params and MCP headers; only the JSON-RPC id may differ), for the
 * same user, locale, site and negotiated protocol version. Before serving,
 * the route's own permission callback runs and, for session-based protocol
 * versions, the adapter's own session validator. Anything else (batches,
 * other methods, failed checks, cache misses) falls through to the adapter
 * untouched.
 *
 * It does not skip WordPress loading, REST route registration or the
 * adapter's tool registration: those run before any REST dispatch.
 */
class CloseHub_Discovery_Cache {
	public const METHODS = [ 'tools/list', 'server/discover' ];
	public const GENERATION_OPTION = 'closehub_mcp_discovery_generation';
	public const DEFAULT_TTL = 12 * HOUR_IN_SECONDS;
	private const MCP_ROUTE = '/mcp/mcp-adapter-default-server';
	private const MODERN_REVISION = '2026-07-28';

	/** Cache context of the current request, set when it is cacheable. */
	private static ?array $context = null;
	private static bool $served = false;

	public static function register(): void {
		add_filter( 'rest_pre_dispatch', [ self::class, 'maybe_serve' ], 20, 3 );
		add_filter( 'rest_post_dispatch', [ self::class, 'maybe_store' ], 5, 3 );

		foreach ( [ 'activated_plugin', 'deactivated_plugin', 'switch_theme', 'upgrader_process_complete', 'update_option_active_plugins', 'update_site_option_active_sitewide_plugins' ] as $hook ) {
			add_action( $hook, [ self::class, 'flush' ] );
		}
	}

	public static function enabled(): bool {
		return class_exists( HttpSessionValidator::class ) && (bool) apply_filters( 'closehub_mcp_discovery_cache_enabled', true );
	}

	public static function ttl(): int {
		return max( 60, (int) apply_filters( 'closehub_mcp_discovery_cache_ttl', self::DEFAULT_TTL ) );
	}

	/** Invalidate every entry, on every site, by moving to a new key generation. */
	public static function flush(): void {
		update_site_option( self::GENERATION_OPTION, (int) get_site_option( self::GENERATION_OPTION, 0 ) + 1 );
	}

	/**
	 * @param mixed $result Pre-dispatch result; non-null when another filter answered.
	 */
	public static function maybe_serve( $result, $server, $request ) {
		self::$context = null;
		self::$served  = false;
		if ( null !== $result || ! $request instanceof WP_REST_Request || ! $server instanceof WP_REST_Server || ! self::enabled() ) {
			return $result;
		}

		try {
			$message = self::message( $request );
			if ( null === $message || true !== self::permitted( $server, $request ) ) {
				return $result;
			}
			$context = self::context( $request, $message );
			if ( null === $context ) {
				return $result;
			}
			self::$context = $context;

			$cached = get_transient( $context['key'] );
			$data   = is_string( $cached ) ? json_decode( $cached ) : null;
			if ( ! is_object( $data ) ) {
				return $result;
			}
		} catch ( Throwable $e ) {
			self::$context = null;
			return $result;
		}

		self::$served = true;
		// Decoded as objects so empty JSON objects ({}) stay objects.
		$response = new WP_REST_Response( [ 'jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $data ], 200 );
		$response->header( 'X-CloseHub-MCP-Cache', 'HIT' );
		return $response;
	}

	/**
	 * @param mixed $response Response about to be served.
	 */
	public static function maybe_store( $response, $server, $request ) {
		$context       = self::$context;
		self::$context = null;
		if ( self::$served || null === $context || ! $response instanceof WP_REST_Response || 200 !== $response->get_status() ) {
			return $response;
		}

		// The adapter returns records/stdClass; decode as objects so empty
		// JSON objects ({}) survive the round trip.
		$encoded = wp_json_encode( $response->get_data() );
		$data    = is_string( $encoded ) ? json_decode( $encoded ) : null;
		if ( ! is_object( $data ) || isset( $data->error ) || ! property_exists( $data, 'result' ) || ! is_object( $data->result ) || ( $data->id ?? null ) !== $context['id'] ) {
			return $response;
		}

		$json = wp_json_encode( $data->result );
		if ( is_string( $json ) && '' !== $json ) {
			set_transient( $context['key'], $json, self::ttl() );
			$response->header( 'X-CloseHub-MCP-Cache', 'MISS' );
		}
		return $response;
	}

	/**
	 * A single cacheable JSON-RPC request, or null.
	 *
	 * @return array{method:string,id:string|int,params:mixed}|null
	 */
	public static function message( WP_REST_Request $request ): ?array {
		if ( 'POST' !== strtoupper( (string) $request->get_method() ) ) {
			return null;
		}
		$route = (string) $request->get_route();
		if ( self::MCP_ROUTE !== $route ) {
			return null;
		}
		$body = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $body ) || array_is_list( $body ) || '2.0' !== ( $body['jsonrpc'] ?? null ) ) {
			return null;
		}
		$method = $body['method'] ?? null;
		$id     = $body['id'] ?? null;
		if ( ! in_array( $method, self::METHODS, true ) || ! ( is_string( $id ) || is_int( $id ) ) ) {
			return null;
		}
		return [ 'method' => $method, 'id' => $id, 'params' => $body['params'] ?? null ];
	}

	/** The MCP route's own permission callback (CloseHub/OAuth auth already ran). */
	private static function permitted( WP_REST_Server $server, WP_REST_Request $request ) {
		foreach ( $server->get_routes()[ self::MCP_ROUTE ] ?? [] as $handler ) {
			if ( empty( $handler['methods']['POST'] ) ) {
				continue;
			}
			return isset( $handler['permission_callback'] ) && is_callable( $handler['permission_callback'] )
				? call_user_func( $handler['permission_callback'], $request )
				: false;
		}
		return false;
	}

	/**
	 * Cache key for this request, or null when it must go to the adapter
	 * (no user, missing or invalid session).
	 *
	 * @return array{key:string,id:string|int}|null
	 */
	private static function context( WP_REST_Request $request, array $message ): ?array {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return null;
		}

		$protocol   = (string) $request->get_header( 'mcp_protocol_version' );
		$negotiated = '';
		if ( self::MODERN_REVISION !== $protocol ) {
			// Session-based revisions: server/discover does not exist there,
			// and the session must still be valid for this user.
			if ( 'server/discover' === $message['method'] ) {
				return null;
			}
			if ( true !== HttpSessionValidator::validate_session_with_error_handler( new HttpRequestContext( $request ), null, $message['id'] ) ) {
				return null;
			}
			$session = SessionManager::get_session( $user_id, (string) $request->get_header( 'mcp_session_id' ) );
			if ( ! is_array( $session ) || ! is_array( $session['client_params'] ?? null ) ) {
				return null;
			}
			$negotiated = McpWireOrchestrator::negotiated_protocol_version( $session['client_params'] );
		}

		$parts = [
			(string) get_site_option( self::GENERATION_OPTION, 0 ),
			self::fingerprint(),
			(string) get_current_blog_id(),
			(string) $user_id,
			function_exists( 'get_user_locale' ) ? get_user_locale( $user_id ) : get_locale(),
			$message['method'],
			(string) wp_json_encode( $message['params'] ),
			$protocol,
			(string) $request->get_header( 'mcp_method' ),
			(string) $request->get_header( 'mcp_name' ),
			$negotiated,
		];

		return [ 'key' => 'closehub_mcpd_' . md5( implode( "\n", $parts ) ), 'id' => $message['id'] ];
	}

	/**
	 * What the tool list depends on beyond the request: plugin versions,
	 * active plugins and theme, and the number of registered tools. Catches
	 * changes made without the hooks above (e.g. a direct database edit).
	 */
	private static function fingerprint(): string {
		$server = class_exists( McpAdapter::class ) ? McpAdapter::instance()->get_server( 'mcp-adapter-default-server' ) : null;
		return md5(
			(string) wp_json_encode(
				[
					defined( 'CLOSEHUB_VERSION' ) ? CLOSEHUB_VERSION : '',
					get_option( 'active_plugins', [] ),
					is_multisite() ? get_site_option( 'active_sitewide_plugins', [] ) : [],
					get_option( 'stylesheet' ),
					$server ? $server->count_tools() : 0,
				]
			)
		);
	}
}
