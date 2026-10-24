<?php
/**
 * Arcio_Embedding_Migration: re-embeds stored vectors after an embedding
 * model change.
 *
 * Embeddings from different models live in different vector spaces and
 * cannot be compared, even at the same dimension. When
 * Arcio_Vector_Search::EMBEDDING_MODEL changes, rows stored with any other
 * model are re-embedded in small background batches. Old rows are kept
 * until their replacement is written, and are left out of similarity search
 * in the meantime, so nothing is lost if the relay is unavailable.
 *
 * Scheduling uses Action Scheduler when it is present, otherwise WP-Cron.
 * Batches are small and spaced out; on relay errors the job backs off.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

class Arcio_Embedding_Migration {

	/** Option: the embedding model the stored index has been migrated to. */
	const MODEL_OPTION = 'arcio_embedding_model';

	/** Option: state of a running or finished migration. */
	const STATE_OPTION = 'arcio_embedding_migration';

	/** Hook fired for each batch. */
	const BATCH_HOOK = 'arcio_embedding_migration_batch';

	/** Rows re-embedded per batch. */
	const BATCH_SIZE = 10;

	/** Seconds between batches while things go well. */
	const BATCH_INTERVAL = 60;

	/** First back-off delay after an error (doubles each time, capped). */
	const BACKOFF_START = 15 * MINUTE_IN_SECONDS;

	/** Longest back-off delay. */
	const BACKOFF_MAX = DAY_IN_SECONDS;

	/**
	 * Register hooks. Call once from the plugin bootstrap.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'admin_init', [ static::class, 'maybe_start' ] );
		add_action( self::BATCH_HOOK, [ static::class, 'run_batch' ] );
		add_action( 'admin_notices', [ static::class, 'render_notice' ] );
		add_action( 'admin_post_arcio_dismiss_embedding_notice', [ static::class, 'handle_dismiss' ] );
	}

	// -------------------------------------------------------------------------
	// Detection
	// -------------------------------------------------------------------------

	/**
	 * Count stored rows whose model differs from the current model.
	 *
	 * @return int
	 */
	public static function count_outdated(): int {
		global $wpdb;
		$table = $wpdb->prefix . Arcio_Vector_Search::TABLE_BASE;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$table}` WHERE model != %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Arcio_Vector_Search::EMBEDDING_MODEL
			)
		);
	}

	/**
	 * Start a migration if the stored model differs from the current one.
	 * Cheap on every admin request: one get_option once migrated.
	 *
	 * @return void
	 */
	public static function maybe_start(): void {
		if ( get_option( self::MODEL_OPTION ) === Arcio_Vector_Search::EMBEDDING_MODEL ) {
			return;
		}

		$state = get_option( self::STATE_OPTION );
		if ( is_array( $state ) && 'running' === ( $state['status'] ?? '' ) && ( $state['to'] ?? '' ) === Arcio_Vector_Search::EMBEDDING_MODEL ) {
			// Already running; make sure a batch is queued (cron can be lost).
			self::ensure_scheduled( (int) ( $state['next_run'] ?? time() ) );
			return;
		}

		$outdated = self::count_outdated();

		if ( 0 === $outdated ) {
			// Fresh install or nothing stored: just record the model.
			update_option( self::MODEL_OPTION, Arcio_Vector_Search::EMBEDDING_MODEL, false );
			return;
		}

		// Cached query vectors may come from the old model; drop them.
		self::purge_embedding_transients();

		update_option(
			self::STATE_OPTION,
			[
				'status'     => 'running',
				'to'         => Arcio_Vector_Search::EMBEDDING_MODEL,
				'total'      => $outdated,
				'done'       => 0,
				'failed'     => 0,
				'started_at' => time(),
				'next_run'   => time() + 30,
				'backoff'    => 0,
				'last_error' => '',
			],
			false
		);

		Arcio_Logger::log( 'Embedding Migration', sprintf( 'Started: %d stored embeddings use an older model.', $outdated ) );

		self::ensure_scheduled( time() + 30 );
	}

	// -------------------------------------------------------------------------
	// Batch processing
	// -------------------------------------------------------------------------

	/**
	 * Re-embed one batch of outdated rows.
	 *
	 * @return void
	 */
	public static function run_batch(): void {
		global $wpdb;

		$state = get_option( self::STATE_OPTION );
		if ( ! is_array( $state ) || 'running' !== ( $state['status'] ?? '' ) ) {
			return;
		}

		// Respect a back-off window even if a run was queued earlier.
		if ( ! empty( $state['backoff'] ) && time() < (int) ( $state['next_run'] ?? 0 ) ) {
			self::ensure_scheduled( (int) $state['next_run'], true );
			return;
		}

		$table = $wpdb->prefix . Arcio_Vector_Search::TABLE_BASE;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM `{$table}` WHERE model != %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Arcio_Vector_Search::EMBEDDING_MODEL,
				self::BATCH_SIZE
			)
		);

		if ( empty( $post_ids ) ) {
			self::finish( $state );
			return;
		}

		$search = new Arcio_Vector_Search();

		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			$post    = get_post( $post_id );

			// A post that is gone, unpublished or password-protected must not
			// keep an embedding at all (same rule as the save_post hooks).
			if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
				$search->delete_embedding( $post_id );
				$state['done']++;
				continue;
			}

			$result = $search->store_embedding( $post_id );

			if ( is_wp_error( $result ) ) {
				if ( 'post_protected' === $result->get_error_code() || 'post_not_found' === $result->get_error_code() ) {
					$search->delete_embedding( $post_id );
					$state['done']++;
					continue;
				}

				// Relay or network problem: keep the old row, back off, retry later.
				$state['backoff']    = $state['backoff'] ? min( self::BACKOFF_MAX, $state['backoff'] * 2 ) : self::BACKOFF_START;
				$state['last_error'] = $result->get_error_message();
				$state['failed']++;
				$state['next_run'] = time() + $state['backoff'];
				update_option( self::STATE_OPTION, $state, false );

				Arcio_Logger::log(
					'Embedding Migration',
					sprintf( 'Paused after error on post %d: %s. Next try in %d minutes.', $post_id, $result->get_error_message(), (int) ( $state['backoff'] / 60 ) )
				);

				self::ensure_scheduled( $state['next_run'], true );
				return;
			}

			$state['done']++;
		}

		$state['backoff']    = 0;
		$state['last_error'] = '';
		$state['next_run']   = time() + self::BATCH_INTERVAL;
		update_option( self::STATE_OPTION, $state, false );
		delete_transient( 'arcio_vector_stats' );

		if ( 0 === self::count_outdated() ) {
			self::finish( $state );
			return;
		}

		self::ensure_scheduled( $state['next_run'], true );
	}

	/**
	 * Mark the migration finished.
	 *
	 * @param array $state Current state.
	 * @return void
	 */
	private static function finish( array $state ): void {
		$state['status']      = 'done';
		$state['finished_at'] = time();
		$state['last_error']  = '';
		update_option( self::STATE_OPTION, $state, false );
		update_option( self::MODEL_OPTION, Arcio_Vector_Search::EMBEDDING_MODEL, false );
		delete_transient( 'arcio_vector_stats' );
		self::purge_embedding_transients();
		Arcio_Logger::log( 'Embedding Migration', sprintf( 'Finished: %d embeddings updated.', (int) $state['done'] ) );
	}

	/**
	 * Queue the next batch.
	 *
	 * @param int  $timestamp When to run.
	 * @param bool $replace   Drop any queued batch first, so a back-off delay
	 *                        is not cut short by an earlier queued run.
	 * @return void
	 */
	private static function ensure_scheduled( int $timestamp, bool $replace = false ): void {
		$timestamp = max( time(), $timestamp );

		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) ) {
			if ( $replace && function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::BATCH_HOOK, [], 'arcio' );
			}
			if ( ! as_has_scheduled_action( self::BATCH_HOOK, [], 'arcio' ) ) {
				as_schedule_single_action( $timestamp, self::BATCH_HOOK, [], 'arcio' );
			}
			return;
		}

		if ( $replace ) {
			wp_clear_scheduled_hook( self::BATCH_HOOK );
		}
		if ( ! wp_next_scheduled( self::BATCH_HOOK ) ) {
			wp_schedule_single_event( $timestamp, self::BATCH_HOOK );
		}
	}

	/**
	 * Delete cached per-post query embeddings.
	 *
	 * @return void
	 */
	private static function purge_embedding_transients(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . Arcio_Vector_Search::TRANSIENT_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . Arcio_Vector_Search::TRANSIENT_PREFIX ) . '%'
			)
		);
		if ( function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( 'transient' );
		}
	}

	// -------------------------------------------------------------------------
	// Admin notice
	// -------------------------------------------------------------------------

	/**
	 * Show progress while running, and a one-time note when finished.
	 *
	 * @return void
	 */
	public static function render_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$state = get_option( self::STATE_OPTION );
		if ( ! is_array( $state ) || ! empty( $state['dismissed'] ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$on_arcio_or_dashboard = $screen && ( false !== strpos( (string) $screen->id, 'arcio' ) || 'dashboard' === $screen->id || 'plugins' === $screen->id );
		if ( ! $on_arcio_or_dashboard ) {
			return;
		}

		$status = $state['status'] ?? '';

		if ( 'running' === $status ) {
			echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'Arcio is updating its semantic index.', 'arcio' ) . '</strong> ';
			echo esc_html(
				sprintf(
					/* translators: 1: posts done, 2: total posts */
					__( 'Google retired the AI model Arcio used for embeddings, so stored embeddings are being rebuilt with the new model in small background batches (%1$d of %2$d done). Link suggestions keep working while this runs. No action is needed.', 'arcio' ),
					(int) $state['done'],
					(int) $state['total']
				)
			);
			if ( ! empty( $state['last_error'] ) ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: 1: error message, 2: local date and time */
						__( 'Paused after an error (%1$s). It will try again around %2$s.', 'arcio' ),
						$state['last_error'],
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['next_run'] )
					)
				);
			}
			echo '</p></div>';
			return;
		}

		if ( 'done' === $status ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=arcio_dismiss_embedding_notice' ), 'arcio_dismiss_embedding_notice' );
			echo '<div class="notice notice-success"><p>';
			echo esc_html__( 'Arcio finished rebuilding its semantic index with the new embedding model.', 'arcio' );
			echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Dismiss', 'arcio' ) . '</a></p></div>';
		}
	}

	/**
	 * Dismiss the finished notice.
	 *
	 * @return void
	 */
	public static function handle_dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'arcio' ) );
		}
		check_admin_referer( 'arcio_dismiss_embedding_notice' );
		$state = get_option( self::STATE_OPTION );
		if ( is_array( $state ) ) {
			$state['dismissed'] = true;
			update_option( self::STATE_OPTION, $state, false );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
