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
		$this->process_request();
	}

	/** Share the same validation and accounting with the legacy analysis action. */
	private function process_request(): void {
		$post_id = absint( $_POST['post_id'] ?? 0 );
		if ( ! $post_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid post ID.', 'arcio' ) ] );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions to process this post.', 'arcio' ) ], 403 );
		}

		try {
			$result = ( new Arcio_Background() )->process_single_post( $post_id );
		} catch ( \Throwable $e ) {
			Arcio_Logger::log( 'Analysis exception for post ' . $post_id, get_class( $e ) );
			$result = new WP_Error( 'exception', __( 'Analysis stopped unexpectedly. Retry this post.', 'arcio' ) );
		}
		$quota = Arcio_Usage::get_quota_summary();
		if ( is_wp_error( $result ) ) {
			$details = $result->get_error_data();
			wp_send_json_error( [
				'post_id'       => $post_id,
				'indexed'       => ! empty( $details['indexed'] ),
				'analyzed'      => false,
				'message'       => $result->get_error_message(),
				'error_code'    => $result->get_error_code(),
				'limit_reached' => $quota['limit_reached'],
				'upgrade_url'   => $quota['limit_reached'] ? $quota['upgrade_url'] : '',
				'quota'         => $quota,
			] );
		}

		wp_send_json_success( $result + [ 'post_id' => $post_id, 'quota' => $quota ] );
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
				'has_password'   => false,
				'post_type'      => $post_types,
				'posts_per_page' => -1,
				'fields'         => 'ids',
			] );

			$post_ids = array_map( 'intval', $query->posts );
		} elseif ( is_array( $raw_post_ids ) ) {
			$post_ids = array_map( 'absint', $raw_post_ids );
			$post_ids = array_filter( $post_ids );
			$post_ids = array_values( array_unique( $post_ids ) );
		} else {
			$post_ids = $background->get_unanalyzed_posts( 50 );
		}

		// Filter out posts the user cannot edit.
		$post_ids = array_filter( $post_ids, function( $pid ) {
			return current_user_can( 'edit_post', $pid ) && Arcio_Indexer::is_eligible( get_post( $pid ) );
		});
		$post_ids = array_values( array_unique( $post_ids ) );

		if ( empty( $post_ids ) ) {
			wp_send_json_error( [ 'message' => __( 'No posts to analyze, or insufficient permissions.', 'arcio' ) ] );
		}

		// ---------------------------------------------------------------------------
		// Cap the queue to however many analyses remain this month.
		// ---------------------------------------------------------------------------
		$remaining = Arcio_Usage::get_remaining();
		if ( $remaining !== PHP_INT_MAX && count( $post_ids ) > $remaining ) {
			if ( $remaining === 0 ) {
				$quota = Arcio_Usage::get_quota_summary();
				wp_send_json_error( [
					'message'       => Arcio_Usage::limit_message(),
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
		$this->process_request();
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
		$this->verify_request( 'suggestions' );
		$id     = absint( $_POST['suggestion_id'] ?? 0 );
		$action = sanitize_key( $_POST['action_type'] ?? '' );
		$result = $this->change_suggestion( $id, $action, ! empty( $_POST['apply_on_approval'] ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] + (array) $result->get_error_data() );
		}
		wp_send_json_success( $result );
	}

	/** Use identical transition rules for single and bulk reviews. */
	private function change_suggestion( int $id, string $action, bool $confirmed ): array|WP_Error {
		global $wpdb;
		if ( ! in_array( $action, [ 'approve', 'reject', 'apply', 'delete' ], true ) ) {
			return new WP_Error( 'invalid_action', __( 'Invalid action type.', 'arcio' ) );
		}
		$table = $wpdb->prefix . 'arcio_suggestions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT source_post_id, status FROM {$wpdb->prefix}arcio_suggestions WHERE id = %d", $id ) );
		if ( ! $row || ! current_user_can( 'edit_post', $row->source_post_id ) ) {
			return new WP_Error( 'unavailable', __( 'This suggestion is unavailable or you cannot edit its post.', 'arcio' ) );
		}
		$post_id = (int) $row->source_post_id;
		$status  = $row->status;
		$where   = [ 'id' => $id, 'status' => $status ];
		if ( 'applied' === $status ) {
			return new WP_Error( 'already_applied', __( 'Revert this link before changing its review status.', 'arcio' ) );
		}

		$auto = 'approve' === $action && '1' === get_option( 'arcio_auto_insert', '0' );
		if ( $auto && ! $confirmed ) {
			return new WP_Error( 'confirmation_required', __( 'Apply on approval is enabled. Reload and confirm the edit before approving.', 'arcio' ) );
		}

		if ( 'delete' === $action ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$changed = $wpdb->delete( $table, $where, [ '%d', '%s' ] );
			$status  = 'deleted';
		} elseif ( 'apply' !== $action ) {
			$status = 'approve' === $action ? 'approved' : 'rejected';
			if ( $status === $row->status ) {
				return new WP_Error( 'unchanged', __( 'This decision was already saved. Reload to see the current status.', 'arcio' ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$changed = $wpdb->update( $table, [ 'status' => $status ], $where, [ '%s' ], [ '%d', '%s' ] );
		}

		if ( 'apply' !== $action && ! $changed ) {
			return new WP_Error( 'unchanged', __( 'The suggestion could not be changed. Reload and check its status.', 'arcio' ) );
		}
		if ( $auto || 'apply' === $action ) {
			$result = ( new Arcio_Linker() )->apply_suggestion( $id );
			if ( is_wp_error( $result ) ) {
				if ( $auto && ! in_array( $result->get_error_code(), [ 'history_failed', 'edit_unverified' ], true ) ) {
					/* translators: %s: the reason insertion failed. */
					return new WP_Error( 'approved_only', sprintf( __( 'Approved, but the link was not applied. %s', 'arcio' ), $result->get_error_message() ), compact( 'id', 'post_id', 'status' ) );
				}
				return $result;
			}
			$status = 'applied';
		}
		return compact( 'id', 'post_id', 'status' );
	}

	/**
	 * Handle the 'arcio_bulk_action' AJAX action.
	 *
	 * Accepts 'suggestion_ids' (array) and 'action_type' (approve|reject|delete|apply).
	 */
	public function handle_bulk_action(): void {
		$this->verify_request( 'suggestions' );
		$ids       = array_unique( array_filter( array_map( 'absint', (array) ( $_POST['suggestion_ids'] ?? [] ) ) ) );
		$action    = sanitize_key( $_POST['action_type'] ?? '' );
		$confirmed = ! empty( $_POST['apply_on_approval'] );
		if ( ! $ids || ! in_array( $action, [ 'approve', 'reject', 'apply', 'delete' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'Select suggestions and a valid action.', 'arcio' ) ], 400 );
		}

		$results = [];
		$errors  = [];
		foreach ( $ids as $id ) {
			$result = $this->change_suggestion( $id, $action, $confirmed );
			if ( is_wp_error( $result ) ) {
				$errors[] = [ 'id' => $id, 'message' => $result->get_error_message() ] + (array) $result->get_error_data();
			} else {
				$results[] = $result;
			}
		}
		wp_send_json_success( [
			'processed' => count( $results ),
			'failed'    => count( $errors ),
			'results'   => $results,
			'errors'    => $errors,
			'action'    => $action,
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
		$post_types = array_intersect( array_unique( $post_types ), get_post_types( [ 'public' => true ] ) );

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
			return current_user_can( 'edit_post', $pid ) && Arcio_Indexer::is_eligible( get_post( $pid ) );
		});
		$post_ids = array_values( array_unique( $post_ids ) );

		if ( empty( $post_ids ) ) {
			wp_send_json_error( [ 'message' => __( 'All manageable posts are already indexed and up to date.', 'arcio' ) ] );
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

		if ( ! Arcio_Indexer::is_eligible( get_post( $post_id ) ) ) {
			wp_send_json_error( [ 'message' => __( 'This post is no longer eligible for indexing.', 'arcio' ) ] );
		}
		$indexer = new Arcio_Indexer();
		if ( ! empty( $_POST['only_if_stale'] ) && ! $indexer->post_needs_index( $post_id ) ) {
			wp_send_json_success( [ 'post_id' => $post_id, 'indexed' => false ] );
		}
		try {
			$result = $indexer->index_post( $post_id );
		} catch ( \Throwable $e ) {
			Arcio_Logger::log( 'Indexing exception for post ' . $post_id, get_class( $e ) );
			$result = new WP_Error( 'exception', __( 'Indexing stopped unexpectedly. Retry this post.', 'arcio' ) );
		}

		if ( is_wp_error( $result ) ) {
			$error_code = $result->get_error_code();
			wp_send_json_error( [
				'message'    => $result->get_error_message(),
				'error_code' => $error_code,
			] );
		}

		wp_send_json_success( [
			'post_id' => $post_id,
			'indexed' => true,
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
