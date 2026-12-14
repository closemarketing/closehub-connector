<?php

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

// The adapter's session validator only has to exist: the modern revision used here needs no session.
eval( 'namespace WP\MCP\Transport\Infrastructure; class HttpSessionValidator {}' );

$GLOBALS['test_options']    = [];
$GLOBALS['test_transients'] = [];
$GLOBALS['test_user_id']    = 7;
$GLOBALS['test_permitted']  = true;

function apply_filters( string $hook, $value ) { return $value; }
function add_filter(): void {}
function add_action(): void {}
function get_site_option( string $name, $default = false ) { return $GLOBALS['test_options'][ $name ] ?? $default; }
function update_site_option( string $name, $value ): bool { $GLOBALS['test_options'][ $name ] = $value; return true; }
function get_option( string $name, $default = false ) { return $default; }
function is_multisite(): bool { return false; }
function get_current_user_id(): int { return $GLOBALS['test_user_id']; }
function get_current_blog_id(): int { return 1; }
function get_user_locale(): string { return 'es_ES'; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function get_transient( string $key ) { return $GLOBALS['test_transients'][ $key ] ?? false; }
function set_transient( string $key, $value, int $ttl ): bool { $GLOBALS['test_transients'][ $key ] = $value; return true; }

class WP_REST_Request {
	private array $headers;
	public function __construct( private string $method, private string $route, private string $body, array $headers = [] ) {
		$this->headers = $headers;
	}
	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function get_body(): string { return $this->body; }
	public function get_header( string $key ): ?string { return $this->headers[ $key ] ?? null; }
}

class WP_REST_Response {
	public array $headers = [];
	public function __construct( private $data = null, private int $status = 200 ) {}
	public function get_data() { return $this->data; }
	public function get_status(): int { return $this->status; }
	public function header( string $key, string $value ): void { $this->headers[ $key ] = $value; }
}

class WP_REST_Server {
	public function get_routes(): array {
		return [
			'/mcp/mcp-adapter-default-server' => [
				[
					'methods'             => [ 'POST' => true ],
					'permission_callback' => static fn() => $GLOBALS['test_permitted'],
				],
			],
		];
	}
}

require_once dirname( __DIR__ ) . '/includes/class-discovery-cache.php';

function closehub_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, $message . PHP_EOL );
		exit( 1 );
	}
}

function closehub_test_request( $id, string $method = 'tools/list', string $route = '/mcp/mcp-adapter-default-server' ): WP_REST_Request {
	return new WP_REST_Request(
		'POST',
		$route,
		(string) json_encode( [ 'jsonrpc' => '2.0', 'id' => $id, 'method' => $method ] ),
		[ 'mcp_protocol_version' => '2026-07-28', 'mcp_method' => $method ]
	);
}

$server = new WP_REST_Server();
$result = (object) [ 'tools' => [ (object) [ 'name' => 'closehub-list-posts', 'inputSchema' => (object) [ 'type' => 'object', 'properties' => new stdClass() ] ] ] ];

// Only single tools/list and server/discover requests to the MCP route are cacheable.
closehub_test_assert( null !== CloseHub_Discovery_Cache::message( closehub_test_request( 1 ) ), 'tools/list must be cacheable.' );
closehub_test_assert( null !== CloseHub_Discovery_Cache::message( closehub_test_request( 'a', 'server/discover' ) ), 'server/discover must be cacheable.' );
closehub_test_assert( null === CloseHub_Discovery_Cache::message( closehub_test_request( 1, 'tools/call' ) ), 'tools/call must never be cached.' );
closehub_test_assert( null === CloseHub_Discovery_Cache::message( closehub_test_request( 1, 'tools/list', '/wp/v2/posts' ) ), 'Other routes must be ignored.' );
closehub_test_assert( null === CloseHub_Discovery_Cache::message( new WP_REST_Request( 'POST', '/mcp/mcp-adapter-default-server', '{"jsonrpc":"2.0","method":"tools/list"}' ) ), 'Notifications (no id) must be ignored.' );
closehub_test_assert( null === CloseHub_Discovery_Cache::message( new WP_REST_Request( 'POST', '/mcp/mcp-adapter-default-server', '[{"jsonrpc":"2.0","id":1,"method":"tools/list"}]' ) ), 'Batches must be ignored.' );

