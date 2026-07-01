<?php
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- Text domain matches plugin header; folder name on test site differs.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View file included in class method scope.
defined('ABSPATH') || exit;

$quota       = Arcio_Usage::get_quota_summary();
$is_premium  = $quota['is_premium'];
$plan_limit  = $quota['limit'];
$used        = $quota['used'];
$remaining   = $quota['remaining'];
$plan_name   = '—';

if ( $is_premium && function_exists( 'arcio_fs' ) ) {
	$plan = arcio_fs()->get_plan();
	if ( $plan && ! empty( $plan->name ) ) {
		$plan_name = ucfirst( strtolower( $plan->name ) );
	}
}

$pct_used = $plan_limit > 0 ? min( 100, round( ( $used / $plan_limit ) * 100 ) ) : 0;
?>

<div class="wrap arcio-settings">
  <h1><?php esc_html_e('Arcio — Settings', 'arcio'); ?></h1>

  <!-- Tab navigation -->
  <nav class="nav-tab-wrapper">
    <a href="#service-settings" class="nav-tab nav-tab-active" data-tab="service-settings">
      <?php esc_html_e('Service', 'arcio'); ?>
    </a>
    <a href="#analysis-settings" class="nav-tab" data-tab="analysis-settings">
      <?php esc_html_e('Analysis', 'arcio'); ?>
    </a>
    <a href="#insertion-settings" class="nav-tab" data-tab="insertion-settings">
      <?php esc_html_e('Link Insertion', 'arcio'); ?>
    </a>
  </nav>

  <form id="arcio-settings-form">
    <?php wp_nonce_field('arcio_save_settings', 'arcio_settings_nonce'); ?>

    <!-- ===== Service Status Tab ===== -->
    <div id="service-settings" class="arcio-tab-content">

      <h2><?php esc_html_e('Plan &amp; Quota', 'arcio'); ?></h2>

      <table class="widefat arcio-service-table" style="max-width:580px;">
        <tbody>
          <tr>
            <td style="width:200px;font-weight:600;"><?php esc_html_e('Current plan', 'arcio'); ?></td>
            <td>
              <?php if ( $is_premium ): ?>
                <span class="arcio-badge arcio-badge--green"><?php echo esc_html( $plan_name ); ?></span>
              <?php else: ?>
                <span class="arcio-badge arcio-badge--yellow"><?php esc_html_e('Free', 'arcio'); ?></span>
              <?php endif; ?>
            </td>
          </tr>
          <tr>
            <td style="font-weight:600;"><?php esc_html_e('Analyses this month', 'arcio'); ?></td>
            <td>
              <strong><?php echo esc_html( number_format( $used ) ); ?></strong>
              <?php echo esc_html( ' / ' . number_format( $plan_limit ) ); ?>
              <div style="margin-top:6px;background:#e2e8f0;border-radius:4px;height:8px;max-width:300px;">
                <div style="background:<?php echo esc_attr( $pct_used >= 90 ? '#dc3545' : ( $pct_used >= 70 ? '#f6ad00' : '#28a745' ) ); ?>;width:<?php echo esc_attr( $pct_used ); ?>%;height:8px;border-radius:4px;transition:width .3s;"></div>
              </div>
              <p class="description" style="margin-top:4px;">
                <?php
                printf(
                  /* translators: %d: analyses remaining */
                  esc_html__( '%d analyses remaining this month. Resets on the 1st.', 'arcio' ),
                  (int) $remaining
                );
                ?>
              </p>
            </td>
          </tr>
          <tr>
            <td style="font-weight:600;"><?php esc_html_e('AI service', 'arcio'); ?></td>
            <td>
              <span class="arcio-badge arcio-badge--green"><?php esc_html_e('Arcio Managed (Gemini)', 'arcio'); ?></span>
              <p class="description">
                <?php esc_html_e('Your plugin is connected to the Arcio managed AI service. No API key is required.', 'arcio'); ?>
              </p>
            </td>
          </tr>
          <?php if ( ! $is_premium ): ?>
          <tr>
            <td colspan="2" style="padding-top:12px;">
              <a href="<?php echo esc_url( $quota['upgrade_url'] ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer">
                <?php esc_html_e('Upgrade for more analyses →', 'arcio'); ?>
              </a>
            </td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>

      <div class="notice notice-info inline" style="margin:20px 0;max-width:580px;">
        <p>
          <strong><?php esc_html_e('Privacy:', 'arcio'); ?></strong>
          <?php echo wp_kses_post( sprintf(
            /* translators: 1: Terms of Service URL, 2: Privacy Policy URL */
            __( 'When you analyze posts, their titles and body text are sent to Arcio\'s managed AI service for processing. No personal user data is transmitted. Data is sent only when an administrator triggers analysis. By using this service, you agree to our <a href="%1$s" target="_blank" rel="noopener noreferrer">Terms of Service</a> and <a href="%2$s" target="_blank" rel="noopener noreferrer">Privacy Policy</a>.', 'arcio' ),
            'https://getarcio.com/terms/',
            'https://getarcio.com/privacy-policy/'
          ) ); ?>
        </p>
      </div>

    </div><!-- #service-settings -->

    <!-- ===== Analysis Settings Tab ===== -->
    <div id="analysis-settings" class="arcio-tab-content" style="display:none">
      <table class="form-table" role="presentation">
        <tr>
          <th scope="row">
            <label for="arcio_batch_size"><?php esc_html_e('Batch Size', 'arcio'); ?></label>
          </th>
          <td>
            <input
              type="number"
              id="arcio_batch_size"
              name="arcio_batch_size"
              value="<?php echo esc_attr(get_option('arcio_batch_size', '5')); ?>"
              min="1"
              max="50"
              class="small-text"
            >
            <p class="description">
              <?php esc_html_e('Number of posts to analyze per batch. Lower values are safer for shared hosting.', 'arcio'); ?>
            </p>
          </td>
        </tr>
        <tr>
          <th scope="row">
            <label for="arcio_confidence_threshold">
              <?php esc_html_e('Confidence Threshold', 'arcio'); ?>
            </label>
          </th>
          <td>
            <input
              type="range"
              id="arcio_confidence_threshold"
              name="arcio_confidence_threshold"
              value="<?php echo esc_attr(get_option('arcio_confidence_threshold', '0.7')); ?>"
              min="0.1"
              max="1.0"
              step="0.05"
              style="vertical-align:middle"
            >
            <span id="confidence-display">
              <?php echo esc_html(get_option('arcio_confidence_threshold', '0.7')); ?>
            </span>
            <p class="description">
              <?php esc_html_e('Minimum confidence score (0.1–1.0). Higher = fewer but better suggestions.', 'arcio'); ?>
            </p>
          </td>
        </tr>
        <tr>
          <th scope="row">
            <label for="arcio_max_suggestions">
              <?php esc_html_e('Max Suggestions Per Post', 'arcio'); ?>
            </label>
          </th>
          <td>
            <input
              type="number"
              id="arcio_max_suggestions"
              name="arcio_max_suggestions"
              value="<?php echo esc_attr(get_option('arcio_max_suggestions', '5')); ?>"
              min="1"
              max="10"
              class="small-text"
            >
          </td>
        </tr>
        <tr>
          <th scope="row"><?php esc_html_e('Post Types to Analyze', 'arcio'); ?></th>
          <td>
            <?php
            $saved_types = arcio_get_post_types();
            $post_types  = get_post_types(['public' => true], 'objects');
            foreach ($post_types as $pt):
            ?>
              <label style="display:inline-block;margin-right:15px;">
                <input
                  type="checkbox"
                  name="arcio_post_types[]"
                  value="<?php echo esc_attr($pt->name); ?>"
                  <?php checked(in_array($pt->name, $saved_types, true)); ?>
                >
                <?php echo esc_html($pt->label); ?>
              </label>
            <?php endforeach; ?>
          </td>
        </tr>
      </table>
    </div><!-- #analysis-settings -->

    <!-- ===== Link Insertion Tab ===== -->
    <div id="insertion-settings" class="arcio-tab-content" style="display:none">
      <table class="form-table" role="presentation">
        <tr>
          <th scope="row"><?php esc_html_e('Auto-Insert Links', 'arcio'); ?></th>
          <td>
            <label>
              <input
                type="checkbox"
                id="arcio_auto_insert"
                name="arcio_auto_insert"
                value="1"
                <?php checked(get_option('arcio_auto_insert', '0'), '1'); ?>
              >
              <?php esc_html_e('Automatically insert approved links into post content', 'arcio'); ?>
            </label>
            <div
              id="auto-insert-warning"
              class="notice notice-warning inline"
              <?php echo get_option('arcio_auto_insert') !== '1' ? 'style="display:none"' : ''; ?>
            >
              <p>
                <strong><?php esc_html_e('Warning:', 'arcio'); ?></strong>
                <?php esc_html_e('With auto-insert enabled, links will be inserted into your posts automatically after analysis without manual review. WordPress revisions are kept so you can roll back. Use with caution on production sites.', 'arcio'); ?>
              </p>
            </div>
          </td>
        </tr>
        <tr>
          <th scope="row">
            <label for="arcio_max_links_per_post"><?php esc_html_e('Max internal links per post', 'arcio'); ?></label>
          </th>
          <td>
            <input
              type="number"
              id="arcio_max_links_per_post"
              name="arcio_max_links_per_post"
              value="<?php echo esc_attr(get_option('arcio_max_links_per_post', '5')); ?>"
              min="1"
              max="50"
              class="small-text"
            >
            <p class="description">
              <?php esc_html_e('Stop auto-inserting links once a post already has this many internal links.', 'arcio'); ?>
            </p>
          </td>
        </tr>
        <tr>
          <th scope="row">
            <label for="arcio_max_same_target"><?php esc_html_e('Max links to same target post', 'arcio'); ?></label>
          </th>
          <td>
            <input
              type="number"
              id="arcio_max_same_target"
              name="arcio_max_same_target"
              value="<?php echo esc_attr(get_option('arcio_max_same_target', '2')); ?>"
              min="1"
              max="10"
              class="small-text"
            >
            <p class="description">
              <?php esc_html_e('Prevent inserting more than this many links pointing to the same target post.', 'arcio'); ?>
            </p>
          </td>
        </tr>
        <tr>
          <th scope="row">
            <label for="arcio_min_word_distance"><?php esc_html_e('Min words between links (0 = off)', 'arcio'); ?></label>
          </th>
          <td>
            <input
              type="number"
              id="arcio_min_word_distance"
              name="arcio_min_word_distance"
              value="<?php echo esc_attr(get_option('arcio_min_word_distance', '100')); ?>"
              min="0"
              max="500"
              class="small-text"
            >
            <p class="description">
              <?php esc_html_e('Require at least this many words between consecutive links. Set to 0 to disable.', 'arcio'); ?>
            </p>
          </td>
        </tr>
      </table>
    </div><!-- #insertion-settings -->

    <p class="submit">
      <button type="submit" id="save-settings" class="button button-primary">
        <?php esc_html_e('Save Settings', 'arcio'); ?>
      </button>
      <span id="save-settings-status"></span>
    </p>

  </form>
</div><!-- .wrap.arcio-settings -->


