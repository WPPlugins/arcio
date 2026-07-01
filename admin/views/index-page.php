<?php
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- Text domain matches plugin header; folder name on test site differs.
/**
 * Post Index admin page template.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View file included in class method scope.

$indexer  = new Arcio_Indexer();
$stats    = $indexer->get_index_stats();
// Build the per-post status table.
$post_types     = arcio_get_post_types();

$all_posts = get_posts( [
	'post_status'    => 'publish',
	'post_type'      => $post_types,
	'posts_per_page' => 100,
	'orderby'        => 'modified',
	'order'          => 'DESC',
] );

$needs_more = ( $stats['total'] > 100 );

// Load all index entries in one query for efficiency.
global $wpdb;
$index_table = $wpdb->prefix . 'arcio_post_index';
$index_map   = [];

if ( ! empty( $all_posts ) ) {
	$post_id_list = array_map( 'intval', wp_list_pluck( $all_posts, 'ID' ) );
	$placeholders = implode( ',', array_fill( 0, count( $post_id_list ), '%d' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$index_rows   = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, indexed_at, post_modified FROM `{$index_table}` WHERE post_id IN ({$placeholders})", $post_id_list ) );
	foreach ( (array) $index_rows as $row ) {
		$index_map[ (int) $row->post_id ] = $row;
	}
}
$needs_indexing_count = $stats['not_indexed'] + $stats['stale'];
?>
<div class="wrap arcio-post-index"
	data-needs-indexing="<?php echo esc_attr( $needs_indexing_count ); ?>"
	data-total-posts="<?php echo esc_attr( $stats['total'] ); ?>"
>
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Arcio — Post Index', 'arcio' ); ?></h1>
	<hr class="wp-header-end">

	<div id="arcio-index-notices" aria-live="polite"></div>

	<!-- ===== Coverage Summary ===== -->
	<div class="arcio-stats-grid" style="grid-template-columns:repeat(4,1fr)">
		<div class="arcio-stat-card">
			<span class="stat-number"><?php echo esc_html( $stats['total'] ); ?></span>
			<span class="stat-label"><?php esc_html_e( 'Total Posts', 'arcio' ); ?></span>
		</div>
		<div class="arcio-stat-card arcio-stat-applied">
			<span class="stat-number"><?php echo esc_html( $stats['indexed'] ); ?></span>
			<span class="stat-label"><?php esc_html_e( 'Indexed (Fresh)', 'arcio' ); ?></span>
		</div>
		<div class="arcio-stat-card">
			<span class="stat-number" style="color:#dba617"><?php echo esc_html( $stats['stale'] ); ?></span>
			<span class="stat-label"><?php esc_html_e( 'Stale', 'arcio' ); ?></span>
		</div>
		<div class="arcio-stat-card arcio-stat-pending">
			<span class="stat-number"><?php echo esc_html( $stats['not_indexed'] ); ?></span>
			<span class="stat-label"><?php esc_html_e( 'Not Indexed', 'arcio' ); ?></span>
		</div>
	</div>

	<!-- ===== Index Controls ===== -->
	<div class="arcio-panel">
		<h2><?php esc_html_e( 'Index Posts', 'arcio' ); ?></h2>

		<?php if ( $stats['not_indexed'] === 0 && $stats['stale'] === 0 ) : ?>
			<p style="color:#00a32a;font-weight:600">
				&#10003; <?php esc_html_e( 'All posts are indexed and up to date.', 'arcio' ); ?>
			</p>
		<?php else : ?>
			<p>
				<?php
				printf(
					/* translators: 1: not indexed count, 2: stale count */
					esc_html__( '%1$d posts need indexing and %2$d are stale (post was updated after last index). Click below to process the next batch of 10.', 'arcio' ),
					absint( $stats['not_indexed'] ),
					absint( $stats['stale'] )
				);
				?>
			</p>
		<?php endif; ?>

		<div class="arcio-analyze-controls">
			<button id="arcio-index-next" class="button button-primary" <?php echo ( $stats['not_indexed'] === 0 && $stats['stale'] === 0 ) ? 'disabled' : ''; ?>>
				<?php esc_html_e( 'Index Next 10', 'arcio' ); ?>
			</button>
			<span id="arcio-index-status" style="font-size:13px;color:#646970;margin-left:8px"></span>
		</div>

		<!-- Progress bar (hidden until job runs) -->
		<div id="arcio-index-progress" style="display:none">
			<div class="arcio-progress-bar-wrap">
				<div class="arcio-progress-bar" id="index-progress-bar"></div>
			</div>
			<span id="index-progress-text"></span>
		</div>
	</div>

	<!-- ===== Per-Post Status Table ===== -->
	<div class="arcio-panel">
		<h2>
			<?php esc_html_e( 'Post Status', 'arcio' ); ?>
			<?php if ( $needs_more ) : ?>
				<span style="font-size:13px;font-weight:normal;color:#646970">
					<?php
					printf(
						/* translators: %d: total post count */
						esc_html__( '(showing 100 of %d, sorted by recently modified)', 'arcio' ),
						absint( $stats['total'] )
					);
					?>
				</span>
			<?php endif; ?>
		</h2>

		<table class="wp-list-table widefat fixed striped" id="arcio-index-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Title', 'arcio' ); ?></th>
					<th style="width:80px"><?php esc_html_e( 'Type', 'arcio' ); ?></th>
					<th style="width:140px"><?php esc_html_e( 'Last Modified', 'arcio' ); ?></th>
					<th style="width:140px"><?php esc_html_e( 'Indexed At', 'arcio' ); ?></th>
					<th style="width:110px"><?php esc_html_e( 'Status', 'arcio' ); ?></th>
					<th style="width:100px"><?php esc_html_e( 'Action', 'arcio' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $all_posts as $post ) :
					$entry  = $index_map[ $post->ID ] ?? null;
					$status = 'not_indexed';

					if ( $entry ) {
						$status = ( $entry->post_modified < $post->post_modified ) ? 'stale' : 'fresh';
					}
				?>
				<tr id="index-row-<?php echo esc_attr( $post->ID ); ?>">
					<td>
						<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>">
							<?php echo esc_html( get_the_title( $post ) ); ?>
						</a>
					</td>
					<td><?php echo esc_html( $post->post_type ); ?></td>
					<td>
						<abbr title="<?php echo esc_attr( $post->post_modified ); ?>">
							<?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $post->post_modified ) ) ); ?>
						</abbr>
					</td>
					<td>
						<?php if ( $entry ) : ?>
							<abbr title="<?php echo esc_attr( $entry->indexed_at ); ?>">
								<?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $entry->indexed_at ) ) ); ?>
							</abbr>
						<?php else : ?>
							<span style="color:#646970">—</span>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( 'fresh' === $status ) : ?>
							<span class="arcio-status-badge arcio-status-applied"><?php esc_html_e( 'Fresh', 'arcio' ); ?></span>
						<?php elseif ( 'stale' === $status ) : ?>
							<span class="arcio-badge-warning"><?php esc_html_e( 'Stale', 'arcio' ); ?></span>
						<?php else : ?>
							<span class="arcio-status-badge arcio-status-pending"><?php esc_html_e( 'Not Indexed', 'arcio' ); ?></span>
						<?php endif; ?>
					</td>
					<td>
						<button
							class="button button-small arcio-reindex-btn"
							data-post-id="<?php echo esc_attr( $post->ID ); ?>"
						>
							<?php echo ( 'not_indexed' === $status ) ? esc_html__( 'Index', 'arcio' ) : esc_html__( 'Re-index', 'arcio' ); ?>
						</button>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