// First request: miss, falls through to the adapter, and its response is stored.
$request = closehub_test_request( 1 );
closehub_test_assert( null === CloseHub_Discovery_Cache::maybe_serve( null, $server, $request ), 'An empty cache must fall through to the adapter.' );
$adapter = new WP_REST_Response( (object) [ 'jsonrpc' => '2.0', 'id' => 1, 'result' => $result ], 200 );
CloseHub_Discovery_Cache::maybe_store( $adapter, $server, $request );
closehub_test_assert( 'MISS' === ( $adapter->headers['X-CloseHub-MCP-Cache'] ?? '' ), 'A stored response must be marked MISS.' );
closehub_test_assert( 1 === count( $GLOBALS['test_transients'] ), 'The adapter response must be stored once.' );

// Second request with another id: served from cache with the new id and the same result.
$request = closehub_test_request( 'req-2' );
$cached  = CloseHub_Discovery_Cache::maybe_serve( null, $server, $request );
closehub_test_assert( $cached instanceof WP_REST_Response && 'HIT' === $cached->headers['X-CloseHub-MCP-Cache'], 'A repeated discovery must be served from cache.' );
closehub_test_assert( 'req-2' === $cached->get_data()['id'], 'The cached answer must carry the new JSON-RPC id.' );
closehub_test_assert( json_encode( $result ) === json_encode( $cached->get_data()['result'] ), 'The cached result must be byte-identical, empty objects included.' );
$after = CloseHub_Discovery_Cache::maybe_store( $cached, $server, $request );
closehub_test_assert( 1 === count( $GLOBALS['test_transients'] ) && $after === $cached, 'A cache hit must not be stored again.' );

// Another filter already answered: leave it alone.
closehub_test_assert( 'other' === CloseHub_Discovery_Cache::maybe_serve( 'other', $server, closehub_test_request( 3 ) ), 'An earlier pre-dispatch answer must be kept.' );

// The route permission callback must still pass.
$GLOBALS['test_permitted'] = false;
closehub_test_assert( null === CloseHub_Discovery_Cache::maybe_serve( null, $server, closehub_test_request( 4 ) ), 'A request the route refuses must go to the adapter.' );
$GLOBALS['test_permitted'] = true;

// Another user gets their own entry.
$GLOBALS['test_user_id'] = 8;
closehub_test_assert( null === CloseHub_Discovery_Cache::maybe_serve( null, $server, closehub_test_request( 5 ) ), 'The cache must be per user.' );
CloseHub_Discovery_Cache::maybe_store( new WP_REST_Response( (object) [ 'id' => 5, 'error' => (object) [ 'code' => -32603 ] ], 200 ), $server, closehub_test_request( 5 ) );
closehub_test_assert( 1 === count( $GLOBALS['test_transients'] ), 'Error responses must not be stored.' );
$GLOBALS['test_user_id'] = 0;
closehub_test_assert( null === CloseHub_Discovery_Cache::maybe_serve( null, $server, closehub_test_request( 6 ) ), 'Anonymous requests must not be served from cache.' );
$GLOBALS['test_user_id'] = 7;

// Flushing moves to a new generation, so the old entry is no longer served.
CloseHub_Discovery_Cache::flush();
closehub_test_assert( null === CloseHub_Discovery_Cache::maybe_serve( null, $server, closehub_test_request( 7 ) ), 'A flush must invalidate every entry.' );

echo "mcp-discovery-cache-test: OK\n";
