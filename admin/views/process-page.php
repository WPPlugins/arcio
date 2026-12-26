<?php
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- Text domain matches plugin header; folder name on test site differs.
/**
 * Process Posts page — unified index + analyze pipeline.
 *
 * @package Arcio
 */
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View file included in class method scope.

global $wpdb;

$quota            = Arcio_Usage::get_quota_summary();

// Keep batches bounded. Older posts remain reachable on subsequent pages.
$post_types = arcio_get_post_types();
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
$list_page = max( 1, absint( $_GET['arcio_batch'] ?? 1 ) );
$list      = new WP_Query( [
	'post_status'    => 'publish',
	'has_password'   => false,
	'post_type'      => $post_types,
	'posts_per_page' => 200,
	'orderby'        => [ 'modified' => 'DESC', 'ID' => 'DESC' ],
	'paged'          => $list_page,
	'ignore_sticky_posts' => true,
] );

$all_posts = array_values( array_filter( $post_types ? $list->posts : [], static fn( $post ) => current_user_can( 'edit_post', $post->ID ) ) );

// Bulk-fetch index entries.
$index_table = $wpdb->prefix . 'arcio_post_index';
$index_map   = [];
if ( ! empty( $all_posts ) ) {
	$ids          = array_map( 'intval', wp_list_pluck( $all_posts, 'ID' ) );
	$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, post_modified AS indexed_modified FROM `{$index_table}` WHERE post_id IN ({$placeholders})", $ids ) );
	foreach ( (array) $rows as $row ) {
		$index_map[ (int) $row->post_id ] = $row->indexed_modified;
	}
}
// Bulk-fetch _arcio_analyzed meta.
$analyzed_map = [];
if ( ! empty( $all_posts ) ) {
	$ids          = array_map( 'intval', wp_list_pluck( $all_posts, 'ID' ) );
	$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$meta_rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_arcio_analyzed' AND post_id IN ({$placeholders})", $ids ) );
	foreach ( (array) $meta_rows as $row ) {
		$analyzed_map[ (int) $row->post_id ] = $row->meta_value;
	}
}
// Derive a simple status for each post.
$posts_data = [];
foreach ( $all_posts as $post ) {
	$id           = $post->ID;
	$index_time   = $index_map[ $id ] ?? null;
	$is_stale     = $index_time && ( $index_time < $post->post_modified );
	$is_fresh     = $index_time && ! $is_stale;
	$is_analyzed  = isset( $analyzed_map[ $id ] );

	if ( $is_analyzed && $is_fresh ) {
		$status = 'done';        // Up to date — processed and index is fresh.
	} elseif ( $is_analyzed && $is_stale ) {
		$status = 'stale';       // Post was updated since last process run.
	} else {
		$status = 'unprocessed'; // Never been through the pipeline.
	}

	$posts_data[] = [
		'id'        => $id,
		'title'     => get_the_title( $post ),
		'type'      => $post->post_type,
		'modified'  => $post->post_modified,
		'edit_link' => get_edit_post_link( $id ),
		'status'    => $status,
	];
}

