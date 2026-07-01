<?php
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- Text domain matches plugin header; folder name on test site differs.
/**
 * Link Health admin page template.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View file included in class method scope.

$health    = new Arcio_Link_Health();
$orphaned  = $health->get_orphaned_posts( 50 );
$over_linked = $health->get_over_linked_posts( 10 );
$anchor_stats = $health->get_anchor_text_stats();
?>
<div class="wrap arcio-link-health">
	<h1><?php esc_html_e( 'Arcio — Link Health', 'arcio' ); ?></h1>

	<!-- ===== Orphaned Posts ===== -->
	<div class="arcio-panel">
		<h2>
			<?php esc_html_e( 'Orphaned Posts', 'arcio' ); ?>
			<span class="arcio-badge"><?php echo esc_html( count( $orphaned ) ); ?></span>
		</h2>
		<p class="description">
			<?php esc_html_e( 'Published posts with no applied incoming internal links. Consider adding links pointing to these posts.', 'arcio' ); ?>
		</p>

		<?php if ( empty( $orphaned ) ) : ?>
			<p><em><?php esc_html_e( 'No orphaned posts found.', 'arcio' ); ?></em></p>
		<?php else : ?>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Title', 'arcio' ); ?></th>
						<th style="width:100px"><?php esc_html_e( 'Type', 'arcio' ); ?></th>
						<th style="width:130px"><?php esc_html_e( 'Published', 'arcio' ); ?></th>
						<th style="width:120px"><?php esc_html_e( 'Action', 'arcio' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $orphaned as $post ) : ?>
						<tr>
							<td>
								<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>">
									<?php echo esc_html( get_the_title( $post ) ); ?>
								</a>
							</td>
							<td><?php echo esc_html( $post->post_type ); ?></td>
							<td><?php echo esc_html( get_the_date( get_option( 'date_format' ), $post ) ); ?></td>
							<td>
								<button
									class="button button-small arcio-analyze-single"
									data-post-id="<?php echo esc_attr( $post->ID ); ?>"
								>
									<?php esc_html_e( 'Analyze', 'arcio' ); ?>
								</button>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div><!-- .arcio-panel -->

	<!-- ===== Over-Linked Posts ===== -->
	<div class="arcio-panel">
		<h2>
			<?php esc_html_e( 'Over-Linked Posts', 'arcio' ); ?>
			<span class="arcio-badge"><?php echo esc_html( count( $over_linked ) ); ?></span>
		</h2>
		<p class="description">
			<?php esc_html_e( 'Source posts with more than 10 applied outgoing internal links.', 'arcio' ); ?>
		</p>

		<?php if ( empty( $over_linked ) ) : ?>
			<p><em><?php esc_html_e( 'No over-linked posts found.', 'arcio' ); ?></em></p>
		<?php else : ?>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Title', 'arcio' ); ?></th>
						<th style="width:160px"><?php esc_html_e( 'Applied Outgoing Links', 'arcio' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $over_linked as $row ) : ?>
						<?php $post_id = (int) $row->source_post_id; ?>
						<tr>
							<td>
								<a href="<?php echo esc_url( get_edit_post_link( $post_id ) ); ?>">
									<?php echo esc_html( get_the_title( $post_id ) ); ?>
								</a>
							</td>
							<td><?php echo esc_html( $row->link_count ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div><!-- .arcio-panel -->

	<!-- ===== Anchor Text Diversity ===== -->
	<div class="arcio-panel">
		<h2><?php esc_html_e( 'Anchor Text Diversity', 'arcio' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Usage counts for anchor texts in applied suggestions. Anchors used more than 3 times are flagged as overused.', 'arcio' ); ?>
		</p>

		<?php if ( empty( $anchor_stats ) ) : ?>
			<p><em><?php esc_html_e( 'No applied suggestions yet.', 'arcio' ); ?></em></p>
		<?php else : ?>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Anchor Text', 'arcio' ); ?></th>
						<th style="width:120px"><?php esc_html_e( 'Times Used', 'arcio' ); ?></th>
						<th style="width:120px"><?php esc_html_e( 'Status', 'arcio' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $anchor_stats as $row ) : ?>
						<tr>
							<td><code><?php echo esc_html( $row->anchor_text ); ?></code></td>
							<td><?php echo esc_html( $row->usage_count ); ?></td>
							<td>
								<?php if ( $row->is_overused ) : ?>
									<span class="arcio-badge-warning">
										<?php esc_html_e( 'Overused', 'arcio' ); ?>
									</span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div><!-- .arcio-panel -->
</div><!-- .wrap.arcio-link-health -->

<?php
// Page script + its data, enqueued per WordPress.org guidelines (no output buffering).
wp_enqueue_script(
	'arcio-link-health-page',
	ARCIO_PLUGIN_URL . 'admin/js/arcio-link-health-page.js',
	[ 'jquery', 'arcio-admin' ],
	ARCIO_VERSION,
	true
);
wp_add_inline_script(
	'arcio-link-health-page',
	'var arcioLinkHealthData = ' . wp_json_encode( [
		'i18n' => [
			'analyzing'      => __( 'Analyzing…', 'arcio' ),
			'queued'         => __( 'Queued!', 'arcio' ),
			'analyze'        => __( 'Analyze', 'arcio' ),
			'errorStarting'  => __( 'Error starting analysis.', 'arcio' ),
		],
	] ) . ';',
	'before'
);
?>
