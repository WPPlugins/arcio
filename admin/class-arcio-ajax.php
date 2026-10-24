<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.WP.I18n.TextDomainMismatch -- All AJAX handler methods call verify_request() which invokes check_ajax_referer().
defined( 'ABSPATH' ) || exit;

class Arcio_Ajax {

	/**
	 * Register all AJAX action hooks for admin users.
	 */
	public function init(): void {
		add_action( 'wp_ajax_arcio_process_single_post', [ $this, 'handle_process_single_post' ] );
		add_action( 'wp_ajax_arcio_start_analysis',      [ $this, 'handle_start_analysis' ] );
		add_action( 'wp_ajax_arcio_analyze_single_post', [ $this, 'handle_analyze_single_post' ] );
		add_action( 'wp_ajax_arcio_get_progress',        [ $this, 'handle_get_progress' ] );
		add_action( 'wp_ajax_arcio_update_suggestion', [ $this, 'handle_update_suggestion' ] );
		add_action( 'wp_ajax_arcio_bulk_action',       [ $this, 'handle_bulk_action' ] );
		add_action( 'wp_ajax_arcio_save_settings',     [ $this, 'handle_save_settings' ] );
		add_action( 'wp_ajax_arcio_revert_suggestion',  [ $this, 'handle_revert_suggestion' ] );
		add_action( 'wp_ajax_arcio_start_indexing',    [ $this, 'handle_start_indexing' ] );
		add_action( 'wp_ajax_arcio_reindex_post',      [ $this, 'handle_reindex_post' ] );
		add_action( 'wp_ajax_arcio_get_bulk_counts',   [ $this, 'handle_get_bulk_counts' ] );
	}

