<?php
/**
 * Arcio_Vector_Search_Admin — Admin UI for the vector search index.
 *
 * Adds a "Vector Index" sub-page under the Arcio admin menu that shows:
 *   - Index coverage statistics (total / indexed / stale / missing)
 *   - A "Re-index All Posts" action
 *   - A "Clear Index" action
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

class Arcio_Vector_Search_Admin {

	/** Admin page slug. */
	const PAGE_SLUG = 'arcio-vector-index';

	/** User-meta key for queued admin notices (post-redirect-get pattern). */
	const NOTICE_TRANSIENT_KEY = 'arcio_vs_notice_';

	/**
	 * Register WordPress hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu',                              [ $this, 'register_admin_menu' ], 100 );
		add_action( 'admin_post_arcio_reindex_all',            [ $this, 'handle_reindex_all' ] );
		add_action( 'admin_post_arcio_clear_vector_index',     [ $this, 'handle_clear_index' ] );
		add_action( 'admin_enqueue_scripts',                   [ $this, 'enqueue_admin_styles' ] );
	}

	// -------------------------------------------------------------------------
	// Menu registration
	// -------------------------------------------------------------------------

	/**
	 * Register the Vector Index sub-page under the Arcio parent menu.
	 *
	 * @return void
	 */
	public function register_admin_menu(): void {
		$parent = 'arcio'; // Arcio's top-level menu slug.

		add_submenu_page(
			$parent,
			__( 'Vector Index', 'arcio' ),
			__( 'Vector Index', 'arcio' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_admin_page' ]
		);
	}

	// -------------------------------------------------------------------------
	// Page rendering
	// -------------------------------------------------------------------------

	/**
	 * Render the Vector Index admin page.
	 *
	 * @return void
	 */
	public function render_admin_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'arcio' ) );
		}

		$stats = Arcio_Vector_Search::get_index_stats();
		?>
		<div class="wrap arcio-vector-index">
			<h1><?php esc_html_e( 'Arcio — Vector Index', 'arcio' ); ?></h1>
			<p class="arcio-vs-description">
				<?php esc_html_e( 'The vector index stores semantic embeddings for each post, enabling fast and accurate internal link candidate retrieval without sending the entire library to the AI on every analysis.', 'arcio' ); ?>
			</p>

			<?php $this->render_admin_notices(); ?>
			<?php $this->render_stats_table( $stats ); ?>
			<?php $this->render_action_buttons( $stats ); ?>
			<?php $this->render_performance_notes(); ?>
		</div>
		<?php
	}

	/**
	 * Render the index statistics table.
	 *
	 * @param array $stats From Arcio_Vector_Search::get_index_stats().
	 * @return void
	 */
	private function render_stats_table( array $stats ): void {
		$coverage_pct = $stats['total_posts'] > 0
			? round( ( $stats['indexed'] / $stats['total_posts'] ) * 100, 1 )
			: 0;
		?>
		<h2><?php esc_html_e( 'Index Coverage', 'arcio' ); ?></h2>
		<table class="widefat arcio-vs-stats-table" style="max-width:600px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Metric', 'arcio' ); ?></th>
					<th><?php esc_html_e( 'Count', 'arcio' ); ?></th>
					<th><?php esc_html_e( 'Status', 'arcio' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<tr>
					<td><?php esc_html_e( 'Total published posts & pages', 'arcio' ); ?></td>
					<td><strong><?php echo esc_html( number_format( $stats['total_posts'] ) ); ?></strong></td>
					<td>—</td>
				</tr>
				<tr>
					<td><?php esc_html_e( 'Indexed (embedding stored)', 'arcio' ); ?></td>
					<td><strong><?php echo esc_html( number_format( $stats['indexed'] ) ); ?></strong></td>
					<td>
						<span class="arcio-vs-badge arcio-vs-badge--<?php echo $coverage_pct >= 90 ? 'green' : ( $coverage_pct >= 50 ? 'yellow' : 'red' ); ?>">
							<?php echo esc_html( $coverage_pct ); ?>%
						</span>
					</td>
				</tr>
				<tr>
					<td><?php esc_html_e( 'Stale (content changed since indexing)', 'arcio' ); ?></td>
					<td><strong><?php echo esc_html( number_format( $stats['stale'] ) ); ?></strong></td>
					<td>
						<?php if ( $stats['stale'] > 0 ) : ?>
							<span class="arcio-vs-badge arcio-vs-badge--yellow">
								<?php esc_html_e( 'Re-index recommended', 'arcio' ); ?>
							</span>
						<?php else : ?>
							<span class="arcio-vs-badge arcio-vs-badge--green">
								<?php esc_html_e( 'Up to date', 'arcio' ); ?>
							</span>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<td><?php esc_html_e( 'Missing (not yet indexed)', 'arcio' ); ?></td>
					<td><strong><?php echo esc_html( number_format( $stats['missing'] ) ); ?></strong></td>
					<td>
						<?php if ( $stats['missing'] > 0 ) : ?>
							<span class="arcio-vs-badge arcio-vs-badge--red">
								<?php esc_html_e( 'Action required', 'arcio' ); ?>
							</span>
						<?php else : ?>
							<span class="arcio-vs-badge arcio-vs-badge--green">
								<?php esc_html_e( 'Complete', 'arcio' ); ?>
							</span>
						<?php endif; ?>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the Re-index and Clear Index action cards.
	 *
	 * @param array $stats From Arcio_Vector_Search::get_index_stats().
	 * @return void
	 */
	private function render_action_buttons( array $stats ): void {
		?>
		<h2 style="margin-top:2em;"><?php esc_html_e( 'Actions', 'arcio' ); ?></h2>
		<div class="arcio-vs-actions">

			<div class="arcio-vs-action-card">
				<h3><?php esc_html_e( 'Re-index All Posts', 'arcio' ); ?></h3>
				<p>
					<?php esc_html_e( 'Generate or refresh embeddings for all published posts and pages. Only posts whose content has changed since the last index will call the Gemini API — unchanged posts are skipped automatically.', 'arcio' ); ?>
				</p>
				<p>
					<em><?php esc_html_e( 'Recommended when: you first install the plugin, after importing posts, or when the index shows stale or missing entries above.', 'arcio' ); ?></em>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="arcio_reindex_all">
					<?php wp_nonce_field( 'arcio_reindex_all', 'arcio_reindex_nonce' ); ?>
					<?php submit_button(
						__( 'Re-index All Posts', 'arcio' ),
						'primary',
						'arcio_reindex_submit',
						false,
						[ 'onclick' => 'return confirm("' . esc_js( __( 'This will re-index all posts. For large sites this may take a few minutes. Continue?', 'arcio' ) ) . '")' ]
					); ?>
				</form>
			</div>

			<div class="arcio-vs-action-card arcio-vs-action-card--danger">
				<h3><?php esc_html_e( 'Clear Index', 'arcio' ); ?></h3>
				<p>
					<?php esc_html_e( 'Delete all stored embeddings. The index will be empty until you run Re-index All. This does not affect your posts or any other Arcio data.', 'arcio' ); ?>
				</p>
				<p>
					<em><?php esc_html_e( 'Use this to rebuild the index from scratch or free up database space.', 'arcio' ); ?></em>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="arcio_clear_vector_index">
					<?php wp_nonce_field( 'arcio_clear_vector_index', 'arcio_clear_nonce' ); ?>
					<?php submit_button(
						__( 'Clear Index', 'arcio' ),
						'delete',
						'arcio_clear_submit',
						false,
						[ 'onclick' => 'return confirm("' . esc_js( __( 'This will permanently delete all stored embeddings. Are you sure?', 'arcio' ) ) . '")' ]
					); ?>
				</form>
			</div>

		</div>
		<?php
	}

	/**
	 * Render a performance notes section.
	 *
	 * @return void
	 */
	private function render_performance_notes(): void {
		?>
		<h2 style="margin-top:2em;"><?php esc_html_e( 'How It Works', 'arcio' ); ?></h2>
		<div class="arcio-vs-notes">
			<ul>
				<li>
					<strong><?php esc_html_e( 'Automatic indexing:', 'arcio' ); ?></strong>
					<?php esc_html_e( 'New and updated posts are embedded automatically in the background when you publish or update them — no manual action required after the initial index.', 'arcio' ); ?>
				</li>
				<li>
					<strong><?php esc_html_e( 'Quota:', 'arcio' ); ?></strong>
					<?php esc_html_e( 'Indexing is included with every Arcio plan and does not count toward your monthly analysis quota. Re-indexing unchanged posts is skipped automatically — the checksum system only re-embeds posts whose content has changed.', 'arcio' ); ?>
				</li>
				<li>
					<strong><?php esc_html_e( 'Scale limit:', 'arcio' ); ?></strong>
					<?php
					printf(
						/* translators: %s: ARCIO_VECTOR_MAX_IN_MEMORY constant value */
						esc_html__( 'The in-memory cosine similarity approach works well for sites up to %s posts. For larger sites, consider a dedicated vector database.', 'arcio' ),
						esc_html( number_format( ARCIO_VECTOR_MAX_IN_MEMORY ) )
					);
					?>
				</li>
			</ul>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Action handlers
	// -------------------------------------------------------------------------

	/**
	 * Handle the "Re-index All Posts" form submission.
	 *
	 * @return void
	 */
	public function handle_reindex_all(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorised.', 'arcio' ) );
		}

		check_admin_referer( 'arcio_reindex_all', 'arcio_reindex_nonce' );

		Arcio_Vector_Search::reindex_all();

		$this->queue_admin_notice(
			'success',
			__( 'Re-indexing complete. All posts have been embedded.', 'arcio' )
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	/**
	 * Handle the "Clear Index" form submission.
	 *
	 * @return void
	 */
	public function handle_clear_index(): void {
		global $wpdb;

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorised.', 'arcio' ) );
		}

		check_admin_referer( 'arcio_clear_vector_index', 'arcio_clear_nonce' );

		$table = $wpdb->prefix . Arcio_Vector_Search::TABLE_BASE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE `{$table}`" );

		// Delete all embedding transients.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				'_transient_' . Arcio_Vector_Search::TRANSIENT_PREFIX . '%',
				'_transient_timeout_' . Arcio_Vector_Search::TRANSIENT_PREFIX . '%'
			)
		);

		$this->queue_admin_notice(
			'success',
			__( 'Vector index cleared. Run "Re-index All Posts" to rebuild it.', 'arcio' )
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// Admin notices (post-redirect-get pattern)
	// -------------------------------------------------------------------------

	/**
	 * Store a notice to display after the next redirect.
	 *
	 * @param string $type    'success' | 'error' | 'warning'.
	 * @param string $message Notice text (plain, not HTML).
	 * @return void
	 */
	private function queue_admin_notice( string $type, string $message ): void {
		$key = self::NOTICE_TRANSIENT_KEY . get_current_user_id();
		set_transient( $key, [ 'type' => $type, 'message' => $message ], 60 );
	}

	/**
	 * Display and clear any queued admin notices.
	 *
	 * @return void
	 */
	public function render_admin_notices(): void {
		$key    = self::NOTICE_TRANSIENT_KEY . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! $notice ) {
			return;
		}

		delete_transient( $key );

		$class = 'notice notice-' . sanitize_html_class( $notice['type'] );
		?>
		<div class="<?php echo esc_attr( $class ); ?> is-dismissible">
			<p><?php echo esc_html( $notice['message'] ); ?></p>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Styles
	// -------------------------------------------------------------------------

	/**
	 * Enqueue inline styles scoped to the Vector Index admin page.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_admin_styles( string $hook ): void {
		if ( false === strpos( $hook, self::PAGE_SLUG ) ) {
			return;
		}

		$css = '
			.arcio-vs-description { max-width: 700px; color: #555; }
			.arcio-vs-stats-table th { font-weight: 600; }
			.arcio-vs-badge { display:inline-block; padding:2px 8px; border-radius:3px; font-size:12px; font-weight:600; }
			.arcio-vs-badge--green  { background:#d4edda; color:#155724; }
			.arcio-vs-badge--yellow { background:#fff3cd; color:#856404; }
			.arcio-vs-badge--red    { background:#f8d7da; color:#721c24; }
			.arcio-vs-actions { display:flex; gap:24px; flex-wrap:wrap; margin-top:12px; }
			.arcio-vs-action-card { background:#fff; border:1px solid #ccd0d4; border-radius:4px; padding:20px 24px; max-width:420px; }
			.arcio-vs-action-card h3 { margin-top:0; }
			.arcio-vs-action-card--danger { border-color:#dc3545; }
			.arcio-vs-notes ul { list-style:disc; padding-left:20px; max-width:700px; }
			.arcio-vs-notes li { margin-bottom:8px; }
		';

		wp_register_style( 'arcio-vs-admin', false, array(), ARCIO_VERSION );
		wp_enqueue_style( 'arcio-vs-admin' );
		wp_add_inline_style( 'arcio-vs-admin', $css );
	}
}
