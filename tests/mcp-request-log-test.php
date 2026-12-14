<?php

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }

require_once dirname( __DIR__ ) . '/includes/class-request-log.php';

function closehub_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, $message . PHP_EOL );
		exit( 1 );
	}
}

// Successful tool call, with a target site on a network.
$row = CloseHub_Request_Log::summarize(
	[ 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => [ 'name' => 'closehub-update-post', 'arguments' => [ 'id' => 12, 'site_id' => 4 ] ] ],
	[ 'jsonrpc' => '2.0', 'id' => 3, 'result' => [ 'content' => [ [ 'type' => 'text', 'text' => '{}' ] ] ] ],
	200
);
closehub_test_assert( 'tools/call' === $row['rpc_method'], 'The JSON-RPC method must be logged.' );
closehub_test_assert( 'closehub-update-post' === $row['tool'], 'The called tool must be logged.' );
closehub_test_assert( 4 === $row['target_site_id'], 'The site_id argument must be logged.' );
closehub_test_assert( 0 === $row['is_error'], 'A successful call must not be an error.' );

// Tool result flagged isError.
$row = CloseHub_Request_Log::summarize(
	[ 'method' => 'tools/call', 'params' => [ 'name' => 'closehub-get-post', 'arguments' => [ 'id' => 999 ] ] ],
	[ 'result' => [ 'isError' => true, 'content' => [ [ 'type' => 'text', 'text' => 'Post not found.' ] ] ] ],
	200
);
closehub_test_assert( 1 === $row['is_error'], 'An isError tool result must be logged as an error.' );
closehub_test_assert( 'Post not found.' === $row['error_message'], 'The tool error text must be logged.' );

// JSON-RPC error.
$row = CloseHub_Request_Log::summarize( [ 'method' => 'tools/list' ], [ 'error' => [ 'code' => -32600, 'message' => 'Missing Mcp-Session-Id header' ] ], 400 );
closehub_test_assert( 1 === $row['is_error'] && 'Missing Mcp-Session-Id header' === $row['error_message'], 'A JSON-RPC error must be logged with its message.' );

// Execute-ability wrapper reports the real ability and its site.
$row = CloseHub_Request_Log::summarize(
	[ 'method' => 'tools/call', 'params' => [ 'name' => 'mcp-adapter-execute-ability', 'arguments' => [ 'ability_name' => 'rank-math/get-seo', 'parameters' => [ 'site_id' => 2 ] ] ] ],
	null,
	200
);
closehub_test_assert( 'mcp-adapter-execute-ability → rank-math/get-seo' === $row['tool'], 'The wrapped ability must be logged.' );
closehub_test_assert( 2 === $row['target_site_id'], 'The wrapped ability site_id must be logged.' );

// Failed authentication: no JSON-RPC body in the response, REST error instead.
$row = CloseHub_Request_Log::summarize( [ 'method' => 'initialize' ], [ 'code' => 'invalid_token', 'message' => 'The access token is invalid or revoked.' ], 401 );
closehub_test_assert( 1 === $row['is_error'] && 'The access token is invalid or revoked.' === $row['error_message'], 'A 401 must be logged as an error with its message.' );

// Notification accepted with 202 and no body; GET stream without body.
$row = CloseHub_Request_Log::summarize( [ 'method' => 'notifications/initialized' ], null, 202 );
closehub_test_assert( 'notifications/initialized' === $row['rpc_method'] && 0 === $row['is_error'], 'A notification must be logged as a success.' );
$row = CloseHub_Request_Log::summarize( null, null, 405 );
closehub_test_assert( '' === $row['rpc_method'] && 1 === $row['is_error'], 'A bodyless 405 must be logged as an error.' );

// Batch and oversized values.
$row = CloseHub_Request_Log::summarize( [ [ 'method' => 'ping' ], [ 'method' => 'tools/list' ] ], null, 200 );
closehub_test_assert( 'batch' === $row['rpc_method'], 'A JSON-RPC batch must be logged as batch.' );
$row = CloseHub_Request_Log::summarize( [ 'method' => 'tools/call', 'params' => [ 'name' => str_repeat( 'x', 500 ) ] ], [ 'error' => [ 'message' => str_repeat( 'y', 500 ) ] ], 200 );
closehub_test_assert( 191 === strlen( $row['tool'] ) && 255 === strlen( $row['error_message'] ), 'Long values must be truncated to the column size.' );

echo "MCP request log checks passed.\n";
