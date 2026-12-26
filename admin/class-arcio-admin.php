<?php
defined('ABSPATH') || exit;

class Arcio_Admin {

    /**
     * Register WordPress hooks.
     */
    public function init(): void {
        add_action('admin_menu', [$this, 'register_menu_pages'], 99);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_init', [$this, 'register_privacy_policy_content']);
        add_action('admin_init', [$this, 'maybe_activation_redirect']);
        add_action('admin_notices', [$this, 'welcome_notice']);
        add_action('wp_ajax_arcio_dismiss_welcome', [$this, 'dismiss_welcome_notice']);
        add_action('wp_ajax_arcio_dismiss_checklist', [$this, 'dismiss_checklist']);
    }

    /**
     * Redirect to the plugin dashboard on first activation.
     *
     * We defer to Freemius if the user has not yet completed the opt-in /
     * license activation flow — Freemius handles that redirect itself.
     * Only redirect to our own dashboard once Freemius has been registered.
     */
    public function maybe_activation_redirect(): void {
        if ( ! get_transient( 'arcio_activation_redirect' ) ) {
            return;
        }

        // Don't redirect during bulk activations or network admin.
        if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of activate-multi flag set by WordPress core during bulk activation
            delete_transient( 'arcio_activation_redirect' );
            return;
        }

        // If the user hasn't gone through the Freemius opt-in yet, clear our
        // transient and let Freemius own the post-activation redirect.
        if ( function_exists( 'arcio_fs' ) && ! arcio_fs()->is_registered() ) {
            delete_transient( 'arcio_activation_redirect' );
            return;
        }

        delete_transient( 'arcio_activation_redirect' );

