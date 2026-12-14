<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-translatepress.php';

class CloseHub_Content_Abilities {
	private const MCP_TOOL_ABILITIES = [
		'closehub/list-posts',
		'closehub/get-post',
		'closehub/create-post',
		'closehub/update-post',
		'closehub/upload-media',
		'closehub/update-post-slug',
		'closehub/replace-gutenberg-block',
		'closehub/trash-post',
		'closehub/link-translations',
		'closehub/unlink-translation',
		'closehub/get-order-summary',
	];

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', [ self::class, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ self::class, 'register_abilities' ] );
		add_filter( 'mcp_adapter_default_server_config', [ self::class, 'add_tools_to_default_server' ] );
	}

	/** Add CloseHub content abilities as direct tools on the default MCP server. */
	public static function add_tools_to_default_server( array $config ): array {
		$config['tools'] = array_values( array_unique( array_merge( $config['tools'] ?? [], self::MCP_TOOL_ABILITIES ) ) );
		return $config;
	}

	public static function register_category(): void {
		wp_register_ability_category( 'closehub-content', [
			'label'       => 'CloseHub Content',
			'description' => 'Manage WordPress posts connected to CloseHub.',
		] );

		wp_register_ability_category( 'closehub-commerce', [
			'label'       => 'CloseHub Commerce',
			'description' => 'Read WooCommerce sales data connected to CloseHub.',
		] );
	}

	public static function register_abilities(): void {
		self::ability( 'closehub/list-posts', 'List posts', 'List or search posts, or another post type such as "page" or "product", with status, language, and pagination filters.', [ self::class, 'list_posts' ], [ self::class, 'can_edit_posts' ], true, true, [
			'status' => [ 'type' => 'string' ], 'search' => [ 'type' => 'string' ], 'language' => [ 'type' => 'string' ], 'page' => [ 'type' => 'integer', 'default' => 1 ], 'per_page' => [ 'type' => 'integer', 'default' => 20 ], 'post_type' => [ 'type' => 'string', 'default' => 'post' ],
			'missing_translation' => [ 'type' => 'string', 'description' => 'WPML language code. Only return posts whose translation group has no post in that language (requires WPML). Each post also returns its translations.' ],
		] );
		self::ability( 'closehub/get-post', 'Get post', 'Get one post, page, product, or other supported content item and its CloseHub-managed metadata, including its page template slug (template, "default" when none is assigned).', [ self::class, 'get_post' ], [ self::class, 'can_edit_post' ], true, true, [ 'post_id' => [ 'type' => 'integer' ] ], [ 'post_id' ], false, 'closehub-content', self::post_output_schema() );
		self::ability( 'closehub/create-post', 'Create post', 'Create a post as a draft unless another valid status is supplied. To schedule it, send status=future and a future date (site local time, Y-m-d\\TH:i:s). Pass post_type to create a page, product, or other registered content type instead of a post. With WPML, pass language to create it in that language; add translation_of (the original post ID) to also link it as a translation of that post, or omit it to keep it unlinked. To copy an existing post into another language use duplicate-post.', [ self::class, 'create_post' ], [ self::class, 'can_create_post' ], false, false, self::post_fields( true ), [ 'title', 'content' ] );
		self::ability( 'closehub/update-post', 'Update post', 'Update an existing post, page, product, or other supported content item and its CloseHub metadata. To schedule it, send status=future and a future date (site local time, Y-m-d\\TH:i:s); status=draft on a scheduled post unschedules it. The response returns the final status, date and date_gmt. To change the page template (pages and other post types that support templates), send template with a slug from the active theme (e.g. page-full); template="default" or "" goes back to the default template. An unknown slug returns an error with the valid templates and changes nothing.', [ self::class, 'update_post' ], [ self::class, 'can_edit_post' ], false, false, self::post_fields( false ) + [ 'template' => [ 'type' => 'string', 'description' => 'Page template slug from the active theme, as listed by get_page_templates() for this post type (classic templates and theme.json customTemplates). "default" or "" removes the assigned template.' ] ], [ 'post_id' ], false, 'closehub-content', self::post_output_schema() );
		self::ability( 'closehub/upload-media', 'Upload image', 'Upload one image to the Media Library. Use its returned URL as featured_image_url when creating or updating content.', [ self::class, 'upload_media' ], [ self::class, 'can_upload_media' ], false, false, [
			'filename'    => [ 'type' => 'string' ],
			'data_base64' => [ 'type' => 'string' ],
			'alt_text'    => [ 'type' => 'string' ],
		], [ 'filename', 'data_base64' ] );
		self::ability( 'closehub/update-post-slug', 'Update post slug', 'Update the URL slug of one post, page, product, or other supported content item. WordPress normalizes the slug and adds a suffix when needed to keep it unique.', [ self::class, 'update_post_slug' ], [ self::class, 'can_edit_post' ], false, true, [
			'post_id' => [ 'type' => 'integer' ],
			'slug'    => [ 'type' => 'string' ],
		], [ 'post_id', 'slug' ], true );
		self::ability( 'closehub/replace-gutenberg-block', 'Replace Gutenberg block', 'Replace one Gutenberg block at an exact block path after confirming the post content version and existing block type.', [ self::class, 'replace_gutenberg_block' ], [ self::class, 'can_edit_post' ], false, true, [
			'post_id'             => [ 'type' => 'integer' ],
			'block_path'          => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
			'expected_block_name' => [ 'type' => 'string' ],
			'expected_content_hash' => [ 'type' => 'string' ],
			'block'               => [ 'type' => 'string' ],
			], [ 'post_id', 'block_path', 'expected_block_name', 'expected_content_hash', 'block' ], true );
		self::ability( 'closehub/trash-post', 'Trash post', 'Send an existing post, page, product, or other supported content item to the WordPress trash without permanently deleting it.', [ self::class, 'trash_post' ], [ self::class, 'can_delete_post' ], false, true, [ 'post_id' => [ 'type' => 'integer' ] ], [ 'post_id' ], true );
		self::ability( 'closehub/link-translations', 'Link translations', 'Link two EXISTING posts as WPML translations of each other without creating or editing content. post_id is attached to the translation group of translation_of (the original), in the given language. Rejects a language mismatch, different post types, or an existing translation in that language unless force is true. force is destructive: it detaches the existing translation and can move a post that is the source of others. Use dry_run=true first to see the current group, target group and what would be detached, without changing anything. Writes WPML icl_translations only; it does not create a WPML Translation Management status record. Purges the page cache of the affected posts.', [ self::class, 'link_translations' ], [ self::class, 'can_link_translations' ], false, true, [
			'post_id'        => [ 'type' => 'integer', 'description' => 'Existing post to attach as the translation.' ],
			'translation_of' => [ 'type' => 'integer', 'description' => 'Existing original (source language) post.' ],
			'language'       => [ 'type' => 'string', 'description' => 'WPML language code post_id is in.' ],
			'force'          => [ 'type' => 'boolean', 'default' => false, 'description' => 'DESTRUCTIVE. Detach an existing translation in that language, and allow moving a post that is the source of other translations.' ],
			'dry_run'        => [ 'type' => 'boolean', 'default' => false, 'description' => 'Return what would change (groups, detached post, requires_force) without writing.' ],
			'clear_cache'    => [ 'type' => 'boolean', 'default' => true ],
		], [ 'post_id', 'translation_of', 'language' ], true );
		self::ability( 'closehub/unlink-translation', 'Unlink translation', 'Split a WPML translation off its translation group into a group of its own without touching content. The original post of a group cannot be unlinked while it has translations.', [ self::class, 'unlink_translation' ], [ self::class, 'can_edit_post' ], false, true, [
			'post_id'     => [ 'type' => 'integer' ],
			'clear_cache' => [ 'type' => 'boolean', 'default' => true ],
		], [ 'post_id' ] );
		self::ability( 'closehub/get-order-summary', 'Get WooCommerce order summary', 'Get order count, total sales, average order value, and orders for a date range.', [ self::class, 'get_order_summary' ], [ self::class, 'can_manage_woocommerce' ], true, true, [ 'after' => [ 'type' => 'string' ], 'before' => [ 'type' => 'string' ], 'status' => [ 'type' => 'string', 'default' => 'completed,processing' ] ], [ 'after', 'before' ], false, 'closehub-commerce' );
	}

	private static function ability( string $id, string $label, string $description, array $execute, array $permission, bool $readonly, bool $idempotent, array $properties, array $required = [], bool $destructive = false, string $category = 'closehub-content', array $output_schema = [] ): void {
		wp_register_ability( $id, [
			'label' => $label, 'description' => CloseHub_Network::description( $id, $description ), 'category' => $category,
			'input_schema' => [ 'type' => 'object', 'properties' => CloseHub_Network::input_properties( $id, $properties ), 'required' => CloseHub_Network::required( $id, $required ) ],
			'execute_callback' => CloseHub_Network::execute( $id, $execute, $permission ), 'permission_callback' => CloseHub_Network::permission( $id, $permission ),
			'meta' => [ 'show_in_rest' => true, 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => $readonly, 'destructive' => $destructive, 'idempotent' => $idempotent ] ],
		] + ( $output_schema ? [ 'output_schema' => $output_schema ] : [] ) );
	}

	/** Output of get-post/update-post: only the template field is described; the other fields stay open. */
	private static function post_output_schema(): array {
		return [ 'type' => 'object', 'properties' => [ 'template' => [ 'type' => 'string', 'description' => 'Assigned page template slug, or "default" when none is assigned.' ] ] ];
	}

	private static function post_fields( bool $creating ): array {
		$fields = [ 'post_id' => [ 'type' => 'integer' ], 'title' => [ 'type' => 'string' ], 'content' => [ 'type' => 'string' ], 'excerpt' => [ 'type' => 'string' ], 'parent_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'Parent post ID for hierarchical post types such as page. Use 0 to move to the top level.' ], 'status' => [ 'type' => 'string', 'enum' => [ 'draft', 'publish', 'pending', 'future' ], 'description' => 'Post status. To schedule, send status=future and a future date in the site local time.' ], 'date' => [ 'type' => 'string', 'description' => 'Publish date in the site local time, format Y-m-d\\TH:i:s (e.g. 2026-12-22T09:00:00). To schedule, send status=future and a future date. Use status=draft on a scheduled post to unschedule it (the date is kept).' ], 'date_gmt' => [ 'type' => 'string', 'description' => 'Same date in UTC, format Y-m-d\\TH:i:s. If both date and date_gmt are sent, date_gmt wins.' ], 'categories' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ], 'featured_image_url' => [ 'type' => 'string' ], 'seo_title' => [ 'type' => 'string' ], 'seo_description' => [ 'type' => 'string' ], 'seo_focus_keyword' => [ 'type' => 'string' ] ];
		if ( $creating ) { $fields['status']['default'] = 'draft'; $fields['post_type'] = [ 'type' => 'string', 'default' => 'post' ]; $fields['language'] = [ 'type' => 'string' ]; $fields['translation_of'] = [ 'type' => 'integer' ]; unset( $fields['post_id'] ); }
		return $fields;
	}

	public static function can_edit_posts( $input ): bool { return self::type_cap( $input['post_type'] ?? 'post', 'edit_posts' ); }
	public static function can_create_post( $input ): bool { return self::type_cap( $input['post_type'] ?? 'post', 'create_posts' ) && ( ! in_array( $input['status'] ?? 'draft', [ 'publish', 'future' ], true ) || self::type_cap( $input['post_type'] ?? 'post', 'publish_posts' ) ); }
	public static function can_edit_post( $input ): bool {
		$post_id = absint( $input['post_id'] ?? 0 );
		$status  = $input['status'] ?? '';
		// Moving the date of a post that is already scheduled or live is a publishing action too.
		$current = ( isset( $input['date'] ) || isset( $input['date_gmt'] ) ) ? get_post_status( $post_id ) : '';
		$needs   = in_array( $status, [ 'publish', 'future' ], true ) || in_array( $current, [ 'publish', 'future' ], true );
		return current_user_can( 'edit_post', $post_id ) && ( ! $needs || self::type_cap( get_post_type( $post_id ) ?: 'post', 'publish_posts' ) );
	}
	public static function can_link_translations( $input ): bool {
		$post_id        = absint( $input['post_id'] ?? 0 );
		$translation_of = absint( $input['translation_of'] ?? 0 );
		if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'edit_post', $translation_of ) ) {
			return false;
		}
		// force=true detaches or moves other posts: the caller must be allowed to edit each of them too.
		if ( ! empty( $input['force'] ) ) {
			foreach ( CloseHub_WPML::forced_link_collateral( $post_id, $translation_of, sanitize_key( $input['language'] ?? '' ) ) as $other_id ) {
				if ( ! current_user_can( 'edit_post', $other_id ) ) {
					return false;
				}
			}
		}
		return true;
	}
	public static function can_delete_post( $input ): bool { return current_user_can( 'delete_post', absint( $input['post_id'] ?? 0 ) ); }
	public static function can_manage_woocommerce(): bool { return current_user_can( 'manage_woocommerce' ); }
	public static function can_upload_media(): bool { return current_user_can( 'upload_files' ); }

	/** Check a post type's own meta capability (e.g. 'publish_products' for a product) instead of assuming 'post'. */
	private static function type_cap( string $post_type, string $cap ): bool {
		$post_type_object = get_post_type_object( $post_type );
		return null !== $post_type_object && current_user_can( $post_type_object->cap->{$cap} ?? $cap );
	}

	public static function list_posts( $input ): array|WP_Error {
		$input = is_array( $input ) ? $input : [];
		$post_type = sanitize_key( $input['post_type'] ?? 'post' );
		if ( ! CloseHub_REST_API::post_type_allowed( $post_type ) ) {
			return new WP_Error( 'closehub_post_type_not_allowed', sprintf( 'The "%s" post type is not available.', $post_type ), [ 'status' => 400 ] );
		}
		$page = max( 1, absint( $input['page'] ?? 1 ) );
		$args = [ 'post_type' => $post_type, 'post_status' => $input['status'] ?? 'publish', 'perm' => 'readable', 's' => sanitize_text_field( $input['search'] ?? '' ), 'paged' => $page, 'posts_per_page' => min( 100, max( 1, absint( $input['per_page'] ?? 20 ) ) ) ];
		if ( ! empty( $input['language'] ) ) { $args['lang'] = sanitize_key( $input['language'] ); }
		// Validate before switching WPML's language, so an early return never leaves it switched.
		$missing = sanitize_key( $input['missing_translation'] ?? '' );
		if ( $missing && ! has_filter( 'wpml_active_languages' ) ) { return CloseHub_WPML::unavailable( 'filter by missing_translation' ); }
		$previous_language = null;
		if ( ! empty( $input['language'] ) && has_filter( 'wpml_current_language' ) ) {
			$previous_language = apply_filters( 'wpml_current_language', null );
			do_action( 'wpml_switch_language', sanitize_key( $input['language'] ) ); // WPML filters queries by its current language, not by a "lang" argument. "all" is valid.
		}
		if ( $missing ) {
			$missing_filter = static function ( string $where ) use ( $missing ): string {
				global $wpdb;
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return $where . $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}icl_translations mt1 JOIN {$wpdb->prefix}icl_translations mt2 ON mt1.trid = mt2.trid WHERE mt1.element_id = {$wpdb->posts}.ID AND mt1.element_type = CONCAT( 'post_', {$wpdb->posts}.post_type ) AND mt2.language_code = %s AND mt2.element_id IS NOT NULL )", $missing );
			};
			add_filter( 'posts_where', $missing_filter );
			$args['suppress_filters'] = false;
		}
		$query = new WP_Query( $args );
		if ( isset( $missing_filter ) ) { remove_filter( 'posts_where', $missing_filter ); }
		if ( null !== $previous_language ) { do_action( 'wpml_switch_language', $previous_language ); }
		CloseHub_WPML::prefetch( $query->posts );
		return [ 'posts' => array_map( [ self::class, 'post_data' ], $query->posts ), 'page' => $page, 'total' => (int) $query->found_posts, 'total_pages' => (int) $query->max_num_pages ];
	}

	public static function get_post( $input ): array|WP_Error {
		$post = get_post( absint( $input['post_id'] ?? 0 ) );
		return $post && CloseHub_REST_API::post_type_allowed( $post->post_type ) && ! post_password_required( $post ) ? self::post_data( $post, true ) : new WP_Error( 'closehub_post_not_found', 'Post not found.', [ 'status' => 404 ] );
	}

	public static function create_post( $input ): array|WP_Error {
		$input = is_array( $input ) ? $input : [];
		if ( ! empty( $input['post_id'] ) ) {
			return new WP_Error( 'closehub_create_post_id_unsupported', 'create-post always creates a new post and does not accept post_id. Use update-post to edit an existing post, or link-translations to link existing posts as translations.', [ 'status' => 400 ] );
		}
		$post_type = sanitize_key( $input['post_type'] ?? 'post' );
		if ( ! CloseHub_REST_API::post_type_allowed( $post_type ) ) {
			return new WP_Error( 'closehub_post_type_not_allowed', sprintf( 'The "%s" post type is not available.', $post_type ), [ 'status' => 400 ] );
		}
		$forbidden = self::forbidden_new_categories( $input['categories'] ?? [], $post_type );
		if ( $forbidden ) { return $forbidden; }
		$request = self::request( 'POST', '/closehub/v1/posts', $input );
		$request->set_param( 'post_type', $post_type );
		if ( ! $request->get_param( 'status' ) ) { $request->set_param( 'status', 'draft' ); }
		$permission_input = $input;
		$permission_input['post_type'] = $post_type;
		$permission_input['status']    = $request->get_param( 'status' );
		return ( new CloseHub_REST_API() )->create_post_for_mcp( $request, fn() => self::can_create_post( $permission_input ) );
	}

	public static function link_translations( $input ): array|WP_Error {
		$input          = is_array( $input ) ? $input : [];
		$post_id        = absint( $input['post_id'] ?? 0 );
		$translation_of = absint( $input['translation_of'] ?? 0 );
		foreach ( [ $post_id, $translation_of ] as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! CloseHub_REST_API::post_type_allowed( $post->post_type ) ) {
				return new WP_Error( 'closehub_post_not_found', 'Post not found.', [ 'status' => 404 ] );
			}
		}
		$result = CloseHub_WPML::link( $post_id, $translation_of, sanitize_key( $input['language'] ?? '' ), ! empty( $input['force'] ), ! empty( $input['dry_run'] ) );
		if ( ! is_wp_error( $result ) && ! empty( $result['dry_run'] ) ) { return $result; }
		return is_wp_error( $result ) ? $result : self::finish_translation_change( $result, $input );
	}

	public static function unlink_translation( $input ): array|WP_Error {
		$input   = is_array( $input ) ? $input : [];
		$post_id = absint( $input['post_id'] ?? 0 );
		$post    = get_post( $post_id );
		if ( ! $post || ! CloseHub_REST_API::post_type_allowed( $post->post_type ) ) {
			return new WP_Error( 'closehub_post_not_found', 'Post not found.', [ 'status' => 404 ] );
		}
		$result = CloseHub_WPML::unlink( $post_id );
		return is_wp_error( $result ) ? $result : self::finish_translation_change( $result, $input );
	}

	/** Linking changes hreflang and language switchers on every post of both groups, so purge them (opt out with clear_cache=false). */
	public static function finish_translation_change( array $result, array $input ): array {
		$ids = $result['affected_post_ids'];
		unset( $result['affected_post_ids'] );
		if ( ( $input['clear_cache'] ?? true ) && ( $result['changed'] ?? true ) ) {
			$cache = CloseHub_Site_Abilities::clear_cache( [ 'scope' => 'posts', 'post_ids' => $ids ] );
			$result['cache'] = is_wp_error( $cache ) ? [ 'cleared' => false, 'reason' => $cache->get_error_message() ] : $cache;
		}
		return $result;
	}

	public static function update_post( $input ): array|WP_Error {
		$input = is_array( $input ) ? $input : [];
		$post_id = absint( $input['post_id'] ?? 0 );
		$post = get_post( $post_id );
		if ( ! $post || ! CloseHub_REST_API::post_type_allowed( $post->post_type ) ) {
			return new WP_Error( 'closehub_post_not_found', 'Post not found.', [ 'status' => 404 ] );
		}
		$forbidden = self::forbidden_new_categories( $input['categories'] ?? [], $post->post_type );
		if ( $forbidden ) { return $forbidden; }
		$request = self::request( 'PUT', '/closehub/v1/posts/' . $post_id, $input );
		$request->set_param( 'id', $post_id );
		return ( new CloseHub_REST_API() )->update_post_for_mcp( $request, fn() => self::can_edit_post( $input ) );
	}

	/** Upload one allowed image from a base64 payload into the Media Library. */
	public static function upload_media( $input ): array|WP_Error {
		$input = is_array( $input ) ? $input : [];

		if ( ! isset( $input['filename'] ) || ! is_string( $input['filename'] ) || '' === $input['filename'] ) {
			return new WP_Error( 'closehub_missing_filename', 'filename is required.', [ 'status' => 400 ] );
		}
		if ( ! isset( $input['data_base64'] ) || ! is_string( $input['data_base64'] ) || '' === $input['data_base64'] ) {
			return new WP_Error( 'closehub_missing_data_base64', 'data_base64 is required.', [ 'status' => 400 ] );
		}

		$filename = sanitize_file_name( $input['filename'] );
		if ( '' === $filename ) {
			return new WP_Error( 'closehub_invalid_filename', 'filename must contain a valid file name.', [ 'status' => 400 ] );
		}

		$contents = base64_decode( $input['data_base64'], true );
		if ( false === $contents || '' === $contents ) {
			return new WP_Error( 'closehub_invalid_data_base64', 'data_base64 must be valid, non-empty base64 data.', [ 'status' => 400 ] );
		}
		$max_size = wp_max_upload_size();
		if ( $max_size <= 0 || strlen( $contents ) > $max_size ) {
			return new WP_Error( 'closehub_invalid_data_base64', 'The decoded image exceeds this site\'s maximum upload size.', [ 'status' => 413 ] );
		}

		$allowed_mimes = get_allowed_mime_types();
		$filetype      = wp_check_filetype( $filename, $allowed_mimes );
		if ( empty( $filetype['type'] ) || ! str_starts_with( $filetype['type'], 'image/' ) ) {
			return new WP_Error( 'closehub_invalid_media_type', 'Only image files allowed by this site may be uploaded.', [ 'status' => 400 ] );
		}

		$upload = wp_upload_bits( $filename, null, $contents );
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'closehub_media_upload_failed', $upload['error'] );
		}

		$image_mime = wp_get_image_mime( $upload['file'] );
		if ( ! $image_mime || ! in_array( $image_mime, $allowed_mimes, true ) || $image_mime !== $filetype['type'] ) {
			wp_delete_file( $upload['file'] );
			return new WP_Error( 'closehub_invalid_media_type', 'The uploaded file is not a permitted image or does not match its filename.', [ 'status' => 400 ] );
		}

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$attachment_id = wp_insert_attachment( [
			'post_mime_type' => $image_mime,
			'post_title'     => sanitize_text_field( pathinfo( $filename, PATHINFO_FILENAME ) ),
			'post_status'    => 'inherit',
		], $upload['file'], 0, true );
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $upload['file'] );
			return $attachment_id;
		}

		$metadata = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
		if ( is_wp_error( $metadata ) || ! is_array( $metadata ) ) {
			if ( ! wp_delete_attachment( $attachment_id, true ) ) {
				return new WP_Error( 'closehub_media_cleanup_failed', 'The image metadata could not be generated and the incomplete attachment could not be removed. Manual cleanup is required.', [ 'status' => 500 ] );
			}
			return is_wp_error( $metadata )
				? $metadata
				: new WP_Error( 'closehub_media_upload_failed', 'The image metadata could not be generated.', [ 'status' => 500 ] );
		}
		if ( ! wp_update_attachment_metadata( $attachment_id, $metadata ) && wp_get_attachment_metadata( $attachment_id ) !== $metadata ) {
			if ( ! wp_delete_attachment( $attachment_id, true ) ) {
				return new WP_Error( 'closehub_media_cleanup_failed', 'The image metadata could not be saved and the incomplete attachment could not be removed. Manual cleanup is required.', [ 'status' => 500 ] );
			}
			return new WP_Error( 'closehub_media_upload_failed', 'The image metadata could not be saved.', [ 'status' => 500 ] );
		}

		if ( isset( $input['alt_text'] ) && is_string( $input['alt_text'] ) && '' !== $input['alt_text'] ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $input['alt_text'] ) );
		}

		return [
			'attachment_id' => $attachment_id,
			'url'           => wp_get_attachment_url( $attachment_id ),
			'mime_type'     => $image_mime,
		];
	}

	/** Update only a post's permalink slug through WordPress's normal unique-slug handling. */
	public static function update_post_slug( $input ): array|WP_Error {
		$input   = is_array( $input ) ? $input : [];
		$post_id = absint( $input['post_id'] ?? 0 );
		$post    = get_post( $post_id );
		if ( ! $post || ! CloseHub_REST_API::post_type_allowed( $post->post_type ) ) {
			return new WP_Error( 'closehub_post_not_found', 'Post not found.', [ 'status' => 404 ] );
		}

		$slug = sanitize_title( (string) ( $input['slug'] ?? '' ) );
		if ( '' === $slug ) {
			return new WP_Error( 'closehub_invalid_post_slug', 'slug must normalize to a non-empty URL slug.', [ 'status' => 400 ] );
		}

		$updated = wp_update_post( [ 'ID' => $post_id, 'post_name' => $slug ], true );
		if ( $updated instanceof WP_Error ) {
			return $updated;
		}
		$post = get_post( $post_id );
		return [ 'post_id' => $post_id, 'slug' => $post->post_name, 'url' => get_permalink( $post_id ) ];
	}

	/**
	 * Replace a single parsed block, rather than asking a client to rewrite an
	 * entire post_content string. block_path is a zero-based path through each
	 * block's innerBlocks array, e.g. [ 2, 0 ] selects the first child of the
	 * third top-level block.
	 */
	public static function replace_gutenberg_block( $input ): array|WP_Error {
		$input   = is_array( $input ) ? $input : [];
		$post_id = absint( $input['post_id'] ?? 0 );
		$post    = get_post( $post_id );
		if ( ! $post || ! CloseHub_REST_API::post_type_allowed( $post->post_type ) ) {
			return new WP_Error( 'closehub_post_not_found', 'Post not found.', [ 'status' => 404 ] );
		}

		$expected_hash = (string) ( $input['expected_content_hash'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected_hash ) ) {
			return new WP_Error( 'closehub_content_changed', 'Post content has changed. Get the post again before replacing a block.', [ 'status' => 409 ] );
		}

		$path = $input['block_path'] ?? [];
		if ( ! is_array( $path ) || [] === $path ) {
			return new WP_Error( 'closehub_invalid_block_path', 'block_path must identify one block.', [ 'status' => 400 ] );
		}
		foreach ( $path as $index ) {
			if ( ! is_int( $index ) && ! ctype_digit( (string) $index ) || (int) $index < 0 ) {
				return new WP_Error( 'closehub_invalid_block_path', 'block_path must contain non-negative indexes.', [ 'status' => 400 ] );
			}
		}
		$path = array_map( 'intval', array_values( $path ) );

		$replacement = parse_blocks( trim( (string) ( $input['block'] ?? '' ) ) );
		if ( 1 !== count( $replacement ) || empty( $replacement[0]['blockName'] ) ) {
			return new WP_Error( 'closehub_invalid_gutenberg_block', 'block must contain exactly one valid Gutenberg block.', [ 'status' => 400 ] );
		}
		$expected_name = self::canonical_block_name( sanitize_text_field( (string) ( $input['expected_block_name'] ?? '' ) ) );
		if ( '' === $expected_name || $expected_name !== $replacement[0]['blockName'] ) {
			return new WP_Error( 'closehub_block_type_mismatch', 'The replacement block must have the expected Gutenberg block type.', [ 'status' => 400 ] );
		}

		if ( ! hash_equals( hash( 'sha256', $post->post_content ), $expected_hash ) ) {
			return new WP_Error( 'closehub_content_changed', 'Post content has changed. Get the post again before replacing a block.', [ 'status' => 409 ] );
		}
		$blocks = self::replace_block_at_path( parse_blocks( $post->post_content ), $path, $replacement[0], $expected_name );
		if ( $blocks instanceof WP_Error ) {
			return $blocks;
		}
		$updated = self::replace_post_content_if_current( $post, $expected_hash, serialize_blocks( $blocks ) );
		if ( $updated instanceof WP_Error ) {
			return $updated;
		}

		return [ 'post_id' => $post_id, 'block_path' => $path, 'block_name' => $expected_name, 'content_hash' => $updated ];
	}

	private static function canonical_block_name( string $block_name ): string {
		return '' === $block_name || str_contains( $block_name, '/' ) ? $block_name : 'core/' . $block_name;
	}
	/**
	 * Lock the row before checking its raw bytes, then use WordPress's normal
	 * update lifecycle while the transaction prevents any other content writer
	 * from changing it. A PHP-level lock cannot coordinate Gutenberg, REST, or
	 * third-party writers that do not opt into it.
	 */
	private static function replace_post_content_if_current( WP_Post $post, string $expected_hash, string $content ): string|WP_Error {
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'closehub_post_update_failed', 'Post could not be updated.', [ 'status' => 500 ] );
		}
		try {
			$current_content = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $post->ID ) );
			if ( ! is_string( $current_content ) || ! hash_equals( hash( 'sha256', $current_content ), $expected_hash ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'closehub_content_changed', 'Post content has changed. Get the post again before replacing a block.', [ 'status' => 409 ] );
			}

			$updated = wp_update_post( [ 'ID' => $post->ID, 'post_content' => wp_slash( $content ) ], true );
			if ( $updated instanceof WP_Error ) {
				$wpdb->query( 'ROLLBACK' );
				return $updated;
			}
			$saved = get_post( $post->ID );
			if ( ! $saved || false === $wpdb->query( 'COMMIT' ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'closehub_post_update_failed', 'Post could not be updated.', [ 'status' => 500 ] );
			}
			return hash( 'sha256', $saved->post_content );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		}
	}

	/** @return array<array<string,mixed>|WP_Error>|WP_Error */
	private static function replace_block_at_path( array $blocks, array $path, array $replacement, string $expected_name ): array|WP_Error {
		$index = array_shift( $path );
		if ( ! isset( $blocks[ $index ] ) ) {
			return new WP_Error( 'closehub_block_not_found', 'No Gutenberg block exists at block_path.', [ 'status' => 404 ] );
		}
		if ( [] === $path ) {
			if ( $expected_name !== ( $blocks[ $index ]['blockName'] ?? '' ) ) {
				return new WP_Error( 'closehub_block_type_mismatch', 'The block at block_path is not the expected Gutenberg block type.', [ 'status' => 409 ] );
			}
			$blocks[ $index ] = $replacement;
			return $blocks;
		}

		$children = self::replace_block_at_path( $blocks[ $index ]['innerBlocks'] ?? [], $path, $replacement, $expected_name );
		if ( $children instanceof WP_Error ) {
			return $children;
		}
		$blocks[ $index ]['innerBlocks'] = $children;
		return $blocks;
	}

	public static function trash_post( $input ): array|WP_Error {
		$post_id = absint( $input['post_id'] ?? 0 );
		$post = get_post( $post_id );
		if ( ! $post || ! CloseHub_REST_API::post_type_allowed( $post->post_type ) ) { return new WP_Error( 'closehub_post_not_found', 'Post not found.', [ 'status' => 404 ] ); }
		if ( defined( 'EMPTY_TRASH_DAYS' ) && 0 === (int) EMPTY_TRASH_DAYS ) { return new WP_Error( 'closehub_trash_disabled', 'WordPress trash is disabled.', [ 'status' => 409 ] ); }
		if ( ! wp_trash_post( $post_id ) ) { return new WP_Error( 'closehub_post_trash_failed', 'Post could not be moved to trash.', [ 'status' => 500 ] ); }
		return [ 'post_id' => $post_id, 'status' => 'trash' ];
	}

	public static function get_order_summary( $input ): array|WP_Error {
		$request = self::request( 'GET', '/closehub/v1/woocommerce/orders', $input );
		if ( ! $request->get_param( 'status' ) ) { $request->set_param( 'status', 'completed,processing' ); }
		return ( new CloseHub_REST_API() )->get_woocommerce_orders_for_mcp( $request );
	}

	private static function request( string $method, string $route, $input ): WP_REST_Request {
		$request = new WP_REST_Request( $method, $route );
		foreach ( is_array( $input ) ? $input : [] as $key => $value ) {
			$request->set_param( (string) $key, $value );
		}
		return $request;
	}

	/**
	 * CloseHub_REST_API::save_post_metadata() creates any category name that
	 * doesn't already exist without its own capability check — correct for
	 * the plain API-key-authenticated /posts route, which runs with no
	 * current WordPress user and where the key itself is the authorization.
	 * An MCP ability call is authenticated as a real WordPress user, though,
	 * so it must not let a caller without manage_categories create new
	 * taxonomy terms just by naming one that doesn't exist yet.
	 */
	private static function forbidden_new_categories( $categories, string $post_type = 'post' ): ?WP_Error {
		$categories = (array) $categories;
		if ( ! $categories ) { return null; }
		if ( ! is_object_in_taxonomy( $post_type, 'category' ) ) {
			return new WP_Error( 'closehub_categories_not_supported', sprintf( 'The "%s" post type does not support categories.', $post_type ), [ 'status' => 400 ] );
		}
		if ( current_user_can( 'manage_categories' ) ) { return null; }
		foreach ( $categories as $category ) {
			if ( ! term_exists( sanitize_text_field( (string) $category ), 'category' ) ) {
				return new WP_Error( 'closehub_category_forbidden', 'You cannot create categories.', [ 'status' => 403 ] );
			}
		}
		return null;
	}

	private static function post_data( WP_Post $post, bool $full = false ): array {
		$data = [ 'post_id' => $post->ID, 'post_type' => $post->post_type, 'title' => $post->post_title, 'status' => $post->post_status, 'url' => get_permalink( $post ), 'edit_url' => get_edit_post_link( $post->ID, 'raw' ), 'date' => $post->post_date, 'date_gmt' => '0000-00-00 00:00:00' === $post->post_date_gmt ? null : $post->post_date_gmt ] + ( is_post_type_hierarchical( $post->post_type ) ? [ 'parent_id' => (int) $post->post_parent ] : [] ) + CloseHub_WPML::details( $post->ID ) + CloseHub_TranslatePress::details( $post->ID );
		$translations = CloseHub_WPML::translations( $post->ID );
		if ( $translations ) { $data['translations'] = $translations; }
		if ( $full ) {
			$categories = is_object_in_taxonomy( $post->post_type, 'category' ) ? wp_get_post_categories( $post->ID, [ 'fields' => 'names' ] ) : [];
			$data += [ 'content' => $post->post_content, 'content_hash' => hash( 'sha256', $post->post_content ), 'excerpt' => $post->post_excerpt, 'categories' => $categories, 'template' => CloseHub_REST_API::template_slug( $post->ID ) ] + CloseHub_REST_API::cms_metadata( $post->ID );
			if ( in_array( $post->post_type, [ 'product', 'product_variation' ], true ) && function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $post->ID );
				if ( $product ) { $data['backorders'] = (string) $product->get_backorders(); }
			}
		}
		return $data;
	}
}
