<?php
/**
 * Page templates through update-post (template param) and get-post (template field).
 *
 * Standalone like the rest of the suite: run with `php tests/post-template-test.php`.
 * wp_update_post() is stubbed in memory and mimics core's page_template handling:
 * it rejects a slug missing from the theme's templates and stores _wp_page_template.
 */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
class WP_Post {
	public int $ID = 0;
	public string $post_type = 'page';
	public string $post_status = 'publish';
	public string $post_title = 'Page';
	public string $post_content = '';
	public string $post_excerpt = '';
	public int $post_parent = 0;
	public string $post_date = '2026-01-01 10:00:00';
	public string $post_date_gmt = '2026-01-01 09:00:00';
}
class WP_REST_Request {
	private array $params = [];
	public function __construct( array|string $params = [], string $route = '' ) { $this->params = is_array( $params ) ? $params : []; }
	public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
	public function set_param( string $key, mixed $value ): void { $this->params[ $key ] = $value; }
}
/** Theme templates per post type, as WP_Theme::get_page_templates( null, $post_type ) returns them. */
class Test_Theme {
	public function get_page_templates( $post = null, string $post_type = 'page' ): array {
		return $GLOBALS['templates'][ $post_type ] ?? [];
	}
}

$GLOBALS['posts']     = [];
$GLOBALS['meta']      = [];
$GLOBALS['updates']   = 0;
$GLOBALS['caps']      = [ 'edit_post' => true, 'publish_posts' => true, 'edit_posts' => true ];
$GLOBALS['templates'] = [
	'page' => [ 'page-full' => 'Full width', 'page-no-title' => 'No title' ],
	'post' => [ 'single-wide' => 'Wide single' ],
];

