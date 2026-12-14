<?php

defined( 'ABSPATH' ) || exit;

/**
 * Logs every request received by the MCP endpoint (one row per HTTP request)
 * so a site owner can see who is calling which tool, how often and how it
 * ended, without server log access.
 *
 * One table for the whole install ({$wpdb->base_prefix}closehub_mcp_log): on
 * a network every site's MCP endpoint writes to it, with its blog_id. Rows
 * older than the retention period are pruned daily by WP-Cron.
 */
class CloseHub_Request_Log {
	public const DB_VERSION = '1';
	public const DB_VERSION_OPTION = 'closehub_mcp_log_db_version';
	public const CRON_HOOK = 'closehub_mcp_log_prune';
	public const DEFAULT_RETENTION_DAYS = 30;
	private const MCP_ROUTE = '/mcp/mcp-adapter-default-server';

	public static function register(): void {
		self::maybe_upgrade();
		add_filter( 'rest_post_dispatch', [ self::class, 'capture' ], 999, 3 );
		add_action( self::CRON_HOOK, [ self::class, 'prune' ] );
		add_action( 'init', [ self::class, 'schedule_prune' ] );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'closehub_mcp_log';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
created_at datetime NOT NULL,
blog_id bigint(20) unsigned NOT NULL DEFAULT 0,
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
auth varchar(20) NOT NULL DEFAULT '',
client_id varchar(191) NOT NULL DEFAULT '',
http_method varchar(10) NOT NULL DEFAULT '',
rpc_method varchar(100) NOT NULL DEFAULT '',
tool varchar(191) NOT NULL DEFAULT '',
target_site_id bigint(20) unsigned NOT NULL DEFAULT 0,
http_status smallint(5) unsigned NOT NULL DEFAULT 0,
is_error tinyint(1) NOT NULL DEFAULT 0,
error_message varchar(255) NOT NULL DEFAULT '',
duration_ms int(10) unsigned NOT NULL DEFAULT 0,
ip varchar(45) NOT NULL DEFAULT '',
user_agent varchar(255) NOT NULL DEFAULT '',
session_id varchar(100) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
KEY created_at (created_at),
KEY tool (tool)
) {$charset};"
		);
		update_site_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	public static function uninstall(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_site_option( self::DB_VERSION_OPTION );
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	private static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_site_option( self::DB_VERSION_OPTION ) ) {
			self::install();
		}
	}

	/** Whether requests are logged. Filterable so a site can turn it off. */
	public static function enabled(): bool {
		return (bool) apply_filters( 'closehub_mcp_log_enabled', true );
	}

	public static function retention_days(): int {
		return max( 1, (int) apply_filters( 'closehub_mcp_log_retention_days', self::DEFAULT_RETENTION_DAYS ) );
	}

	public static function schedule_prune(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function prune(): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::retention_days() * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	public static function clear(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * rest_post_dispatch runs for every REST response, including the 401 an
	 * unauthenticated MCP request gets, so failed connections are logged too.
	 * It never changes the response.
	 *
	 * @param mixed $response Response about to be served.
	 */
	public static function capture( $response, $server, $request ) {
		if ( ! $request instanceof WP_REST_Request || ! $response instanceof WP_REST_Response ) {
			return $response;
		}
		$route = (string) $request->get_route();
		if ( self::MCP_ROUTE !== $route && ! str_starts_with( $route, self::MCP_ROUTE . '/' ) ) {
			return $response;
		}
		if ( ! self::enabled() ) {
			return $response;
		}

		try {
			self::insert( self::build_row( $request, $response ) );
		} catch ( Throwable $e ) {
			// Logging must never break an MCP response.
			unset( $e );
		}
		return $response;
	}

	private static function build_row( WP_REST_Request $request, WP_REST_Response $response ): array {
		$payload = json_decode( (string) $request->get_body(), true );
		$data    = $response->get_data();
		// Response bodies hold value objects (Records, stdClass); flatten to arrays.
		$data    = null === $data ? null : json_decode( (string) wp_json_encode( $data ), true );
		$summary = self::summarize( is_array( $payload ) ? $payload : null, $data, (int) $response->get_status() );
		$auth    = self::auth_context( $request );
		$start   = (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) );
		// initialize gets its session id in the response, later calls send it.
		$session = (string) $request->get_header( 'mcp_session_id' );
		$session = '' !== $session ? $session : (string) ( $response->get_headers()['Mcp-Session-Id'] ?? '' );

		return array_merge(
			$summary,
			[
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'blog_id'     => get_current_blog_id(),
				'user_id'     => get_current_user_id(),
				'auth'        => $auth['auth'],
				'client_id'   => $auth['client_id'],
				'http_method' => strtoupper( (string) $request->get_method() ),
				'http_status' => (int) $response->get_status(),
				'duration_ms' => max( 0, (int) round( ( microtime( true ) - $start ) * 1000 ) ),
				'ip'          => self::client_ip(),
				'user_agent'  => self::truncate( (string) $request->get_header( 'user_agent' ), 255 ),
				'session_id'  => self::truncate( $session, 100 ),
			]
		);
	}

	/**
	 * Pure summary of one JSON-RPC exchange: method, tool, target site and
	 * whether it failed (HTTP error, JSON-RPC error, or a tool result with
	 * isError). Kept free of WordPress calls so it can be unit tested.
	 *
	 * @param array|null $payload Decoded request body.
	 * @param mixed      $data    Decoded response body.
	 * @return array{rpc_method:string,tool:string,target_site_id:int,is_error:int,error_message:string}
	 */
	public static function summarize( ?array $payload, $data, int $status ): array {
		$rpc_method = '';
		$tool       = '';
		$target     = 0;

		if ( is_array( $payload ) && array_is_list( $payload ) ) {
			$rpc_method = 'batch';
		} elseif ( is_array( $payload ) ) {
			$rpc_method = is_string( $payload['method'] ?? null ) ? $payload['method'] : '';
			$params     = is_array( $payload['params'] ?? null ) ? $payload['params'] : [];
			if ( 'tools/call' === $rpc_method ) {
				$tool      = is_string( $params['name'] ?? null ) ? $params['name'] : '';
				$arguments = is_array( $params['arguments'] ?? null ) ? $params['arguments'] : [];
				// mcp-adapter-execute-ability wraps the real ability.
				if ( is_string( $arguments['ability_name'] ?? null ) ) {
					$tool     .= ' → ' . $arguments['ability_name'];
					$arguments = is_array( $arguments['parameters'] ?? null ) ? $arguments['parameters'] : $arguments;
				}
				$target = is_numeric( $arguments['site_id'] ?? null ) ? (int) $arguments['site_id'] : 0;
			} elseif ( is_string( $params['uri'] ?? null ) ) {
				$tool = $params['uri'];
			} elseif ( is_string( $params['name'] ?? null ) ) {
				$tool = $params['name'];
			}
		}

		$is_error = $status >= 400;
		$message  = '';
		if ( is_array( $data ) && is_array( $data['error'] ?? null ) ) {
			$is_error = true;
			$message  = (string) ( $data['error']['message'] ?? '' );
		} elseif ( is_array( $data ) && is_array( $data['result'] ?? null ) && true === ( $data['result']['isError'] ?? false ) ) {
			$is_error = true;
			$message  = (string) ( $data['result']['content'][0]['text'] ?? '' );
		} elseif ( is_array( $data ) && $status >= 400 && is_string( $data['message'] ?? null ) ) {
			// A WP_Error from the REST layer, e.g. failed authentication.
			$message = $data['message'];
		}

		return [
			'rpc_method'     => self::truncate( $rpc_method, 100 ),
			'tool'           => self::truncate( $tool, 191 ),
			'target_site_id' => max( 0, $target ),
			'is_error'       => $is_error ? 1 : 0,
			'error_message'  => self::truncate( $message, 255 ),
		];
	}

	/** @return array{auth:string,client_id:string} */
	private static function auth_context( WP_REST_Request $request ): array {
		$context = CloseHub_OAuth::last_auth();
		if ( '' !== $context['auth'] ) {
			return $context;
		}
		return [
			'auth'      => is_user_logged_in() ? 'cookie' : ( '' === (string) $request->get_header( 'authorization' ) ? 'none' : 'invalid' ),
			'client_id' => '',
		];
	}

	private static function client_ip(): string {
		$ip = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		return false === filter_var( $ip, FILTER_VALIDATE_IP ) ? '' : $ip;
	}

	private static function truncate( string $value, int $length ): string {
		$value = trim( wp_strip_all_tags( $value ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}

	private static function insert( array $row ): void {
		global $wpdb;
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	// ── Queries for the admin screen ──────────────────────────────────────────

	/**
	 * The site a request is shown under: the `site_id` it targeted on a
	 * network, otherwise the site whose endpoint received it. Every site
	 * filter uses it so a subsite's requests are found where they are shown.
	 */
	public const SITE_EXPR = '(CASE WHEN target_site_id > 0 THEN target_site_id ELSE blog_id END)';

	/**
	 * @param array{tool?:string,errors?:bool,blog_id?:int} $filters
	 * @return array{rows:array<int,array>,total:int}
	 */
	public static function query( array $filters, int $per_page, int $page ): array {
		global $wpdb;
		[ $where, $args ] = self::where( $filters );
		$table  = self::table();
		$total  = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where}", $args ) : "SELECT COUNT(*) FROM {$table} {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$offset = max( 0, ( $page - 1 ) * $per_page );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $args, [ $per_page, $offset ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		return [ 'rows' => is_array( $rows ) ? $rows : [], 'total' => $total ];
	}

	/** @return array{total:int,errors:int} Requests since $since (UTC). */
	public static function counts_since( string $since, int $blog_id = 0 ): array {
		global $wpdb;
		$sql  = 'SELECT COUNT(*) AS total, COALESCE(SUM(is_error), 0) AS errors FROM ' . self::table() . ' WHERE created_at >= %s';
		$args = [ $since ];
		if ( $blog_id > 0 ) {
			$sql   .= ' AND ' . self::SITE_EXPR . ' = %d';
			$args[] = $blog_id;
		}
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		return [ 'total' => (int) ( $row['total'] ?? 0 ), 'errors' => (int) ( $row['errors'] ?? 0 ) ];
	}

	/**
	 * Most frequent values of a column since $since.
	 *
	 * @param 'tool'|'user_agent'|'ip' $column
	 */
	public static function top( string $column, string $since, int $limit = 10, int $blog_id = 0 ): array {
		global $wpdb;
		if ( ! in_array( $column, [ 'tool', 'user_agent', 'ip' ], true ) ) {
			return [];
		}
		// Calls without a tool (initialize, tools/list…) are grouped by method.
		$expr = 'tool' === $column ? "CASE WHEN tool <> '' THEN tool ELSE rpc_method END" : $column;
		$sql  = "SELECT {$expr} AS label, COUNT(*) AS total, COALESCE(SUM(is_error), 0) AS errors, ROUND(AVG(duration_ms)) AS avg_ms FROM " . self::table() . " WHERE created_at >= %s AND {$expr} <> ''";
		$args = [ $since ];
		if ( $blog_id > 0 ) {
			$sql   .= ' AND ' . self::SITE_EXPR . ' = %d';
			$args[] = $blog_id;
		}
		$sql   .= " GROUP BY {$expr} ORDER BY total DESC LIMIT %d";
		$args[] = $limit;
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		return is_array( $rows ) ? $rows : [];
	}

	/** @return array{0:string,1:array} */
	private static function where( array $filters ): array {
		$clauses = [];
		$args    = [];
		if ( ! empty( $filters['tool'] ) ) {
			$clauses[] = "(tool = %s OR (tool = '' AND rpc_method = %s))";
			$args[]    = (string) $filters['tool'];
			$args[]    = (string) $filters['tool'];
		}
		if ( ! empty( $filters['errors'] ) ) {
			$clauses[] = 'is_error = 1';
		}
		if ( ! empty( $filters['blog_id'] ) ) {
			$clauses[] = self::SITE_EXPR . ' = %d';
			$args[]    = (int) $filters['blog_id'];
		}
		return [ $clauses ? 'WHERE ' . implode( ' AND ', $clauses ) : '', $args ];
	}
}
