<?php

defined( 'ABSPATH' ) || exit;

/** OAuth 2.1 server for the CloseHub MCP endpoint. */
class CloseHub_OAuth {
	private const NS = 'closehub-oauth/v1';
	private const SCOPE = 'mcp:tools';
	private const DB_VERSION = '4';
	private const CLIENT_ID_MAX_LENGTH = 191;
	private const CLIENT_METADATA_CACHE_TTL = 300;
	private const MANAGED_DISCOVERY_OPTION = 'closehub_oauth_managed_discovery';
	private const METADATA_REPAIR_OPTION = 'closehub_oauth_metadata_needs_regeneration';
	private const HTACCESS_BEGIN = '# BEGIN CloseHub OAuth Discovery';
	private const HTACCESS_END = '# END CloseHub OAuth Discovery';
	private const MIME_HTACCESS_BEGIN = '# BEGIN CloseHub OAuth Discovery MIME';
	private const MIME_HTACCESS_END = '# END CloseHub OAuth Discovery MIME';

	/** How the current MCP request authenticated, for the request log. */
	private static array $last_auth = [ 'auth' => '', 'client_id' => '' ];

	/** @return array{auth:string,client_id:string} '' auth when this request was not a Bearer MCP call. */
	public static function last_auth(): array {
		return self::$last_auth;
	}

	public static function init(): void {
		self::maybe_upgrade();
		add_action( 'init', [ self::class, 'well_known' ], 1 );
		add_action( 'rest_api_init', [ self::class, 'routes' ] );
		add_filter( 'rest_authentication_errors', [ self::class, 'authenticate' ], 5 );
		add_filter( 'rest_pre_serve_request', [ self::class, 'serve_html_response' ], 10, 4 );
		add_action( 'update_option_home', [ self::class, 'refresh_well_known_files' ], 10, 2 );
		add_action( 'update_option_siteurl', [ self::class, 'refresh_well_known_files' ], 10, 2 );
	}

	/**
	 * The REST server JSON-encodes every response by default; the consent
	 * page needs to serve real HTML instead. Same pattern WordPress core
	 * itself uses for oEmbed's non-JSON responses.
	 */
	public static function serve_html_response( $served, WP_REST_Response $result, WP_REST_Request $request, $server ) {
		if ( self::NS . '/authorize' !== ltrim( (string) $request->get_route(), '/' ) || ! is_string( $result->get_data() ) ) {
			return $served;
		}
		status_header( $result->get_status() );
		header( 'Content-Type: text/html; charset=utf-8' );
		foreach ( $result->get_headers() as $name => $value ) {
			if ( 'Content-Type' !== $name ) {
				header( "{$name}: {$value}" );
			}
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already-escaped HTML built by consent_page().
		return true;
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::table( 'clients' ) . " (client_id varchar(191) NOT NULL, client_name varchar(191) NOT NULL, redirect_uris longtext NOT NULL, created_at datetime NOT NULL, PRIMARY KEY (client_id)) {$charset};" );
		dbDelta( 'CREATE TABLE ' . self::table( 'codes' ) . " (code_hash char(64) NOT NULL, client_id varchar(191) NOT NULL, user_id bigint(20) unsigned NOT NULL, redirect_uri text NOT NULL, challenge varchar(128) NOT NULL, expires_at datetime NOT NULL, used tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY (code_hash), KEY expires_at (expires_at)) {$charset};" );
		dbDelta( 'CREATE TABLE ' . self::table( 'tokens' ) . " (access_hash char(64) NOT NULL, refresh_hash char(64) NOT NULL, client_id varchar(191) NOT NULL, user_id bigint(20) unsigned NOT NULL, expires_at datetime NOT NULL, refresh_expires_at datetime NOT NULL, revoked tinyint(1) NOT NULL DEFAULT 0, created_at datetime NOT NULL, PRIMARY KEY (access_hash), UNIQUE KEY refresh_hash (refresh_hash), KEY user_id (user_id)) {$charset};" );
		update_option( 'closehub_oauth_db_version', self::DB_VERSION, false );
	}

	/**
	 * Write OAuth discovery metadata for servers that serve .well-known files
	 * directly instead of passing those requests to WordPress.
	 */
	public static function ensure_well_known_files(): bool {
		if ( is_multisite() && ! is_main_site() ) {
			return true;
		}

		$directory = self::well_known_directory();
		if ( ! self::ensure_well_known_directory( $directory ) ) {
			return false;
		}
		if ( ! self::can_write_well_known_files( $directory ) ) {
			return false;
		}

		$written = true;
		foreach ( self::well_known_metadata() as $filename => $metadata ) {
			$written = self::write_well_known_file( $directory . '/' . $filename, $metadata ) && $written;
		}
		$written = self::ensure_well_known_content_type( $directory ) && $written;

		if ( $written && ! self::well_known_files_need_regeneration() ) {
			delete_option( self::METADATA_REPAIR_OPTION );
			return true;
		}
		return false;
	}

	/**
	 * Initialize the WordPress filesystem transport. When direct writes are not
	 * available, this renders WordPress's built-in credentials form in wp-admin.
	 */
	public static function initialize_filesystem( string $url, string $action = 'closehub_regenerate_oauth_metadata' ): bool {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		// request_filesystem_credentials() only carries explicitly listed POST
		// fields through its credentials form. Keep both the action flag and the
		// nonce, otherwise the second request fails check_admin_referer().
		$extra_fields = [ $action, '_wpnonce' ];
		$credentials = request_filesystem_credentials( $url, '', false, false, $extra_fields );
		if ( false === $credentials ) {
			return false;
		}
		if ( ! WP_Filesystem( $credentials ) ) {
			request_filesystem_credentials( $url, '', true, false, $extra_fields );
			return false;
		}

		return true;
	}

	/** Whether the static OAuth discovery metadata is missing or stale. */
	public static function well_known_files_need_regeneration(): bool {
		if ( is_multisite() && ! is_main_site() ) {
			return false;
		}

		if ( get_option( self::METADATA_REPAIR_OPTION, false ) ) {
			return true;
		}
		$directory = self::well_known_directory();
		if ( ! self::path_is_dir( $directory ) ) {
			return true;
		}

		foreach ( self::well_known_metadata() as $filename => $metadata ) {
			$path = $directory . '/' . $filename;
			$json = self::well_known_json( $metadata );
			if ( false === $json || self::read_contents( $path ) !== $json ) {
				return true;
			}
		}

		return false;
	}

