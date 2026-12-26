<?php
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- Text domain matches plugin header; folder name on test site differs.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
defined( 'ABSPATH' ) || exit;

$progress         = ( new Arcio_Background() )->get_analysis_progress();
$total_posts      = $progress['total_posts'];
$analyzed_posts   = $progress['analyzed_posts'];
$unanalyzed_posts = max( 0, $total_posts - $analyzed_posts );
$pending          = $progress['pending_suggestions'];
$approved         = $progress['approved_suggestions'];
$applied          = $progress['applied_suggestions'];
$rejected         = $progress['rejected_suggestions'];
$quota            = Arcio_Usage::get_quota_summary();
$auto             = '1' === get_option( 'arcio_auto_insert', '0' );

?>
<div class="wrap arcio-dashboard"
	data-total-posts="<?php echo esc_attr( $total_posts ); ?>"
	data-analyzed-posts="<?php echo esc_attr( $analyzed_posts ); ?>"
	data-unanalyzed-posts="<?php echo esc_attr( $unanalyzed_posts ); ?>"
>
	<h1><?php esc_html_e( 'Arcio Dashboard', 'arcio' ); ?></h1>
	<?php Arcio_Admin::connection_notice(); ?>

	<div id="arcio-notices"></div>

	<section class="arcio-next-step">
		<div class="arcio-next-copy">
			<?php if ( $pending || $approved ) : ?>
				<h2><?php esc_html_e( 'Review your next link', 'arcio' ); ?></h2>
				<p><?php esc_html_e( 'Check the phrase in context. Does the destination answer the reader’s question?', 'arcio' ); ?></p>
			<?php elseif ( $total_posts < 2 ) : ?>
				<h2><?php esc_html_e( 'Start with two related posts', 'arcio' ); ?></h2>
				<p><?php esc_html_e( 'Publish two related posts or pages so each has a possible destination. A single post can be indexed for free.', 'arcio' ); ?></p>
			<?php else : ?>
				<h2><?php echo $analyzed_posts ? esc_html__( 'Find more internal links', 'arcio' ) : esc_html__( 'Find your first internal link', 'arcio' ); ?></h2>
				<p><?php esc_html_e( 'Select two related published posts in Process Posts. Arcio prepares both summaries for free and uses one credit per completed analysis.', 'arcio' ); ?></p>
			<?php endif; ?>
			<p class="arcio-review-mode"><?php echo $auto
				? esc_html__( 'Apply on approval is on. Confirming approval edits the published post.', 'arcio' )
				: esc_html__( 'Manual review is on. Approve saves your decision. Apply Link edits the post.', 'arcio' ); ?></p>
		</div>
		<div class="arcio-next-actions">
			<?php if ( $pending || $approved || $quota['limit_reached'] ) : ?>
				<a class="button button-primary button-large" href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-suggestions' ) ); ?>"><?php esc_html_e( 'Review Suggestions', 'arcio' ); ?></a>
			<?php endif; ?>
			<?php if ( Arcio_Relay_Client::is_connected() && ! $quota['limit_reached'] ) : ?>
				<a class="button button-large <?php echo $pending || $approved ? '' : 'button-primary'; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-process' ) ); ?>"><?php esc_html_e( 'Process Posts', 'arcio' ); ?></a>
			<?php endif; ?>
		</div>
	</section>

	<!-- Stats cards -->
	<div class="arcio-stats-grid">
		<div class="arcio-stat-card">
			<span class="stat-number"><?php echo esc_html( number_format_i18n( $total_posts ) ); ?></span>
			<span class="stat-label"><?php esc_html_e( 'Total Posts', 'arcio' ); ?></span>
		</div>
		<div class="arcio-stat-card">
			<span class="stat-number"><?php echo esc_html( number_format_i18n( $analyzed_posts ) ); ?></span>
			<span class="stat-label"><?php esc_html_e( 'Analyzed', 'arcio' ); ?></span>
		</div>
		<div class="arcio-stat-card arcio-stat-pending">
			<span class="stat-number"><?php echo esc_html( number_format_i18n( $pending ) ); ?></span>
			<span class="stat-label"><?php esc_html_e( 'Pending Review', 'arcio' ); ?></span>
		</div>
		<div class="arcio-stat-card arcio-stat-applied">
			<span class="stat-number"><?php echo esc_html( number_format_i18n( $applied ) ); ?></span>
			<span class="stat-label"><?php esc_html_e( 'Applied Links', 'arcio' ); ?></span>
		</div>
	</div>

	<div class="arcio-panel arcio-usage-panel">
		<div class="arcio-quota-heading">
			<h2><?php echo 'account' === $quota['scope'] ? esc_html__( 'Monthly account usage', 'arcio' ) : esc_html__( 'Monthly site usage', 'arcio' ); ?></h2>
			<?php if ( ! empty( $quota['upgrade_url'] ) && current_user_can( 'manage_options' ) ) : ?>
				<a href="<?php echo esc_url( $quota['upgrade_url'] ); ?>"><?php esc_html_e( 'View plans', 'arcio' ); ?></a>
			<?php endif; ?>
		</div>
		<p><?php
			printf(
				/* translators: 1: analyses used, 2: plan allowance, 3: credits remaining. */
				esc_html__( '%1$s of %2$s analyses used this month. %3$s remaining.', 'arcio' ),
				esc_html( number_format_i18n( $quota['used'] ) ),
				esc_html( number_format_i18n( $quota['limit'] ) ),
				esc_html( number_format_i18n( $quota['remaining'] ) )
			);
		?></p>
		<div class="arcio-quota-track" aria-hidden="true">
			<div class="arcio-quota-fill" style="width:<?php echo esc_attr( min( 100, round( 100 * $quota['used'] / $quota['limit'] ) ) ); ?>%"></div>
		</div>
		<?php if ( $quota['limit_reached'] ) : ?>
			<p><?php esc_html_e( 'New analyses pause until the monthly reset. Saved suggestions are still available to review and apply.', 'arcio' ); ?></p>
		<?php endif; ?>
	</div>

	<!-- Summary of all statuses -->
	<div class="arcio-panel">
		<h2><?php esc_html_e( 'Suggestion Summary', 'arcio' ); ?></h2>
		<table class="widefat striped arcio-summary-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Status', 'arcio' ); ?></th>
					<th><?php esc_html_e( 'Count', 'arcio' ); ?></th>
					<th><?php esc_html_e( 'Action', 'arcio' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<tr>
					<td><span class="arcio-status-badge arcio-status-pending"><?php esc_html_e( 'Pending', 'arcio' ); ?></span></td>
					<td><?php echo esc_html( number_format_i18n( $pending ) ); ?></td>
					<td>
						<?php if ( $pending > 0 ) : ?>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=arcio-suggestions&status=pending' ), 'arcio_suggestions_filter' ) ); ?>">
							<?php esc_html_e( 'View', 'arcio' ); ?>
						</a>
						<?php else : ?>
						&mdash;
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<td><span class="arcio-status-badge arcio-status-approved"><?php esc_html_e( 'Approved', 'arcio' ); ?></span></td>
					<td><?php echo esc_html( number_format_i18n( $approved ) ); ?></td>
					<td>
						<?php if ( $approved > 0 ) : ?>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=arcio-suggestions&status=approved' ), 'arcio_suggestions_filter' ) ); ?>">
							<?php esc_html_e( 'View', 'arcio' ); ?>
						</a>
						<?php else : ?>
						&mdash;
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<td><span class="arcio-status-badge arcio-status-applied"><?php esc_html_e( 'Applied', 'arcio' ); ?></span></td>
					<td><?php echo esc_html( number_format_i18n( $applied ) ); ?></td>
					<td>
						<?php if ( $applied > 0 ) : ?>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=arcio-suggestions&status=applied' ), 'arcio_suggestions_filter' ) ); ?>">
							<?php esc_html_e( 'View', 'arcio' ); ?>
						</a>
						<?php else : ?>
						&mdash;
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<td><span class="arcio-status-badge arcio-status-rejected"><?php esc_html_e( 'Rejected', 'arcio' ); ?></span></td>
					<td><?php echo esc_html( number_format_i18n( $rejected ) ); ?></td>
					<td>
						<?php if ( $rejected > 0 ) : ?>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=arcio-suggestions&status=rejected' ), 'arcio_suggestions_filter' ) ); ?>">
							<?php esc_html_e( 'View', 'arcio' ); ?>
						</a>
						<?php else : ?>
						&mdash;
						<?php endif; ?>
					</td>
				</tr>
			</tbody>
		</table>
	</div>
</div><!-- .arcio-dashboard -->