$needs_processing_count = count( array_filter( $posts_data, fn( $p ) => $p['status'] !== 'done' ) );
?>
<div class="wrap arcio-process-page">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Process Posts', 'arcio' ); ?></h1>
	<?php Arcio_Admin::connection_notice(); ?>
	<hr class="wp-header-end">

	<p class="arcio-intro"><?php esc_html_e( 'Start with two related published posts. Arcio prepares their summaries for free, then uses one credit per completed analysis. Analysis never changes your posts.', 'arcio' ); ?></p>
	<div class="arcio-process-quota-bar" id="arcio-quota-bar">
		<span class="arcio-quota-count" aria-live="polite">
			<?php
			printf(
				/* translators: 1: remaining analyses, 2: monthly limit. */
				esc_html__( '%1$d of %2$d analyses left this month', 'arcio' ),
				(int) $quota['remaining'],
				(int) $quota['limit']
			);
			?>
		</span>
		<div class="arcio-quota-track" aria-hidden="true">
			<div class="arcio-quota-fill" style="width:<?php echo esc_attr( min( 100, round( 100 * $quota['used'] / $quota['limit'] ) ) ); ?>%"></div>
		</div>
		<?php if ( ! empty( $quota['upgrade_url'] ) ) : ?>
			<a href="<?php echo esc_url( $quota['upgrade_url'] ); ?>" class="arcio-quota-upgrade-link">
				<?php esc_html_e( 'View plans', 'arcio' ); ?>
			</a>
		<?php endif; ?>
	</div>

	<!-- Post selector panel -->
	<div class="arcio-panel">

		<?php if ( $list->max_num_pages > 1 || $list_page > 1 ) : ?>
			<nav class="arcio-batches" aria-label="<?php esc_attr_e( 'Post list pages', 'arcio' ); ?>">
				<?php if ( $list_page > 1 ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( 'arcio_batch', min( $list_page - 1, max( 1, $list->max_num_pages ) ) ) ); ?>"><?php esc_html_e( 'Newer posts', 'arcio' ); ?></a>
				<?php endif; ?>
				<?php
				/* translators: 1: current page, 2: total pages. */
				printf( esc_html__( 'Page %1$d of %2$d. Selections and filters apply to this page.', 'arcio' ), (int) $list_page, (int) $list->max_num_pages );
				?>
				<?php if ( $list_page < $list->max_num_pages ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( 'arcio_batch', $list_page + 1 ) ); ?>"><?php esc_html_e( 'Older posts', 'arcio' ); ?></a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>

		<!-- Filter tabs -->
		<div class="arcio-process-filters" role="group" aria-label="<?php esc_attr_e( 'Filter posts', 'arcio' ); ?>">
			<button class="arcio-filter-btn is-active" aria-pressed="true" data-filter="all">
				<?php esc_html_e( 'All', 'arcio' ); ?>
				<span class="arcio-filter-count"><?php echo esc_html( count( $posts_data ) ); ?></span>
			</button>
			<button class="arcio-filter-btn" aria-pressed="false" data-filter="unprocessed">
				<?php esc_html_e( 'Needs Processing', 'arcio' ); ?>
				<span class="arcio-filter-count"><?php echo esc_html( $needs_processing_count ); ?></span>
			</button>
			<button class="arcio-filter-btn" aria-pressed="false" data-filter="done">
				<?php esc_html_e( 'Up to Date', 'arcio' ); ?>
				<span class="arcio-filter-count"><?php echo esc_html( count( $posts_data ) - $needs_processing_count ); ?></span>
			</button>
		</div>

		<!-- Select all row -->
		<div class="arcio-select-all-row">
			<label>
				<input type="checkbox" id="arcio-select-all">
				<span id="arcio-select-all-label"><?php esc_html_e( 'Select all visible', 'arcio' ); ?></span>
			</label>
			<span id="arcio-selected-summary" class="arcio-selected-summary" style="display:none"></span>
		</div>

		<!-- Post list -->
		<div id="arcio-post-list" class="arcio-post-list">
			<?php foreach ( $posts_data as $p ) : ?>
			<div class="arcio-post-row" data-post-id="<?php echo esc_attr( $p['id'] ); ?>" data-status="<?php echo esc_attr( $p['status'] ); ?>">
				<label class="arcio-post-row-label">
					<input
						type="checkbox"
						class="arcio-post-checkbox"
						value="<?php echo esc_attr( $p['id'] ); ?>"
						<?php echo ( $quota['limit_reached'] ) ? 'disabled' : ''; ?>
					>
					<span class="arcio-post-title">
						<a href="<?php echo esc_url( $p['edit_link'] ); ?>" target="_blank" rel="noopener">
							<?php echo esc_html( $p['title'] ?: __( '(no title)', 'arcio' ) ); ?>
						</a>
						<span class="arcio-post-type-label"><?php echo esc_html( $p['type'] ); ?></span>
					</span>
				</label>
				<span class="arcio-post-status-col">
					<?php if ( 'done' === $p['status'] ) : ?>
						<span class="arcio-pill arcio-pill-done"><?php esc_html_e( 'Up to date', 'arcio' ); ?></span>
					<?php elseif ( 'stale' === $p['status'] ) : ?>
						<span class="arcio-pill arcio-pill-stale"><?php esc_html_e( 'Updated — re-process', 'arcio' ); ?></span>
					<?php else : ?>
						<span class="arcio-pill arcio-pill-unprocessed"><?php esc_html_e( 'Not processed', 'arcio' ); ?></span>
					<?php endif; ?>
				</span>
				<span class="arcio-post-result-col" id="result-<?php echo esc_attr( $p['id'] ); ?>"></span>
			</div>
			<?php endforeach; ?>

			<?php if ( empty( $posts_data ) ) : ?>
			<p style="padding:16px;color:#646970;">
				<?php esc_html_e( 'No published posts found. Check your post type settings.', 'arcio' ); ?>
			</p>
			<?php endif; ?>
		</div>

		<!-- Action bar -->
		<div class="arcio-process-action-bar">
			<button
				id="arcio-process-btn"
				class="button button-primary button-large"
				disabled
			>
				<?php esc_html_e( 'Process Selected Posts', 'arcio' ); ?>
			</button>

			<?php if ( $quota['limit_reached'] && ! $quota['is_premium'] && ! empty( $quota['upgrade_url'] ) ) : ?>
			<a href="<?php echo esc_url( $quota['upgrade_url'] ); ?>" class="button button-primary button-large">
				<?php esc_html_e( 'Upgrade to Process More', 'arcio' ); ?>
			</a>
			<?php endif; ?>

			<span id="arcio-process-status" class="arcio-process-status-text" aria-live="polite"></span>
		</div>
	</div>

	<!-- Progress panel (hidden until a run starts) -->
	<div id="arcio-process-progress" class="arcio-panel" style="display:none">
		<h2 style="margin-top:0"><?php esc_html_e( 'Processing…', 'arcio' ); ?></h2>

		<div class="arcio-pipeline-stages">
			<div class="arcio-pipeline-stage" id="stage-index">
				<span class="arcio-stage-icon" aria-hidden="true">⚙</span>
				<div>
					<strong><?php esc_html_e( 'Preparing summaries', 'arcio' ); ?></strong>
					<p style="margin:2px 0 0;color:#646970;font-size:12px;">
						<?php esc_html_e( 'Preparing every selected post before analysis. Existing summaries are reused if the post is unchanged.', 'arcio' ); ?>
					</p>
				</div>
			</div>
			<div class="arcio-pipeline-stage" id="stage-analyze">
				<span class="arcio-stage-icon" aria-hidden="true">🔗</span>
				<div>
					<strong><?php esc_html_e( 'Finding link opportunities', 'arcio' ); ?></strong>
					<p style="margin:2px 0 0;color:#646970;font-size:12px;">
						<?php esc_html_e( 'Looking for relevant destinations and saving suggestions for your review.', 'arcio' ); ?>
					</p>
				</div>
			</div>
		</div>

		<div class="arcio-progress-bar-wrap" style="margin-top:16px">
			<div id="arcio-process-bar" class="arcio-progress-bar" style="width:0%;transition:width .4s"></div>
		</div>
		<p id="arcio-process-progress-text" role="status" style="color:#646970;font-size:13px;margin:6px 0 0"></p>
	</div>

	<!-- Results panel (shown after a run completes) -->
	<div id="arcio-process-results" class="arcio-panel" style="display:none">
		<h2 id="arcio-results-title" tabindex="-1"><?php esc_html_e( 'Processing results', 'arcio' ); ?></h2>
		<p id="arcio-results-summary" role="status"></p>
		<ul id="arcio-result-details"></ul>

		<div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:8px">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-suggestions' ) ); ?>" class="button button-primary">
				<?php esc_html_e( 'Review Suggestions →', 'arcio' ); ?>
			</a>
			<button id="arcio-retry" class="button" style="display:none">
				<?php esc_html_e( 'Retry failed posts', 'arcio' ); ?>
			</button>
			<button id="arcio-process-again" class="button">
				<?php esc_html_e( 'Process More Posts', 'arcio' ); ?>
			</button>
		</div>

		<!-- Post-run upgrade nudge for free users who haven't maxed out -->
		<?php if ( ! $quota['is_premium'] && ! empty( $quota['upgrade_url'] ) ) : ?>
		<div class="arcio-upsell-nudge" id="arcio-post-run-nudge" style="display:none">
			<p>
				<?php
				printf(
					/* translators: %d: free monthly analysis limit */
					esc_html__( 'Need more than %d analyses a month?', 'arcio' ),
					(int) Arcio_Usage::FREE_MONTHLY_LIMIT
				);
				?>
				<a href="<?php echo esc_url( $quota['upgrade_url'] ); ?>">
					<?php esc_html_e( 'Paid plans start at $9.99/month for 100 analyses (Starter). Growth, Pro and Scale include 500, 1,000 and 5,000 analyses a month.', 'arcio' ); ?>
				</a>
			</p>
		</div>
		<?php endif; ?>
	</div>