	/**
	 * Verify an AJAX request by checking the nonce and the current user capability.
	 *
	 * Sends a JSON error response and terminates execution on failure.
	 *
	 * @param string $action     Nonce action suffix (appended to 'arcio_').
	 * @param string $capability Required capability. Default 'edit_posts'.
	 */
	private function verify_request( string $action, string $capability = 'edit_posts' ): void {
		check_ajax_referer( 'arcio_' . $action, 'nonce' );

		if ( ! current_user_can( $capability ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions', 'arcio' ) ], 403 );
		}
	}

	/**
	 * Handle the 'arcio_process_single_post' AJAX action.
	 *
	 * Unified pipeline: auto-indexes the post if stale/missing, then analyzes it.
	 * Returns stage metadata so the UI can show two-stage progress.
	 */
	public function handle_process_single_post(): void {
		$this->verify_request( 'process' );

		$post_id = absint( $_POST['post_id'] ?? 0 );

		if ( ! $post_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid post ID.', 'arcio' ) ] );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions to process this post.', 'arcio' ) ], 403 );
		}

		try {
			$bg     = new Arcio_Background();
			$result = $bg->process_single_post( $post_id );

			if ( is_wp_error( $result ) ) {
				$code = $result->get_error_code();
				wp_send_json_error( [
					'message'       => $result->get_error_message(),
					'error_code'    => $code,
					'limit_reached' => ( $code === 'arcio_monthly_limit_reached' ),
					'upgrade_url'   => ( $code === 'arcio_monthly_limit_reached' && function_exists( 'arcio_fs' ) )
						? arcio_fs()->get_upgrade_url()
						: '',
				] );
			}

			$response = [
				'post_id'     => $post_id,
				'indexed'     => $result['indexed'],
				'suggestions' => $result['suggestions'],
				'quota'       => Arcio_Usage::get_quota_summary(),
			];

			if ( ! empty( $result['notice'] ) ) {
				$response['notice'] = $result['notice'];
			}

			wp_send_json_success( $response );

		} catch ( \Throwable $e ) {
			Arcio_Logger::log( 'AJAX Error', $e->getMessage() );
			wp_send_json_error( [
				'message'    => __( 'An internal error occurred. Please check the logs for details.', 'arcio' ),
				'error_code' => 'exception',
			] );
		}
	}

	/**
	 * Handle the 'arcio_start_analysis' AJAX action.
	 *
	 * Accepts an optional 'post_ids' POST parameter:
	 *   - 'all'  : schedules all published posts of the configured types.
	 *   - array  : schedules the provided post IDs.
	 *   - absent : schedules up to 50 unanalyzed posts.
	 */
	public function handle_start_analysis(): void {
		$this->verify_request( 'analyze' );

		$background = new Arcio_Background();

		$raw_post_ids = null;
		if ( isset( $_POST['post_ids'] ) ) {
			$raw_post_ids = is_array( $_POST['post_ids'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['post_ids'] ) ) : sanitize_text_field( wp_unslash( $_POST['post_ids'] ) );
		}

		if ( $raw_post_ids === 'all' ) {
			// Fetch every published post of the configured types.
			$post_types = arcio_get_post_types();

			$query = new WP_Query( [
				'post_status'    => 'publish',
				'post_type'      => $post_types,
				'posts_per_page' => -1,
				'fields'         => 'ids',
			] );

			$post_ids = array_map( 'intval', $query->posts );
		} elseif ( is_array( $raw_post_ids ) ) {
			$post_ids = array_map( 'absint', $raw_post_ids );
			$post_ids = array_filter( $post_ids );
			$post_ids = array_values( $post_ids );
		} else {
			$post_ids = $background->get_unanalyzed_posts( 50 );
		}

		// Filter out posts the user cannot edit.
		$post_ids = array_filter( $post_ids, function( $pid ) {
			return current_user_can( 'edit_post', $pid );
		});
		$post_ids = array_values( $post_ids );

		if ( empty( $post_ids ) ) {
			wp_send_json_error( [ 'message' => __( 'No posts to analyze, or insufficient permissions.', 'arcio' ) ] );
		}

		// ---------------------------------------------------------------------------
		// Free-plan quota: cap the queue to however many analyses remain this month.
		// ---------------------------------------------------------------------------
		$remaining = Arcio_Usage::get_remaining();
		if ( $remaining !== PHP_INT_MAX && count( $post_ids ) > $remaining ) {
			if ( $remaining === 0 ) {
				$quota = Arcio_Usage::get_quota_summary();
				wp_send_json_error( [
					'message'       => sprintf(
						/* translators: %d: monthly limit */
						__( 'Monthly limit of %d analyses reached. Upgrade your plan for more analyses, or wait until the count resets next month.', 'arcio' ),
						Arcio_Usage::FREE_MONTHLY_LIMIT
					),
					'limit_reached' => true,
					'upgrade_url'   => $quota['upgrade_url'],
				] );
			}
			// Trim to the number of analyses still available this month.
			$post_ids = array_slice( $post_ids, 0, $remaining );
		}

		// If the client requested background processing and Action Scheduler is available,
		// schedule all posts and return immediately so the browser tab can be closed.
		$use_background = ! empty( $_POST['use_background'] );
		if ( $use_background && function_exists( 'as_schedule_single_action' ) ) {
			$scheduled = $background->schedule_bulk_analysis( $post_ids );
			if ( $scheduled ) {
				wp_send_json_success( [
					'background' => true,
					'scheduled'  => count( $post_ids ),
					'message'    => sprintf(
						/* translators: %d: number of posts */
						__( 'Analysis scheduled for %d posts in the background. You can close this tab.', 'arcio' ),
						count( $post_ids )
					),
				] );
			}
		}

		wp_send_json_success( [
			'post_ids'  => $post_ids,
			'scheduled' => count( $post_ids ),
			'message'   => sprintf(
				/* translators: %d: number of posts */
				__( 'Analysis queued for %d posts', 'arcio' ),
				count( $post_ids )
			),
		] );
	}

	/**
	 * Handle the 'arcio_analyze_single_post' AJAX action.
	 *
	 * Provides a browser-powered alternative to the WP-Cron process.
	 */
	public function handle_analyze_single_post(): void {
		$this->verify_request( 'analyze' );

		$post_id = absint( $_POST['post_id'] ?? 0 );

		if ( ! $post_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid post ID', 'arcio' ) ] );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions to analyze this post.', 'arcio' ) ], 403 );
		}

		try {
			$bg = new Arcio_Background();
			$result = $bg->analyze_single_post( $post_id );

			if ( is_wp_error( $result ) ) {
				Arcio_Logger::log( 'Analyze Error', $result->get_error_message() );
				$error_code = $result->get_error_code();
				wp_send_json_error( [
					'message'    => $result->get_error_message(),
					'error_code' => $error_code,
				] );
			}
		} catch ( \Throwable $e ) {
			Arcio_Logger::log( 'AJAX Error', $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
			wp_send_json_error( [
				'message'    => __( 'An internal error occurred. Please check the logs for details.', 'arcio' ),
				'error_code' => 'exception',
			] );
		}

		$response = [ 'post_id' => $post_id ];

		if ( isset( $result ) && is_array( $result ) && ! empty( $result['notice'] ) ) {
			$response['notice'] = $result['notice'];
		}

		wp_send_json_success( $response );
	}

	/**
	 * Handle the 'arcio_get_progress' AJAX action.
	 */
	public function handle_get_progress(): void {
		$this->verify_request( 'progress' );

		$progress = ( new Arcio_Background() )->get_analysis_progress();

		wp_send_json_success( $progress );
	}

	/**
	 * Handle the 'arcio_update_suggestion' AJAX action.
	 *
	 * Accepts 'suggestion_id' and 'action_type' (approve|reject|delete).
	 */
	public function handle_update_suggestion(): void {
		global $wpdb;

		$this->verify_request( 'suggestions' );

		$id          = absint( $_POST['suggestion_id'] ?? 0 );
		$action_type = sanitize_key( $_POST['action_type'] ?? '' );

		if ( ! in_array( $action_type, [ 'approve', 'reject', 'delete', 'apply' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid action type', 'arcio' ) ], 400 );
		}

		$table      = $wpdb->prefix . 'arcio_suggestions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$suggestion = $wpdb->get_row( 
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) 
		);
		if ( ! $suggestion ) {
			wp_send_json_error( [ 'message' => __( 'Suggestion not found', 'arcio' ) ], 404 );
		}

		if ( ! current_user_can( 'edit_post', $suggestion->source_post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions to edit this post.', 'arcio' ) ], 403 );
		}

		$new_status = '';

		switch ( $action_type ) {
			case 'approve':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$table,
					[ 'status' => 'approved' ],
					[ 'id' => $id ],
					[ '%s' ],
					[ '%d' ]
				);
				$new_status = 'approved';

				if ( get_option( 'arcio_auto_insert', '0' ) === '1' ) {
					$linker = new Arcio_Linker();
					$result = $linker->apply_suggestion( $id );
					if ( is_wp_error( $result ) ) {
						Arcio_Logger::log( 'Auto-insert failed: ' . $result->get_error_message() );
						/* translators: %s: error message */
					wp_send_json_error( [ 'message' => sprintf( __( 'Approved, but apply failed: %s', 'arcio' ), $result->get_error_message() ) ], 400 );
					} else {
						$new_status = 'applied';
					}
				}
				break;

			case 'apply':
				$linker = new Arcio_Linker();
				$result = $linker->apply_suggestion( $id );
				if ( is_wp_error( $result ) ) {
					Arcio_Logger::log( 'Apply failed: ' . $result->get_error_message() );
					/* translators: %s: error message */
				wp_send_json_error( [ 'message' => sprintf( __( 'Apply failed: %s', 'arcio' ), $result->get_error_message() ) ], 400 );
				} else {
					$new_status = 'applied';
				}
				break;

			case 'reject':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$table,
					[ 'status' => 'rejected' ],
					[ 'id' => $id ],
					[ '%s' ],
					[ '%d' ]
				);
				$new_status = 'rejected';
				break;

			case 'delete':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );
				$new_status = 'deleted';
				break;
		}

		wp_send_json_success( [
			'id'     => $id,
			'status' => $new_status,
		] );
	}

	/**
	 * Handle the 'arcio_bulk_action' AJAX action.
	 *
	 * Accepts 'suggestion_ids' (array) and 'action_type' (approve|reject|delete|apply).
	 */
	public function handle_bulk_action(): void {
		global $wpdb;

		$this->verify_request( 'suggestions' );

		$ids         = array_map( 'absint', (array) ( $_POST['suggestion_ids'] ?? [] ) );
		$ids         = array_filter( $ids );
		$ids         = array_values( $ids );
		$action_type = sanitize_key( $_POST['action_type'] ?? '' );

		if ( ! in_array( $action_type, [ 'approve', 'reject', 'delete', 'apply' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid action type', 'arcio' ) ], 400 );
		}

		if ( empty( $ids ) ) {
			wp_send_json_error( [ 'message' => __( 'No suggestion IDs provided', 'arcio' ) ], 400 );
		}

		$table = $wpdb->prefix . 'arcio_suggestions';

		foreach ( $ids as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$suggestion = $wpdb->get_row( $wpdb->prepare( "SELECT source_post_id FROM {$table} WHERE id = %d", $id ) );
			if ( ! $suggestion || ! current_user_can( 'edit_post', $suggestion->source_post_id ) ) {
				continue;
			}

			switch ( $action_type ) {
				case 'approve':
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$table,
						[ 'status' => 'approved' ],
						[ 'id' => $id ],
						[ '%s' ],
						[ '%d' ]
					);
					if ( get_option( 'arcio_auto_insert', '0' ) === '1' ) {
						$linker = new Arcio_Linker();
						$linker->apply_suggestion( $id );
					}
					break;

				case 'reject':
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$table,
						[ 'status' => 'rejected' ],
						[ 'id' => $id ],
						[ '%s' ],
						[ '%d' ]
					);
					break;

				case 'delete':
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );
					break;

				case 'apply':
					$linker = new Arcio_Linker();
					$result = $linker->apply_suggestion( $id );
					if ( is_wp_error( $result ) ) {
						Arcio_Logger::log( "Bulk apply failed for ID {$id}: " . $result->get_error_message() );
					}
					break;
			}
		}

		wp_send_json_success( [
			'processed' => count( $ids ),
			'action'    => $action_type,
		] );
	}

	/**
	 * Handle the 'arcio_save_settings' AJAX action.
	 *
	 * Validates and persists all plugin settings from the POST payload.
	 */
	public function handle_save_settings(): void {
		$this->verify_request( 'settings', 'manage_options' );

		$auto_insert = isset( $_POST['arcio_auto_insert'] ) ? sanitize_text_field( wp_unslash( $_POST['arcio_auto_insert'] ) ) : '';
		update_option(
			'arcio_auto_insert',
			( $auto_insert === '1' ) ? '1' : '0'
		);

		// Batch size: clamp 1–50.
		$batch_size = absint( $_POST['arcio_batch_size'] ?? 10 );
		$batch_size = max( 1, min( 50, $batch_size ) );
		update_option( 'arcio_batch_size', $batch_size );

		// Confidence threshold: clamp 0.1–1.0.
		$confidence = floatval( $_POST['arcio_confidence_threshold'] ?? 0.7 );
		$confidence = max( 0.1, min( 1.0, $confidence ) );
		update_option( 'arcio_confidence_threshold', (string) $confidence );

		// Max suggestions per post: clamp 1–10.
		$max_suggestions = absint( $_POST['arcio_max_suggestions'] ?? 5 );
		$max_suggestions = max( 1, min( 10, $max_suggestions ) );
		update_option( 'arcio_max_suggestions', $max_suggestions );

		// Post types: sanitize each element as a key string.
		$arcio_post_types = isset( $_POST['arcio_post_types'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['arcio_post_types'] ) ) : [];
		$post_types = array_map( 'sanitize_key', $arcio_post_types );
		$post_types = array_filter( $post_types );

		if ( empty( $post_types ) ) {
			$post_types = [ 'post' ];
		}

		update_option( 'arcio_post_types', wp_json_encode( array_values( $post_types ) ) );

		// Guardrail: max links per post, clamp 1–50.
		$max_links_per_post = absint( $_POST['arcio_max_links_per_post'] ?? 5 );
		$max_links_per_post = max( 1, min( 50, $max_links_per_post ) );
		update_option( 'arcio_max_links_per_post', $max_links_per_post );

		// Guardrail: max links to same target, clamp 1–10.
		$max_same_target = absint( $_POST['arcio_max_same_target'] ?? 2 );
		$max_same_target = max( 1, min( 10, $max_same_target ) );
		update_option( 'arcio_max_same_target', $max_same_target );

		// Guardrail: min word distance, clamp 0–500.
		$min_word_distance = absint( $_POST['arcio_min_word_distance'] ?? 100 );
		$min_word_distance = max( 0, min( 500, $min_word_distance ) );
		update_option( 'arcio_min_word_distance', $min_word_distance );

		wp_send_json_success( [ 'message' => __( 'Settings saved successfully', 'arcio' ) ] );
	}

	/**
	 * Handle the 'arcio_start_indexing' AJAX action.
	 *
	 * Returns the list of post IDs that need indexing so the browser can
	 * process them one-by-one via arcio_reindex_post. This avoids
	 * relying on WP-Cron, which only fires on site visits.
	 */
	public function handle_start_indexing(): void {
		$this->verify_request( 'index' );

		$indexer        = new Arcio_Indexer();
		$raw_ids = null;
		if ( isset( $_POST['post_ids'] ) ) {
			$raw_ids = is_array( $_POST['post_ids'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['post_ids'] ) ) : sanitize_text_field( wp_unslash( $_POST['post_ids'] ) );
		}
		$use_background = ! empty( $_POST['use_background'] );

		if ( is_array( $raw_ids ) ) {
			$post_ids = array_values( array_filter( array_map( 'absint', $raw_ids ) ) );
		} else {
			// When background processing is requested, fetch all posts needing index.
			$limit    = $use_background ? -1 : 10;
			$post_ids = $indexer->get_posts_needing_index( $limit );
		}

		// Filter out posts the user cannot edit.
		$post_ids = array_filter( $post_ids, function( $pid ) {
			return current_user_can( 'edit_post', $pid );
		});
		$post_ids = array_values( $post_ids );

		if ( empty( $post_ids ) ) {
			wp_send_json_error( [ 'message' => __( 'All manageable posts are already indexed and up to date.', 'arcio' ) ] );
		}

		// ---------------------------------------------------------------------------
		// Free-plan quota: cap the queue to however many runs remain this month.
		// ---------------------------------------------------------------------------
		$remaining = Arcio_Usage::get_remaining();
		if ( $remaining !== PHP_INT_MAX && count( $post_ids ) > $remaining ) {
			if ( $remaining === 0 ) {
				$quota = Arcio_Usage::get_quota_summary();
				wp_send_json_error( [
					'message'       => sprintf(
						/* translators: %d: monthly limit */
						__( 'Monthly limit of %d analyses reached. Upgrade your plan for more analyses, or wait until the count resets next month.', 'arcio' ),
						Arcio_Usage::FREE_MONTHLY_LIMIT
					),
					'limit_reached' => true,
					'upgrade_url'   => $quota['upgrade_url'],
				] );
			}
			// Trim to the number of operations still available this month.
			$post_ids = array_slice( $post_ids, 0, $remaining );
		}

		// If the client requested background processing and Action Scheduler is available,
		// schedule all posts and return immediately.
		if ( $use_background && function_exists( 'as_schedule_single_action' ) ) {
			$background = new Arcio_Background();
			$scheduled  = $background->schedule_bulk_indexing( $post_ids );
			if ( $scheduled ) {
				wp_send_json_success( [
					'background' => true,
					'scheduled'  => count( $post_ids ),
					'message'    => sprintf(
						/* translators: %d: number of posts */
						__( 'Indexing scheduled for %d posts in the background. You can close this tab.', 'arcio' ),
						count( $post_ids )
					),
				] );
			}
		}

		wp_send_json_success( [
			'post_ids' => $post_ids,
			'message'  => sprintf(
				/* translators: %d: number of posts to index */
				__( 'Indexing %d posts…', 'arcio' ),
				count( $post_ids )
			),
		] );
	}

	/**
	 * Handle the 'arcio_reindex_post' AJAX action.
	 *
	 * Re-indexes a single post immediately (synchronous, used for per-row action).
	 */
	public function handle_reindex_post(): void {
		$this->verify_request( 'index' );

		$post_id = absint( $_POST['post_id'] ?? 0 );

		if ( ! $post_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid post ID.', 'arcio' ) ] );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions to index this post.', 'arcio' ) ], 403 );
		}

		$indexer = new Arcio_Indexer();
		$result  = $indexer->index_post( $post_id );

		if ( is_wp_error( $result ) ) {
			$error_code = $result->get_error_code();
			wp_send_json_error( [
				'message'    => $result->get_error_message(),
				'error_code' => $error_code,
			] );
		}

		wp_send_json_success( [
			'post_id' => $post_id,
			'message' => __( 'Post re-indexed successfully.', 'arcio' ),
		] );
	}

	/**
	 * Handle the 'arcio_revert_suggestion' AJAX action.
	 *
	 * Reverts a previously applied suggestion, restoring the original post content.
	 */
	public function handle_revert_suggestion(): void {
		$this->verify_request( 'suggestions' );

		global $wpdb;

		$id = absint( $_POST['suggestion_id'] ?? 0 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$source_post_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT source_post_id FROM {$wpdb->prefix}arcio_suggestions WHERE id = %d",
				$id
			)
		);

		if ( ! $source_post_id || ! current_user_can( 'edit_post', $source_post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions to edit this post.', 'arcio' ) ], 403 );
		}

		$linker = new Arcio_Linker();
		$result = $linker->revert_suggestion( $id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( [ 'id' => $id ] );
	}

	/**
	 * Handle the 'arcio_get_bulk_counts' AJAX action.
	 *
	 * Returns post counts for cost estimation before bulk operations.
	 * Accepts 'operation' POST parameter: 'analyze_all', 'analyze_unanalyzed', or 'index'.
	 */
	public function handle_get_bulk_counts(): void {
		$this->verify_request( 'analyze' );

		$operation = sanitize_key( $_POST['operation'] ?? '' );

		$post_types = arcio_get_post_types();

		$total_posts = 0;
		foreach ( $post_types as $pt ) {
			$counts       = wp_count_posts( $pt );
			$total_posts += isset( $counts->publish ) ? (int) $counts->publish : 0;
		}

		$count = $total_posts;

		if ( $operation === 'analyze_unanalyzed' ) {
			$background = new Arcio_Background();
			$unanalyzed = $background->get_unanalyzed_posts( -1 );
			$count      = is_array( $unanalyzed ) ? count( $unanalyzed ) : 0;
		} elseif ( $operation === 'index' ) {
			$indexer  = new Arcio_Indexer();
			$needing  = $indexer->get_posts_needing_index( -1 );
			$count    = is_array( $needing ) ? count( $needing ) : 0;
		}

		wp_send_json_success( [
			'count'       => $count,
			'total_posts' => $total_posts,
			'operation'   => $operation,
		] );
	}
}
