<?php

defined( 'ABSPATH' ) || exit;

/**
 * MCP abilities for the CLOSE web go-live checklist (see GitHub issue #20):
 * operations that today are manual or wp-cli-only steps when publishing a
 * WordPress site, exposed the same way CloseHub_Content_Abilities exposes
 * post/order abilities.
 */
class CloseHub_Site_Abilities {
	private const MCP_TOOL_ABILITIES = [
		'closehub/search-replace-domain',
		'closehub/set-robots-txt',
		'closehub/set-post-noindex',
		'closehub/flush-permalinks',
		'closehub/get-htaccess',
		'closehub/set-site-settings',
		'closehub/reassign-posts-author',
		'closehub/install-wp-org-plugin',
		'closehub/install-plugin-zip',
		'closehub/install-theme-zip',
		'closehub/create-deploy-ticket',
		'closehub/get-installed-version',
		'closehub/rollback-package',
		'closehub/list-unused-plugins',
		'closehub/update-plugins-and-core',
		'closehub/create-site-user',
		'closehub/clear-cache',
		'closehub/set-product-backorders',
	];

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', [ self::class, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ self::class, 'register_abilities' ] );
		add_filter( 'robots_txt', [ self::class, 'filter_virtual_robots_txt' ], 20 );
		add_filter( 'mcp_adapter_default_server_config', [ self::class, 'add_tools_to_default_server' ] );
	}

	/** Add CloseHub site abilities as direct tools on the default MCP server. */
	public static function add_tools_to_default_server( array $config ): array {
		$config['tools'] = array_values( array_unique( array_merge( $config['tools'] ?? [], self::MCP_TOOL_ABILITIES ) ) );
		return $config;
	}

	public static function register_category(): void {
		wp_register_ability_category( 'closehub-site', [
			'label'       => 'CloseHub Site',
			'description' => 'Manage WordPress site configuration for the CLOSE go-live checklist.',
		] );
	}

	public static function register_abilities(): void {
		self::ability( 'closehub/search-replace-domain', 'Search-replace domain', 'Replace one domain with another across post content, options, comments, and meta tables, handling serialized values safely. Skips the posts.guid column.', [ self::class, 'search_replace_domain' ], [ self::class, 'can_manage_site' ], false, true, [
			'old_domain' => [ 'type' => 'string' ], 'new_domain' => [ 'type' => 'string' ], 'dry_run' => [ 'type' => 'boolean', 'default' => false ],
		], [ 'old_domain', 'new_domain' ], true );

		self::ability( 'closehub/set-robots-txt', 'Set robots.txt content', 'Write robots.txt with the given content, physically if the site root is writable, otherwise served virtually.', [ self::class, 'set_robots_txt' ], [ self::class, 'can_manage_site' ], false, true, [
			'content' => [ 'type' => 'string' ],
		], [ 'content' ] );

		self::ability( 'closehub/set-post-noindex', 'Set post noindex', 'Set or clear the noindex robots meta for one post/page using the active SEO plugin (Rank Math, Yoast or SEOPress).', [ self::class, 'set_post_noindex' ], [ self::class, 'can_edit_post_meta' ], false, true, [
			'post_id' => [ 'type' => 'integer' ], 'noindex' => [ 'type' => 'boolean' ],
		], [ 'post_id', 'noindex' ] );

		self::ability( 'closehub/flush-permalinks', 'Flush permalinks', 'Regenerate the site\'s rewrite rules (equivalent to `wp rewrite flush`).', [ self::class, 'flush_permalinks' ], [ self::class, 'can_manage_site' ], false, true, [], [], true );

		self::ability( 'closehub/get-htaccess', 'Get .htaccess content', 'Read the current contents of the site\'s .htaccess file, if any.', [ self::class, 'get_htaccess' ], [ self::class, 'can_manage_site' ], true, true, [] );

		self::ability( 'closehub/set-site-settings', 'Set timezone and admin email', 'Update the site timezone and/or admin email address. At least one of the two must be given.', [ self::class, 'set_site_settings' ], [ self::class, 'can_manage_site' ], false, true, [
			'timezone' => [ 'type' => 'string' ], 'admin_email' => [ 'type' => 'string' ],
		] );

		self::ability( 'closehub/reassign-posts-author', 'Bulk reassign post author', 'Reassign every post by one author to another author.', [ self::class, 'reassign_posts_author' ], [ self::class, 'can_reassign_posts' ], false, true, [
			'from_author_id' => [ 'type' => 'integer' ], 'to_author_id' => [ 'type' => 'integer' ], 'post_type' => [ 'type' => 'string', 'default' => 'post' ],
		], [ 'from_author_id', 'to_author_id' ] );

		self::ability( 'closehub/install-wp-org-plugin', 'Install a WordPress.org plugin', 'Install (without activating) a plugin by slug from the WordPress.org plugin directory.', [ self::class, 'install_wp_org_plugin' ], [ self::class, 'can_install_plugins' ], false, false, [
			'slug' => [ 'type' => 'string' ],
		], [ 'slug' ] );

		$zip_properties = [
			'filename'    => [ 'type' => 'string', 'description' => 'Name of the zip file, e.g. my-plugin.zip.' ],
			'data_base64' => [ 'type' => 'string', 'description' => 'The zip file contents, base64-encoded. Only for small zips: for real packages use create-deploy-ticket and upload the zip from disk to the URL it returns.' ],
			'slug'        => [ 'type' => 'string', 'description' => 'Expected folder name. The call fails if the zip contains a different folder, so it can never replace another plugin or theme.' ],
			'overwrite'   => [ 'type' => 'boolean', 'default' => true, 'description' => 'Replace the installed copy when one with the same folder exists, like "Replace current with uploaded" in the admin. The installed copy is backed up first. When false, an existing copy makes the call fail.' ],
			'activate'    => [ 'type' => 'boolean', 'default' => false, 'description' => 'Activate it after installing. A replaced item that was already active stays active either way.' ],
		];
		$package_properties = [
			'type' => [ 'type' => 'string', 'enum' => CloseHub_Package_Installer::TYPES ],
			'slug' => [ 'type' => 'string', 'description' => 'Plugin folder or theme stylesheet folder name.' ],
		];

		self::ability( 'closehub/install-plugin-zip', 'Install or replace a plugin from a zip', 'Upload a plugin zip and install it exactly like Plugins > Add New > Upload Plugin, replacing the installed copy when overwrite is true (the default) after backing it up. Clears WP Rocket and OPcache. Does not activate unless activate is true.', [ self::class, 'install_plugin_zip' ], [ self::class, 'can_install_plugins' ], false, true, $zip_properties, [ 'filename', 'data_base64' ], true );

		self::ability( 'closehub/install-theme-zip', 'Install or replace a theme from a zip', 'Upload a theme zip and install it exactly like Appearance > Themes > Add New > Upload Theme, replacing the installed copy when overwrite is true (the default) after backing it up. Clears WP Rocket and OPcache. Does not activate unless activate is true.', [ self::class, 'install_theme_zip' ], [ self::class, 'can_install_themes' ], false, true, $zip_properties, [ 'filename', 'data_base64' ], true );

		self::ability( 'closehub/create-deploy-ticket', 'Create a deploy ticket for a zip upload', 'Create a single-use ticket to upload one plugin or theme zip from disk (for example with bin/closehub-deploy or curl) to the returned upload_url, sending it in the X-CloseHub-Deploy-Ticket header. The ticket is bound to the current user, this type and this slug, expires in 15 minutes and is burned on first use. The upload installs or replaces the package like install-plugin-zip / install-theme-zip, with a backup first.', [ self::class, 'create_deploy_ticket' ], [ self::class, 'can_install_package' ], false, false, $package_properties, [ 'type', 'slug' ] );

		self::ability( 'closehub/get-installed-version', 'Get installed plugin or theme version', 'Get the installed version of one plugin or theme, whether it is active, and the backups available for rollback-package. Use it to verify a deploy.', [ self::class, 'get_installed_version' ], [ self::class, 'can_view_package' ], true, true, $package_properties, [ 'type', 'slug' ] );

		self::ability( 'closehub/rollback-package', 'Roll back a plugin or theme', 'Reinstall a backup taken before a zip install replaced a plugin or theme. Uses the most recent backup unless backup names one returned by get-installed-version. The current copy is backed up first.', [ self::class, 'rollback_package' ], [ self::class, 'can_replace_package' ], false, false, $package_properties + [ 'backup' => [ 'type' => 'string' ] ], [ 'type', 'slug' ], true );

		self::ability( 'closehub/list-unused-plugins', 'List unused plugins', 'List installed plugins that are not currently active, as candidates for removal.', [ self::class, 'list_unused_plugins' ], [ self::class, 'can_view_plugins' ], true, true, [] );

		self::ability( 'closehub/update-plugins-and-core', 'Update plugins and core', 'Update every plugin with an available update and WordPress core to the latest available version.', [ self::class, 'update_plugins_and_core' ], [ self::class, 'can_update_site' ], false, false, [], [], true );

		self::ability( 'closehub/create-site-user', 'Create a client user', 'Create a WordPress user for the site\'s client with the Administrator or Editor role.', [ self::class, 'create_site_user' ], [ self::class, 'can_create_user' ], false, false, [
			'email' => [ 'type' => 'string' ], 'username' => [ 'type' => 'string' ], 'role' => [ 'type' => 'string', 'enum' => [ 'administrator', 'editor' ], 'default' => 'editor' ], 'send_notification' => [ 'type' => 'boolean', 'default' => true ],
		], [ 'email' ] );

		self::ability( 'closehub/clear-cache', 'Clear site cache', 'Purge the page cache of the active caching plugin (WP Rocket or LiteSpeed Cache). Can clear the whole site or only specific posts.', [ self::class, 'clear_cache' ], [ self::class, 'can_clear_cache' ], false, true, [
			'scope' => [ 'type' => 'string', 'enum' => [ 'all', 'posts' ], 'default' => 'all' ], 'post_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ], 'minify' => [ 'type' => 'boolean', 'default' => false ],
		] );

		self::ability( 'closehub/set-product-backorders', 'Set product backorders in bulk', 'Change only the backorders setting (no|notify|yes) of up to 500 WooCommerce products or variations. Optional sku is checked against the real SKU and mismatches are not touched. dry_run defaults to true: pass dry_run=false to save. Purges the cache of changed products afterwards.', [ self::class, 'set_product_backorders' ], [ self::class, 'can_edit_products' ], false, true, [
			'items'   => [ 'type' => 'array', 'maxItems' => 500, 'items' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'sku' => [ 'type' => 'string' ], 'backorders' => [ 'type' => 'string', 'enum' => [ 'no', 'notify', 'yes' ] ] ], 'required' => [ 'id', 'backorders' ] ] ],
			'dry_run' => [ 'type' => 'boolean', 'default' => true ],
		], [ 'items' ], true );
	}

	private static function ability( string $id, string $label, string $description, array $execute, array $permission, bool $readonly, bool $idempotent, array $properties, array $required = [], bool $destructive = false ): void {
		wp_register_ability( $id, [
			'label' => $label, 'description' => CloseHub_Network::description( $id, $description ), 'category' => 'closehub-site',
			'input_schema' => [ 'type' => 'object', 'properties' => CloseHub_Network::input_properties( $id, $properties ), 'required' => CloseHub_Network::required( $id, $required ) ],
			'execute_callback' => CloseHub_Network::execute( $id, $execute, $permission ), 'permission_callback' => CloseHub_Network::permission( $id, $permission ),
			'meta' => [ 'show_in_rest' => true, 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => $readonly, 'destructive' => $destructive, 'idempotent' => $idempotent ] ],
		] );
	}

	// ── Permission callbacks ───────────────────────────────────────────────────

	public static function can_manage_site(): bool { return current_user_can( 'manage_options' ); }
	public static function can_edit_post_meta( $input ): bool { return current_user_can( 'edit_post', absint( $input['post_id'] ?? 0 ) ); }
	public static function can_reassign_posts(): bool { return current_user_can( 'edit_others_posts' ); }
	public static function can_install_plugins(): bool { return current_user_can( 'install_plugins' ); }
	public static function can_install_themes(): bool { return current_user_can( 'install_themes' ); }
	public static function can_install_package( $input ): bool { return current_user_can( 'theme' === ( $input['type'] ?? '' ) ? 'install_themes' : 'install_plugins' ); }
	public static function can_view_package( $input ): bool { return current_user_can( 'theme' === ( $input['type'] ?? '' ) ? 'switch_themes' : 'activate_plugins' ); }
	public static function can_replace_package( $input ): bool {
		return 'theme' === ( $input['type'] ?? '' )
			? current_user_can( 'install_themes' ) && current_user_can( 'update_themes' )
			: current_user_can( 'install_plugins' ) && current_user_can( 'update_plugins' );
	}
	public static function can_view_plugins(): bool { return current_user_can( 'activate_plugins' ); }
	public static function can_update_site(): bool { return current_user_can( 'update_plugins' ) && current_user_can( 'update_core' ); }
	/** WP Rocket registers rocket_purge_cache so non-admin roles can be allowed to purge; respect it alongside manage_options. */
	public static function can_edit_products(): bool { return current_user_can( 'edit_products' ); }
	public static function can_clear_cache(): bool { return current_user_can( 'rocket_purge_cache' ) || current_user_can( 'manage_options' ); }

	/** A caller may only request the administrator role if they can promote users to it. */
	public static function can_create_user( $input ): bool {
		$role = sanitize_key( (string) ( is_array( $input ) ? ( $input['role'] ?? 'editor' ) : 'editor' ) );
		return current_user_can( 'create_users' ) && ( 'administrator' !== $role || current_user_can( 'promote_users' ) );
	}

	// ── Domain search-replace ──────────────────────────────────────────────────

	/**
	 * There is no WordPress core API for a generic, serialization-safe
	 * search-replace across tables, so this reads/writes $wpdb directly
	 * (the same exception AGENTS.md documents for CloseHub_OAuth's tables).
	 * Table and column names below are fixed identifiers, never user input,
	 * so they are safe to interpolate; only values go through $wpdb->prepare().
	 */
	public static function search_replace_domain( $input ): array|WP_Error {
		global $wpdb;

		$from = trim( (string) ( $input['old_domain'] ?? '' ) );
		$to   = trim( (string) ( $input['new_domain'] ?? '' ) );
		if ( '' === $from || '' === $to ) {
			return new WP_Error( 'closehub_search_replace_invalid', 'old_domain and new_domain are required.', [ 'status' => 400 ] );
		}

		$dry_run = ! empty( $input['dry_run'] );
		$tables  = [
			$wpdb->options     => [ 'primary' => 'option_id', 'columns' => [ 'option_value' ] ],
			$wpdb->posts       => [ 'primary' => 'ID', 'columns' => [ 'post_content', 'post_content_filtered', 'post_title', 'post_excerpt' ] ], // guid intentionally skipped
			$wpdb->postmeta    => [ 'primary' => 'meta_id', 'columns' => [ 'meta_value' ] ],
			$wpdb->comments    => [ 'primary' => 'comment_ID', 'columns' => [ 'comment_content', 'comment_author_url' ] ],
			$wpdb->commentmeta => [ 'primary' => 'meta_id', 'columns' => [ 'meta_value' ] ],
			$wpdb->usermeta    => [ 'primary' => 'umeta_id', 'columns' => [ 'meta_value' ] ],
			$wpdb->termmeta    => [ 'primary' => 'meta_id', 'columns' => [ 'meta_value' ] ],
		];

		$report = [];
		foreach ( $tables as $table => $spec ) {
			$changed = 0;
			foreach ( $spec['columns'] as $column ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table/$column are fixed identifiers above, not user input.
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$spec['primary']} AS row_id, {$column} AS value FROM {$table} WHERE {$column} LIKE %s", '%' . $wpdb->esc_like( $from ) . '%' ) );

				foreach ( $rows as $row ) {
					$new_value = self::replace_serialized_value( (string) $row->value, $from, $to );
					if ( $new_value === $row->value ) {
						continue;
					}
					++$changed;
					if ( ! $dry_run ) {
						$wpdb->update( $table, [ $column => $new_value ], [ $spec['primary'] => $row->row_id ] );
					}
				}
			}
			if ( $changed > 0 ) {
				$report[ $table ] = $changed;
			}
		}

		return [ 'dry_run' => $dry_run, 'changed_rows' => $report, 'total_changed_rows' => array_sum( $report ) ];
	}

	/** Replace $from with $to inside a value, re-serializing it if it was a serialized PHP value. */
	public static function replace_serialized_value( string $value, string $from, string $to ): string {
		if ( is_serialized( $value ) ) {
			$unserialized = @unserialize( $value ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $unserialized || 'b:0;' === $value ) {
				return serialize( self::recursive_replace( $unserialized, $from, $to ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			}
		}
		return str_replace( $from, $to, $value );
	}

	private static function recursive_replace( mixed $data, string $from, string $to ): mixed {
		if ( is_string( $data ) ) {
			return str_replace( $from, $to, $data );
		}
		if ( is_array( $data ) ) {
			$out = [];
			foreach ( $data as $key => $value ) {
				$out[ is_string( $key ) ? str_replace( $from, $to, $key ) : $key ] = self::recursive_replace( $value, $from, $to );
			}
			return $out;
		}
		if ( is_object( $data ) ) {
			foreach ( $data as $key => $value ) {
				$data->$key = self::recursive_replace( $value, $from, $to );
			}
		}
		return $data;
	}

	// ── robots.txt ──────────────────────────────────────────────────────────────

	public static function set_robots_txt( $input ): array|WP_Error {
		$content = (string) ( $input['content'] ?? '' );
		if ( '' === trim( $content ) ) {
			return new WP_Error( 'closehub_robots_txt_empty', 'content is required.', [ 'status' => 400 ] );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$path = trailingslashit( ABSPATH ) . 'robots.txt';
			if ( $wp_filesystem->is_writable( ABSPATH ) && $wp_filesystem->put_contents( $path, $content, FS_CHMOD_FILE ) ) {
				return [ 'mode' => 'physical', 'path' => $path ];
			}
		}

		update_option( 'closehub_virtual_robots_txt', $content );
		return [ 'mode' => 'virtual' ];
	}

	/** Served via the robots_txt filter when no physical robots.txt could be written. */
	public static function filter_virtual_robots_txt( string $output ): string {
		$content = get_option( 'closehub_virtual_robots_txt' );
		return $content ? $content : $output;
	}

	// ── Per-page noindex ────────────────────────────────────────────────────────

	public static function set_post_noindex( $input ): array|WP_Error {
		$post_id = absint( $input['post_id'] ?? 0 );
		$noindex = ! empty( $input['noindex'] );

		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'closehub_post_not_found', 'Post not found.', [ 'status' => 404 ] );
		}

		if ( defined( 'RANK_MATH_VERSION' ) ) {
			update_post_meta( $post_id, 'rank_math_robots', $noindex ? [ 'noindex' ] : [] );
		} elseif ( defined( 'WPSEO_VERSION' ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', $noindex ? '1' : '0' );
		} elseif ( defined( 'SEOPRESS_VERSION' ) ) {
			// SEOPress stores 'yes' when the per-post noindex checkbox is ticked and drops the meta otherwise.
			if ( $noindex ) {
				update_post_meta( $post_id, '_seopress_robots_index', 'yes' );
			} else {
				delete_post_meta( $post_id, '_seopress_robots_index' );
			}
		} else {
			return new WP_Error( 'closehub_seo_plugin_missing', 'No supported SEO plugin (Rank Math, Yoast or SEOPress) is active.', [ 'status' => 503 ] );
		}

		return [ 'post_id' => $post_id, 'noindex' => $noindex ];
	}

	// ── Permalinks ──────────────────────────────────────────────────────────────

	public static function flush_permalinks(): array {
		// On multisite, CloseHub_Network runs this after switch_to_blog(). WordPress does not re-register
		// the target site's post types and taxonomies on a switch, so flushing here would store rules built
		// only from what the site that received the request registered, leaving the target's own custom
		// post types without rules. Drop the stored rules instead: WordPress regenerates them, in the
		// site's own context, on its next request (warmed up below).
		if ( self::is_switched_to_other_site() ) {
			delete_option( 'rewrite_rules' );
			wp_remote_get( home_url( '/' ), [ 'blocking' => false, 'timeout' => 1 ] );
			return [ 'flushed' => true, 'deferred' => true ];
		}

		flush_rewrite_rules( false );
		return [ 'flushed' => true ];
	}

	/** True when a multisite switch_to_blog() put us on a site other than the one that received the request. */
	private static function is_switched_to_other_site(): bool {
		if ( ! function_exists( 'ms_is_switched' ) || ! ms_is_switched() ) {
			return false;
		}
		$stack = $GLOBALS['_wp_switched_stack'] ?? [];
		return $stack && (int) $stack[0] !== get_current_blog_id();
	}

	// ── .htaccess ───────────────────────────────────────────────────────────────

	public static function get_htaccess(): array|WP_Error {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$path = trailingslashit( get_home_path() ) . '.htaccess';

		if ( ! file_exists( $path ) ) {
			return [ 'exists' => false, 'content' => null ];
		}
		if ( ! WP_Filesystem() ) {
			return new WP_Error( 'closehub_filesystem_unavailable', 'Could not access the filesystem.', [ 'status' => 500 ] );
		}

		global $wp_filesystem;
		return [ 'exists' => true, 'content' => $wp_filesystem->get_contents( $path ) ];
	}

	// ── Timezone / admin email ─────────────────────────────────────────────────

	public static function set_site_settings( $input ): array|WP_Error {
		$timezone    = trim( (string) ( $input['timezone'] ?? '' ) );
		$admin_email = trim( (string) ( $input['admin_email'] ?? '' ) );
		$result      = [];

		if ( '' !== $timezone ) {
			if ( ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
				return new WP_Error( 'closehub_invalid_timezone', 'Invalid timezone identifier.', [ 'status' => 400 ] );
			}
			update_option( 'timezone_string', $timezone );
			update_option( 'gmt_offset', '' );
			$result['timezone'] = $timezone;
		}

		if ( '' !== $admin_email ) {
			if ( ! is_email( $admin_email ) ) {
				return new WP_Error( 'closehub_invalid_email', 'Invalid admin email address.', [ 'status' => 400 ] );
			}
			update_option( 'admin_email', $admin_email );
			$result['admin_email'] = $admin_email;
		}

		if ( ! $result ) {
			return new WP_Error( 'closehub_no_settings_provided', 'Provide at least a timezone or admin_email.', [ 'status' => 400 ] );
		}

		return $result;
	}

	// ── Bulk author reassign ───────────────────────────────────────────────────

	public static function reassign_posts_author( $input ): array|WP_Error {
		$from = absint( $input['from_author_id'] ?? 0 );
		$to   = absint( $input['to_author_id'] ?? 0 );
		if ( ! $from || ! $to ) {
			return new WP_Error( 'closehub_reassign_invalid', 'from_author_id and to_author_id are required.', [ 'status' => 400 ] );
		}
		if ( ! get_userdata( $to ) ) {
			return new WP_Error( 'closehub_reassign_target_missing', 'to_author_id does not match an existing user.', [ 'status' => 404 ] );
		}

		$post_ids = get_posts( [
			'author'      => $from,
			'post_type'   => sanitize_key( (string) ( $input['post_type'] ?? 'post' ) ),
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		] );

		$results = [];
		foreach ( $post_ids as $post_id ) {
			$updated   = wp_update_post( [ 'ID' => $post_id, 'post_author' => $to ], true );
			$results[] = [ 'post_id' => $post_id, 'success' => ! is_wp_error( $updated ) ];
		}

		return [
			'reassigned' => count( array_filter( $results, static fn( $r ) => $r['success'] ) ),
			'total'      => count( $results ),
			'results'    => $results,
		];
	}

	// ── WordPress.org plugin install ───────────────────────────────────────────

	public static function install_wp_org_plugin( $input ): array|WP_Error {
		$slug = sanitize_key( (string) ( $input['slug'] ?? '' ) );
		if ( '' === $slug ) {
			return new WP_Error( 'closehub_plugin_slug_required', 'slug is required.', [ 'status' => 400 ] );
		}

		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$api = plugins_api( 'plugin_information', [ 'slug' => $slug, 'fields' => [ 'sections' => false ] ] );
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $api->download_link );

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result ) {
			return new WP_Error( 'closehub_plugin_install_failed', implode( ' ', $skin->get_upgrade_messages() ) ?: 'Plugin installation failed.', [ 'status' => 500 ] );
		}

		return [ 'slug' => $slug, 'plugin_file' => $upgrader->plugin_info(), 'installed' => true, 'activated' => false ];
	}

	// ── Zip upload (plugins and themes) ─────────────────────────────────────────

	public static function install_plugin_zip( $input ): array|WP_Error {
		return self::install_zip_payload( 'plugin', is_array( $input ) ? $input : [] );
	}

	public static function install_theme_zip( $input ): array|WP_Error {
		return self::install_zip_payload( 'theme', is_array( $input ) ? $input : [] );
	}

	public static function create_deploy_ticket( $input ): array|WP_Error {
		$type = (string) ( $input['type'] ?? '' );
		$slug = (string) ( $input['slug'] ?? '' );
		if ( ! in_array( $type, CloseHub_Package_Installer::TYPES, true ) || ! CloseHub_Package_Installer::valid_slug( $slug ) ) {
			return new WP_Error( 'closehub_package_invalid_slug', 'A valid type (plugin or theme) and slug are required.', [ 'status' => 400 ] );
		}
		if ( ! wp_is_file_mod_allowed( 'closehub_zip_install' ) ) {
			return new WP_Error( 'closehub_file_mods_disabled', 'File modifications are disabled on this site (DISALLOW_FILE_MODS).', [ 'status' => 403 ] );
		}
		return CloseHub_Deploy_Ticket::issue( get_current_user_id(), $type, $slug ) + [
			'type'       => $type,
			'slug'       => $slug,
			'upload_url' => add_query_arg( [ 'type' => $type, 'slug' => $slug ], rest_url( CloseHub_REST_API::NAMESPACE . '/packages/install' ) ),
			'header'     => CloseHub_Deploy_Ticket::HEADER,
		];
	}

	public static function get_installed_version( $input ): array|WP_Error {
		$type = (string) ( $input['type'] ?? '' );
		$slug = (string) ( $input['slug'] ?? '' );
		if ( ! in_array( $type, CloseHub_Package_Installer::TYPES, true ) || ! CloseHub_Package_Installer::valid_slug( $slug ) ) {
			return new WP_Error( 'closehub_package_invalid_slug', 'A valid type (plugin or theme) and slug are required.', [ 'status' => 400 ] );
		}
		$installed = CloseHub_Package_Installer::installed( $type, $slug );
		return [ 'type' => $type, 'slug' => $slug, 'installed' => null !== $installed ] + ( $installed ?? [] ) + [ 'backups' => CloseHub_Package_Installer::backups( $type, $slug ) ];
	}

	public static function rollback_package( $input ): array|WP_Error {
		return CloseHub_Package_Installer::rollback( (string) ( $input['type'] ?? '' ), (string) ( $input['slug'] ?? '' ), (string) ( $input['backup'] ?? '' ) );
	}

	private static function install_zip_payload( string $type, array $input ): array|WP_Error {
		$zip = self::write_zip_to_temp_file( $input );
		if ( is_wp_error( $zip ) ) {
			return $zip;
		}
		$result = CloseHub_Package_Installer::install( $type, $zip, [
			'slug'      => (string) ( $input['slug'] ?? '' ),
			'overwrite' => ! array_key_exists( 'overwrite', $input ) || ! empty( $input['overwrite'] ),
			'activate'  => ! empty( $input['activate'] ),
		] );
		wp_delete_file( $zip );
		return $result;
	}

	/**
	 * Validate the zip payload and write it to a temp file the upgrader can read.
	 * The caller must delete the returned file.
	 */
	private static function write_zip_to_temp_file( array $input ): string|WP_Error {
		if ( ! wp_is_file_mod_allowed( 'closehub_zip_install' ) ) {
			return new WP_Error( 'closehub_file_mods_disabled', 'File modifications are disabled on this site (DISALLOW_FILE_MODS).', [ 'status' => 403 ] );
		}
		if ( ! isset( $input['filename'] ) || ! is_string( $input['filename'] ) || '' === $input['filename'] ) {
			return new WP_Error( 'closehub_missing_filename', 'filename is required.', [ 'status' => 400 ] );
		}
		if ( ! isset( $input['data_base64'] ) || ! is_string( $input['data_base64'] ) || '' === $input['data_base64'] ) {
			return new WP_Error( 'closehub_missing_data_base64', 'data_base64 is required.', [ 'status' => 400 ] );
		}
		$filename = sanitize_file_name( $input['filename'] );
		if ( '' === $filename || 'zip' !== strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
			return new WP_Error( 'closehub_invalid_filename', 'filename must be a .zip file name.', [ 'status' => 400 ] );
		}
		$contents = base64_decode( $input['data_base64'], true );
		if ( false === $contents || '' === $contents ) {
			return new WP_Error( 'closehub_invalid_data_base64', 'data_base64 must be valid, non-empty base64 data.', [ 'status' => 400 ] );
		}
		$max_size = wp_max_upload_size();
		if ( $max_size <= 0 || strlen( $contents ) > $max_size ) {
			return new WP_Error( 'closehub_zip_too_large', 'The decoded zip exceeds this site\'s maximum upload size.', [ 'status' => 413 ] );
		}
		if ( ! str_starts_with( $contents, "PK\x03\x04" ) ) {
			return new WP_Error( 'closehub_invalid_zip', 'The uploaded data is not a zip archive.', [ 'status' => 400 ] );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$path = wp_tempnam( $filename );
		if ( ! $path || false === file_put_contents( $path, $contents ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'closehub_zip_write_failed', 'Could not write the zip to a temporary file.', [ 'status' => 500 ] );
		}

		return $path;
	}

	// ── Unused plugins ──────────────────────────────────────────────────────────

	public static function list_unused_plugins(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$active = get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			// Server-wide result: a plugin active on any one subsite is in use, not just on the current site.
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
			foreach ( get_sites( [ 'number' => 0, 'fields' => 'ids' ] ) as $site_id ) {
				$active = array_merge( $active, (array) get_blog_option( (int) $site_id, 'active_plugins', [] ) );
			}
			$active = array_unique( $active );
		}

		$plugins = [];
		foreach ( get_plugins() as $file => $data ) {
			if ( in_array( $file, $active, true ) ) {
				continue;
			}
			$plugins[] = [ 'file' => $file, 'name' => $data['Name'], 'version' => $data['Version'] ];
		}

		return [ 'plugins' => $plugins, 'total' => count( $plugins ) ];
	}

	// ── Plugin/core updates ─────────────────────────────────────────────────────

	public static function update_plugins_and_core(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';

		wp_update_plugins();
		$plugin_updates = get_plugin_updates();
		$plugin_results = [];

		if ( $plugin_updates ) {
			$upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
			$files    = array_keys( $plugin_updates );
			$results  = $upgrader->bulk_upgrade( $files );

			foreach ( $files as $file ) {
				$plugin_results[] = [ 'plugin' => $file, 'success' => ! empty( $results[ $file ] ) && ! is_wp_error( $results[ $file ] ) ];
			}
		}

		wp_version_check();
		$core_updates = get_core_updates();
		$core_result  = [ 'attempted' => false, 'success' => null ];

		if ( $core_updates && ! empty( $core_updates[0]->response ) && 'latest' !== $core_updates[0]->response ) {
			$core_upgrader            = new Core_Upgrader( new Automatic_Upgrader_Skin() );
			$core_result['attempted'] = true;
			$upgrade_result           = $core_upgrader->upgrade( $core_updates[0] );
			$core_result['success']   = ! is_wp_error( $upgrade_result );
			if ( is_wp_error( $upgrade_result ) ) {
				$core_result['error'] = $upgrade_result->get_error_message();
			}
		}

		return [ 'plugins' => $plugin_results, 'core' => $core_result ];
	}

	// ── Client user creation ────────────────────────────────────────────────────

	public static function create_site_user( $input ): array|WP_Error {
		$email    = sanitize_email( (string) ( $input['email'] ?? '' ) );
		$role     = sanitize_key( (string) ( $input['role'] ?? 'editor' ) );
		$username = sanitize_user( (string) ( $input['username'] ?? '' ), true );

		if ( ! is_email( $email ) ) {
			return new WP_Error( 'closehub_invalid_email', 'A valid email is required.', [ 'status' => 400 ] );
		}
		if ( ! in_array( $role, [ 'administrator', 'editor' ], true ) ) {
			return new WP_Error( 'closehub_invalid_role', 'role must be administrator or editor.', [ 'status' => 400 ] );
		}
		if ( '' === $username ) {
			$username = sanitize_user( strstr( $email, '@', true ) ?: $email, true );
		}
		if ( username_exists( $username ) || email_exists( $email ) ) {
			return new WP_Error( 'closehub_user_exists', 'A user with that username or email already exists.', [ 'status' => 409 ] );
		}

		$user_id = wp_insert_user( [
			'user_login' => $username,
			'user_email' => $email,
			'user_pass'  => wp_generate_password( 20 ),
			'role'       => $role,
		] );

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		if ( is_multisite() && ! is_user_member_of_blog( $user_id, get_current_blog_id() ) ) {
			add_user_to_blog( get_current_blog_id(), $user_id, $role );
		}

		if ( ! isset( $input['send_notification'] ) || $input['send_notification'] ) {
			wp_new_user_notification( $user_id, null, 'user' );
		}

		return [ 'user_id' => $user_id, 'username' => $username, 'email' => $email, 'role' => $role ];
	}

	// ── Cache purge ─────────────────────────────────────────────────────────────

	/**
	 * Purges the current blog's page cache through the first active provider.
	 * On multisite this only touches the current blog, like every other site
	 * ability; WP Rocket's functions resolve the blog's own URLs.
	 */
	public static function clear_cache( $input ): array|WP_Error {
		$scope  = (string) ( $input['scope'] ?? 'all' );
		$minify = ! empty( $input['minify'] );
		if ( ! in_array( $scope, [ 'all', 'posts' ], true ) ) {
			return new WP_Error( 'closehub_cache_invalid_scope', 'scope must be all or posts.', [ 'status' => 400 ] );
		}

		$post_ids = [];
		$invalid  = [];
		if ( 'posts' === $scope ) {
			$requested = array_values( array_unique( array_map( 'absint', (array) ( $input['post_ids'] ?? [] ) ) ) );
			if ( ! $requested ) {
				return new WP_Error( 'closehub_cache_post_ids_required', 'post_ids is required when scope is posts.', [ 'status' => 400 ] );
			}
			foreach ( $requested as $post_id ) {
				if ( $post_id && get_post( $post_id ) ) {
					$post_ids[] = $post_id;
				} else {
					$invalid[] = $post_id;
				}
			}
			if ( ! $post_ids ) {
				return new WP_Error( 'closehub_cache_posts_not_found', 'None of the given post_ids match an existing post.', [ 'status' => 404, 'invalid_post_ids' => $invalid ] );
			}
		}

		$providers = self::cache_providers();
		$slug      = self::detect_cache_provider( $providers );
		if ( null === $slug ) {
			$labels = implode( ', ', array_filter( array_map( static fn( $p ) => $p['label'] ?? '', $providers ) ) );
			return new WP_Error( 'closehub_cache_no_provider', sprintf( 'No supported cache plugin is active (supported: %s).', $labels ), [ 'status' => 503 ] );
		}

		$result = call_user_func( $providers[ $slug ]['purge'], $scope, $post_ids, $minify );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$output = [ 'provider' => $slug, 'scope' => $scope, 'cleared' => ! empty( $result['cleared'] ), 'post_ids' => array_values( (array) ( $result['post_ids'] ?? [] ) ) ];
		if ( ! empty( $result['failed_post_ids'] ) ) {
			$output['failed_post_ids'] = array_values( $result['failed_post_ids'] );
		}
		if ( $invalid ) {
			$output['invalid_post_ids'] = $invalid;
		}
		if ( $minify ) {
			$output['minify_cleared'] = ! empty( $result['minify_cleared'] );
		}
		return $output;
	}

	/**
	 * Bulk-set only the backorders field of WooCommerce products/variations.
	 * Never touches stock, price or any other field. dry_run defaults to true.
	 */
	public static function set_product_backorders( $input ): array|WP_Error {
		$items = is_array( $input ) ? ( $input['items'] ?? null ) : null;
		if ( ! is_array( $items ) || ! $items ) {
			return new WP_Error( 'closehub_backorders_items_required', 'items must be a non-empty array.', [ 'status' => 400 ] );
		}
		if ( count( $items ) > 500 ) {
			return new WP_Error( 'closehub_backorders_too_many', 'items accepts at most 500 elements.', [ 'status' => 400 ] );
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			return new WP_Error( 'closehub_woocommerce_inactive', 'WooCommerce is not active.', [ 'status' => 503 ] );
		}

		$dry_run = ! array_key_exists( 'dry_run', $input ) || ! empty( $input['dry_run'] );
		$results = [];
		$counts  = [ 'changed' => 0, 'unchanged' => 0, 'would_change' => 0, 'error' => 0 ];
		$purge   = [];

		foreach ( $items as $item ) {
			$item   = is_array( $item ) ? $item : [];
			$id     = absint( $item['id'] ?? 0 );
			$wanted = (string) ( $item['backorders'] ?? '' );
			$row    = [ 'id' => $id, 'sku' => isset( $item['sku'] ) ? (string) $item['sku'] : '', 'before' => null, 'after' => null, 'status' => 'error' ];

			if ( ! $id || ! in_array( $wanted, [ 'no', 'notify', 'yes' ], true ) ) {
				$row['message'] = 'Each item needs a positive id and backorders of no, notify or yes.';
			} else {
				$product = wc_get_product( $id );
				if ( ! $product ) {
					$row['message'] = 'Product not found.';
				} elseif ( isset( $item['sku'] ) && '' !== (string) $item['sku'] && (string) $item['sku'] !== (string) $product->get_sku() ) {
					$row['message'] = sprintf( 'SKU mismatch: expected "%s", product has "%s".', (string) $item['sku'], (string) $product->get_sku() );
					$row['before']  = (string) $product->get_backorders();
				} else {
					$row['sku']    = (string) $product->get_sku();
					$before        = (string) $product->get_backorders();
					$row['before'] = $before;
					if ( $before === $wanted ) {
						$row['after']  = $before;
						$row['status'] = 'unchanged';
					} elseif ( $dry_run ) {
						$row['after']  = $wanted;
						$row['status'] = 'would_change';
					} else {
						$product->set_backorders( $wanted );
						$product->save();
						$row['after']  = $wanted;
						$row['status'] = 'changed';
						$purge[ $id ]  = $id;
						$parent_id     = (int) $product->get_parent_id();
						if ( $parent_id ) {
							$purge[ $parent_id ] = $parent_id;
						}
					}
				}
			}

			++$counts[ $row['status'] ];
			$results[] = $row;
		}

		$output = [ 'dry_run' => $dry_run, 'counts' => $counts, 'items' => $results ];
		if ( $purge ) {
			$cache = self::clear_cache( [ 'scope' => 'posts', 'post_ids' => array_values( $purge ) ] );
			$output['cache'] = is_wp_error( $cache ) ? [ 'cleared' => false, 'message' => $cache->get_error_message() ] : $cache;
		}
		return $output;
	}

	/**
	 * Supported cache providers, keyed by slug. Each entry has a `label`, an
	 * `is_active` callable, and a `purge( string $scope, int[] $post_ids, bool $minify )`
	 * callable returning `{ cleared, post_ids, failed_post_ids?, minify_cleared? }`
	 * or a WP_Error. Filterable so more cache plugins can be added without
	 * changing the ability's input/output contract; the first active one wins.
	 */
	private static function cache_providers(): array {
		return (array) apply_filters( 'closehub_clear_cache_providers', [
			'wp-rocket' => [
				'label'     => 'WP Rocket',
				'is_active' => static fn(): bool => function_exists( 'rocket_clean_domain' ) && function_exists( 'rocket_clean_post' ),
				'purge'     => [ self::class, 'purge_wp_rocket' ],
			],
			'litespeed' => [
				'label'     => 'LiteSpeed Cache',
				'is_active' => static fn(): bool => defined( 'LSCWP_V' ) && has_action( 'litespeed_purge_all' ) && has_action( 'litespeed_purge_post' ),
				'purge'     => [ self::class, 'purge_litespeed' ],
			],
		] );
	}

	private static function detect_cache_provider( array $providers ): ?string {
		foreach ( $providers as $slug => $provider ) {
			if ( isset( $provider['is_active'], $provider['purge'] ) && is_callable( $provider['is_active'] ) && is_callable( $provider['purge'] ) && call_user_func( $provider['is_active'] ) ) {
				return (string) $slug;
			}
		}
		return null;
	}

	/** Uses WP Rocket's public API only; never deletes files under wp-content/cache/wp-rocket/ directly. */
	public static function purge_wp_rocket( string $scope, array $post_ids, bool $minify ): array {
		$result = [ 'cleared' => false, 'post_ids' => [], 'failed_post_ids' => [] ];

		// WP Rocket's purge functions return void (not false) when they skip: while importing, and
		// rocket_clean_domain() only runs once per request (so a second call after switch_to_blog()
		// is a no-op). Detect those cases up front instead of reading void as success.
		$importing = function_exists( 'rocket_is_importing' ) && rocket_is_importing();

		if ( 'all' === $scope ) {
			// Older WP Rocket versions always return void; only an explicit false is a failure.
			$result['cleared'] = ! $importing && ! did_action( 'rocket_after_clean_domain' ) && function_exists( 'rocket_clean_domain' ) && false !== rocket_clean_domain(); // With preload enabled, WP Rocket re-warms the cache itself.
		} else {
			foreach ( $post_ids as $post_id ) {
				if ( ! $importing && function_exists( 'rocket_clean_post' ) && false !== rocket_clean_post( $post_id ) ) {
					$result['post_ids'][] = $post_id;
				} else {
					$result['failed_post_ids'][] = $post_id;
				}
			}
			$result['cleared'] = (bool) $result['post_ids'];
		}

		if ( $minify ) {
			$result['minify_cleared'] = false;
			if ( function_exists( 'rocket_clean_minify' ) ) {
				rocket_clean_minify();
				$result['minify_cleared'] = true;
			}
		}

		return $result;
	}

	/**
	 * Uses LiteSpeed Cache's public `litespeed_purge_*` actions only. LiteSpeed
	 * queues purges and sends them to the server as an X-LiteSpeed-Purge header
	 * when this request ends, so "cleared" means the purge was queued.
	 */
	public static function purge_litespeed( string $scope, array $post_ids, bool $minify ): array {
		$result = [ 'cleared' => false, 'post_ids' => [], 'failed_post_ids' => [] ];

		if ( 'all' === $scope ) {
			// purge_all also clears LiteSpeed's combined/minified CSS/JS.
			do_action( 'litespeed_purge_all', 'CloseHub clear-cache' );
			$result['cleared'] = true;
		} else {
			foreach ( $post_ids as $post_id ) {
				// litespeed_purge_post silently ignores posts outside these statuses.
				if ( in_array( get_post_status( $post_id ), [ 'publish', 'trash', 'private', 'draft' ], true ) ) {
					do_action( 'litespeed_purge_post', $post_id );
					$result['post_ids'][] = $post_id;
				} else {
					$result['failed_post_ids'][] = $post_id;
				}
			}
			$result['cleared'] = (bool) $result['post_ids'];
		}

		if ( $minify ) {
			// LiteSpeed has no public action to clear only CSS/JS; purge_all is the one that does it.
			$result['minify_cleared'] = 'all' === $scope;
		}

		return $result;
	}
}
