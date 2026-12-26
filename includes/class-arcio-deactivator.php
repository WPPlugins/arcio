<?php
/**
 * Fired during plugin deactivation.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Arcio_Deactivator
 *
 * Cleans up scheduled cron events and transients when the plugin is deactivated.
 * Plugin options and database tables are intentionally preserved so that data
 * survives a deactivate/reactivate cycle.  Full cleanup is handled by
 * arcio_uninstall_cleanup() after the Freemius uninstall hook.
 */
class Arcio_Deactivator {

	/**
	 * Run all deactivation routines.
	 *
	 * @return void
	 */
	public static function deactivate() {
		self::clear_cron_events();
		self::delete_transients();
	}

	// -----------------------------------------------------------------------
	// Private helpers
	// -----------------------------------------------------------------------

	/**
	 * Unschedule all WP-Cron events registered by this plugin.
	 *
	 * @return void
	 */
	private static function clear_cron_events() {
		$hooks = [ 'arcio_daily_cleanup', 'arcio_embedding_migration_batch', 'arcio_async_embed_post', 'arcio_index_post', 'arcio_analyze_post' ];
		foreach ( $hooks as $hook ) {
			// Clear events with and without post IDs. Do not loop on a failed unschedule.
			wp_unschedule_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, [], 'arcio' );
			}
		}
	}

	/**
	 * Delete transients created by this plugin.
	 *
	 * @return void
	 */
	private static function delete_transients() {
		delete_transient( 'arcio_post_index' );
		delete_transient( 'arcio_models_cache' );
	}
}
