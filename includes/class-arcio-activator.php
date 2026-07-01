<?php
/**
 * Fired during plugin activation.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Arcio_Activator
 *
 * Creates the required database table and sets default plugin options.
 */
class Arcio_Activator {

	/**
	 * Run all activation routines.
	 *
	 * @return void
	 */
	public static function activate() {
		self::create_tables();
		self::set_default_options();

		// Ensure the log directory and its protective files exist.
		Arcio_Logger::get_log_dir();

		// Schedule the daily database cleanup event.
		if ( ! wp_next_scheduled( 'arcio_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'arcio_daily_cleanup' );
		}

		// Set a transient so we can redirect to the settings page on first load.
		set_transient( 'arcio_activation_redirect', 1, 30 );
	}

	// -----------------------------------------------------------------------
	// Private helpers
	// -----------------------------------------------------------------------

	/**
	 * Create (or upgrade) the suggestions table using dbDelta().
	 *
	 * @return void
	 */
	private static function create_tables() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$table_name      = $wpdb->prefix . 'arcio_suggestions';

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source_post_id bigint(20) unsigned NOT NULL,
			target_post_id bigint(20) unsigned NOT NULL,
			anchor_text varchar(500) NOT NULL,
			context_before text,
			context_after text,
			paragraph_index int DEFAULT 0,
			confidence float DEFAULT 0,
			status enum('pending','approved','rejected','applied') DEFAULT 'pending',
			model_used varchar(255),
			reason varchar(1000) DEFAULT '',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			applied_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY source_status (source_post_id, status),
			KEY target_post (target_post_id),
			KEY status (status)
		) {$charset_collate};";

		$index_table = $wpdb->prefix . 'arcio_post_index';

		$index_sql = "CREATE TABLE {$index_table} (
			post_id bigint(20) unsigned NOT NULL,
			summary text,
			topics text,
			intent varchar(50) DEFAULT 'informational',
			key_entities text,
			questions_answered text,
			indexed_at datetime DEFAULT CURRENT_TIMESTAMP,
			post_modified datetime DEFAULT NULL,
			PRIMARY KEY  (post_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		dbDelta( $index_sql );
	}

	/**
	 * Run DB upgrade if the stored schema version differs from the current one.
	 *
	 * @return void
	 */
	public static function check_db_upgrade(): void {
		if ( get_option( 'arcio_db_version' ) !== ARCIO_DB_VERSION ) {
			self::create_tables();
			update_option( 'arcio_db_version', ARCIO_DB_VERSION );
		}
	}

	/**
	 * Seed default option values if they have not been set yet.
	 *
	 * @return void
	 */
	private static function set_default_options() {
		$defaults = array(
			'arcio_auto_insert'           => '0',
			'arcio_batch_size'            => '5',
			'arcio_confidence_threshold'  => '0.7',
			'arcio_max_suggestions'       => '5',
			'arcio_post_types'            => wp_json_encode( array( 'post', 'page' ) ),
			'arcio_max_links_per_post'    => '5',
			'arcio_max_same_target'       => '2',
			'arcio_min_word_distance'     => '100',
		);

		foreach ( $defaults as $option => $value ) {
			if ( false === get_option( $option ) ) {
				add_option( $option, $value );
			}
		}

		// Always write the current DB schema version.
		update_option( 'arcio_db_version', ARCIO_DB_VERSION );
	}
}