        // Send the user to the dashboard, not the settings page.
        wp_safe_redirect( admin_url( 'admin.php?page=arcio' ) );
        exit;
    }

    /**
     * Welcome notice — intentionally suppressed: the managed relay
     * requires no configuration, so there is nothing to prompt for.
     */
    public function welcome_notice(): void {
        // Only show to users who can manage options.
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        // Managed relay — service is always configured; welcome notice is suppressed.
        return;
    }

    /**
     * AJAX handler: mark the welcome notice as dismissed for the current user.
     */
    public function dismiss_welcome_notice(): void {
        check_ajax_referer( 'arcio_dismiss_welcome' );
        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_die( -1 );
        }
        update_user_meta( get_current_user_id(), 'arcio_welcome_dismissed', 1 );
        wp_send_json_success();
    }

    /**
     * AJAX handler: mark the Getting Started checklist as dismissed.
     */
    public function dismiss_checklist(): void {
        check_ajax_referer( 'arcio_dismiss_checklist' );
        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_die( -1 );
        }
        update_user_meta( get_current_user_id(), 'arcio_checklist_dismissed', 1 );
        wp_send_json_success();
    }

    /**
     * Register suggested privacy policy content for the WordPress privacy policy guide.
     */
    public function register_privacy_policy_content(): void {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }

        $content = sprintf(
            '<h2>%s</h2><p>%s</p><p>%s</p><p>%s</p><p>%s</p>',
            __( 'Arcio Plugin', 'arcio' ),
            __( 'This site uses Arcio for internal linking. Preparing summaries and analyzing posts sends published titles, content and relevant candidate information to the managed Arcio AI service.', 'arcio' ),
            __( 'Saving a public, supported post can also send its title and up to the first 300 words to create a search embedding. Rebuilding embeddings can repeat this processing.', 'arcio' ),
            __( 'Requests can include installation and license identifiers for access and usage checks. Published text can contain personal information. Arcio stores summaries, embeddings, suggestions and diagnostic logs in WordPress. Freemius manages the connection and licensing. Arcio sends text to Google Gemini for processing.', 'arcio' ),
            sprintf(
                /* translators: %s: link to Arcio privacy policy */
                __(
                    'For more information about how Arcio handles data, please review our privacy policy at %s.', 'arcio'
                ),
                '<a href="https://getarcio.com/privacy-policy/" target="_blank" rel="noopener noreferrer">https://getarcio.com/privacy-policy/</a>'
            )
        );

        wp_add_privacy_policy_content( __( 'Arcio', 'arcio' ), $content );
    }

    /** Offer setup only to site administrators. Local review remains available after Skip. */
    public static function connection_notice(): void {
        if ( Arcio_Relay_Client::is_connected() ) {
            return;
        }
        ?>
        <div class="notice notice-info inline arcio-connection">
            <p><strong><?php esc_html_e( 'Connect Arcio to start analyzing posts', 'arcio' ); ?></strong></p>
            <p><?php esc_html_e( 'The free plan requires a site connection through Freemius. Indexing and analysis send published content to Arcio. Saving a supported public post can send its title and up to 300 words for search. Saved suggestions remain available while disconnected.', 'arcio' ); ?></p>
            <?php if ( current_user_can( 'manage_options' ) && function_exists( 'arcio_fs' ) ) : ?>
                <p><a class="button button-primary" href="<?php echo esc_url( arcio_fs()->get_reconnect_url() ); ?>"><?php esc_html_e( 'Connect Arcio', 'arcio' ); ?></a>
                <a href="https://getarcio.com/privacy-policy/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'arcio' ); ?></a></p>
            <?php else : ?>
                <p><?php esc_html_e( 'Ask your site administrator to connect Arcio.', 'arcio' ); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Register top-level menu and submenu pages.
     */
    public function register_menu_pages(): void {
        global $menu;

        // Only create the parent menu if Freemius hasn't already registered it.
        $parent_exists = false;
        if ( is_array( $menu ) ) {
            foreach ( $menu as $item ) {
                if ( isset( $item[2] ) && $item[2] === 'arcio' ) {
                    $parent_exists = true;
                    break;
                }
            }
        }

        if ( ! $parent_exists ) {
            add_menu_page(
                __( 'Arcio', 'arcio' ),
                __( 'Arcio', 'arcio' ),
                'edit_posts', 'arcio',
                [$this, 'render_dashboard'],
                'dashicons-randomize',
                80
            );
        }

        add_submenu_page(
            'arcio',
            __( 'Dashboard', 'arcio' ),
            __( 'Dashboard', 'arcio' ),
            'edit_posts', 'arcio',
            [$this, 'render_dashboard']
        );

        add_submenu_page(
            'arcio',
            __( 'Process Posts', 'arcio' ),
            __( 'Process Posts', 'arcio' ),
            'edit_posts',
            'arcio-process',
            [$this, 'render_process']
        );

        add_submenu_page(
            'arcio',
            __( 'Suggestions', 'arcio' ),
            __( 'Suggestions', 'arcio' ),
            'edit_posts',
            'arcio-suggestions',
            [$this, 'render_suggestions']
        );

        add_submenu_page(
            'arcio',
            __( 'Link Health', 'arcio' ),
            __( 'Link Health', 'arcio' ),
            'edit_posts',
            'arcio-link-health',
            [$this, 'render_link_health']
        );

        add_submenu_page(
            'arcio',
            __( 'Settings', 'arcio' ),
            __( 'Settings', 'arcio' ),
            'manage_options',
            'arcio-settings',
            [$this, 'render_settings']
        );

        // Post Index kept as a registered (but hidden) page so old links still work.
        add_submenu_page(
            null,
            __( 'Post Index', 'arcio' ),
            __( 'Post Index', 'arcio' ),
            'edit_posts',
            'arcio-post-index',
            [$this, 'render_post_index']
        );

        // Logs menu option for debugging.
        add_submenu_page(
            'arcio',
            __( 'Logs', 'arcio' ),
            __( 'Logs', 'arcio' ),
            'manage_options',
            'arcio-logs',
            [$this, 'render_logs']
        );
    }

    /**
     * Enqueue admin CSS and JS only on Arcio admin pages.
     *
     * @param string $hook Current admin page hook suffix.
     */
    public function enqueue_assets(string $hook): void {
        if (
            strpos($hook, 'toplevel_page_arcio') !== 0 &&
            strpos($hook, 'arcio') === false
        ) {
            return;
        }

        $suffix = defined('SCRIPT_DEBUG') && SCRIPT_DEBUG ? '' : '.min';

        $css_file = 'admin/css/arcio-admin' . $suffix . '.css';
        if ( ! file_exists( ARCIO_PLUGIN_DIR . $css_file ) ) {
            $css_file = 'admin/css/arcio-admin.css';
        }
        wp_enqueue_style(
            'arcio-admin',
            ARCIO_PLUGIN_URL . $css_file,
            [],
            ARCIO_VERSION
        );

        $js_file = 'admin/js/arcio-admin' . $suffix . '.js';
        if ( ! file_exists( ARCIO_PLUGIN_DIR . $js_file ) ) {
            $js_file = 'admin/js/arcio-admin.js';
        }
        wp_enqueue_script(
            'arcio-admin',
            ARCIO_PLUGIN_URL . $js_file,
            ['jquery'],
            ARCIO_VERSION,
            true
        );

        wp_localize_script('arcio-admin', 'arcioData', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonces'  => [
                'analyze'       => wp_create_nonce('arcio_analyze'),
                'process'       => wp_create_nonce('arcio_process'),
                'progress'      => wp_create_nonce('arcio_progress'),
                'suggestions'   => wp_create_nonce('arcio_suggestions'),
                'settings'      => wp_create_nonce('arcio_settings'),
                'index'         => wp_create_nonce('arcio_index'),
            ],
            'autoInsert'         => get_option('arcio_auto_insert', '0'),
            'hasActionScheduler' => function_exists('as_schedule_single_action'),
            'strings'    => [
                'analyzing'        => __('Analyzing...', 'arcio'),
                /* translators: %d: number of posts to analyze */
                'analyzing_n'      => __('Analyzing %d posts...', 'arcio'),
                'done'             => __('Analysis complete!', 'arcio'),
                'error'            => __('An error occurred.', 'arcio'),
                'confirm_auto'     => __('Apply on approval is enabled. Approving will edit the selected published posts now. Continue?', 'arcio'),
                'confirm_delete'   => __('Permanently delete the selected suggestions?', 'arcio'),
                'bulk_updated'     => __('Updated', 'arcio'),
                'bulk_failed'      => __('Failed', 'arcio'),
                'applied_posts'    => __('Links applied to posts', 'arcio'),
                'confirm_apply'    => __('Apply the selected approved links to the published posts?', 'arcio'),
                'confirm_revert'   => __('Remove this link from the post content?', 'arcio'),
                'dismiss_notice'   => __('Dismiss this notice.', 'arcio'),
                'loading'          => __('Loading...', 'arcio'),
                'saving'           => __('Saving...', 'arcio'),
                'settings_saved'   => __('Settings saved.', 'arcio'),
                'connected'        => __('Connected!', 'arcio'),
                'hide'             => __('Hide', 'arcio'),
                'show'             => __('Show', 'arcio'),
                /* translators: 1: completed count, 2: total count */
                'analyzing_progress' => __('Analyzing... (%1$d of %2$d completed)', 'arcio'),
                /* translators: %d: error count */
                'finished_errors'  => __('Processing finished with %d errors.', 'arcio'),
                /* translators: %d: error count */
                'done_with_errors' => __('Analysis complete, but encountered %d errors.', 'arcio'),
                'deleted'          => __('Suggestion deleted.', 'arcio'),
                'updated'          => __('Suggestion updated.', 'arcio'),
                'select_one'       => __('Please select at least one suggestion.', 'arcio'),
                'approve'          => '1' === get_option('arcio_auto_insert', '0') ? __('Approve & apply', 'arcio') : __('Approve', 'arcio'),
                'reject'           => __('Reject', 'arcio'),
                'apply'            => __('Apply Link', 'arcio'),
                'revert'           => __('Revert', 'arcio'),
                'delete'           => __('Delete', 'arcio'),
                'pending'          => __('Pending', 'arcio'),
                'approved'         => __('Approved', 'arcio'),
                'applied'          => __('Applied', 'arcio'),
                'rejected'         => __('Rejected', 'arcio'),
                /* translators: %s: operation name */
                'cost_estimation'  => __('Confirm: %s', 'arcio'),
                /* translators: %s: number of posts */
                'posts_to_process' => __('Posts to process: %s', 'arcio'),
                'cost_note'        => __('Each analyzed post counts toward your monthly Arcio plan quota.', 'arcio'),
                'cost_check'       => __('Check your plan details at getarcio.com.', 'arcio'),
                'proceed'          => __('Proceed?', 'arcio'),
                /* translators: %s: seconds */
                'throttle_active'  => __('Throttle active: %ss delay between API requests', 'arcio'),
                /* translators: %d: number of seconds */
                'rate_limit_retry' => __('Rate limit reached. Retrying in %d seconds...', 'arcio'),
                'stopped_funds'    => __('Stopped: Monthly analysis limit reached.', 'arcio'),
                'insufficient_funds_detail' => __('Monthly analysis limit reached. Please upgrade your Arcio plan to continue.', 'arcio'),
                'stopped_timeout'  => __('Stopped: Server timeout.', 'arcio'),
                'server_timeout_detail' => __('Server timeout. The analysis is taking longer than your web server allows (usually 60 seconds). Please try again — analyzing fewer posts at a time may help.', 'arcio'),
                /* translators: 1: post ID, 2: error message */
                'post_failed'      => __('Post %1$s failed: %2$s', 'arcio'),
                'unknown_error'    => __('Unknown analysis error.', 'arcio'),
                /* translators: 1: analyzed count, 2: total count, 3: pending count */
                'progress_text'    => __('Analyzed %1$d of %2$d posts. %3$d suggestions pending review.', 'arcio'),
                'testing_connection' => __('Testing connection...', 'arcio'),
                'analyze_unanalyzed' => __('Analyze Unanalyzed Posts', 'arcio'),
                'reanalyze_all'    => __('Re-analyze All Posts', 'arcio'),
            ],
        ]);
    }

    /**
     * Render the Dashboard admin page.
     */
    public function render_dashboard(): void {
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('Insufficient permissions', 'arcio'));
        }
        include ARCIO_PLUGIN_DIR . 'admin/views/dashboard-page.php';
    }

    /**
     * Render the Suggestions admin page.
     */
    public function render_suggestions(): void {
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('Insufficient permissions', 'arcio'));
        }
        include ARCIO_PLUGIN_DIR . 'admin/views/suggestions-page.php';
    }

    /**
     * Render the Settings admin page.
     */
    public function render_settings(): void {
        if (!current_user_can('manage_options')) {
            wp_die( esc_html__( 'Insufficient permissions', 'arcio' ) );
        }
        include ARCIO_PLUGIN_DIR . 'admin/views/settings-page.php';
    }

    /**
     * Render the Process Posts admin page.
     */
    public function render_process(): void {
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('Insufficient permissions', 'arcio'));
        }
        include ARCIO_PLUGIN_DIR . 'admin/views/process-page.php';
    }

    /**
     * Render the Post Index admin page.
     */
    public function render_post_index(): void {
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('Insufficient permissions', 'arcio'));
        }
        include ARCIO_PLUGIN_DIR . 'admin/views/index-page.php';
    }

    /**
     * Render the Link Health admin page.
     */
    public function render_link_health(): void {
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('Insufficient permissions', 'arcio'));
        }
        include ARCIO_PLUGIN_DIR . 'admin/views/link-health-page.php';
    }

    /**
     * Render the Logs admin page.
     */
    public function render_logs(): void {
        if (!current_user_can('manage_options')) {
            wp_die( esc_html__( 'Insufficient permissions', 'arcio' ) );
        }
        include ARCIO_PLUGIN_DIR . 'admin/views/logs-page.php';
    }
}
