<?php
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- Text domain matches plugin header; folder name on test site differs.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
defined( 'ABSPATH' ) || exit;

global $wpdb;
$table = $wpdb->prefix . 'arcio_suggestions';

// ---------------------------------------------------------------------------
// Stats
// ---------------------------------------------------------------------------
$total_posts  = 0;
$post_types   = arcio_get_post_types();
foreach ( $post_types as $pt ) {
	$counts       = wp_count_posts( $pt );
	$total_posts += isset( $counts->publish ) ? (int) $counts->publish : 0;
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
$analyzed_posts = (int) $wpdb->get_var(
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	$wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s", '_arcio_analyzed' )
);
$unanalyzed_posts = max( 0, $total_posts - $analyzed_posts );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
$pending  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE status = %s", 'pending' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
$approved = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE status = %s", 'approved' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
$applied  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE status = %s", 'applied' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
$rejected = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE status = %s", 'rejected' ) );
// Free-plan quota summary.
$quota = Arcio_Usage::get_quota_summary();
?>
<div class="wrap arcio-dashboard"
	data-total-posts="<?php echo esc_attr( $total_posts ); ?>"
	data-analyzed-posts="<?php echo esc_attr( $analyzed_posts ); ?>"
	data-unanalyzed-posts="<?php echo esc_attr( $unanalyzed_posts ); ?>"
>
	<h1><?php esc_html_e( 'Arcio Dashboard', 'arcio' ); ?></h1>

	<div id="arcio-notices"></div>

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
			<span class="stat-label"><?php esc_html_e( 'Links Applied', 'arcio' ); ?></span>
		</div>
	</div>

	<!-- Quick action: process posts -->
	<?php if ( $unanalyzed_posts > 0 ) : ?>
	<div class="arcio-panel" style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
		<p style="margin:0; color:#1d2327;">
			<?php
			printf(
				/* translators: %s: number of unprocessed posts */
				esc_html( _n( '%s post hasn\'t been analyzed yet.', '%s posts haven\'t been analyzed yet.', $unanalyzed_posts, 'arcio' ) ),
				'<strong>' . esc_html( number_format_i18n( $unanalyzed_posts ) ) . '</strong>'
			);
			?>
		</p>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-process' ) ); ?>" class="button button-primary" style="white-space:nowrap;">
			<?php esc_html_e( 'Process Posts →', 'arcio' ); ?>
		</a>
	</div>
	<?php endif; ?>

	<!-- Free-plan usage meter -->
	<?php if ( ! $quota['is_premium'] ) : ?>
	<div class="arcio-panel arcio-usage-panel" style="border-left: 4px solid <?php echo esc_attr( $quota['limit_reached'] ? '#d63638' : '#2271b1' ); ?>;">
		<div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
			<div>
				<h2 style="margin:0 0 4px;">
					<?php if ( $quota['limit_reached'] ) : ?>
						<?php esc_html_e( 'Monthly Limit Reached', 'arcio' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'Free Plan Usage', 'arcio' ); ?>
					<?php endif; ?>
				</h2>
				<p style="margin:0; color:#646970;">
					<?php
					printf(
						/* translators: 1: analyses used, 2: monthly limit */
						esc_html__( '%1$d of %2$d analyses used this month.', 'arcio' ),
						(int) $quota['used'],
						(int) $quota['limit']
					);
					if ( $quota['limit_reached'] ) {
						echo ' ';
						esc_html_e( 'Resets on the 1st of next month.', 'arcio' );
					}
					?>
				</p>
				<!-- Progress bar -->
				<?php $pct = min( 100, (int) round( ( $quota['limit'] > 0 ? ( $quota['used'] / $quota['limit'] ) : 0 ) * 100 ) ); ?>
				<div style="margin-top:10px; background:#dde0e4; border-radius:4px; height:8px; width:260px; max-width:100%;">
					<div style="
						width:<?php echo esc_attr( $pct ); ?>%;
						background:<?php echo esc_attr( $quota['limit_reached'] ? '#d63638' : '#2271b1' ); ?>;
						height:8px;
						border-radius:4px;
						transition:width .3s;
					"></div>
				</div>
			</div>
			<?php if ( ! empty( $quota['upgrade_url'] ) ) : ?>
			<a href="<?php echo esc_url( $quota['upgrade_url'] ); ?>" class="button button-primary" style="white-space:nowrap;">
				<?php esc_html_e( 'Upgrade to Pro', 'arcio' ); ?>
			</a>
			<?php endif; ?>
		</div>
		<?php if ( $quota['limit_reached'] ) : ?>
		<p style="margin:12px 0 0; color:#d63638; font-weight:600;">
			<?php esc_html_e( 'Analysis is paused until next month or until you upgrade.', 'arcio' ); ?>
		</p>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<!-- Pending suggestions panel -->
	<?php if ( $pending > 0 ) : ?>
	<div class="arcio-panel">
		<h2>
			<?php esc_html_e( 'Pending Review', 'arcio' ); ?>
			<span class="arcio-badge"><?php echo esc_html( number_format_i18n( $pending ) ); ?></span>
		</h2>
		<p>
			<?php
			printf(
				/* translators: %s: number of pending suggestions */
				esc_html( _n( 'You have %s suggestion awaiting review.', 'You have %s suggestions awaiting review.', $pending, 'arcio' ) ),
				'<strong>' . esc_html( number_format_i18n( $pending ) ) . '</strong>'
			);
			?>
		</p>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-suggestions' ) ); ?>" class="button button-primary">
			<?php esc_html_e( 'Review Suggestions', 'arcio' ); ?>
		</a>
	</div>
	<?php endif; ?>

	<!-- Applied links panel -->
	<?php if ( $applied > 0 ) : ?>
	<div class="arcio-panel">
		<h2><?php esc_html_e( 'Applied Links', 'arcio' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: %s: number of applied links */
				esc_html( _n( '%s internal link has been inserted into your content.', '%s internal links have been inserted into your content.', $applied, 'arcio' ) ),
				'<strong>' . esc_html( number_format_i18n( $applied ) ) . '</strong>'
			);
			?>
		</p>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-suggestions&status=applied' ) ); ?>" class="button">
			<?php esc_html_e( 'View Applied Links', 'arcio' ); ?>
		</a>
	</div>
	<?php endif; ?>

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
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-suggestions&status=pending' ) ); ?>">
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
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-suggestions&status=approved' ) ); ?>">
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
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-suggestions&status=applied' ) ); ?>">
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
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=arcio-suggestions&status=rejected' ) ); ?>">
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