</div><!-- .arcio-process-page -->

<?php
// Page script + its data, enqueued per WordPress.org guidelines (no output buffering).
wp_enqueue_script(
	'arcio-process-page',
	ARCIO_PLUGIN_URL . 'admin/js/arcio-process-page.js',
	[ 'jquery', 'arcio-admin' ],
	ARCIO_VERSION,
	true
);
wp_add_inline_script(
	'arcio-process-page',
	'var arcioProcessPageData = ' . wp_json_encode( [
		'connected' => Arcio_Relay_Client::is_connected(),
		'quota'     => $quota,
		'i18n' => [
			'selected'  => __( 'Selected', 'arcio' ),
			'prepare'   => __( 'Preparing summaries', 'arcio' ),
			'analyze'   => __( 'Analyzing posts', 'arcio' ),
			'indexed'   => __( 'Summaries updated', 'arcio' ),
			'completed' => __( 'Analyses completed', 'arcio' ),
			'failed'    => __( 'Failed', 'arcio' ),
			'deferred'  => __( 'Not analyzed', 'arcio' ),
			'new'       => __( 'New suggestions', 'arcio' ),
			'ready'     => __( 'Ready', 'arcio' ),
			'done'      => __( 'Up to date', 'arcio' ),
			'request'   => __( 'The connection was interrupted. Refresh to check the result before retrying.', 'arcio' ),
			'capped'    => __( 'Monthly allowance reached. You can still review your saved suggestions.', 'arcio' ),
			/* translators: %d: remaining analyses. */
			'limited'   => __( 'All selected posts will be prepared. Up to %d can be analyzed this month.', 'arcio' ),
			/* translators: 1: remaining analyses, 2: monthly limit. */
			'balance'   => __( '%1$d of %2$d analyses left this month', 'arcio' ),
		],
	] ) . ';',
	'before'
);
?>