	/** Return the static discovery documents keyed by their required filenames. */
	public static function well_known_file_contents(): array {
		$contents = [];
		foreach ( self::well_known_metadata() as $filename => $metadata ) {
			$json = self::well_known_json( $metadata );
			if ( false !== $json ) {
				$contents[ $filename ] = $json;
			}
		}

		return $contents;
	}

	/** Enable Apache routing of OAuth discovery requests through WordPress. */
	public static function enable_managed_discovery(): bool {
		if ( is_multisite() && ! is_main_site() ) {
			return false;
		}

		$directory = self::well_known_directory();
		if ( ! self::ensure_well_known_directory( $directory ) ) {
			return false;
		}
		if ( ! self::ensure_well_known_content_type( $directory ) ) {
			return false;
		}

		$path = $directory . '/.htaccess';
		$current = self::read_contents( $path );
		if ( false === $current && self::path_exists( $path ) ) {
			return false;
		}
		$current = false === $current ? '' : $current;
		$rules = self::managed_discovery_rules();
		if ( ! self::has_owned_block( $current, self::HTACCESS_BEGIN, self::HTACCESS_END ) || ! str_contains( $current, $rules ) ) {
			$updated = self::remove_owned_block( $current, self::HTACCESS_BEGIN, self::HTACCESS_END );
			if ( ! self::write_contents( $path, rtrim( $updated ) . "\n\n" . $rules ) ) {
				return false;
			}
			$wrote_rules = true;
		}

		if ( ! self::has_managed_discovery_rules() || ! self::managed_discovery_response_is_valid() ) {
			if ( ! empty( $wrote_rules ) ) {
				self::write_contents( $path, $current );
			}
			return false;
		}
		update_option( self::MANAGED_DISCOVERY_OPTION, true, false );
		return true;
	}

	/** Whether the Apache routing rules installed by managed discovery exist. */
	public static function managed_discovery_is_enabled(): bool {
		if ( is_multisite() && ! is_main_site() ) {
			return false;
		}
		return (bool) get_option( self::MANAGED_DISCOVERY_OPTION, false ) && self::has_managed_discovery_rules();
	}

	/** Refresh static discovery after a domain or WordPress URL change. */
	public static function refresh_well_known_files( $old_value, $new_value ): void {
		if ( $old_value === $new_value || ( is_multisite() && ! is_main_site() ) ) {
			return;
		}
		if ( ! self::initialize_filesystem_for_refresh() || ! self::ensure_well_known_files() ) {
			// FTP/SSH credentials cannot safely be requested from an option-update
			// hook. Flag the explicit admin repair action instead of pretending a
			// native filesystem write reached the remote public directory.
			update_option( self::METADATA_REPAIR_OPTION, true, false );
			return;
		}
		if ( self::managed_discovery_is_enabled() && ! self::enable_managed_discovery() ) {
			update_option( self::METADATA_REPAIR_OPTION, true, false );
		}
	}