</div><!-- .wrap -->

<?php
// Page script + its data, enqueued per WordPress.org guidelines (no output buffering).
wp_enqueue_script(
	'arcio-index-page',
	ARCIO_PLUGIN_URL . 'admin/js/arcio-index-page.js',
	[ 'jquery', 'arcio-admin' ],
	ARCIO_VERSION,
	true
);
wp_add_inline_script(
	'arcio-index-page',
	'var arcioIndexPageData = ' . wp_json_encode( [
		'i18n' => [
			'fresh' => __( 'Fresh', 'arcio' ),
			'justNow' => __( 'Just now', 'arcio' ),
			'reindex' => __( 'Re-index', 'arcio' ),
			'error' => __( 'Error', 'arcio' ),
			'indexConfirmTitle' => __( 'Index Posts', 'arcio' ),
			'postsToIndex' => __( 'Posts to index:', 'arcio' ),
			'indexQuotaNote' => __( 'Indexing builds local content summaries in your WordPress database. It does not count toward your monthly analysis quota.', 'arcio' ),
			'proceedWithIndexing' => __( 'Proceed with indexing?', 'arcio' ),
			'fetchingPosts' => __( 'Fetching posts…', 'arcio' ),
			'errorDot' => __( 'Error.', 'arcio' ),
			'postsIndexed' => __( 'posts indexed', 'arcio' ),
			'indexingComplete' => __( 'Indexing complete. Reload the page to see updated statuses.', 'arcio' ),
			'indexingPost' => __( 'Indexing post', 'arcio' ),
			'indexing' => __( 'Indexing…', 'arcio' ),
			'working' => __( 'Working…', 'arcio' ),
		],
	] ) . ';',
	'before'
);
?>
