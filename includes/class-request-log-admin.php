<?php

defined( 'ABSPATH' ) || exit;

/**
 * Settings → CloseHub MCP log (Network Admin → Settings on multisite): the
 * requests received by the MCP endpoint, with 24 h / 7 day totals, the most
 * called tools and clients, and a filterable, paginated list.
 */
class CloseHub_Request_Log_Admin {
	public const SLUG = 'closehub-mcp-log';
	private const PER_PAGE = 50;

	public function register(): void {
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', [ $this, 'add_network_menu' ] );
		} else {
			add_action( 'admin_menu', [ $this, 'add_menu' ] );
		}
		add_action( 'admin_init', [ $this, 'handle_clear' ] );
	}

	public function add_menu(): void {
		add_options_page(
			__( 'CloseHub MCP requests', 'closehub-connector' ),
			__( 'CloseHub MCP log', 'closehub-connector' ),
			'manage_options',
			self::SLUG,
			[ $this, 'render' ]
		);
	}

	public function add_network_menu(): void {
		add_submenu_page(
			'settings.php',
			__( 'CloseHub MCP requests', 'closehub-connector' ),
			__( 'CloseHub MCP log', 'closehub-connector' ),
			'manage_network_options',
			self::SLUG,
			[ $this, 'render' ]
		);
	}

	public static function url( array $args = [] ): string {
		$base = is_multisite() ? network_admin_url( 'settings.php?page=' . self::SLUG ) : admin_url( 'options-general.php?page=' . self::SLUG );
		return add_query_arg( $args, $base );
	}

	private static function capability(): string {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	public function handle_clear(): void {
		if ( ! isset( $_POST['closehub_clear_mcp_log'] ) ) {
			return;
		}
		check_admin_referer( 'closehub_clear_mcp_log' );
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Not allowed.', 'closehub-connector' ) );
		}
		CloseHub_Request_Log::clear();
		wp_safe_redirect( self::url( [ 'closehub_notice' => 'log_cleared' ] ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$tool    = isset( $_GET['tool'] ) ? sanitize_text_field( wp_unslash( $_GET['tool'] ) ) : '';
		$errors  = ! empty( $_GET['errors'] );
		$blog_id = is_multisite() && isset( $_GET['site'] ) ? absint( $_GET['site'] ) : 0;
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$notice  = isset( $_GET['closehub_notice'] ) ? sanitize_key( $_GET['closehub_notice'] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$day     = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$week    = gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS );
		$last24  = CloseHub_Request_Log::counts_since( $day, $blog_id );
		$last7   = CloseHub_Request_Log::counts_since( $week, $blog_id );
		$hour    = CloseHub_Request_Log::counts_since( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), $blog_id );
		$tools   = CloseHub_Request_Log::top( 'tool', $week, 10, $blog_id );
		$clients = CloseHub_Request_Log::top( 'user_agent', $week, 5, $blog_id );
		$ips     = CloseHub_Request_Log::top( 'ip', $week, 5, $blog_id );
		$result  = CloseHub_Request_Log::query( [ 'tool' => $tool, 'errors' => $errors, 'blog_id' => $blog_id ], self::PER_PAGE, $paged );
		$pages   = (int) ceil( $result['total'] / self::PER_PAGE );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'CloseHub MCP requests', 'closehub-connector' ); ?></h1>
			<p>
				<?php
				printf(
					/* translators: %d: number of days requests are kept. */
					esc_html__( 'Every request received by the MCP endpoint. Requests older than %d days are deleted automatically.', 'closehub-connector' ),
					(int) CloseHub_Request_Log::retention_days()
				);
				?>
			</p>

			<?php if ( 'log_cleared' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The MCP request log was cleared.', 'closehub-connector' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! CloseHub_Request_Log::enabled() ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Logging is turned off by the closehub_mcp_log_enabled filter.', 'closehub-connector' ); ?></p></div>
			<?php endif; ?>

			<div class="closehub-log-cards">
				<?php
				$this->card( __( 'Last hour', 'closehub-connector' ), $hour );
				$this->card( __( 'Last 24 hours', 'closehub-connector' ), $last24 );
				$this->card( __( 'Last 7 days', 'closehub-connector' ), $last7 );
				?>
			</div>

			<div class="closehub-log-columns">
				<div>
					<h2><?php esc_html_e( 'Most called (7 days)', 'closehub-connector' ); ?></h2>
					<?php $this->top_table( $tools, __( 'Tool / method', 'closehub-connector' ), true ); ?>
				</div>
				<div>
					<h2><?php esc_html_e( 'Clients (7 days)', 'closehub-connector' ); ?></h2>
					<?php $this->top_table( $clients, __( 'User agent', 'closehub-connector' ), false ); ?>
					<h2><?php esc_html_e( 'IP addresses (7 days)', 'closehub-connector' ); ?></h2>
					<?php $this->top_table( $ips, __( 'IP', 'closehub-connector' ), false ); ?>
				</div>
			</div>

			<h2><?php esc_html_e( 'Requests', 'closehub-connector' ); ?></h2>
			<form method="get" class="closehub-log-filters">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
				<label>
					<?php esc_html_e( 'Tool or method', 'closehub-connector' ); ?>
					<input type="text" name="tool" value="<?php echo esc_attr( $tool ); ?>" class="regular-text" placeholder="closehub-update-post" />
				</label>
				<?php if ( is_multisite() ) : ?>
					<label>
						<?php esc_html_e( 'Site ID', 'closehub-connector' ); ?>
						<input type="number" min="0" name="site" value="<?php echo $blog_id ? (int) $blog_id : ''; ?>" class="small-text" />
					</label>
				<?php endif; ?>
				<label><input type="checkbox" name="errors" value="1" <?php checked( $errors ); ?> /> <?php esc_html_e( 'Errors only', 'closehub-connector' ); ?></label>
				<?php submit_button( __( 'Filter', 'closehub-connector' ), 'secondary', '', false ); ?>
				<?php if ( $tool || $errors || $blog_id ) : ?>
					<a class="button-link" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Reset', 'closehub-connector' ); ?></a>
				<?php endif; ?>
			</form>

			<table class="widefat striped closehub-log-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Date', 'closehub-connector' ); ?></th>
						<th><?php esc_html_e( 'Method', 'closehub-connector' ); ?></th>
						<th><?php esc_html_e( 'Tool', 'closehub-connector' ); ?></th>
						<th><?php esc_html_e( 'Status', 'closehub-connector' ); ?></th>
						<th><?php esc_html_e( 'Time', 'closehub-connector' ); ?></th>
						<th><?php esc_html_e( 'User', 'closehub-connector' ); ?></th>
						<th><?php esc_html_e( 'Auth', 'closehub-connector' ); ?></th>
						<?php if ( is_multisite() ) : ?>
							<th><?php esc_html_e( 'Site', 'closehub-connector' ); ?></th>
						<?php endif; ?>
						<th><?php esc_html_e( 'Client', 'closehub-connector' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $result['rows'] ) : ?>
						<tr><td colspan="9"><?php esc_html_e( 'No requests logged yet.', 'closehub-connector' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $result['rows'] as $row ) : ?>
						<?php $this->row( $row ); ?>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<span class="displaying-num">
						<?php
						/* translators: %s: number of requests. */
						echo esc_html( sprintf( _n( '%s request', '%s requests', $result['total'], 'closehub-connector' ), number_format_i18n( $result['total'] ) ) );
						?>
					</span>
					<?php
					echo wp_kses_post(
						(string) paginate_links(
							[
								'base'    => add_query_arg( 'paged', '%#%' ),
								'format'  => '',
								'current' => $paged,
								'total'   => $pages,
							]
						)
					);
					?>
				</div></div>
			<?php endif; ?>

			<form method="post" data-closehub-confirm="<?php echo esc_attr__( 'Delete every logged MCP request?', 'closehub-connector' ); ?>" style="margin-top:24px">
				<?php wp_nonce_field( 'closehub_clear_mcp_log' ); ?>
				<?php submit_button( __( 'Clear log', 'closehub-connector' ), 'delete', 'closehub_clear_mcp_log', false ); ?>
			</form>
		</div>
		<style>
			.closehub-log-cards { display: flex; gap: 16px; flex-wrap: wrap; margin: 16px 0; }
			.closehub-log-card { background: #fff; border: 1px solid #dcdcde; border-radius: 4px; padding: 12px 16px; min-width: 160px; }
			.closehub-log-card strong { display: block; font-size: 24px; line-height: 1.3; }
			.closehub-log-card .closehub-log-errors { color: #b32d2e; }
			.closehub-log-columns { display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 24px; }
			.closehub-log-filters { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; margin-bottom: 12px; }
			.closehub-log-table td { vertical-align: top; }
			.closehub-log-table .closehub-log-error { color: #b32d2e; }
			.closehub-log-ua { max-width: 260px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; display: inline-block; }
		</style>
		<script>
		document.addEventListener( 'submit', function ( event ) {
			var message = event.target.getAttribute( 'data-closehub-confirm' );
			if ( message && ! window.confirm( message ) ) {
				event.preventDefault();
			}
		} );
		</script>
		<?php
	}

	/** @param array{total:int,errors:int} $counts */
	private function card( string $label, array $counts ): void {
		?>
		<div class="closehub-log-card">
			<span><?php echo esc_html( $label ); ?></span>
			<strong><?php echo esc_html( number_format_i18n( $counts['total'] ) ); ?></strong>
			<?php if ( $counts['errors'] > 0 ) : ?>
				<span class="closehub-log-errors">
					<?php
					/* translators: %s: number of failed requests. */
					echo esc_html( sprintf( _n( '%s error', '%s errors', $counts['errors'], 'closehub-connector' ), number_format_i18n( $counts['errors'] ) ) );
					?>
				</span>
			<?php endif; ?>
		</div>
		<?php
	}

	private function top_table( array $rows, string $label, bool $link ): void {
		if ( ! $rows ) {
			echo '<p class="description">' . esc_html__( 'Nothing yet.', 'closehub-connector' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php echo esc_html( $label ); ?></th>
					<th><?php esc_html_e( 'Requests', 'closehub-connector' ); ?></th>
					<th><?php esc_html_e( 'Errors', 'closehub-connector' ); ?></th>
					<th><?php esc_html_e( 'Avg. time', 'closehub-connector' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td>
							<?php if ( $link ) : ?>
								<a href="<?php echo esc_url( self::url( [ 'tool' => $row['label'] ] ) ); ?>"><code><?php echo esc_html( $row['label'] ); ?></code></a>
							<?php else : ?>
								<span class="closehub-log-ua" title="<?php echo esc_attr( $row['label'] ); ?>"><?php echo esc_html( $row['label'] ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( number_format_i18n( (int) $row['total'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $row['errors'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $row['avg_ms'] ) ); ?> ms</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private function row( array $row ): void {
		$user   = (int) $row['user_id'] > 0 ? get_userdata( (int) $row['user_id'] ) : false;
		$method = '' !== $row['rpc_method'] ? $row['rpc_method'] : $row['http_method'];
		$site   = (int) $row['target_site_id'] > 0 ? (int) $row['target_site_id'] : (int) $row['blog_id'];
		?>
		<tr>
			<td><?php echo esc_html( get_date_from_gmt( $row['created_at'], 'Y-m-d H:i:s' ) ); ?></td>
			<td><code><?php echo esc_html( $method ); ?></code></td>
			<td><?php echo '' !== $row['tool'] ? '<code>' . esc_html( $row['tool'] ) . '</code>' : '—'; ?></td>
			<td class="<?php echo (int) $row['is_error'] ? 'closehub-log-error' : ''; ?>">
				<?php echo esc_html( (string) $row['http_status'] ); ?>
				<?php if ( (int) $row['is_error'] ) : ?>
					<?php esc_html_e( 'error', 'closehub-connector' ); ?>
					<?php if ( '' !== $row['error_message'] ) : ?>
						<br /><small><?php echo esc_html( $row['error_message'] ); ?></small>
					<?php endif; ?>
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( number_format_i18n( (int) $row['duration_ms'] ) ); ?> ms</td>
			<td><?php echo $user ? esc_html( $user->user_login ) : '—'; ?></td>
			<td>
				<?php echo esc_html( $row['auth'] ); ?>
				<?php if ( '' !== $row['client_id'] ) : ?>
					<br /><small class="closehub-log-ua" title="<?php echo esc_attr( $row['client_id'] ); ?>"><?php echo esc_html( $row['client_id'] ); ?></small>
				<?php endif; ?>
			</td>
			<?php if ( is_multisite() ) : ?>
				<td><?php echo (int) $site; ?></td>
			<?php endif; ?>
			<td>
				<span class="closehub-log-ua" title="<?php echo esc_attr( $row['user_agent'] ); ?>"><?php echo esc_html( '' !== $row['user_agent'] ? $row['user_agent'] : '—' ); ?></span>
				<?php if ( '' !== $row['ip'] ) : ?>
					<br /><small><?php echo esc_html( $row['ip'] ); ?></small>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}
}
