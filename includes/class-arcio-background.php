<?php
defined( 'ABSPATH' ) || exit;

class Arcio_Background {

	/**
	 * Register Action Scheduler hooks if available.
	 */
	public function init(): void {
		add_action( 'arcio_analyze_post', [ $this, 'background_analyze_post' ] );
		add_action( 'arcio_index_post',   [ $this, 'background_index_post' ] );
		add_action( 'arcio_daily_cleanup', [ $this, 'cleanup_old_suggestions' ] );
	}

	/**
	 * Run a daily database cleanup to remove stale suggestions.
	 * Keeps the database lean on large sites.
	 *
	 * @return void
	 */
	public function cleanup_old_suggestions(): void {
		global $wpdb;

		// Prune applied and rejected suggestions older than 90 days.
		// Pending status suggestions are kept as they need review.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$wpdb->prefix}arcio_suggestions` WHERE status IN ('applied', 'rejected') AND created_at < DATE_SUB(NOW(), INTERVAL %d DAY)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				90
			)
		);
	}

	/**
	 * Schedule bulk analysis via Action Scheduler.
	 *
	 * Each post is scheduled with a staggered delay (5 seconds apart) to
	 * avoid hammering the LLM API.
	 *
	 * @param array $post_ids Post IDs to analyze.
	 * @return bool True if actions were scheduled, false if Action Scheduler is unavailable.
	 */
	public function schedule_bulk_analysis( array $post_ids ): bool {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}

		$delay = 0;
		foreach ( $post_ids as $post_id ) {
			$args = [ 'post_id' => (int) $post_id ];
			if ( function_exists( 'as_has_scheduled_action' ) ) {
				if ( as_has_scheduled_action( 'arcio_analyze_post', $args, 'arcio' ) ) {
					continue;
				}
			} elseif ( function_exists( 'as_next_scheduled_action' ) ) {
				if ( as_next_scheduled_action( 'arcio_analyze_post', $args, 'arcio' ) ) {
					continue;
				}
			}
			as_schedule_single_action(
				time() + $delay,
				'arcio_analyze_post',
				$args, 'arcio'
			);
			$delay += 5;
		}

		return true;
	}

	/**
	 * Schedule bulk indexing via Action Scheduler.
	 *
	 * Each post is scheduled with a staggered delay (5 seconds apart).
	 *
	 * @param array $post_ids Post IDs to index.
	 * @return bool True if actions were scheduled, false if Action Scheduler is unavailable.
	 */
	public function schedule_bulk_indexing( array $post_ids ): bool {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}

		$delay = 0;
		foreach ( $post_ids as $post_id ) {
			$args = [ 'post_id' => (int) $post_id ];
			if ( function_exists( 'as_has_scheduled_action' ) ) {
				if ( as_has_scheduled_action( 'arcio_index_post', $args, 'arcio' ) ) {
					continue;
				}
			} elseif ( function_exists( 'as_next_scheduled_action' ) ) {
				if ( as_next_scheduled_action( 'arcio_index_post', $args, 'arcio' ) ) {
					continue;
				}
			}
			as_schedule_single_action(
				time() + $delay,
				'arcio_index_post',
				$args, 'arcio'
			);
			$delay += 5;
		}

		return true;
	}

	/**
	 * Action Scheduler callback: analyze a single post in the background.
	 *
	 * @param int $post_id Post ID.
	 */
	public function background_analyze_post( int $post_id ): void {
		$result = $this->analyze_single_post( $post_id );

		if ( is_wp_error( $result ) ) {
			Arcio_Logger::log(
				'Background analysis failed for post ' . $post_id,
				$result->get_error_message()
			);
		}
	}

	/**
	 * Action Scheduler callback: index a single post in the background.
	 *
	 * @param int $post_id Post ID.
	 */
	public function background_index_post( int $post_id ): void {
		$indexer = new Arcio_Indexer();
		$result  = $indexer->index_post( $post_id );

		if ( is_wp_error( $result ) ) {
			Arcio_Logger::log(
				'Background indexing failed for post ' . $post_id,
				$result->get_error_message()
			);
		}
	}

	/**
	 * Get the count of pending scheduled Arcio actions.
	 *
	 * @return int Number of pending actions, or 0 if Action Scheduler is unavailable.
	 */
	public function get_scheduled_actions_count(): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}

		$actions = as_get_scheduled_actions( [
			'group'    => 'arcio',
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 0,
		], 'ARRAY_A' );

		// as_get_scheduled_actions with per_page=0 returns a count in some
		// versions; otherwise count the returned array.
		if ( is_int( $actions ) ) {
			return $actions;
		}

		return is_array( $actions ) ? count( $actions ) : 0;
	}

	/**
	 * Unified pipeline: index (if needed) then analyze a single post.
	 *
	 * This is the primary entry point for the Process Posts page.
	 * Staleness detection runs silently — the user just clicks "Process".
	 * Returns an array with pipeline metadata on success, or WP_Error on failure.
	 *
	 * @param int $post_id
	 * @return array|WP_Error {
	 *     @type bool   indexed      Whether indexing ran this time.
	 *     @type int    suggestions  Number of new suggestions created.
	 * }
	 */
	public function process_single_post( int $post_id ) {
		// ---------------------------------------------------------------------------
		// Free-plan quota enforcement for the whole process run.
		// pre-claim the quota for the pipeline.
		// ---------------------------------------------------------------------------
		if ( ! Arcio_Usage::claim_quota() ) {
			return new WP_Error(
				'arcio_monthly_limit_reached',
				sprintf(
					/* translators: %d: monthly analysis limit */
					__( 'Monthly limit of %d analyses reached. Upgrade your plan for more analyses, or wait until the count resets next month.', 'arcio' ),
					Arcio_Usage::FREE_MONTHLY_LIMIT
				)
			);
		}

		$was_indexed = false;
		$charged     = true; // We claimed it upfront
		$indexer     = new Arcio_Indexer();

		// Auto-index if the post has never been indexed or is stale.
		if ( $indexer->post_needs_index( $post_id ) ) {
			$index_result = $indexer->index_post( $post_id, false );

			if ( is_wp_error( $index_result ) ) {
				Arcio_Usage::refund_quota(); // Refund on failure
				return $index_result;
			}

			$was_indexed = true;
		}

		// Run analysis (quota enforcement lives inside analyze_single_post).
		$analyze_result = $this->analyze_single_post( $post_id, ! $charged );

		if ( is_wp_error( $analyze_result ) ) {
			$error_code = $analyze_result->get_error_code();

			// Partial success: the post is indexed but analysis can't run yet
			// (e.g. only 1 post on the site — nothing to link to).
			if ( in_array( $error_code, [ 'no_index' ], true ) ) {
				return [
					'indexed'     => $was_indexed,
					'suggestions' => 0,
					'notice'      => $analyze_result->get_error_message(),
				];
			}

			// If it wasn't indexed here either, the full quota charge mapped to nothing, so refund it.
			if ( ! $was_indexed ) {
				Arcio_Usage::refund_quota();
			}

			return $analyze_result;
		}

		// Count how many new suggestions were just created.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$new_suggestions = (int) $wpdb->get_var(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}arcio_suggestions
				 WHERE source_post_id = %d AND status = 'pending'
				   AND created_at >= DATE_SUB( NOW(), INTERVAL 10 SECOND )",
				$post_id
			)
		);

		// Build the result with an optional notice for the UI.
		$result = [
			'indexed'     => $was_indexed,
			'suggestions' => $new_suggestions,
		];

		if ( isset( $analyze_result['notice'] ) ) {
			$result['notice'] = $analyze_result['notice'];
		}

		return $result;
	}

	/**
	 * Analyze a single post via WP-Cron.
	 *
	 * Runs the LLM analysis for the given post, saves suggestions, and
	 * optionally applies them immediately when auto-insert is enabled.
	 *
	 * @return bool|WP_Error
	 */
	public function analyze_single_post( int $post_id, bool $charge_credit = true ) {
		global $wpdb;

		// ---------------------------------------------------------------------------
		// Free-plan quota enforcement: block analysis when the monthly limit is hit.
		// ---------------------------------------------------------------------------
		if ( $charge_credit && ! Arcio_Usage::claim_quota() ) {
			return new WP_Error(
				'arcio_monthly_limit_reached',
				sprintf(
					/* translators: %d: monthly analysis limit */
					__( 'Monthly limit of %d analyses reached. Upgrade your plan for more analyses, or wait until the count resets next month.', 'arcio' ),
					Arcio_Usage::FREE_MONTHLY_LIMIT
				)
			);
		}

		$openrouter = Arcio_Relay_Client::get_instance();
		$analyzer   = new Arcio_Analyzer( $openrouter );

		$analysis = $analyzer->analyze_post( $post_id );

		if ( is_wp_error( $analysis ) ) {
			Arcio_Logger::log(
				'Failed to analyze post ' . $post_id,
				$analysis->get_error_message()
			);
			if ( $charge_credit ) { Arcio_Usage::refund_quota(); }
			return $analysis;
		}

		// analyze_post returns [ 'suggestions' => [...], 'notice' => '...' ].
		$suggestions = $analysis['suggestions'] ?? [];
		$notice      = $analysis['notice']      ?? '';

		if ( ! empty( $suggestions ) ) {
			// Model is fixed on the managed relay; record it for auditability.
			$model = 'gemini-2.5-flash-lite';
			$analyzer->save_suggestions( $suggestions, $post_id, $model );

			if ( get_option( 'arcio_auto_insert', '0' ) === '1' ) {
				$linker = new Arcio_Linker();

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$ids = $wpdb->get_col(
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$wpdb->prepare(
						"SELECT id FROM {$wpdb->prefix}arcio_suggestions
						 WHERE source_post_id = %d AND status = 'pending'
						 ORDER BY id DESC LIMIT %d",
						$post_id,
						count( $suggestions )
					)
				);
				foreach ( $ids as $id ) {
					// Skip the per-post cap check: in the Action Scheduler path there
					// is no user context, and in the AJAX path the handler already
					// verified edit_post for this same source post.
					$linker->apply_suggestion( (int) $id, true );
				}
			}
		}

		update_post_meta( $post_id, '_arcio_analyzed', current_time( 'mysql' ) );

		// The monthly usage counter was atomically claimed upfront.

		$result = true;

		if ( ! empty( $notice ) ) {
			$result = [ 'notice' => $notice ];
		}

		return $result;
	}

	/**
	 * Return post IDs that have not yet been analyzed by Arcio.
	 *
	 * Only posts without the '_arcio_analyzed' meta key are returned.
	 *
	 * @param int   $limit      Maximum number of posts to return.
	 * @param array $post_types Post types to include. Defaults to the saved option.
	 * @return array Array of post IDs.
	 */
	public function get_unanalyzed_posts( int $limit = 10, array $post_types = [] ): array {
		if ( empty( $post_types ) ) {
			$post_types = arcio_get_post_types();
		}

		$query = new WP_Query( [
			'post_status'    => 'publish',
			'post_type'      => $post_types,
			'posts_per_page' => $limit,
			'fields'         => 'ids',
			'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- required to find unanalyzed posts
				[
					'key'     => '_arcio_analyzed',
					'compare' => 'NOT EXISTS',
				],
			],
		] );

		return array_map( 'intval', $query->posts );
	}

	/**
	 * Gather overall analysis progress statistics.
	 *
	 * @return array {
	 *     @type int total_posts          Total published posts of configured types.
	 *     @type int analyzed_posts       Posts that have been analyzed.
	 *     @type int pending_suggestions  Suggestions with status 'pending'.
	 *     @type int approved_suggestions Suggestions with status 'approved'.
	 *     @type int applied_suggestions  Suggestions with status 'applied'.
	 *     @type int rejected_suggestions Suggestions with status 'rejected'.
	 * }
	 */
	public function get_analysis_progress(): array {
		global $wpdb;

		$post_types = arcio_get_post_types();

		// Total published posts.
		$total_query = new WP_Query( [
			'post_status'    => 'publish',
			'post_type'      => $post_types,
			'posts_per_page' => -1,
			'fields'         => 'ids',
		] );
		$total_posts = (int) $total_query->found_posts;

		// Posts that have been analyzed.
		$analyzed_query = new WP_Query( [
			'post_status'    => 'publish',
			'post_type'      => $post_types,
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- required to count analyzed posts
				[
					'key'     => '_arcio_analyzed',
					'compare' => 'EXISTS',
				],
			],
		] );
		$analyzed_posts = (int) $analyzed_query->found_posts;

		// Suggestion counts per status.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT status, COUNT(*) AS cnt FROM `{$wpdb->prefix}arcio_suggestions` GROUP BY status", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			ARRAY_A
		);
		$counts = [
			'pending'  => 0,
			'approved' => 0,
			'applied'  => 0,
			'rejected' => 0,
		];

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$status = $row['status'] ?? '';
				if ( isset( $counts[ $status ] ) ) {
					$counts[ $status ] = (int) $row['cnt'];
				}
			}
		}

		return [
			'total_posts'          => $total_posts,
			'analyzed_posts'       => $analyzed_posts,
			'pending_suggestions'  => $counts['pending'],
			'approved_suggestions' => $counts['approved'],
			'applied_suggestions'  => $counts['applied'],
			'rejected_suggestions' => $counts['rejected'],
		];
	}

	/**
	 * Remove pending and rejected suggestions for a given source post.
	 *
	 * @param int $post_id Source post ID.
	 * @return int Number of rows deleted.
	 */
	public function clear_suggestions_for_post( int $post_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$result = $wpdb->query(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}arcio_suggestions
				 WHERE source_post_id = %d AND status IN ('pending', 'rejected')",
				$post_id
			)
		);
		return (int) $result;
	}
}
