<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-translatepress.php';

class CloseHub_REST_API {

	const NAMESPACE = 'closehub/v1';

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes(): void {
		// ── Posts ──────────────────────────────────────────────────────────────
		register_rest_route( self::NAMESPACE, '/posts', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'create_post' ],
			'permission_callback' => [ $this, 'check_api_key' ],
			'args'                => [
				'title'   => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'content' => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'wp_kses_post' ],
				'excerpt' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ],
				'parent_id' => [ 'required' => false, 'type' => 'integer', 'minimum' => 0 ],
				'featured_image_url' => [
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'esc_url_raw',
					'validate_callback' => static fn( $v ) => empty( $v ) || (bool) wp_http_validate_url( $v ),
				],
				'seo_title'         => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'seo_description'   => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ],
				'seo_focus_keyword' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'categories'        => [
					'required' => false,
					'type'     => 'array',
					'items'    => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
					'default'  => [],
				],
				'date'     => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'description' => 'Publish date in the site local time, Y-m-d\\TH:i:s.' ],
				'date_gmt' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'description' => 'Publish date in UTC, Y-m-d\\TH:i:s. Wins over date.' ],
				'status'  => [
					'required'          => false,
					'type'              => 'string',
					'default'           => 'publish',
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => static fn( $v ) => in_array( $v, [ 'publish', 'draft', 'pending', 'future' ], true ),
				],
				'post_type' => [
					'required'          => false,
					'type'              => 'string',
					'default'           => 'post',
					'sanitize_callback' => 'sanitize_key',
				],
				'language' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ],
				'translation_of' => [ 'required' => false, 'type' => 'integer', 'sanitize_callback' => 'absint' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/posts/(?P<id>\d+)', [
			'methods'             => 'PUT',
			'callback'            => [ $this, 'update_post' ],
			'permission_callback' => [ $this, 'check_api_key' ],
			'args'                => [
				'id'      => [ 'required' => true, 'type' => 'integer', 'validate_callback' => static fn( $v ) => is_numeric( $v ) ],
				'title'   => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'content' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'wp_kses_post' ],
				'excerpt' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ],
				'parent_id' => [ 'required' => false, 'type' => 'integer', 'minimum' => 0 ],
				'featured_image_url' => [
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'esc_url_raw',
					'validate_callback' => static fn( $v ) => empty( $v ) || (bool) wp_http_validate_url( $v ),
				],
				'seo_title'         => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'seo_description'   => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ],
				'seo_focus_keyword' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'categories'        => [
					'required' => false,
					'type'     => 'array',
					'items'    => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				],
				'date'     => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'description' => 'Publish date in the site local time, Y-m-d\\TH:i:s.' ],
				'date_gmt' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'description' => 'Publish date in UTC, Y-m-d\\TH:i:s. Wins over date.' ],
				'template' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'description' => 'Page template slug from the active theme; "default" or "" removes it.' ],
				'status'  => [
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => static fn( $v ) => in_array( $v, [ 'publish', 'draft', 'pending', 'future' ], true ),
				],
			],
		] );

		// ── WooCommerce ────────────────────────────────────────────────────────
		register_rest_route( self::NAMESPACE, '/woocommerce/orders', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'get_woocommerce_orders' ],
			'permission_callback' => [ $this, 'check_api_key' ],
			'args'                => [
				'after'  => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'before' => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'status' => [ 'required' => false, 'type' => 'string', 'default' => 'completed,processing', 'sanitize_callback' => 'sanitize_text_field' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/woocommerce/store-stats', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'get_woocommerce_store_stats' ],
			'permission_callback' => [ $this, 'check_api_key' ],
			'args'                => [
				'after'  => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'before' => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'top'    => [ 'required' => false, 'type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 50 ],
			],
		] );

		// ── Gravity Forms ──────────────────────────────────────────────────────
		register_rest_route( self::NAMESPACE, '/gravity-forms/forms', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'list_forms' ],
			'permission_callback' => [ $this, 'check_api_key' ],
		] );

		register_rest_route( self::NAMESPACE, '/gravity-forms/forms/(?P<id>\d+)', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'get_form' ],
			'permission_callback' => [ $this, 'check_api_key' ],
			'args'                => [
				'id' => [ 'required' => true, 'type' => 'integer', 'validate_callback' => static fn( $v ) => is_numeric( $v ) ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/gravity-forms/forms/(?P<id>\d+)/entries', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'get_form_entries' ],
			'permission_callback' => [ $this, 'check_api_key' ],
			'args'                => [
				'id'     => [ 'required' => true, 'type' => 'integer' ],
				'after'  => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'before' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
			],
		] );

		// ── Easy License Manager ───────────────────────────────────────────────
		register_rest_route( self::NAMESPACE, '/elm-releases', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'create_elm_release' ],
			'permission_callback' => [ $this, 'check_api_key' ],
			'args'                => [
				'product_id'  => [ 'required' => false, 'type' => 'integer', 'validate_callback' => static fn( $v ) => is_numeric( $v ) ],
				'product_sku' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'version'     => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'changelog'   => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'wp_kses_post' ],
				'zip_url'     => [
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => [ $this, 'sanitize_download_path' ],
					'validate_callback' => static fn( $v ) => '' !== trim( (string) $v ),
				],
				'tested'         => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'requires'       => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'requires_php'   => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'upgrade_notice' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'wp_kses_post' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/elm-releases/(?P<id>\d+)', [
			'methods'             => 'PUT',
			'callback'            => [ $this, 'update_elm_release' ],
			'permission_callback' => [ $this, 'check_api_key' ],
			'args'                => [
				'id'             => [ 'required' => true, 'type' => 'integer', 'validate_callback' => static fn( $v ) => is_numeric( $v ) ],
				'version'        => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'changelog'      => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'wp_kses_post' ],
				'zip_url'        => [
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => [ $this, 'sanitize_download_path' ],
					'validate_callback' => static fn( $v ) => null === $v || '' !== trim( (string) $v ),
				],
				'tested'         => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'requires'       => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'requires_php'   => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
				'upgrade_notice' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'wp_kses_post' ],
			],
		] );

		// ── Ping / verify connection ───────────────────────────────────────────
		register_rest_route( self::NAMESPACE, '/ping', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'ping' ],
			'permission_callback' => [ $this, 'check_api_key' ],
		] );
	}

	// ── Sanitizers ─────────────────────────────────────────────────────────────

	/**
	 * Sanitizes a zip_url value for elm-releases. sanitize_text_field()
	 * strips every %XX percent-encoded sequence (see _sanitize_text_fields()
	 * in wp-includes/formatting.php), which would corrupt a signed URL or a
	 * path containing an encoded character. This value is only ever stored
	 * as a WooCommerce download file path/URL and passed to basename() — it
	 * is never rendered as HTML — so only control characters and surrounding
	 * whitespace need stripping.
	 */
	public function sanitize_download_path( $value ): string {
		$value = (string) $value;
		$value = preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
		return trim( $value );
	}

	// ── Permission callback ────────────────────────────────────────────────────

	public function check_api_key( WP_REST_Request $request ): bool|WP_Error {
		$key = $request->get_header( 'X-CloseHub-Key' );
		if ( ! $key ) {
			$key = $request->get_param( 'closehub_key' );
		}
		if ( ! $key || ! CloseHub_API_Key::verify( (string) $key ) ) {
			return new WP_Error( 'closehub_unauthorized', 'Invalid or missing API key.', [ 'status' => 401 ] ); // phpcs:ignore
		}
		return true;
	}

	// ── Network helper ─────────────────────────────────────────────────────────

	/**
	 * On a multisite network, run a callback on every site and collect the
	 * results instead of the callback's single-site return value. Each entry
	 * always contains 'site_id' and 'url'. If $key is given, the callback's
	 * return value is nested under that key (needed when the value is itself
	 * a list, e.g. Gravity Forms); otherwise it is merged into the entry. A
	 * WP_Error is added under 'error' instead.
	 */
	private function run_across_network( callable $callback, ?string $key = null, ?callable $permission_callback = null ): array {
		$results = [];

		foreach ( get_sites( [ 'number' => 0 ] ) as $site ) {
			$blog_id = (int) $site->blog_id;
			switch_to_blog( $blog_id );

			$entry = [
				'site_id' => $blog_id,
				'url'     => get_site_url(),
			];

			if ( null !== $permission_callback && ! $permission_callback() ) {
				$data = new WP_Error( 'closehub_forbidden', 'You do not have permission to perform this action on this site.', [ 'status' => 403 ] );
			} else {
				$data = $callback();
			}
			if ( is_wp_error( $data ) ) {
				$entry['error'] = $data->get_error_message();
			} elseif ( null !== $key ) {
				$entry[ $key ] = $data;
			} else {
				$entry += $data;
			}

			restore_current_blog();
			$results[] = $entry;
		}

		return $results;
	}

	/**
	 * Wrap a data builder so it runs once on the current site, or across
	 * every site in the network (aggregated under 'sites') when multisite.
	 */
	private function respond( callable $data_builder, ?string $network_key = null ): WP_REST_Response|WP_Error {
		$result = $this->run( $data_builder, $network_key );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( $result );
	}

	/**
	 * Same network fan-out as respond(), but returns the plain array/WP_Error
	 * shape a caller outside the REST response cycle needs — e.g. an MCP
	 * ability's execute_callback, which never sees a WP_REST_Response.
	 */
	public function run( callable $data_builder, ?string $network_key = null, ?callable $permission_callback = null ): array|WP_Error {
		if ( is_multisite() ) {
			return [ 'sites' => $this->run_across_network( $data_builder, $network_key, $permission_callback ) ];
		}

		if ( null !== $permission_callback && ! $permission_callback() ) {
			return new WP_Error( 'closehub_forbidden', 'You do not have permission to perform this action.', [ 'status' => 403 ] );
		}

		return $data_builder();
	}

	// ── Route callbacks ────────────────────────────────────────────────────────

	public function ping(): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->get_ping_data() );
	}

	public function create_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->create_post_data( $request ) );
	}

	public function update_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->update_post_data( $request ) );
	}

	public function get_woocommerce_orders( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->get_woocommerce_orders_data( $request ) );
	}

	public function get_woocommerce_store_stats( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->get_woocommerce_store_stats_data( $request ) );
	}

	public function create_elm_release( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->create_elm_release_data( $request ) );
	}

	public function update_elm_release( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->update_elm_release_data( $request ) );
	}

	// ── MCP-facing wrappers ────────────────────────────────────────────────────
	//
	// CloseHub_Content_Abilities builds a WP_REST_Request and calls these
	// instead of a route callback (an MCP ability's execute_callback never
	// sees a WP_REST_Response to unwrap). The *_data() builders stay private
	// per this repo's REST API convention.
	//
	// CloseHub_Network picks the site(s) an MCP ability runs on and switches to
	// each one, so these wrappers act on the current site only — fanning out
	// again here would repeat the write on every site once per target site.

	/** @return array|WP_Error */
	public function create_post_for_mcp( WP_REST_Request $request, callable $permission_callback ): array|WP_Error {
		return $this->run_on_current_site( fn() => $this->create_post_data( $request ), $permission_callback );
	}

	/** @return array|WP_Error */
	public function update_post_for_mcp( WP_REST_Request $request, callable $permission_callback ): array|WP_Error {
		return $this->run_on_current_site( fn() => $this->update_post_data( $request ), $permission_callback );
	}

	/** @return array|WP_Error */
	public function get_woocommerce_orders_for_mcp( WP_REST_Request $request ): array|WP_Error {
		return $this->run_on_current_site( fn() => $this->get_woocommerce_orders_data( $request ) );
	}

	private function run_on_current_site( callable $data_builder, ?callable $permission_callback = null ): array|WP_Error {
		if ( null !== $permission_callback && ! $permission_callback() ) {
			return new WP_Error( 'closehub_forbidden', 'You do not have permission to perform this action.', [ 'status' => 403 ] );
		}
		return $data_builder();
	}

	public function list_forms(): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->list_forms_data(), 'forms' );
	}

	public function get_form( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->get_form_data( $request ) );
	}

	public function get_form_entries( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn() => $this->get_form_entries_data( $request ) );
	}

	// ── Data builders ───────────────────────────────────────────────────────────

	private function get_ping_data(): array {
		return [
			'ok'                 => true,
			'site'               => get_bloginfo( 'name' ),
			'url'                => get_site_url(),
			'version'            => get_bloginfo( 'version' ),
			'closehub_connector' => CLOSEHUB_VERSION,
			// Features a client can rely on without guessing from the version.
			'capabilities'       => [ 'seo_partial_update' ],
		];
	}

	private function create_post_data( WP_REST_Request $request ): array|WP_Error {
		$post_type = (string) ( $request->get_param( 'post_type' ) ?: 'post' );
		if ( ! self::post_type_allowed( $post_type ) ) {
			return new WP_Error( 'closehub_post_type_not_allowed', sprintf( 'The "%s" post type is not available.', $post_type ), [ 'status' => 400 ] );
		}

		$categories_error = $this->categories_taxonomy_error( $post_type, $request );
		if ( $categories_error ) {
			return $categories_error;
		}

		$parent_id = $this->parent_id_for( $post_type, $request );
		if ( is_wp_error( $parent_id ) ) {
			return $parent_id;
		}

		$requested_status = $request->get_param( 'status' );
		$schedule         = $this->schedule_fields( $request, (string) $requested_status );
		if ( is_wp_error( $schedule ) ) {
			return $schedule;
		}
		$language         = (string) ( $request->get_param( 'language' ) ?? '' );
		$translation_of   = absint( $request->get_param( 'translation_of' ) );
		$language_error   = CloseHub_WPML::validate( $language, $translation_of );
		if ( is_wp_error( $language_error ) ) {
			return $language_error;
		}

		// Keep the post non-public while its metadata is being saved. This makes
		// every publication hook see the final categories, thumbnail, and SEO data.
		$post_args = [
			'post_title'   => $request->get_param( 'title' ),
			'post_content' => $request->get_param( 'content' ),
			'post_excerpt' => $request->get_param( 'excerpt' ) ?? '',
			'post_status'  => 'draft',
			'post_type'    => $post_type,
		];
		if ( null !== $parent_id ) {
			$post_args['post_parent'] = $parent_id;
		}
		// The date goes in with the draft: WordPress ignores it on drafts without edit_date.
		$post_args = array_merge( $post_args, $schedule );
		$post_id   = wp_insert_post( $post_args, true );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		$assigned = CloseHub_WPML::assign( $post_id, $language, $translation_of );
		if ( is_wp_error( $assigned ) ) {
			return $this->rollback_post( $post_id, $assigned );
		}

		$result = $this->save_post_metadata( $post_id, $request );
		if ( is_wp_error( $result ) ) {
			return $this->rollback_post( $post_id, $result );
		}

		if ( 'draft' !== $requested_status ) {
			$updated_post_id = wp_update_post( [
				'ID'          => $post_id,
				'post_status' => $requested_status,
			], true );

			if ( is_wp_error( $updated_post_id ) ) {
				return $this->rollback_post( $post_id, $updated_post_id );
			}
		}

		return $this->post_response( $post_id, (string) $requested_status );
	}

	/**
	 * Update an existing post's core fields plus the same optional SEO,
	 * taxonomy, and featured-image data create_post_data() accepts — reusing
	 * save_post_metadata() so both paths stay in sync with whichever SEO
	 * plugin is active.
	 */
	private function update_post_data( WP_REST_Request $request ): array|WP_Error {
		$post_id = (int) $request->get_param( 'id' );
		$post    = get_post( $post_id );

		if ( ! $post || ! self::post_type_allowed( $post->post_type ) ) {
			return new WP_Error( 'closehub_post_not_found', 'Post not found.', [ 'status' => 404 ] );
		}

		$categories_error = $this->categories_taxonomy_error( $post->post_type, $request );
		if ( $categories_error ) {
			return $categories_error;
		}

		$parent_id = $this->parent_id_for( $post->post_type, $request, $post_id );
		if ( is_wp_error( $parent_id ) ) {
			return $parent_id;
		}

		$schedule = $this->schedule_fields( $request, (string) $request->get_param( 'status' ), $post );
		if ( is_wp_error( $schedule ) ) {
			return $schedule;
		}

		$template = self::template_for( $post->post_type, $request->get_param( 'template' ) );
		if ( is_wp_error( $template ) ) {
			return $template;
		}

		$fields = [ 'ID' => $post_id ] + $schedule;
		if ( null !== $parent_id ) {
			$fields['post_parent'] = $parent_id;
		}
		if ( null !== $template ) {
			// wp_update_post() stores _wp_page_template and runs save_post, so caches see the change.
			$fields['page_template'] = '' === $template ? 'default' : $template;
		}
		foreach ( [
			'title'   => 'post_title',
			'content' => 'post_content',
			'excerpt' => 'post_excerpt',
			'status'  => 'post_status',
		] as $param => $post_field ) {
			if ( null !== $request->get_param( $param ) ) {
				$fields[ $post_field ] = $request->get_param( $param );
			}
		}

		if ( count( $fields ) > 1 ) {
			if ( isset( $fields['post_date'] ) && ! isset( $fields['post_status'] ) && 'future' === $post->post_status && $fields['post_date_gmt'] <= gmdate( 'Y-m-d H:i:s' ) ) {
				return new WP_Error( 'closehub_schedule_date_not_future', 'A scheduled post needs a future date. Send status=publish to publish it now or status=draft to unschedule it.', [ 'status' => 400 ] );
			}
			$result = wp_update_post( $fields, true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		if ( '' === $template ) {
			// Back to the default template: remove the meta instead of keeping "default".
			delete_post_meta( $post_id, '_wp_page_template' );
		}

		$result = $this->save_post_metadata( $post_id, $request );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->post_response( $post_id, (string) $request->get_param( 'status' ) );
	}

	/**
	 * Validate the optional template param against the active theme's page
	 * templates for this post type (classic templates and theme.json
	 * customTemplates). Returns null when not sent, '' for "default" or "",
	 * the slug when valid, or a WP_Error listing the valid slugs.
	 */
	public static function template_for( string $post_type, mixed $template ): string|null|WP_Error {
		if ( null === $template ) {
			return null;
		}
		if ( ! is_string( $template ) ) {
			return new WP_Error( 'closehub_invalid_template', 'template must be a string: a template slug, or "default" to remove it.', [ 'status' => 400 ] );
		}
		$template = trim( $template );
		if ( '' === $template || 'default' === $template ) {
			return '';
		}
		$templates = wp_get_theme()->get_page_templates( null, $post_type );
		if ( ! isset( $templates[ $template ] ) ) {
			$valid = array_keys( $templates );
			return new WP_Error(
				'closehub_invalid_template',
				$valid
					? sprintf( 'The template "%1$s" does not exist for the "%2$s" post type. Valid templates: %3$s, or "default".', $template, $post_type, implode( ', ', $valid ) )
					: sprintf( 'The active theme has no templates for the "%1$s" post type. Only "default" is valid.', $post_type ),
				[ 'status' => 400, 'valid_templates' => $valid ]
			);
		}
		return $template;
	}

	/** Assigned page template slug, or "default" when none is set. */
	public static function template_slug( int $post_id ): string {
		$slug = (string) get_post_meta( $post_id, '_wp_page_template', true );
		return '' === $slug ? 'default' : $slug;
	}

	/**
	 * Validate the optional date/date_gmt params and turn them into wp_insert_post()
	 * fields. date_gmt wins over date. status=future needs a future date. Returns
	 * an empty array when no date was sent, so existing calls behave as before.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function schedule_fields( WP_REST_Request $request, string $status, ?WP_Post $existing = null ): array|WP_Error {
		$date     = (string) ( $request->get_param( 'date' ) ?? '' );
		$date_gmt = (string) ( $request->get_param( 'date_gmt' ) ?? '' );
		$given    = '' !== $date_gmt ? $date_gmt : $date;

		if ( '' === $given ) {
			if ( 'future' === $status && ! ( $existing && 'future' === $existing->post_status && '0000-00-00 00:00:00' !== $existing->post_date_gmt ) ) {
				return new WP_Error( 'closehub_schedule_date_required', 'status=future requires a date (site local time, Y-m-d\TH:i:s) or date_gmt.', [ 'status' => 400 ] );
			}
			return [];
		}

		$parsed = DateTime::createFromFormat( 'Y-m-d\TH:i:s', $given, new DateTimeZone( 'UTC' ) );
		$errors = DateTime::getLastErrors();
		if ( ! $parsed || ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) || $parsed->format( 'Y-m-d\TH:i:s' ) !== $given ) {
			return new WP_Error( 'closehub_invalid_date', sprintf( 'Invalid %s. Use a real date in the format Y-m-d\TH:i:s, for example 2026-12-22T09:00:00.', '' !== $date_gmt ? 'date_gmt' : 'date' ), [ 'status' => 400 ] );
		}

		$wp_format = 'Y-m-d H:i:s';
		$given_wp  = $parsed->format( $wp_format );
		if ( '' !== $date_gmt ) {
			$gmt   = $given_wp;
			$local = get_date_from_gmt( $gmt, $wp_format );
		} else {
			$local = $given_wp;
			$gmt   = get_gmt_from_date( $local, $wp_format );
		}

		if ( 'future' === $status && $gmt <= gmdate( $wp_format ) ) {
			return new WP_Error( 'closehub_schedule_date_not_future', 'status=future needs a date in the future. Use status=publish to publish now.', [ 'status' => 400 ] );
		}

		return [ 'post_date' => $local, 'post_date_gmt' => $gmt, 'edit_date' => true ];
	}

	/**
	 * Whether a post type is one CloseHub abilities and REST routes may read
	 * or write. Requiring both 'public' and 'show_ui' covers 'post', 'page',
	 * and WooCommerce's 'product' (all product types, including ones a
	 * narrower tool like WooCommerce's own product-update ability doesn't
	 * support) without hardcoding a list, while excluding internal record
	 * types that are only admin-manageable, not public content — e.g.
	 * WooCommerce's post-based 'shop_order'/'shop_coupon', which register
	 * 'show_ui' but 'public' => false and must go through WooCommerce's own
	 * order/coupon APIs instead of generic post fields. 'attachment' is
	 * excluded explicitly: it's both public and admin-manageable, but a
	 * Media Library item isn't ordinary content — inserting/updating one
	 * through these generic post fields, with no file involved, would leave
	 * a broken attachment record instead of going through the Media API.
	 */
	public static function post_type_allowed( string $post_type ): bool {
		if ( 'attachment' === $post_type ) {
			return false;
		}
		$post_type_object = get_post_type_object( $post_type );
		return null !== $post_type_object && $post_type_object->show_ui && $post_type_object->public;
	}

	/**
	 * Reject a nonempty 'categories' input up front when the post type doesn't
	 * support the 'category' taxonomy, before create/update_post_data() does
	 * any mutation — save_post_metadata() runs after wp_update_post() already
	 * committed the post's core fields, which would otherwise leave a partial
	 * update in place by the time this is caught.
	 */
	private function categories_taxonomy_error( string $post_type, WP_REST_Request $request ): ?WP_Error {
		$categories = array_filter( array_map( 'sanitize_text_field', (array) $request->get_param( 'categories' ) ) );
		if ( $categories && ! is_object_in_taxonomy( $post_type, 'category' ) ) {
			return new WP_Error( 'closehub_categories_not_supported', sprintf( 'The "%s" post type does not support categories.', $post_type ), [ 'status' => 400 ] );
		}
		return null;
	}

	/** Post id/link plus whichever SEO and featured-image data is stored for it. */
	/**
	 * Validate the optional parent_id param. Returns null when it was not sent
	 * (leave the parent untouched), 0 to move to the top level, or the parent ID.
	 */
	private function parent_id_for( string $post_type, WP_REST_Request $request, int $post_id = 0 ): int|WP_Error|null {
		$param = $request->get_param( 'parent_id' );
		if ( null === $param || '' === $param ) {
			return null;
		}
		if ( ! is_post_type_hierarchical( $post_type ) ) {
			return new WP_Error( 'closehub_parent_not_supported', sprintf( 'The "%s" post type is not hierarchical and does not support a parent.', $post_type ), [ 'status' => 400 ] );
		}
		$parent_id = absint( $param );
		if ( 0 === $parent_id ) {
			return 0;
		}
		$parent = get_post( $parent_id );
		if ( ! $parent || $parent->post_type !== $post_type ) {
			return new WP_Error( 'closehub_parent_invalid', sprintf( 'The parent must be an existing "%s".', $post_type ), [ 'status' => 400 ] );
		}
		if ( $post_id && ( $parent_id === $post_id || in_array( $post_id, get_post_ancestors( $parent_id ), true ) ) ) {
			return new WP_Error( 'closehub_parent_cycle', 'A post cannot be its own parent or the child of one of its descendants.', [ 'status' => 400 ] );
		}
		// The API-key route has no current user; MCP calls run as a real one.
		if ( get_current_user_id() && ! current_user_can( 'edit_post', $parent_id ) ) {
			return new WP_Error( 'closehub_parent_forbidden', 'You cannot edit the parent post.', [ 'status' => 403 ] );
		}
		return $parent_id;
	}

	private function post_response( int $post_id, string $requested_status = '' ): array {
		$post     = get_post( $post_id );
		$response = [ 'id' => $post_id, 'link' => get_permalink( $post_id ), 'parent_id' => (int) wp_get_post_parent_id( $post_id ) ];
		if ( $post ) {
			// Read back from the database, not echoed from the input, so a schedule can be verified.
			$response += [
				'status'   => $post->post_status,
				'date'     => $post->post_date,
				'date_gmt' => '0000-00-00 00:00:00' === $post->post_date_gmt ? null : $post->post_date_gmt,
				'template' => self::template_slug( $post_id ),
			];
			if ( 'publish' === $requested_status && 'future' === $post->post_status ) {
				$response['notice'] = 'The date is in the future, so WordPress scheduled the post (status future) instead of publishing it.';
			}
		}
		return $response + self::cms_metadata( $post_id ) + CloseHub_WPML::details( $post_id ) + CloseHub_TranslatePress::details( $post_id );
	}

	/**
	 * The featured-image and whichever-SEO-plugin-is-active fields
	 * save_post_metadata() writes, read back for a response. Shared with
	 * CloseHub_Content_Abilities so get-post/list-posts return the same
	 * CloseHub-managed metadata create-post and update-post accept.
	 *
	 * @return array<string, string|null>
	 */
	public static function cms_metadata( int $post_id ): array {
		$data = [];

		$thumbnail_id = get_post_thumbnail_id( $post_id );
		if ( $thumbnail_id ) {
			$data['featured_image_url'] = wp_get_attachment_url( $thumbnail_id ) ?: null;
		}

		if ( defined( 'RANK_MATH_VERSION' ) ) {
			$data['seo_title']         = get_post_meta( $post_id, 'rank_math_title', true ) ?: null;
			$data['seo_description']   = get_post_meta( $post_id, 'rank_math_description', true ) ?: null;
			$data['seo_focus_keyword'] = get_post_meta( $post_id, 'rank_math_focus_keyword', true ) ?: null;
		} elseif ( defined( 'WPSEO_VERSION' ) ) {
			$data['seo_title']         = get_post_meta( $post_id, '_yoast_wpseo_title', true ) ?: null;
			$data['seo_description']   = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ) ?: null;
			$data['seo_focus_keyword'] = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ) ?: null;
		} elseif ( defined( 'SEOPRESS_VERSION' ) ) {
			$data['seo_title']         = get_post_meta( $post_id, '_seopress_titles_title', true ) ?: null;
			$data['seo_description']   = get_post_meta( $post_id, '_seopress_titles_desc', true ) ?: null;
			$data['seo_focus_keyword'] = get_post_meta( $post_id, '_seopress_analysis_target_kw', true ) ?: null;
		}

		return $data;
	}

	/** Remove a failed post, or return an error that requires manual cleanup. */
	private function rollback_post( int $post_id, WP_Error $error ): WP_Error {
		if ( wp_delete_post( $post_id, true ) ) {
			return $error;
		}

		return new WP_Error(
			'closehub_post_rollback_failed',
			'Post metadata failed and the incomplete post could not be removed. Manual cleanup is required before retrying.',
			[
				'status'         => 500,
				'metadata_error' => $error->get_error_message(),
			]
		);
	}

	/** Save optional SEO, taxonomy, and featured-image data for a new post. */
	private function save_post_metadata( int $post_id, WP_REST_Request $request ): bool|WP_Error {
		$result = $this->save_seo_metadata( $post_id, $request );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// categories_taxonomy_error() has already confirmed the post type
		// supports the 'category' taxonomy before create/update_post_data()
		// started mutating the post, so this only has to save what's given.
		$categories = array_filter( array_map( 'sanitize_text_field', (array) $request->get_param( 'categories' ) ) );
		if ( $categories ) {
			$category_ids = [];

			foreach ( array_unique( $categories ) as $category_name ) {
				$term = term_exists( $category_name, 'category' );
				if ( ! $term ) {
					$term = wp_insert_term( $category_name, 'category' );
				}

				if ( is_wp_error( $term ) ) {
					// Another request can create the same term after term_exists()
					// but before wp_insert_term(). Reuse its id in that case.
					if ( 'term_exists' !== $term->get_error_code() || ! $term->get_error_data( 'term_exists' ) ) {
						return $term;
					}

					$term = (int) $term->get_error_data( 'term_exists' );
				}

				$category_ids[] = (int) ( is_array( $term ) ? $term['term_id'] : $term );
			}

			$result = wp_set_post_categories( $post_id, $category_ids, false );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$featured_image_url = $request->get_param( 'featured_image_url' );
		if ( $featured_image_url ) {
			// An image uploaded with closehub/upload-media is already a Media
			// Library attachment. Reuse it instead of downloading a duplicate.
			$attachment_id = attachment_url_to_postid( $featured_image_url );
			if ( $attachment_id && 'attachment' === get_post_type( $attachment_id ) ) {
				if ( (int) get_post_thumbnail_id( $post_id ) !== (int) $attachment_id && ! set_post_thumbnail( $post_id, $attachment_id ) ) {
					return new WP_Error( 'closehub_featured_image_failed', 'The featured image could not be assigned to the post.' );
				}
				return true;
			}

			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';

			$attachment_id = $this->sideload_featured_image( $featured_image_url, $post_id );
			if ( is_wp_error( $attachment_id ) ) {
				return $attachment_id;
			}

			if ( ! set_post_thumbnail( $post_id, (int) $attachment_id ) ) {
				if ( ! wp_delete_attachment( (int) $attachment_id, true ) ) {
					return new WP_Error(
						'closehub_featured_image_cleanup_failed',
						'The featured image could not be assigned and its uploaded attachment could not be removed. Manual cleanup is required before retrying.'
					);
				}

				return new WP_Error( 'closehub_featured_image_failed', 'The featured image could not be assigned to the post.' );
			}
		}

		return true;
	}

	/**
	 * Download and attach a featured image, including sources whose URL has no
	 * filename extension (for example, Google Drive's `uc` download endpoint).
	 */
	private function sideload_featured_image( string $image_url, int $post_id ): int|WP_Error {
		$temporary_file = download_url( $image_url );
		if ( is_wp_error( $temporary_file ) ) {
			return $temporary_file;
		}

		$attachment_id = media_handle_sideload(
			[
				// download_url() derives an extension from Content-Disposition or
				// Content-Type before this reaches WordPress's upload validation.
				'name'     => wp_basename( $temporary_file ),
				'tmp_name' => $temporary_file,
			],
			$post_id
		);

		if ( is_wp_error( $attachment_id ) && file_exists( $temporary_file ) ) {
			wp_delete_file( $temporary_file );
		}

		return $attachment_id;
	}

	/**
	 * Write the SEO fields that were sent for whichever supported SEO plugin is
	 * active. A field missing from the request is left as it is, so updating
	 * only seo_title never blanks the stored description or focus keyword; send
	 * an empty string to clear one on purpose.
	 */
	private function save_seo_metadata( int $post_id, WP_REST_Request $request ): bool|WP_Error {
		$fields = [];
		foreach ( [ 'seo_title', 'seo_description', 'seo_focus_keyword' ] as $param ) {
			$value = $request->get_param( $param );
			if ( null !== $value ) {
				$fields[ $param ] = (string) $value;
			}
		}

		$meta_keys = [];
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			$meta_keys[] = [ 'seo_title' => 'rank_math_title', 'seo_description' => 'rank_math_description', 'seo_focus_keyword' => 'rank_math_focus_keyword' ];
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			$meta_keys[] = [ 'seo_title' => '_yoast_wpseo_title', 'seo_description' => '_yoast_wpseo_metadesc', 'seo_focus_keyword' => '_yoast_wpseo_focuskw' ];
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			$meta_keys[] = [ 'seo_title' => '_seopress_titles_title', 'seo_description' => '_seopress_titles_desc', 'seo_focus_keyword' => '_seopress_analysis_target_kw' ];
		}

		foreach ( $meta_keys as $plugin_keys ) {
			foreach ( $fields as $param => $value ) {
				$result = $this->update_post_meta( $post_id, $plugin_keys[ $param ], $value );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}

		return true;
	}

	/** Update a post meta value, reporting a rejected write as a REST error. */
	private function update_post_meta( int $post_id, string $key, string $value ): bool|WP_Error {
		if ( false !== update_post_meta( $post_id, $key, $value ) || get_post_meta( $post_id, $key, true ) === $value ) {
			return true;
		}

		return new WP_Error( 'closehub_seo_metadata_failed', sprintf( 'Could not save %s metadata.', $key ) );
	}

	private function get_woocommerce_orders_data( WP_REST_Request $request ): array|WP_Error {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return new WP_Error( 'closehub_woo_missing', 'WooCommerce is not active.', [ 'status' => 503 ] );
		}

		$statuses = array_map(
			static fn( $s ) => 'wc-' . trim( $s ),
			explode( ',', $request->get_param( 'status' ) )
		);

		$orders = wc_get_orders( [
			'status'      => $statuses,
			'date_after'  => $request->get_param( 'after' ),
			'date_before' => $request->get_param( 'before' ),
			'limit'       => -1,
			'return'      => 'objects',
		] );

		$total_sales = 0.0;
		$items       = [];

		foreach ( $orders as $order ) {
			$total        = (float) $order->get_total();
			$total_sales += $total;
			$items[]      = [
				'id'     => $order->get_id(),
				'total'  => $total,
				'status' => $order->get_status(),
			];
		}

		$count = count( $items );

		return [
			'orders_count'  => $count,
			'total_sales'   => round( $total_sales, 2 ),
			'average_order' => $count > 0 ? round( $total_sales / $count, 2 ) : 0.0,
			'orders'        => $items,
		];
	}

	/**
	 * Best sellers, best customers, new customers, buying hours and unpaid
	 * orders of a period. Customer e-mails never leave the site: see
	 * CloseHub_WooCommerce_Stats.
	 */
	private function get_woocommerce_store_stats_data( WP_REST_Request $request ): array|WP_Error {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return new WP_Error( 'closehub_woo_missing', 'WooCommerce is not active.', [ 'status' => 503 ] );
		}

		$after  = $request->get_param( 'after' );
		$before = $request->get_param( 'before' );
		$paid   = [ 'wc-completed', 'wc-processing' ];

		$rows = static function ( array $statuses ) use ( $after, $before ): array {
			// `type` matters: by default wc_get_orders() also returns refunds (negative
			// totals, no billing data), which would be a fatal error below.
			$orders = wc_get_orders( [
				'type'        => 'shop_order',
				'status'      => $statuses,
				'date_after'  => $after,
				'date_before' => $before,
				'limit'       => -1,
				'return'      => 'objects',
			] );

			return array_map( static function ( $order ): array {
				$items = [];
				foreach ( $order->get_items() as $item ) {
					$items[] = [
						'id'       => (int) ( $item->get_product_id() ),
						'name'     => $item->get_name(),
						'quantity' => (int) $item->get_quantity(),
						'total'    => (float) $item->get_total(),
					];
				}

				$created = $order->get_date_created();
				$date    = $created ? ( new DateTimeImmutable( '@' . $created->getTimestamp() ) )->setTimezone( wp_timezone() ) : new DateTimeImmutable( 'now', wp_timezone() );

				return [
					'email'   => (string) $order->get_billing_email(),
					'name'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					'company' => (string) $order->get_billing_company(),
					'total'   => (float) $order->get_total(),
					'date'    => $date,
					'items'   => $items,
				];
			}, $orders );
		};

		$bought_before = static fn( string $email ): bool => (bool) wc_get_orders( [
			'type'          => 'shop_order',
			'status'        => $paid,
			'billing_email' => $email,
			'date_before'   => $after,
			'limit'         => 1,
			'return'        => 'ids',
		] );

		return CloseHub_WooCommerce_Stats::build(
			$rows( $paid ),
			$rows( [ 'wc-pending', 'wc-failed', 'wc-checkout-draft' ] ),
			$bought_before,
			(int) ( $request->get_param( 'top' ) ?: 10 )
		);
	}

	/**
	 * Creates a release in Easy License Manager (elm-releases) for a product
	 * and points that product's WooCommerce download file at the new zip.
	 * Accepts either `product_id` (Easy License Manager / WooCommerce product
	 * id) or `product_sku` (resolved to a product id via WooCommerce), since
	 * a plugin's own release tooling typically only knows its SKU.
	 */
	private function create_elm_release_data( WP_REST_Request $request ): array|WP_Error {
		if ( ! function_exists( 'elmp_create_release' ) || ! class_exists( '\\Enwikuna\\Enwikuna_License_Manager_Pro\\ELMP_Release' ) ) {
			return new WP_Error( 'closehub_elm_missing', 'Easy License Manager is not active.', [ 'status' => 503 ] );
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			return new WP_Error( 'closehub_woo_missing', 'WooCommerce is not active.', [ 'status' => 503 ] );
		}

		$product_id  = (int) $request->get_param( 'product_id' );
		$product_sku = $request->get_param( 'product_sku' );
		if ( ! $product_id && null !== $product_sku && '' !== $product_sku ) {
			$product_id = (int) wc_get_product_id_by_sku( (string) $product_sku );
		}
		if ( ! $product_id ) {
			return new WP_Error( 'closehub_elm_missing_product', 'Provide product_id or a product_sku that matches an existing product.', [ 'status' => 400 ] );
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return new WP_Error( 'closehub_elm_product_not_found', 'Product not found.', [ 'status' => 404 ] );
		}

		$release = \Enwikuna\Enwikuna_License_Manager_Pro\ELMP_Release::get_instance()->create( [
			'version'        => $request->get_param( 'version' ),
			'release_date'   => current_time( 'Y-m-d' ),
			'product_id'     => $product_id,
			'tested'         => $request->get_param( 'tested' ) ?: null,
			'requires'       => $request->get_param( 'requires' ) ?: null,
			'requires_php'   => $request->get_param( 'requires_php' ) ?: null,
			'changelog'      => maybe_serialize( $request->get_param( 'changelog' ) ),
			'upgrade_notice' => $request->get_param( 'upgrade_notice' ) ?: null,
			'source'         => \ELMP_Release_Source_Abstract::REST_API,
		] );

		if ( ! $release ) {
			return new WP_Error( 'closehub_elm_release_failed', 'Could not create the release.', [ 'status' => 500 ] );
		}

		$zip_url = (string) $request->get_param( 'zip_url' );
		$this->set_product_download( $product, $zip_url );

		return $release->to_array();
	}

	/**
	 * Points a product's downloadable file for this plugin's zip at $zip_url.
	 *
	 * Older versions of the same plugin zip ({slug}-{version}.zip with a
	 * different version) are removed, so the product keeps a single plugin
	 * zip: when a product has several downloads, Easy License Manager serves
	 * all of them bundled in one zip, and WordPress then fails to update with
	 * "No plugins found". Any other download (a manual PDF, a zip with a
	 * different slug) is kept untouched. The id is derived deterministically
	 * from the zip's filename, so a later call for the same filename updates
	 * that same download in place.
	 */
	private function set_product_download( WC_Product $product, string $zip_url ): void {
		$existing     = $product->get_downloads();
		$name         = wp_basename( (string) wp_parse_url( $zip_url, PHP_URL_PATH ) );
		$download_id  = md5( 'closehub-elm-release:' . $name );
		$slug         = $this->get_zip_slug( $name );

		$download = new WC_Product_Download();
		$download->set_id( $download_id );
		$download->set_name( $name );
		$download->set_file( $zip_url );

		// Put the new zip where the previous one was (keeping the order of
		// the product's downloads) and drop any other older copy.
		$downloads = [];
		$placed    = false;
		foreach ( $existing as $key => $old ) {
			$old_name = wp_basename( (string) wp_parse_url( (string) $old->get_file(), PHP_URL_PATH ) );
			$replaces = (string) $key === $download_id || ( '' !== $slug && $this->get_zip_slug( $old_name ) === $slug );
			if ( ! $replaces ) {
				$downloads[ $key ] = $old;
				continue;
			}
			if ( ! $placed ) {
				$downloads[ $download_id ] = $download;
				$placed                    = true;
			}
		}
		if ( ! $placed ) {
			$downloads[ $download_id ] = $download;
		}
		$existing = $downloads;

		$product->set_downloadable( true );
		$product->set_downloads( $existing );
		$product->save();
	}

	/**
	 * Returns the plugin slug of a versioned plugin zip filename
	 * ("frontconsent-pro-1.1.0.zip" -> "frontconsent-pro"), or the name
	 * without ".zip" when it carries no version. Empty for non-zip files.
	 *
	 * @param string $name Zip filename.
	 * @return string
	 */
	private function get_zip_slug( string $name ): string {
		if ( ! preg_match( '/^(.+)\.zip$/i', $name, $m ) ) {
			return '';
		}
		$base = $m[1];
		if ( preg_match( '/^(.+?)-v?\d+(?:\.\d+)*(?:[-.+][0-9A-Za-z.\-]*)?$/', $base, $v ) ) {
			return strtolower( $v[1] );
		}
		return strtolower( $base );
	}

	/**
	 * Updates an existing Easy License Manager release, e.g. to fill in
	 * tested/requires/requires_php/upgrade_notice after the fact without
	 * creating a duplicate release for the same version. Only the given
	 * fields are changed; anything omitted is left as-is. If `zip_url` is
	 * given, the release's product download file is updated too.
	 */
	private function update_elm_release_data( WP_REST_Request $request ): array|WP_Error {
		if ( ! function_exists( 'elmp_find_release' ) || ! function_exists( 'elmp_update_release' ) ) {
			return new WP_Error( 'closehub_elm_missing', 'Easy License Manager is not active.', [ 'status' => 503 ] );
		}

		$release = elmp_find_release( (int) $request->get_param( 'id' ) );
		if ( ! $release ) {
			return new WP_Error( 'closehub_elm_release_not_found', 'Release not found.', [ 'status' => 404 ] );
		}

		// Resolve and validate the download target before changing anything,
		// so a missing product/WooCommerce doesn't leave the release's
		// metadata updated but its download file untouched.
		$product = null;
		$zip_url = $request->get_param( 'zip_url' );
		if ( null !== $zip_url ) {
			if ( ! function_exists( 'wc_get_product' ) ) {
				return new WP_Error( 'closehub_woo_missing', 'WooCommerce is not active.', [ 'status' => 503 ] );
			}
			$product = wc_get_product( $release->get_product_id() );
			if ( ! $product ) {
				return new WP_Error( 'closehub_elm_product_not_found', 'Product not found.', [ 'status' => 404 ] );
			}
		}

		$fields = [];
		foreach ( [ 'version', 'tested', 'requires', 'requires_php', 'upgrade_notice' ] as $field ) {
			if ( null !== $request->get_param( $field ) ) {
				$fields[ $field ] = $request->get_param( $field );
			}
		}
		if ( null !== $request->get_param( 'changelog' ) ) {
			$fields['changelog'] = maybe_serialize( $request->get_param( 'changelog' ) );
		}

		if ( ! empty( $fields ) ) {
			$release = elmp_update_release( $fields, $release );
			if ( ! $release ) {
				return new WP_Error( 'closehub_elm_release_update_failed', 'Could not update the release.', [ 'status' => 500 ] );
			}
		}

		if ( null !== $product ) {
			$this->set_product_download( $product, (string) $zip_url );
		}

		return $release->to_array();
	}

	private function list_forms_data(): array|WP_Error {
		if ( ! class_exists( 'GFAPI' ) ) {
			return new WP_Error( 'closehub_gf_missing', 'Gravity Forms is not active.', [ 'status' => 503 ] );
		}

		$forms = GFAPI::get_forms();
		$data  = array_map( static fn( $f ) => [
			'id'        => (string) $f['id'],
			'title'     => $f['title'],
			'is_active' => (bool) $f['is_active'],
			'entries'   => (int) GFAPI::count_entries( $f['id'] ),
		], $forms );

		return array_values( $data );
	}

	private function get_form_data( WP_REST_Request $request ): array|WP_Error {
		if ( ! class_exists( 'GFAPI' ) ) {
			return new WP_Error( 'closehub_gf_missing', 'Gravity Forms is not active.', [ 'status' => 503 ] );
		}

		$form_id = (int) $request->get_param( 'id' );
		$form    = GFAPI::get_form( $form_id );

		if ( ! $form ) {
			return new WP_Error( 'closehub_gf_not_found', 'Form not found.', [ 'status' => 404 ] );
		}

		$entries    = GFAPI::get_entries( $form_id, [], [ 'direction' => 'DESC', 'key' => 'date_created' ], [ 'offset' => 0, 'page_size' => 1 ] );
		$last_entry = ! empty( $entries ) ? ( $entries[0]['date_created'] ?? null ) : null;

		return [
			'id'         => (string) $form['id'],
			'title'      => $form['title'],
			'is_active'  => (bool) $form['is_active'],
			'entries'    => (int) GFAPI::count_entries( $form_id ),
			'last_entry' => $last_entry,
		];
	}

	private function get_form_entries_data( WP_REST_Request $request ): array|WP_Error {
		if ( ! class_exists( 'GFAPI' ) ) {
			return new WP_Error( 'closehub_gf_missing', 'Gravity Forms is not active.', [ 'status' => 503 ] );
		}

		$form_id = (int) $request->get_param( 'id' );
		$search  = [];

		if ( $request->get_param( 'after' ) ) {
			$search['start_date'] = sanitize_text_field( $request->get_param( 'after' ) );
		}
		if ( $request->get_param( 'before' ) ) {
			$search['end_date'] = sanitize_text_field( $request->get_param( 'before' ) );
		}

		$count = GFAPI::count_entries( $form_id, $search );

		return [
			'form_id'     => $form_id,
			'total_count' => (int) $count,
		];
	}
}