function wp_get_theme(): Test_Theme { return new Test_Theme(); }
function sanitize_key( string $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) ); }
function sanitize_text_field( $value ) { return $value; }
function has_filter( string $hook ): bool { return false; }
function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function absint( $value ): int { return abs( (int) $value ); }
function get_post( int $id ): ?WP_Post { return $GLOBALS['posts'][ $id ] ?? null; }
function get_post_status( int $id ): string|false { return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ]->post_status : false; }
function get_post_type( int $id ): string|false { return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ]->post_type : false; }
function get_permalink( $post ): string { return 'https://example.test/?p=' . ( is_object( $post ) ? $post->ID : $post ); }
function get_edit_post_link( int $id, string $context = '' ): string { return 'https://example.test/wp-admin/post.php?post=' . $id; }
function post_password_required( $post ): bool { return false; }
function wp_get_post_parent_id( int $id ): int { return 0; }
function wp_get_post_categories( int $id, array $args = [] ): array { return []; }
function get_post_thumbnail_id( int $id ): int { return 0; }
function is_post_type_hierarchical( string $type ): bool { return 'page' === $type; }
function is_object_in_taxonomy( string $type, string $taxonomy ): bool { return 'post' === $type; }
function get_post_type_object( string $type ): object { return (object) [ 'show_ui' => true, 'public' => true ]; }
function current_user_can( string $cap, int $id = 0 ): bool { return $GLOBALS['caps'][ $cap ] ?? false; }
function get_current_user_id(): int { return 1; }
function get_post_meta( int $id, string $key, bool $single = false ): mixed { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_post_meta( int $id, string $key, mixed $value ): bool { $GLOBALS['meta'][ $id ][ $key ] = $value; return true; }
function delete_post_meta( int $id, string $key ): bool { unset( $GLOBALS['meta'][ $id ][ $key ] ); return true; }
/** Core-like: page_template must be "default" or a theme template, and is saved as _wp_page_template. */
function wp_update_post( array $args, bool $wp_error = false ): int|WP_Error {
	++$GLOBALS['updates'];
	$post = $GLOBALS['posts'][ $args['ID'] ];
	if ( ! empty( $args['page_template'] ) ) {
		if ( 'default' !== $args['page_template'] && ! isset( wp_get_theme()->get_page_templates( $post, $post->post_type )[ $args['page_template'] ] ) ) {
			return new WP_Error( 'invalid_page_template', 'Invalid page template.' );
		}
		update_post_meta( $post->ID, '_wp_page_template', $args['page_template'] );
	}
	foreach ( [ 'post_title', 'post_status' ] as $key ) {
		if ( isset( $args[ $key ] ) ) { $post->$key = $args[ $key ]; }
	}
	return $post->ID;
}

require_once dirname( __DIR__ ) . '/includes/class-wpml.php';
require_once dirname( __DIR__ ) . '/includes/class-translatepress.php';
require_once dirname( __DIR__ ) . '/includes/class-rest-api.php';
require_once dirname( __DIR__ ) . '/includes/class-network.php';
require_once dirname( __DIR__ ) . '/includes/class-content-abilities.php';

$fail   = static function ( string $message ): void { fwrite( STDERR, $message . "\n" ); exit( 1 ); };
$expect = static function ( mixed $result, string $code, string $label ) use ( $fail ): void {
	if ( ! $result instanceof WP_Error || $code !== $result->code ) { $fail( "Expected {$code} for {$label}, got " . json_encode( $result ) ); }
};
$add_post = static function ( int $id, string $type = 'page' ): void {
	$post            = new WP_Post();
	$post->ID        = $id;
	$post->post_type = $type;
	$GLOBALS['posts'][ $id ] = $post;
};
$add_post( 10 );
$add_post( 11, 'post' );

// 1. get-post on a page without a template returns "default".
$out = CloseHub_Content_Abilities::get_post( [ 'post_id' => 10 ] );
if ( is_wp_error( $out ) || 'default' !== ( $out['template'] ?? null ) ) { $fail( 'get-post must return template=default when none is assigned: ' . json_encode( $out ) ); }

// 2. Assign a valid template: stored in _wp_page_template, returned by update-post and get-post.
$out = CloseHub_Content_Abilities::update_post( [ 'post_id' => 10, 'template' => 'page-full' ] );
if ( is_wp_error( $out ) || 'page-full' !== ( $out['template'] ?? null ) ) { $fail( 'update-post must assign page-full: ' . json_encode( $out ) ); }
if ( 'page-full' !== ( $GLOBALS['meta'][10]['_wp_page_template'] ?? null ) ) { $fail( '_wp_page_template must be page-full.' ); }
$out = CloseHub_Content_Abilities::get_post( [ 'post_id' => 10 ] );
if ( 'page-full' !== ( $out['template'] ?? null ) ) { $fail( 'get-post must return the assigned template: ' . json_encode( $out ) ); }

// 3. An unknown slug is rejected with the valid list, and nothing is written (title included).
$updates = $GLOBALS['updates'];
$out     = CloseHub_Content_Abilities::update_post( [ 'post_id' => 10, 'template' => 'page-missing', 'title' => 'Changed' ] );
$expect( $out, 'closehub_invalid_template', 'an unknown template' );
if ( [ 'page-full', 'page-no-title' ] !== ( $out->data['valid_templates'] ?? null ) || ! str_contains( $out->message, 'page-full, page-no-title' ) ) { $fail( 'The error must list the valid templates: ' . json_encode( $out ) ); }
if ( 400 !== ( $out->data['status'] ?? null ) ) { $fail( 'An unknown template is a 400.' ); }
if ( $updates !== $GLOBALS['updates'] || 'Page' !== $GLOBALS['posts'][10]->post_title || 'page-full' !== $GLOBALS['meta'][10]['_wp_page_template'] ) { $fail( 'A rejected template must not touch the post.' ); }

// Templates are per post type: a page template is not valid on a post, and vice versa.
$expect( CloseHub_Content_Abilities::update_post( [ 'post_id' => 11, 'template' => 'page-full' ] ), 'closehub_invalid_template', 'a page template on a post' );
$out = CloseHub_Content_Abilities::update_post( [ 'post_id' => 11, 'template' => 'single-wide' ] );
if ( is_wp_error( $out ) || 'single-wide' !== $out['template'] ) { $fail( 'A post template must be assignable to a post: ' . json_encode( $out ) ); }

// A post type without templates only accepts default.
$add_post( 12, 'product' );
$out = CloseHub_Content_Abilities::update_post( [ 'post_id' => 12, 'template' => 'page-full' ] );
$expect( $out, 'closehub_invalid_template', 'a template on a type without templates' );
if ( [] !== $out->data['valid_templates'] ) { $fail( 'A type without templates has no valid templates.' ); }
$expect( CloseHub_Content_Abilities::update_post( [ 'post_id' => 10, 'template' => [ 'page-full' ] ] ), 'closehub_invalid_template', 'a non-string template' );

// 4. Back to default with "default" and with "": the meta is removed and both abilities say "default".
foreach ( [ 'default', '' ] as $reset ) {
	CloseHub_Content_Abilities::update_post( [ 'post_id' => 10, 'template' => 'page-no-title' ] );
	$out = CloseHub_Content_Abilities::update_post( [ 'post_id' => 10, 'template' => $reset ] );
	if ( is_wp_error( $out ) || 'default' !== $out['template'] ) { $fail( "template=\"{$reset}\" must reset to default: " . json_encode( $out ) ); }
	if ( isset( $GLOBALS['meta'][10]['_wp_page_template'] ) ) { $fail( "template=\"{$reset}\" must remove _wp_page_template." ); }
	if ( 'default' !== CloseHub_Content_Abilities::get_post( [ 'post_id' => 10 ] )['template'] ) { $fail( 'get-post must return default after a reset.' ); }
}

// 5. Without template, update-post leaves the assigned template alone.
CloseHub_Content_Abilities::update_post( [ 'post_id' => 10, 'template' => 'page-full' ] );
$out = CloseHub_Content_Abilities::update_post( [ 'post_id' => 10, 'title' => 'New title' ] );
if ( 'page-full' !== $out['template'] || 'New title' !== $GLOBALS['posts'][10]->post_title ) { $fail( 'An update without template must keep it: ' . json_encode( $out ) ); }

// 6. Same permission as any edit: edit_post on that ID, no publish_posts needed.
$GLOBALS['caps']['publish_posts'] = false;
if ( ! CloseHub_Content_Abilities::can_edit_post( [ 'post_id' => 10, 'template' => 'page-full' ] ) ) { $fail( 'Changing the template needs only edit_post.' ); }
$GLOBALS['caps']['edit_post'] = false;
if ( CloseHub_Content_Abilities::can_edit_post( [ 'post_id' => 10, 'template' => 'page-full' ] ) ) { $fail( 'Changing the template must need edit_post.' ); }
$expect( CloseHub_Content_Abilities::update_post( [ 'post_id' => 10, 'template' => 'default' ] ), 'closehub_forbidden', 'a template change without edit_post' );
if ( 'page-full' !== $GLOBALS['meta'][10]['_wp_page_template'] ) { $fail( 'A forbidden call must not change the template.' ); }

echo "Post template checks passed.\n";
