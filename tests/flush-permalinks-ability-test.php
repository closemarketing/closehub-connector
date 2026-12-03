<?php

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
}

$GLOBALS['closehub_test_flush_log']  = [];
$GLOBALS['closehub_test_blog']       = 1;
$GLOBALS['_wp_switched_stack']       = [];

function ms_is_switched(): bool { return ! empty( $GLOBALS['_wp_switched_stack'] ); }
function get_current_blog_id(): int { return $GLOBALS['closehub_test_blog']; }
function flush_rewrite_rules( bool $hard = true ): void { $GLOBALS['closehub_test_flush_log'][] = 'flush'; }
function delete_option( string $name ): bool { $GLOBALS['closehub_test_flush_log'][] = "delete:$name"; return true; }
function home_url( string $path = '' ): string { return 'https://site' . $GLOBALS['closehub_test_blog'] . '.test' . $path; }
function wp_remote_get( string $url, array $args = [] ) { $GLOBALS['closehub_test_flush_log'][] = 'warm:' . $url; return []; }

require_once dirname( __DIR__ ) . '/includes/class-site-abilities.php';

function closehub_fail( string $message ): void { fwrite( STDERR, $message . "\n" ); exit( 1 ); }

// Not switched (single site, or the site that received the request): normal flush.
$result = CloseHub_Site_Abilities::flush_permalinks();
if ( [ 'flush' ] !== $GLOBALS['closehub_test_flush_log'] || [ 'flushed' => true ] !== $result ) { closehub_fail( 'An unswitched site should flush its rewrite rules normally.' ); }

// switch_to_blog() to the same site the request arrived on: still a normal flush.
$GLOBALS['closehub_test_flush_log'] = [];
$GLOBALS['_wp_switched_stack']      = [ 1 ];
CloseHub_Site_Abilities::flush_permalinks();
if ( [ 'flush' ] !== $GLOBALS['closehub_test_flush_log'] ) { closehub_fail( 'Switching to the request\'s own site should still flush normally.' ); }

// Switched to another site: its post types are not registered here, so no flush; rules are dropped and warmed up.
$GLOBALS['closehub_test_flush_log'] = [];
$GLOBALS['closehub_test_blog']      = 3;
$result                             = CloseHub_Site_Abilities::flush_permalinks();
if ( [ 'delete:rewrite_rules', 'warm:https://site3.test/' ] !== $GLOBALS['closehub_test_flush_log'] ) { closehub_fail( 'A switched-to site must not be flushed with another site\'s post types; expected rules dropped and a warm-up request.' ); }
if ( empty( $result['flushed'] ) || empty( $result['deferred'] ) ) { closehub_fail( 'The deferred flush should be reported.' ); }

echo "flush-permalinks-ability-test: OK\n";
