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

		// A newly applied link may have waited months for approval. Keep its
		// Revert action available for 90 days from the actual edit.
		$cutoff = wp_date( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}arcio_suggestions
				 WHERE (status = 'applied' AND COALESCE(applied_at, created_at) < %s)
				    OR (status = 'rejected' AND created_at < %s)",
				$cutoff,
				$cutoff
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
		$result = $this->process_single_post( $post_id );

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
	 * Prepare one public source. Indexing by itself never reserves an analysis.
	 * The browser prepares the entire selection before calling this method.
	 */
	public function process_single_post( int $post_id ): array|WP_Error {
		$indexer = new Arcio_Indexer();
		$post    = get_post( $post_id );
		if ( ! $post_id || ! Arcio_Indexer::is_eligible( $post ) ) {
			return new WP_Error( 'not_published', __( 'Select a public, published post of an enabled type.', 'arcio' ) );
		}

		$indexed = $indexer->post_needs_index( $post_id );
		if ( $indexed ) {
			$result = $indexer->index_post( $post_id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		if ( ! $indexer->has_target( $post_id ) ) {
			return [
				'indexed'        => $indexed,
				'analyzed'       => false,
				'suggestions'    => 0,
				'suggestion_ids' => [],
				'notice'         => __( 'Ready for linking. Select this post and another related published post, then process them together. No analysis credit was used.', 'arcio' ),
			];
		}

		$result = $this->analyze_single_post( $post_id );
		if ( is_wp_error( $result ) ) {
			$result->add_data( [ 'indexed' => $indexed ] );
			return $result;
		}
		$result['indexed'] = $indexed;
		return $result;
	}

	/**
	 * Keep both passes in one billing unit. Only a completed result uses a
	 * local credit, including a valid analysis with no suitable destination.
	 */
	public function analyze_single_post( int $post_id ): array|WP_Error {
		$month = null;
		if ( ! Arcio_Usage::claim_quota( $month ) ) {
			if ( Arcio_Usage::can_analyze() ) {
				return new WP_Error( 'arcio_usage_unavailable', __( 'Could not reserve a credit. Please retry this post.', 'arcio' ) );
			}
			return new WP_Error( 'arcio_monthly_limit_reached', Arcio_Usage::limit_message() );
		}

		$completed = false;
		try {
			$analyzer = new Arcio_Analyzer( Arcio_Relay_Client::get_instance() );
			$analysis = $analyzer->analyze_post( $post_id );
			if ( is_wp_error( $analysis ) ) {
				return $analysis;
			}

			$suggestions = $analysis['suggestions'];
			$ids         = $analyzer->save_suggestions( $suggestions, $post_id, 'arcio-managed' );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}

			$notice = $analysis['notice'] ?? '';
			if ( $suggestions && ! $ids ) {
				$notice = __( 'Analysis complete. These suggestions have already been recorded.', 'arcio' );
			}
			update_post_meta( $post_id, '_arcio_analyzed', current_time( 'mysql' ) );
			$completed = true;
			if ( ! Arcio_Relay_Client::end_billing_unit( true ) ) {
				$notice = trim( $notice . ' ' . __( 'Analysis saved locally. The service could not confirm your account balance. Avoid repeating this analysis.', 'arcio' ) );
			}
			return [
				'analyzed'       => true,
				'suggestions'    => count( $ids ),
				'suggestion_ids' => $ids,
				'notice'         => $notice,
			];
		} finally {
			if ( ! $completed ) {
				Arcio_Usage::refund_quota( $month );
			}
		}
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
			'has_password'   => false,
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
			'has_password'   => false,
			'post_type'      => $post_types,
			'posts_per_page' => -1,
			'fields'         => 'ids',
		] );
		$total_posts = (int) $total_query->found_posts;

		// Posts that have been analyzed.
		$analyzed_query = new WP_Query( [
			'post_status'    => 'publish',
			'has_password'   => false,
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