	private static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( 'closehub_oauth_db_version' ) ) {
			self::install();
			// init() is called on plugins_loaded, before rest_url() can safely
			// inspect the rewrite object. Run the actual metadata refresh on init.
			add_action( 'init', [ self::class, 'refresh_well_known_files_after_upgrade' ], 0 );
		}
	}

	/** Refresh persisted discovery metadata after a metadata schema upgrade. */
	public static function refresh_well_known_files_after_upgrade(): void {
		if ( is_multisite() && ! is_main_site() ) {
			return;
		}
		if ( ! self::initialize_filesystem_for_refresh() || ! self::ensure_well_known_files() ) {
			update_option( self::METADATA_REPAIR_OPTION, true, false );
		}
	}

	public static function uninstall(): void {
		global $wpdb;
		foreach ( [ 'tokens', 'codes', 'clients' ] as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		self::remove_well_known_metadata_files();
		self::remove_managed_discovery_rules();
		delete_option( self::MANAGED_DISCOVERY_OPTION );
		delete_option( self::METADATA_REPAIR_OPTION );
	}

	public static function routes(): void {
		$public = [ 'permission_callback' => '__return_true' ];
		register_rest_route( self::NS, '/resource-metadata', [ 'methods' => WP_REST_Server::READABLE, 'callback' => [ self::class, 'resource_metadata' ] ] + $public );
		register_rest_route( self::NS, '/server-metadata', [ 'methods' => WP_REST_Server::READABLE, 'callback' => [ self::class, 'server_metadata' ] ] + $public );
		register_rest_route( self::NS, '/register', [ 'methods' => WP_REST_Server::CREATABLE, 'callback' => [ self::class, 'register_client' ] ] + $public );
		register_rest_route( self::NS, '/authorize', [ [ 'methods' => WP_REST_Server::READABLE, 'callback' => [ self::class, 'authorize_get' ] ] + $public, [ 'methods' => WP_REST_Server::CREATABLE, 'callback' => [ self::class, 'authorize_post' ] ] + $public ] );
		register_rest_route( self::NS, '/token', [ 'methods' => WP_REST_Server::CREATABLE, 'callback' => [ self::class, 'token' ] ] + $public );
		register_rest_route( self::NS, '/revoke', [ 'methods' => WP_REST_Server::CREATABLE, 'callback' => [ self::class, 'revoke' ] ] + $public );
	}

	public static function resource_metadata(): WP_REST_Response { return new WP_REST_Response( self::resource_data() ); }
	public static function server_metadata(): WP_REST_Response { return new WP_REST_Response( self::server_data() ); }

	public static function well_known(): void {
		$uri = strtok( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), '?' );
		$base = (string) ( wp_parse_url( home_url(), PHP_URL_PATH ) ?: '' );
		if ( '' !== $base && str_starts_with( $uri, $base ) ) { $uri = substr( $uri, strlen( $base ) ); }
		if ( '/.well-known/oauth-protected-resource' === $uri ) { wp_send_json( self::resource_data() ); }
		if ( '/.well-known/oauth-authorization-server' === $uri ) { wp_send_json( self::server_data() ); }
	}

	public static function register_client( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$throttled = self::throttle_registration();
		if ( $throttled ) { return $throttled; }
		$data = $request->get_json_params();
		if ( ! is_array( $data ) ) { return self::error( 'invalid_client_metadata', 'Client metadata must be JSON.' ); }
		$metadata_client_id = esc_url_raw( (string) ( $data['client_id'] ?? '' ) );
		if ( strlen( $metadata_client_id ) > self::CLIENT_ID_MAX_LENGTH ) { return self::error( 'invalid_client_metadata', 'client_id is too long.' ); }
		if ( '' !== $metadata_client_id ) {
			$metadata = self::client_metadata_document( $metadata_client_id, false );
			if ( ! $metadata ) { return self::error( 'invalid_client_metadata', 'The Client ID metadata document is invalid.' ); }
			// The fetched, verified document is the client's identity — an
			// unauthenticated request body must not be able to override its
			// client_name or redirect_uris (e.g. naming a real client_id
			// metadata URL while substituting an attacker redirect_uri, so
			// the approving user sees a trusted name but the code goes
			// elsewhere). $data wins only for whatever the document itself
			// didn't specify.
			$data = array_merge( $data, $metadata );
		}
		$name = sanitize_text_field( (string) ( $data['client_name'] ?? '' ) ); $uris = $data['redirect_uris'] ?? [];
		if ( '' === $name || ! is_array( $uris ) || [] === $uris || count( $uris ) > 20 ) { return self::error( 'invalid_client_metadata', 'client_name and redirect_uris are required.' ); }
		foreach ( $uris as $uri ) { if ( ! is_string( $uri ) ) { return self::error( 'invalid_client_metadata', 'redirect_uris must be an array of strings.' ); } }
		$uris = array_values( array_unique( array_map( 'esc_url_raw', $uris ) ) );
		foreach ( $uris as $uri ) { if ( ! self::valid_redirect_uri( $uri ) ) { return self::error( 'invalid_redirect_uri', 'Redirect URIs must use HTTPS or localhost HTTP.' ); } }
		$id = '' !== $metadata_client_id ? $metadata_client_id : 'chc_' . bin2hex( random_bytes( 24 ) ); global $wpdb;
		$client_data = [ 'client_name' => $name, 'redirect_uris' => wp_json_encode( $uris ) ];
		$response_data = [ 'client_id' => $id, 'client_name' => $name, 'redirect_uris' => $uris, 'grant_types' => [ 'authorization_code', 'refresh_token' ], 'response_types' => [ 'code' ], 'token_endpoint_auth_method' => 'none' ];

		// Client ID Metadata Documents identify a client by a stable URL. A
		// reconnect may therefore register the same verified client more than
		// once; refresh it instead of rejecting the duplicate primary key.
		if ( self::client( $id ) ) {
			if ( false === $wpdb->update( self::table( 'clients' ), $client_data, [ 'client_id' => $id ], [ '%s', '%s' ], [ '%s' ] ) ) {
				return self::error( 'server_error', 'Could not update the client registration.', 500 );
			}
			return new WP_REST_Response( $response_data, 200 );
		}

		if ( false === $wpdb->insert( self::table( 'clients' ), array_merge( [ 'client_id' => $id ], $client_data, [ 'created_at' => current_time( 'mysql', true ) ] ), [ '%s', '%s', '%s', '%s' ] ) ) { return self::error( 'server_error', 'Could not register the client.', 500 ); }
		return new WP_REST_Response( $response_data, 201 );
	}

	public static function authorize_get( WP_REST_Request $request ) {
		$params = self::params( $request ); $client = self::valid_authorize( $params ); if ( is_wp_error( $client ) ) { return $client; }
		self::restore_user();
		if ( ! is_user_logged_in() ) {
			// Use the public OAuth parameter names so the request stays valid after login.
			$return_args = self::authorization_query_args( $params );
			wp_safe_redirect( wp_login_url( add_query_arg( $return_args, rest_url( self::NS . '/authorize' ) ) ) );
			exit;
		}
		return self::consent_page( $client, $params );
	}

	public static function authorize_post( WP_REST_Request $request ) {
		$params = self::params( $request ); $client = self::valid_authorize( $params ); if ( is_wp_error( $client ) ) { return $client; }
		self::restore_user();
		if ( ! is_user_logged_in() || ! wp_verify_nonce( (string) $request->get_param( 'closehub_oauth_nonce' ), 'closehub_oauth_authorize' ) ) { return self::error( 'invalid_request', 'Authorization could not be verified.', 403 ); }
		if ( 'approve' !== $request->get_param( 'decision' ) ) { self::redirect( $params['redirect_uri'], [ 'error' => 'access_denied', 'state' => $params['state'] ] ); }
		$code = bin2hex( random_bytes( 32 ) ); global $wpdb;
		if ( false === $wpdb->insert( self::table( 'codes' ), [ 'code_hash' => self::hash( $code ), 'client_id' => $params['client_id'], 'user_id' => get_current_user_id(), 'redirect_uri' => $params['redirect_uri'], 'challenge' => $params['challenge'], 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ), 'used' => 0 ], [ '%s', '%s', '%d', '%s', '%s', '%s', '%d' ] ) ) { return self::error( 'server_error', 'Could not issue an authorization code.', 500 ); }
		self::redirect( $params['redirect_uri'], [ 'code' => $code, 'state' => $params['state'] ] );
	}

	public static function token( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return 'authorization_code' === $request->get_param( 'grant_type' ) ? self::exchange_code( $request ) : ( 'refresh_token' === $request->get_param( 'grant_type' ) ? self::exchange_refresh( $request ) : self::error( 'unsupported_grant_type', 'Unsupported grant type.' ) );
	}

	public static function revoke( WP_REST_Request $request ): WP_REST_Response {
		$token = (string) $request->get_param( 'token' ); if ( '' !== $token ) { global $wpdb; $hash = self::hash( $token ); $wpdb->update( self::table( 'tokens' ), [ 'revoked' => 1 ], [ 'access_hash' => $hash ], [ '%d' ], [ '%s' ] ); $wpdb->update( self::table( 'tokens' ), [ 'revoked' => 1 ], [ 'refresh_hash' => $hash ], [ '%d' ], [ '%s' ] ); }
		return new WP_REST_Response( null, 200 );
	}

	public static function authenticate( $result ) {
		if ( null !== $result || ! self::mcp_request() ) { return $result; }
		$header = self::authorization_header();
		if ( '' === $header && is_user_logged_in() ) { return $result; }
		// The Bearer auth scheme name is case-insensitive per RFC 6750/7235.
		if ( ! preg_match( '/^Bearer\s+(\S+)$/i', $header, $matches ) ) { header( 'WWW-Authenticate: Bearer resource_metadata="' . esc_url( rest_url( self::NS . '/resource-metadata' ) ) . '"' ); return self::error( 'mcp_authentication_required', 'OAuth authentication is required.', 401 ); }
		$token = $matches[1];
		if ( str_starts_with( $token, 'chk_' ) ) {
			$user_id = CloseHub_API_Key::authenticate( $token );
			if ( null === $user_id ) { self::$last_auth = [ 'auth' => 'invalid', 'client_id' => '' ]; return self::error( 'invalid_token', 'The access token is invalid or revoked.', 401 ); }
			self::$last_auth = [ 'auth' => 'api_key', 'client_id' => '' ];
			wp_set_current_user( $user_id ); return true;
		}
		global $wpdb; $row = $wpdb->get_row( $wpdb->prepare( 'SELECT user_id, client_id FROM ' . self::table( 'tokens' ) . ' WHERE access_hash = %s AND revoked = 0 AND expires_at > %s', self::hash( $token ), gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) { self::$last_auth = [ 'auth' => 'invalid', 'client_id' => '' ]; return self::error( 'invalid_token', 'The access token is invalid, expired, or revoked.', 401 ); }
		self::$last_auth = [ 'auth' => 'oauth', 'client_id' => (string) $row['client_id'] ];
		wp_set_current_user( (int) $row['user_id'] ); return true;
	}

	public static function verify_pkce( string $verifier, string $challenge ): bool {
		return strlen( $verifier ) >= 43 && strlen( $verifier ) <= 128 && hash_equals( $challenge, rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ) );
	}

	public static function valid_redirect_uri( string $uri ): bool {
		$parts = wp_parse_url( $uri ); $scheme = $parts['scheme'] ?? ''; $host = $parts['host'] ?? '';
		return 'https' === $scheme || ( 'http' === $scheme && in_array( $host, [ 'localhost', '127.0.0.1', '[::1]' ], true ) );
	}

	private static function exchange_code( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$code = (string) $request->get_param( 'code' ); $client = (string) $request->get_param( 'client_id' ); $uri = esc_url_raw( (string) $request->get_param( 'redirect_uri' ) ); $verifier = (string) $request->get_param( 'code_verifier' );
		global $wpdb; $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'codes' ) . ' WHERE code_hash = %s AND used = 0 AND expires_at > %s', self::hash( $code ), gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row || ! hash_equals( $row['client_id'], $client ) || ! hash_equals( $row['redirect_uri'], $uri ) || ! self::verify_pkce( $verifier, $row['challenge'] ) ) { return self::error( 'invalid_grant', 'The authorization grant is invalid, expired, or revoked.' ); }
		if ( 1 !== $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'codes' ) . ' SET used = 1 WHERE code_hash = %s AND used = 0', self::hash( $code ) ) ) ) { return self::error( 'invalid_grant', 'The authorization grant is invalid, expired, or revoked.' ); } // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return self::issue_tokens( $client, (int) $row['user_id'] );
	}

	private static function exchange_refresh( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$refresh = (string) $request->get_param( 'refresh_token' ); $client = (string) $request->get_param( 'client_id' ); global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'tokens' ) . ' WHERE refresh_hash = %s AND revoked = 0 AND refresh_expires_at > %s', self::hash( $refresh ), gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row || ! hash_equals( $row['client_id'], $client ) || 1 !== $wpdb->update( self::table( 'tokens' ), [ 'revoked' => 1 ], [ 'refresh_hash' => self::hash( $refresh ), 'revoked' => 0 ], [ '%d' ], [ '%s', '%d' ] ) ) { return self::error( 'invalid_grant', 'The refresh token is invalid, expired, or revoked.' ); }
		return self::issue_tokens( $client, (int) $row['user_id'] );
	}

	private static function issue_tokens( string $client, int $user_id ): WP_REST_Response|WP_Error {
		$access = bin2hex( random_bytes( 32 ) ); $refresh = bin2hex( random_bytes( 32 ) ); global $wpdb;
		if ( false === $wpdb->insert( self::table( 'tokens' ), [ 'access_hash' => self::hash( $access ), 'refresh_hash' => self::hash( $refresh ), 'client_id' => $client, 'user_id' => $user_id, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ), 'refresh_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ), 'revoked' => 0, 'created_at' => current_time( 'mysql', true ) ], [ '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s' ] ) ) { return self::error( 'server_error', 'Could not issue tokens.', 500 ); }
		$response = new WP_REST_Response( [ 'access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => HOUR_IN_SECONDS, 'refresh_token' => $refresh, 'scope' => self::SCOPE ] );
		// These are live credentials; a public REST request isn't guaranteed
		// WordPress's logged-in-user no-cache headers, so an intermediary
		// could otherwise cache and replay them.
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	// client_id and state are opaque values a client controls the exact
	// bytes of (client_id can be a full HTTPS metadata URL with
	// percent-encoding; state is arbitrary client-chosen CSRF-protection
	// data) — sanitize_text_field() would strip percent-encoded octets and
	// other characters, breaking an exact-match lookup or round-trip.
	// Both are only ever compared with hash_equals()/in_array() or placed
	// in an already-escaping context (esc_attr(), add_query_arg()), never
	// rendered as raw HTML, so leaving them unsanitized here is safe.
	private static function params( WP_REST_Request $r ): array { return [ 'response_type' => sanitize_text_field( (string) $r->get_param( 'response_type' ) ), 'client_id' => (string) $r->get_param( 'client_id' ), 'redirect_uri' => esc_url_raw( (string) $r->get_param( 'redirect_uri' ) ), 'state' => (string) $r->get_param( 'state' ), 'challenge' => sanitize_text_field( (string) $r->get_param( 'code_challenge' ) ), 'method' => sanitize_text_field( (string) $r->get_param( 'code_challenge_method' ) ) ]; }
	private static function valid_authorize( array $p ): array|WP_Error {
		// Reject malformed requests before an unregistered hosted client can
		// trigger an outbound metadata request on this public endpoint.
		if ( strlen( $p['client_id'] ) > self::CLIENT_ID_MAX_LENGTH ) { return self::error( 'invalid_client', 'The OAuth client is unknown or no longer registered.' ); }
		if ( 'code' !== $p['response_type'] || ! self::valid_redirect_uri( $p['redirect_uri'] ) || 'S256' !== $p['method'] || '' === $p['challenge'] ) { return self::error( 'invalid_request', 'Invalid OAuth authorization request.' ); }

		// A previous dynamic registration remains authoritative even when its
		// client_id is an HTTPS URL. This avoids a remote fetch on every consent
		// request and keeps a registered client available during an outage.
		$c = self::client( $p['client_id'] );
		if ( ! $c && str_starts_with( $p['client_id'], 'https://' ) ) {
			$c = self::client_metadata( $p['client_id'] );
		}
		if ( ! $c ) {
			return self::error( 'invalid_client', 'The OAuth client is unknown or no longer registered.' );
		}
		if ( ! self::redirect_uri_matches( $p['redirect_uri'], $c['redirect_uris'] ) ) { return self::error( 'invalid_request', 'Invalid OAuth authorization request.' ); }
		return $c;
	}
	/** Preserve the public OAuth names when an authorization request crosses wp-login.php. */
	private static function authorization_query_args( array $params ): array {
		return [
			'response_type'         => $params['response_type'],
			'client_id'             => $params['client_id'],
			'redirect_uri'          => $params['redirect_uri'],
			'state'                 => $params['state'],
			'code_challenge'        => $params['challenge'],
			'code_challenge_method' => $params['method'],
		];
	}
	/** Read Authorization across direct, rewritten, and reverse-proxy PHP SAPIs. */
	private static function authorization_header(): string {
		foreach ( [ 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_FORWARDED_AUTHORIZATION', 'HTTP_X_ORIGINAL_AUTHORIZATION' ] as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) && '' !== $_SERVER[ $key ] ) {
				return $_SERVER[ $key ];
			}
		}

		$headers = [];
		if ( function_exists( 'getallheaders' ) ) {
			$headers = getallheaders();
		} elseif ( function_exists( 'apache_request_headers' ) ) {
			$headers = apache_request_headers();
		}
		if ( ! is_array( $headers ) ) {
			return '';
		}
		foreach ( $headers as $name => $value ) {
			if ( 'authorization' === strtolower( (string) $name ) && is_string( $value ) ) {
				return $value;
			}
		}
		return '';
	}
	/**
	 * Match registered redirects exactly, except for a loopback URI's port.
	 *
	 * Native apps bind an available local port immediately before starting
	 * OAuth. RFC 8252 requires authorization servers to accept that ephemeral
	 * port while still matching the registered scheme, host, path, and query.
	 */
	private static function redirect_uri_matches( string $requested, array $registered_uris ): bool {
		foreach ( $registered_uris as $registered ) {
			if ( ! is_string( $registered ) ) {
				continue;
			}
			if ( hash_equals( $registered, $requested ) || self::loopback_redirect_uri_matches( $requested, $registered ) ) {
				return true;
			}
		}
		return false;
	}
	private static function loopback_redirect_uri_matches( string $requested, string $registered ): bool {
		$request_parts    = wp_parse_url( $requested );
		$registered_parts = wp_parse_url( $registered );
		if ( ! is_array( $request_parts ) || ! is_array( $registered_parts ) ) {
			return false;
		}

		$loopback_hosts = [ 'localhost', '127.0.0.1', '[::1]' ];
		$request_host   = $request_parts['host'] ?? '';
		if (
			'http' !== ( $request_parts['scheme'] ?? '' ) ||
			'http' !== ( $registered_parts['scheme'] ?? '' ) ||
			$request_host !== ( $registered_parts['host'] ?? '' ) ||
			! in_array( $request_host, $loopback_hosts, true )
		) {
			return false;
		}

		unset( $request_parts['port'], $registered_parts['port'] );
		return $request_parts === $registered_parts;
	}
	private static function client_metadata( string $id ): ?array {
		$metadata = self::client_metadata_document( $id );
		if ( ! $metadata ) { return null; }
		$name = sanitize_text_field( (string) ( $metadata['client_name'] ?? '' ) );
		if ( '' === $name ) { $name = self::client_display_name( $id ); }
		$uris = $metadata['redirect_uris'] ?? [];
		if ( ! is_array( $uris ) || [] === $uris || count( $uris ) > 20 ) { return null; }
		foreach ( $uris as $uri ) { if ( ! is_string( $uri ) ) { return null; } }
		$uris = array_values( array_unique( array_map( 'esc_url_raw', $uris ) ) );
		foreach ( $uris as $uri ) { if ( ! self::valid_redirect_uri( $uri ) ) { return null; } }
		return [ 'client_id' => $id, 'client_name' => $name, 'redirect_uris' => $uris ];
	}
	/** Retrieve a hosted client document after verifying its stable client_id. */
	private static function client_metadata_document( string $id, bool $use_cache = true ): ?array {
		if ( ! str_starts_with( $id, 'https://' ) || strlen( $id ) > self::CLIENT_ID_MAX_LENGTH ) { return null; }
		$key = 'closehub_oauth_cimd_' . hash( 'sha256', $id );
		if ( $use_cache ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) { return $cached; }
		}
		if ( ! self::throttle_client_metadata() || ! self::reserve_client_metadata_fetch() ) { return null; }
		try {
			$response = wp_safe_remote_get( $id, [ 'timeout' => 10, 'redirection' => 0, 'limit_response_size' => 65536, 'headers' => [ 'Accept' => 'application/json' ] ] );
			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { return null; }
			$metadata = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $metadata ) || ! isset( $metadata['client_id'] ) || ! hash_equals( $id, (string) $metadata['client_id'] ) ) { return null; }
			if ( $use_cache ) { set_transient( $key, $metadata, self::CLIENT_METADATA_CACHE_TTL ); }
			return $metadata;
		} finally {
			self::release_client_metadata_fetch();
		}
	}
	private static function client_display_name( string $id ): string {
		$host = sanitize_text_field( (string) wp_parse_url( $id, PHP_URL_HOST ) );
		return '' !== $host ? $host : 'OAuth client';
	}
	private static function client( string $id ): ?array { global $wpdb; $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'clients' ) . ' WHERE client_id = %s', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) { return null; } $row['redirect_uris'] = json_decode( $row['redirect_uris'], true ) ?: []; return $row; }
	private static function resource_data(): array { return [ 'resource' => rest_url( 'mcp/mcp-adapter-default-server' ), 'authorization_servers' => [ home_url() ], 'bearer_methods_supported' => [ 'header' ], 'scopes_supported' => [ self::SCOPE ] ]; }
	private static function server_data(): array { return [ 'issuer' => home_url(), 'authorization_endpoint' => rest_url( self::NS . '/authorize' ), 'token_endpoint' => rest_url( self::NS . '/token' ), 'registration_endpoint' => rest_url( self::NS . '/register' ), 'revocation_endpoint' => rest_url( self::NS . '/revoke' ), 'response_types_supported' => [ 'code' ], 'grant_types_supported' => [ 'authorization_code', 'refresh_token' ], 'token_endpoint_auth_methods_supported' => [ 'none' ], 'code_challenge_methods_supported' => [ 'S256' ], 'client_id_metadata_document_supported' => true, 'scopes_supported' => [ self::SCOPE ] ]; }
	private static function restore_user(): void { if ( ! is_user_logged_in() ) { $id = wp_validate_auth_cookie( '', 'logged_in' ); if ( $id ) { wp_set_current_user( $id ); } } }
	private static function redirect( string $url, array $args ): void { wp_redirect( add_query_arg( $args, $url ) ); exit; }
	/**
	 * Renders through an output buffer instead of echoing directly, so this
	 * REST callback can return a normal WP_REST_Response like every other
	 * route here — letting the REST server manage headers/output instead of
	 * this method exiting mid-request.
	 */
	private static function consent_page( array $client, array $p ): WP_REST_Response {
		$abilities = self::consent_abilities();
		ob_start();
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title><?php esc_html_e( 'Authorize CloseHub', 'closehub-connector' ); ?></title><style>:root{color:#16164a;font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}*{box-sizing:border-box}body{background:linear-gradient(135deg,#f5f6ff,#f8fafc 48%,#eef1ff);margin:0;min-height:100vh;padding:16px;display:grid;place-items:center}.card{background:#fff;border:1px solid #e6e8f2;border-radius:20px;box-shadow:0 24px 60px #16164a1a;max-width:920px;padding:24px 28px;width:100%}.closehub-logo{display:block;height:auto;margin:0 0 14px;width:140px}h1{font-size:24px;letter-spacing:-.03em;line-height:1.2;margin:0 0 6px}.lead{color:#4b556b;font-size:15px;line-height:1.45;margin:0}.client{align-items:center;background:#f7f8ff;border:1px solid #e1e4ff;border-radius:12px;display:flex;gap:12px;margin:14px 0;padding:8px 12px}.client-mark{align-items:center;background:#1838d8;border-radius:8px;color:#fff;display:flex;font-weight:700;height:28px;justify-content:center;width:28px}.client strong{display:block}.client span{color:#667085;font-size:13px}.permissions{border-top:1px solid #eaecf0;margin-top:14px;padding-top:14px}.permissions h2{font-size:16px;margin:0 0 2px}.permissions>p{color:#667085;font-size:14px;line-height:1.4;margin:0 0 10px}.ability-list{display:grid;gap:6px;grid-template-columns:repeat(3,minmax(0,1fr));list-style:none;margin:0;padding:0}.ability-list li{align-items:center;background:#fafbff;border:1px solid #eaecf7;border-radius:10px;display:flex;gap:8px;min-width:0;padding:7px 10px}.ability-list svg{color:#1838d8;flex:none;height:16px;width:16px}.ability-list strong{display:block;font-size:14px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.notice{background:#fffbeb;border:1px solid #fef0c7;border-radius:10px;color:#854d0e;font-size:13px;line-height:1.4;margin:12px 0 0;padding:8px 12px}.actions{display:flex;gap:12px;margin-top:16px}.button{border:0;border-radius:9px;cursor:pointer;font:inherit;font-weight:650;padding:11px 18px}.button-primary{background:#1838d8;color:#fff}.button-secondary{background:#fff;border:1px solid #d0d5dd;color:#344054}@media(max-width:760px){.ability-list{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:520px){body{padding:16px}.card{border-radius:16px;padding:24px 20px}.closehub-logo{margin-bottom:20px;width:152px}h1{font-size:25px}.ability-list{grid-template-columns:1fr}.actions{flex-direction:column}.button{width:100%}}</style></head>
		<body><main class="card"><img class="closehub-logo" src="<?php echo esc_url( plugins_url( 'assets/logo-closehub.svg', CLOSEHUB_PLUGIN_FILE ) ); ?>" alt="CloseHub"><h1><?php esc_html_e( 'Connect CloseHub to your site', 'closehub-connector' ); ?></h1><p class="lead"><?php esc_html_e( 'Review the access you are about to grant before continuing.', 'closehub-connector' ); ?></p><div class="client"><div class="client-mark" aria-hidden="true">M</div><div><strong><?php echo esc_html( $client['client_name'] ); ?></strong><span><?php esc_html_e( 'MCP client', 'closehub-connector' ); ?></span></div></div><section class="permissions" aria-labelledby="closehub-abilities"><h2 id="closehub-abilities"><?php esc_html_e( 'Authorized abilities', 'closehub-connector' ); ?></h2><p><?php esc_html_e( 'This client may request these actions. Each one will respect your WordPress account permissions.', 'closehub-connector' ); ?></p><?php if ( $abilities ) : ?><ul class="ability-list"><?php foreach ( $abilities as $ability ) : ?><li><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m5 12 4 4L19 6" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"/></svg><strong><?php echo esc_html( $ability['label'] ); ?></strong></li><?php endforeach; ?></ul><?php else : ?><p><?php esc_html_e( 'Available abilities will be determined by your account permissions.', 'closehub-connector' ); ?></p><?php endif; ?></section><p class="notice"><?php esc_html_e( 'By authorizing, CloseHub will act with the permissions of the WordPress account you are signed in with.', 'closehub-connector' ); ?></p><form method="post" action="<?php echo esc_url( rest_url( self::NS . '/authorize' ) ); ?>"><?php wp_nonce_field( 'closehub_oauth_authorize', 'closehub_oauth_nonce' ); foreach ( $p as $key => $value ) : ?><input type="hidden" name="<?php echo esc_attr( $key === 'challenge' ? 'code_challenge' : ( $key === 'method' ? 'code_challenge_method' : $key ) ); ?>" value="<?php echo esc_attr( $value ); ?>"><?php endforeach; ?><div class="actions"><button class="button button-primary" name="decision" value="approve"><?php esc_html_e( 'Authorize access', 'closehub-connector' ); ?></button><button class="button button-secondary" name="decision" value="deny"><?php esc_html_e( 'Cancel', 'closehub-connector' ); ?></button></div></form></main></body></html>
		<?php
		$html = (string) ob_get_clean();

		$response = new WP_REST_Response( $html, 200 );
		$response->header( 'Content-Type', 'text/html; charset=utf-8' );
		// Prevent this page and the code it can obtain from being framed by
		// another origin (clickjacking the Authorize button).
		$response->header( 'X-Frame-Options', 'DENY' );
		$response->header( 'Content-Security-Policy', "frame-ancestors 'none'" );

		return $response;
	}

	/** Return the CloseHub abilities currently exposed as MCP tools. */
	private static function consent_abilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return [];
		}

		$abilities = wp_get_abilities();
		$items = [];
		foreach ( $abilities as $ability ) {
			if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_name' ) || ! method_exists( $ability, 'get_label' ) || ! method_exists( $ability, 'get_description' ) || ! method_exists( $ability, 'get_meta' ) ) {
				continue;
			}
			if ( ! str_starts_with( (string) $ability->get_name(), 'closehub/' ) ) {
				continue;
			}
			$meta = $ability->get_meta();
			if ( ! is_array( $meta ) || true !== ( $meta['mcp']['public'] ?? false ) ) {
				continue;
			}
			$items[] = [
				'label'       => (string) $ability->get_label(),
				'description' => (string) $ability->get_description(),
			];
		}

		usort( $items, static fn( array $left, array $right ): int => strcasecmp( $left['label'], $right['label'] ) );
		return $items;
	}
	/**
	 * Whether this request targets the MCP endpoint, not just any REST route
	 * whose query string happens to contain that path (e.g. a pretty-
	 * permalinks site's ?rest_route= value, or an attacker-crafted query
	 * param) — that would let an mcp:tools-scoped token authenticate as the
	 * token's user for every REST capability that user has, not just MCP.
	 */
	private static function mcp_request(): bool {
		$target = '/mcp/mcp-adapter-default-server';

		// Plain-permalinks sites route through ?rest_route=... — the target
		// path lives in a query value there, not in the URI path, and has no
		// /wp-json prefix to account for.
		$rest_route = (string) ( $_GET['rest_route'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $rest_route ) {
			return $rest_route === $target || str_starts_with( $rest_route, $target . '/' );
		}

		// Pretty-permalinks: the path is {site subdirectory}/{REST prefix,
		// usually wp-json}/mcp/mcp-adapter-default-server — match it as the
		// exact next path segment after the REST prefix, not merely present
		// anywhere in the URI (that's what let an unrelated route's query
		// string satisfy the old substring check).
		$uri  = strtok( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), '?' );
		$base = (string) ( wp_parse_url( home_url(), PHP_URL_PATH ) ?: '' );
		if ( '' !== $base && str_starts_with( $uri, $base ) ) { $uri = substr( $uri, strlen( $base ) ); }
		$prefix = '/' . trim( (string) rest_get_url_prefix(), '/' ) . $target;
		return $uri === $prefix || str_starts_with( $uri, $prefix . '/' );
	}
	/**
	 * /register is public by spec (dynamic client registration), so anyone
	 * can call it. Without a limit, cheap repeated POSTs grow the clients
	 * table without bound. A per-IP transient window is a soft limit, not a
	 * hard security boundary (IPs can be spoofed/shared), but it stops the
	 * cheapest form of the abuse without requiring new infrastructure.
	 */
	private static function throttle_registration(): ?WP_Error {
		$ip  = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		$key = 'closehub_oauth_reg_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= 20 ) {
			return self::error( 'too_many_requests', 'Too many registration attempts. Try again later.', 429 );
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return null;
	}

	/** Limit uncached hosted-client lookups on the public authorization endpoint. */
	private static function throttle_client_metadata(): bool {
		$ip  = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		$key = 'closehub_oauth_cimd_rate_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= 20 ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Reserve the one outbound CIMD request allowed per IP at a time.
	 * add_option() is backed by a unique option_name index, making this an
	 * atomic reservation even without a persistent object cache.
	 */
	private static function reserve_client_metadata_fetch(): bool {
		$key = self::client_metadata_lock_key();
		if ( add_option( $key, time(), '', false ) ) {
			return true;
		}
		// A worker can die mid-request. The remote timeout is ten seconds, so a
		// fifteen-second stale lock can safely be reclaimed.
		if ( (int) get_option( $key, 0 ) >= time() - 15 ) {
			return false;
		}
		delete_option( $key );
		return add_option( $key, time(), '', false );
	}

	private static function release_client_metadata_fetch(): void {
		delete_option( self::client_metadata_lock_key() );
	}

	private static function client_metadata_lock_key(): string {
		return 'closehub_oauth_cimd_lock_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	}

	private static function table( string $name ): string { global $wpdb; return $wpdb->prefix . 'closehub_oauth_' . $name; }
	private static function hash( string $value ): string { return hash( 'sha256', $value ); }
	private static function well_known_directory(): string {
		global $wp_filesystem;
		$home_path = function_exists( 'get_home_path' ) ? get_home_path() : ABSPATH;
		$home_url_path = trim( (string) ( wp_parse_url( home_url(), PHP_URL_PATH ) ?: '' ), '/' );
		foreach ( '' === $home_url_path ? [] : explode( '/', $home_url_path ) as $unused ) {
			$home_path = dirname( rtrim( $home_path, '/' ) );
		}
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'find_folder' ) ) {
			$remote_home_path = $wp_filesystem->find_folder( $home_path );
			if ( is_string( $remote_home_path ) && '' !== $remote_home_path ) {
				return rtrim( $remote_home_path, '/' ) . '/.well-known';
			}
		}
		return rtrim( $home_path, '/' ) . '/.well-known';
	}
	private static function front_controller_path(): string {
		$path = (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '/' );
		return '/' . trim( $path, '/' ) . ( '/' === $path ? '' : '/' ) . 'index.php';
	}
	private static function managed_discovery_rules(): string {
		return self::HTACCESS_BEGIN . "\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^oauth-(protected-resource|authorization-server)$ " . self::front_controller_path() . " [L]\n</IfModule>\n" . self::HTACCESS_END . "\n";
	}
	private static function well_known_metadata(): array { return [ 'oauth-protected-resource' => self::resource_data(), 'oauth-authorization-server' => self::server_data() ]; }
	private static function well_known_json( array $metadata ): string|false { return wp_json_encode( $metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ); }
	private static function path_exists( string $path ): bool {
		global $wp_filesystem;
		return is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'exists' ) ? $wp_filesystem->exists( $path ) : file_exists( $path );
	}
	private static function path_is_dir( string $path ): bool {
		global $wp_filesystem;
		return is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'is_dir' ) ? $wp_filesystem->is_dir( $path ) : is_dir( $path );
	}
	private static function read_contents( string $path ): string|false {
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'get_contents' ) ) {
			return $wp_filesystem->get_contents( $path );
		}
		return self::path_exists( $path ) ? file_get_contents( $path ) : false;
	}
	private static function ensure_well_known_directory( string $directory ): bool {
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'is_dir' ) ) {
			return $wp_filesystem->is_dir( $directory ) || $wp_filesystem->mkdir( $directory, 0755 );
		}

		return is_dir( $directory ) || wp_mkdir_p( $directory );
	}
	private static function write_well_known_file( string $path, array $metadata ): bool {
		$json = self::well_known_json( $metadata );
		if ( false === $json ) {
			return false;
		}
		if ( self::read_contents( $path ) === $json ) {
			return true;
		}

		return self::write_contents( $path, $json );
	}
	private static function can_write_well_known_files( string $directory ): bool {
		foreach ( self::well_known_metadata() as $filename => $metadata ) {
			$contents = self::read_contents( $directory . '/' . $filename );
			if ( false !== $contents && $contents !== self::well_known_json( $metadata ) && ! self::is_closehub_metadata_file( $filename, $contents ) ) {
				return false;
			}
		}
		return true;
	}
	private static function initialize_filesystem_for_refresh(): bool {
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'put_contents' ) ) {
			return true;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		return WP_Filesystem();
	}
	private static function write_contents( string $path, string $contents ): bool {
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'put_contents' ) ) {
			return $wp_filesystem->put_contents( $path, $contents, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
		}

		return false !== file_put_contents( $path, $contents );
	}
	private static function ensure_well_known_content_type( string $directory ): bool {
		$path = $directory . '/.htaccess';
		$current = self::read_contents( $path );
		if ( false === $current && self::path_exists( $path ) ) {
			return false;
		}
		$current = false === $current ? '' : $current;
		if ( self::has_owned_block( $current, self::MIME_HTACCESS_BEGIN, self::MIME_HTACCESS_END ) ) {
			return true;
		}
		$rules = self::MIME_HTACCESS_BEGIN . "\n<IfModule mod_mime.c>\n<FilesMatch \"^oauth-(protected-resource|authorization-server)$\">\nForceType application/json\n</FilesMatch>\n</IfModule>\n" . self::MIME_HTACCESS_END . "\n";
		return self::write_contents( $path, rtrim( $current ) . "\n\n" . $rules );
	}
	private static function has_managed_discovery_rules(): bool {
		$contents = self::read_contents( self::well_known_directory() . '/.htaccess' );
		return false !== $contents && self::has_owned_block( $contents, self::HTACCESS_BEGIN, self::HTACCESS_END );
	}
	private static function has_owned_block( string $contents, string $begin, string $end ): bool {
		return str_contains( $contents, $begin . "\n" ) && str_contains( $contents, "\n" . $end );
	}
	private static function managed_discovery_response_is_valid(): bool {
		foreach ( self::well_known_metadata() as $filename => $metadata ) {
			$response = wp_safe_remote_get( home_url( '/.well-known/' . $filename ), [ 'timeout' => 10, 'redirection' => 0, 'headers' => [ 'Accept' => 'application/json' ] ] );
			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) || ! str_starts_with( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'application/json' ) || $metadata !== json_decode( wp_remote_retrieve_body( $response ), true ) ) {
				return false;
			}
		}
		return true;
	}
	private static function remove_well_known_metadata_files(): void {
		global $wp_filesystem;
		$directory = self::well_known_directory();
		foreach ( self::well_known_metadata() as $filename => $metadata ) {
			$path = $directory . '/' . $filename;
			$json = self::well_known_json( $metadata );
			$contents = self::read_contents( $path );
			if ( false !== $contents && ( $contents === $json || self::is_closehub_metadata_file( $filename, $contents ) ) ) {
				if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'delete' ) ) { $wp_filesystem->delete( $path, false, 'f' ); } elseif ( self::path_exists( $path ) ) { unlink( $path ); }
			}
		}
	}
	private static function remove_managed_discovery_rules(): void {
		$path = self::well_known_directory() . '/.htaccess';
		$current = self::read_contents( $path );
		if ( false === $current ) { return; }
		$updated = self::remove_owned_block( self::remove_owned_block( $current, self::HTACCESS_BEGIN, self::HTACCESS_END ), self::MIME_HTACCESS_BEGIN, self::MIME_HTACCESS_END );
		if ( $updated !== $current ) { self::write_contents( $path, $updated ); }
	}
	private static function remove_owned_block( string $contents, string $begin, string $end ): string {
		return (string) preg_replace( '/(?:^|\\R)' . preg_quote( $begin, '/' ) . '\\R.*?(?:^|\\R)' . preg_quote( $end, '/' ) . '\\R?/ms', '', $contents );
	}
	private static function is_closehub_metadata_file( string $filename, string $contents ): bool {
		$data = json_decode( $contents, true );
		if ( ! is_array( $data ) ) {
			return false;
		}
		if ( 'oauth-protected-resource' === $filename ) {
			return str_ends_with( (string) ( $data['resource'] ?? '' ), '/wp-json/mcp/mcp-adapter-default-server' ) && isset( $data['authorization_servers'] );
		}
		return str_ends_with( (string) ( $data['authorization_endpoint'] ?? '' ), '/wp-json/closehub-oauth/v1/authorize' ) && str_ends_with( (string) ( $data['token_endpoint'] ?? '' ), '/wp-json/closehub-oauth/v1/token' );
	}
	private static function error( string $code, string $message, int $status = 400 ): WP_Error { return new WP_Error( $code, $message, [ 'status' => $status ] ); }
}
