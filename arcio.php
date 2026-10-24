<?php
/**
 * Plugin Name: Arcio - AI Internal Linking
 * Plugin URI: https://getarcio.com/
 * Description: An advanced internal linking plugin leveraging LLM APIs to analyze content and suggest contextual links.
 * Version: 3.2.4
 * Requires at least: 6.0
 * Tested up to: 7.0
 * Requires PHP: 8.2
 * Author: Arcio
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: arcio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ---------------------------------------------------------------------------
// Freemius auto-deactivation: when the premium version activates, it calls
// arc_fs()->set_basename() which triggers the free version to deactivate.
// ---------------------------------------------------------------------------
if ( function_exists( 'arcio_fs' ) ) {
	arcio_fs()->set_basename( true, __FILE__ );
} else {

	/**
	 * DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE
	 * `function_exists` CALL ABOVE TO PROPERLY WORK.
	 */
	if ( ! function_exists( 'arcio_fs' ) ) {
		// Create a helper function for easy SDK access.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Freemius SDK integration alias.
		function arcio_fs() {
			global $arcio_fs; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			if ( ! isset( $arcio_fs ) ) {
				// Include Freemius SDK.
				require_once dirname( __FILE__ ) . '/vendor/freemius/start.php';

				$arcio_fs = fs_dynamic_init( array(
					'id'                  => '26043',
					'slug'                => 'arcio',
					'premium_slug'        => 'arcio-pro',
					'type'                => 'plugin',
					'public_key'          => 'pk_7db6bb56fbe96a2be4f1d7dd8cb4e',
					'is_premium'          => false,
					'premium_suffix'      => 'Pro',
					// No separate premium package exists — Pro features are unlocked
					// in this single package at runtime via can_use_premium_code().
					'has_premium_version' => false,
					'has_addons'          => false,
					'has_paid_plans'      => true,
					'is_org_compliant'    => true,
					'navigation'          => 'tabs',
					'menu'                => array(
						'slug'       => 'arcio',
						'first-path' => 'admin.php?page=arcio',
						'support'    => false,
						'account'    => true,
						'contact'    => false,
						'pricing'    => true,
					),
				) );
			}

			return $arcio_fs;
		}

		// Init Freemius.
		arcio_fs();
		// Signal that SDK was initiated.
		do_action( 'arcio_fs_loaded' );

		// Admin action: ?arcio_reset_freemius=1&_wpnonce=<nonce> wipes all Freemius state for a clean re-registration.
		add_action( 'admin_init', static function () {
			if ( empty( $_GET['arcio_reset_freemius'] ) ) {
				return;
			}
			// Only allow in Freemius dev mode — never on production.
			if ( ! defined( 'WP_FS__DEV_MODE' ) || ! WP_FS__DEV_MODE ) {
				return;
			}
			if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'arcio_reset_freemius' ) ) {
				wp_die( esc_html__( 'Unauthorized request.', 'arcio' ), 403 );
			}
			delete_option( 'fs_accounts' );
			delete_option( 'fs_active_plugins' );
			delete_option( 'fs_debug_mode' );
			delete_option( 'arcio_fs_connectivity_reset_v210' );
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name LIKE %s", '%' . $wpdb->esc_like( 'fs_' ) . '%', '%' . $wpdb->esc_like( 'transient' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			wp_safe_redirect( admin_url( 'admin.php?page=arcio' ) );
			exit;
		} );

		// ---------------------------------------------------------------------------
		// Uninstall cleanup via Freemius so usage data is reported before wiping.
		// (uninstall.php has been deleted per Freemius integration guide — if that
		//  file exists WordPress calls it directly, bypassing Freemius tracking.)
		// ---------------------------------------------------------------------------
		arcio_fs()->add_action( 'after_uninstall', 'arcio_uninstall_cleanup' );

		// Clear cached premium status when the license or plan changes so
		// the quota system picks up the new state immediately.
		arcio_fs()->add_action( 'after_license_change', 'arcio_on_license_change' );
		arcio_fs()->add_action( 'after_plan_change', 'arcio_on_license_change' );
		arcio_fs()->add_action( 'after_license_activation', 'arcio_on_license_change' );
		arcio_fs()->add_action( 'after_license_deactivation', 'arcio_on_license_change' );
		arcio_fs()->add_action( 'after_premium_version_activation', 'arcio_on_license_change' );
		arcio_fs()->add_action( 'after_free_version_reactivation', 'arcio_on_license_change' );

		// -----------------------------------------------------------------
		// Freemius UI customisation filters
		// -----------------------------------------------------------------

		// Set branded plugin icon for the Freemius connect screen and notices.
		arcio_fs()->add_filter( 'plugin_icon', static function () {
			return dirname( __FILE__ ) . '/assets/img/arcio-icon.png';
		} );

		// Show trust signals on the checkout overlay.
		arcio_fs()->add_filter( 'checkout/parameters', static function ( $params ) {
			$params['show_refund_badge'] = true;
			$params['show_reviews']      = true;
			return $params;
		} );

		// Customise the opt-in connect screen message.
		arcio_fs()->add_filter( 'connect_message', static function (
			$message,
			$user_first_name,
			$plugin_title,
			$user_login,
			$site_link,
			$freemius_link
		) {
			return sprintf(
				/* translators: 1: user first name, 2: plugin title, 3: Freemius terms link */
				'Hey %1$s,<br>' .
				'Never miss an important update &mdash; opt in to let <b>%2$s</b> securely share ' .
				'basic diagnostic data so we can improve compatibility with your site and notify you ' .
				'about security patches. No content or personal data is ever shared. %3$s',
				$user_first_name,
				$plugin_title,
				$freemius_link
			);
		}, 10, 6 );

		// Add Arcio-specific deactivation survey reasons.
		arcio_fs()->add_filter( 'uninstall_reasons', static function ( $reasons ) {
			$reasons['long-term'][] = array(
				'id'                => 'links-not-relevant',
				'text'              => 'The suggested links were not relevant to my content',
				'input_type'        => '',
				'input_placeholder' => '',
			);
			$reasons['long-term'][] = array(
				'id'                => 'too-expensive',
				'text'              => 'The paid plans are too expensive for my needs',
				'input_type'        => '',
				'input_placeholder' => '',
			);
			return $reasons;
		} );
	}

	/**
	 * Handle Freemius license / plan change events.
	 *
	 * Resets the static premium-status cache in Arcio_Usage so the next
	 * is_premium() call re-evaluates from the SDK, and prunes stale
	 * monthly counter options from previous months.
	 */
	function arcio_on_license_change() {
		// Force Arcio_Usage to re-evaluate premium status on next call.
		// The static cache lives only for the current request, but clearing
		// transients ensures any object-cached value is also fresh.
		wp_cache_delete( 'alloptions', 'options' );

		// Prune stale monthly usage counters (keep only the current month).
		global $wpdb;
		$current_key = 'arcio_monthly_count_' . gmdate( 'Y_m' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name != %s",
				'arcio_monthly_count_%',
				$current_key
			)
		);

		// Account-wide usage reported by the relay belongs to the old plan.
		delete_option( 'arcio_account_usage' );
	}

	/**
	 * Clean up all plugin data after the plugin is deleted.
	 * Called by Freemius after it has reported the uninstall event to its server.
	 */
	function arcio_uninstall_cleanup() {
		global $wpdb;

		// 1. Drop custom database tables.
		$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}arcio_suggestions`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}arcio_post_index`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}arcio_embeddings`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// 2. Delete known plugin options.
		$options = array(
			// Legacy BYOK options — clean up from old installs.
			'arcio_api_key',
			'arcio_model',
			'arcio_index_model',
			'arcio_auto_insert',
			'arcio_batch_size',
			'arcio_confidence_threshold',
			'arcio_max_suggestions',
			'arcio_post_types',
			'arcio_max_links_per_post',
			'arcio_max_same_target',
			'arcio_min_word_distance',
			'arcio_reasoning_effort',
			'arcio_db_version',
		);
		foreach ( $options as $option ) {
			delete_option( $option );
		}

		// 3. Catch any additional arcio_* options (e.g. monthly usage counters).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$extra_options = $wpdb->get_col(
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'arcio_' ) . '%' )
		);
		foreach ( $extra_options as $option ) {
			delete_option( $option );
		}
		// 4. Delete post meta.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_arcio_analyzed' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// 5. Delete transients.
		delete_transient( 'arcio_models_cache' ); // Legacy BYOK transient — clean up from old installs.
		delete_transient( 'arcio_activation_redirect' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$transient_options = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_arcio_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_arcio_' ) . '%'
			)
		);
		foreach ( $transient_options as $option ) {
			delete_option( $option );
		}
		// 6. Delete user meta.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'arcio_' ) . '%' )
		);
		// 7. Remove log directory.
		$upload_dir = wp_upload_dir();
		$arcio_dir  = trailingslashit( $upload_dir['basedir'] ) . 'arcio-logs';
		if ( is_dir( $arcio_dir ) ) {
			$files = glob( $arcio_dir . '/{,.}*', GLOB_BRACE );
			if ( $files ) {
				foreach ( $files as $file ) {
					if ( is_file( $file ) ) {
						wp_delete_file( $file );
					}
				}
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			@rmdir( $arcio_dir );
		}
	}

	// ---------------------------------------------------------------------------
	// Constants
	// ---------------------------------------------------------------------------
	if ( ! defined( 'ARCIO_PLUGIN_DIR' ) ) {
		define( 'ARCIO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
	}
	if ( ! defined( 'ARCIO_VERSION' ) ) {
		define( 'ARCIO_VERSION', '3.2.4' );
	}
	define( 'ARCIO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
	define( 'ARCIO_DB_VERSION', '1.3' );

	// ---------------------------------------------------------------------------
	// PHP version guard: the class files below use PHP 8.2 syntax. WordPress
	// blocks installs/activations via the "Requires PHP" header, but an
	// already-active plugin can still be loaded by an older PHP binary (e.g.
	// WP-CLI or a host-level PHP downgrade) — bail here with a notice instead
	// of a parse-time fatal in the class files.
	// ---------------------------------------------------------------------------
	if ( version_compare( PHP_VERSION, '8.2', '<' ) ) {
		add_action(
			'admin_notices',
			function () {
				echo '<div class="notice notice-error"><p>';
				echo esc_html(
					sprintf(
						/* translators: %s: current PHP version */
						__( 'Arcio requires PHP 8.2 or newer. Your server is running PHP %s, so Arcio is inactive until PHP is upgraded.', 'arcio' ),
						PHP_VERSION
					)
				);
				echo '</p></div>';
			}
		);
		return;
	}

	// ---------------------------------------------------------------------------
	// Helper: decode arcio_post_types with backward-compat for serialized data
	// ---------------------------------------------------------------------------
	if ( ! function_exists( 'arcio_get_post_types' ) ) {
		/**
		 * Retrieve the configured post types as an array.
		 *
		 * Handles both JSON (new) and PHP-serialized (legacy) stored values.
		 * If a legacy serialized value is found it is re-saved as JSON.
		 *
		 * @return string[]
		 */
		function arcio_get_post_types(): array {
			$raw = get_option( 'arcio_post_types', '[]' );

			$post_types = json_decode( $raw, true );

			if ( ! is_array( $post_types ) && ! empty( $raw ) ) {
				// Backward compat: value may still be PHP-serialized.
				$post_types = maybe_unserialize( $raw );
				if ( is_array( $post_types ) ) {
					// Re-save as JSON so future reads are clean.
					update_option( 'arcio_post_types', wp_json_encode( array_values( $post_types ) ) );
				}
			}

			if ( ! is_array( $post_types ) || empty( $post_types ) ) {
				$post_types = [ 'post', 'page' ];
			}

			return $post_types;
		}
	}

	// ---------------------------------------------------------------------------
	// Require class files (Composer autoloader with manual fallback)
	// ---------------------------------------------------------------------------
	if ( file_exists( ARCIO_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
		require_once ARCIO_PLUGIN_DIR . 'vendor/autoload.php';
	} else {
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-activator.php';
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-deactivator.php';
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-logger.php';
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-relay-client.php';
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-analyzer.php';
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-linker.php';
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-indexer.php';
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-usage.php';
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-background.php';
		require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-link-health.php';
		if ( file_exists( ARCIO_PLUGIN_DIR . 'includes/class-arcio-vector-search.php' ) ) {
			require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-vector-search.php';
		}
		if ( file_exists( ARCIO_PLUGIN_DIR . 'includes/class-arcio-vector-search-api.php' ) ) {
			require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-vector-search-api.php';
		}
		if ( file_exists( ARCIO_PLUGIN_DIR . 'includes/class-arcio-embedding-migration.php' ) ) {
			require_once ARCIO_PLUGIN_DIR . 'includes/class-arcio-embedding-migration.php';
		}
		require_once ARCIO_PLUGIN_DIR . 'admin/class-arcio-admin.php';
		require_once ARCIO_PLUGIN_DIR . 'admin/class-arcio-ajax.php';
		if ( file_exists( ARCIO_PLUGIN_DIR . 'admin/class-arcio-vector-search-admin.php' ) ) {
			require_once ARCIO_PLUGIN_DIR . 'admin/class-arcio-vector-search-admin.php';
		}
	}

	// ---------------------------------------------------------------------------
	// Activation / deactivation hooks
	// ---------------------------------------------------------------------------
	register_activation_hook( __FILE__, array( 'Arcio_Activator', 'activate' ) );
	if ( class_exists( 'Arcio_Vector_Search' ) ) {
		register_activation_hook( __FILE__, array( 'Arcio_Vector_Search', 'create_table' ) );
	}
	register_deactivation_hook( __FILE__, array( 'Arcio_Deactivator', 'deactivate' ) );

	// ---------------------------------------------------------------------------
	// DB Cleanup
	// ---------------------------------------------------------------------------
	add_action( 'deleted_post', function ( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'arcio_post_index', [ 'post_id' => $post_id ], [ '%d' ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'arcio_suggestions', [ 'source_post_id' => $post_id ], [ '%d' ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'arcio_suggestions', [ 'target_post_id' => $post_id ], [ '%d' ] );
	} );

	// ---------------------------------------------------------------------------
	// Bootstrap on plugins_loaded
	// ---------------------------------------------------------------------------
	add_action( 'plugins_loaded', function () {

		Arcio_Activator::check_db_upgrade();

		$admin = new Arcio_Admin();
		$admin->init();

		$ajax = new Arcio_Ajax();
		$ajax->init();

		$bg = new Arcio_Background();
		$bg->init();

		// Vector search — register WP hooks and admin UI (optional feature).
		if ( class_exists( 'Arcio_Vector_Search' ) ) {
			Arcio_Vector_Search::register_hooks();
		}
		// Re-embed vectors stored with an older embedding model (background).
		if ( class_exists( 'Arcio_Vector_Search' ) && class_exists( 'Arcio_Embedding_Migration' ) ) {
			Arcio_Embedding_Migration::register_hooks();
		}
		if ( class_exists( 'Arcio_Vector_Search_Admin' ) ) {
			new Arcio_Vector_Search_Admin();
		}

		// REST API endpoints (arcio/v1/search, arcio/v1/stats).
		if ( class_exists( 'Arcio_Vector_Search_API' ) ) {
			add_action( 'rest_api_init', static function () {
				( new Arcio_Vector_Search_API() )->register_routes();
			} );
		}

	}, 10 );

} // end else (free version bootstrap)
