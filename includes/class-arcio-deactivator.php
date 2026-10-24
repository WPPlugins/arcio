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
 * uninstall.php.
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
		$hooks = array( 'arcio_daily_cleanup', 'arcio_embedding_migration_batch' );

		// The embedding migration may be queued in Action Scheduler instead.
		// It resumes from its saved state on reactivation.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'arcio_embedding_migration_batch', array(), 'arcio' );
		}

		foreach ( $hooks as $hook ) {
			$timestamp = wp_next_scheduled( $hook );

			// wp_next_scheduled() returns false when no event is scheduled,
			// or the Unix timestamp of the next event otherwise.
			while ( false !== $timestamp ) {
				wp_unschedule_event( $timestamp, $hook );
				$timestamp = wp_next_scheduled( $hook );
			}

			// Unschedule every occurrence of the hook regardless of arguments.
			wp_unschedule_hook( $hook );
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
