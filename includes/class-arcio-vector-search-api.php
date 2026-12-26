<?php
/**
 * Arcio_Vector_Search_API — WP REST API endpoints for the vector search index.
 *
 * Registers two endpoints:
 *
 *   POST /wp-json/arcio/v1/search
 *     Find the top-N internal link candidates for a given post.
 *     Requires: edit_posts capability.
 *     Body: { "post_id": int, "top_n": int (optional, 1–100, default 25) }
 *
 *   GET /wp-json/arcio/v1/stats
 *     Return index coverage statistics.
 *     Requires: edit_posts capability.
 *
 * These endpoints are primarily for testing and debugging the vector search
 * before the full analysis pipeline is wired up.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

class Arcio_Vector_Search_API {

	/** REST API namespace. */
	const REST_NAMESPACE = 'arcio/v1';

	/**
	 * Register WP REST API routes.
	 * Call once from the main plugin bootstrap via rest_api_init.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route( self::REST_NAMESPACE, '/search', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'handle_search' ],
			'permission_callback' => [ $this, 'check_permission' ],
			'args'                => $this->get_endpoint_args(),
		] );

		register_rest_route( self::REST_NAMESPACE, '/stats', [
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => [ $this, 'handle_stats' ],
			'permission_callback' => [ $this, 'check_permission' ],
		] );
	}

	// -------------------------------------------------------------------------
	// Permission
	// -------------------------------------------------------------------------

	/**
	 * Require edit_posts capability for all vector search endpoints.
	 *
	 * @return true|WP_Error
	 */
	public function check_permission(): true|\WP_Error {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to access this endpoint.', 'arcio' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return true;
	}

	// -------------------------------------------------------------------------
	// Argument schema
	// -------------------------------------------------------------------------

	/**
	 * Return the WP REST argument schema for the /search endpoint.
	 *
	 * @return array
	 */
	private function get_endpoint_args(): array {
		return [
			'post_id' => [
				'required'          => true,
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
				'description'       => __( 'ID of the post to find link candidates for.', 'arcio' ),
			],
			'top_n'   => [
				'required'          => false,
				'type'              => 'integer',
				'minimum'           => 1,
				'maximum'           => 100,
				'default'           => 25,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
				'description'       => __( 'Number of candidates to return (1–100, default 25).', 'arcio' ),
			],
		];
	}

	// -------------------------------------------------------------------------
	// Endpoint handlers
	// -------------------------------------------------------------------------

	/**
	 * Handle POST /wp-json/arcio/v1/search
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_search( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_id = (int) $request->get_param( 'post_id' );
		$top_n   = (int) $request->get_param( 'top_n' );

		// Validate the post exists and is published.
		$post = get_post( $post_id );

		if ( ! $post ) {
			return new \WP_Error(
				'post_not_found',
				/* translators: %d: post ID */
				sprintf( __( 'Post %d not found.', 'arcio' ), $post_id ),
				[ 'status' => 404 ]
			);
		}

		if ( 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'post_not_published',
				__( 'Post must be published to search for link candidates.', 'arcio' ),
				[ 'status' => 422 ]
			);
		}

		if ( '' !== $post->post_password ) {
			return new \WP_Error(
				'post_protected',
				__( 'Password-protected posts cannot be used for link candidate search.', 'arcio' ),
				[ 'status' => 422 ]
			);
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to search on behalf of this post.', 'arcio' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		// Run the vector search.
		$vs         = new Arcio_Vector_Search();
		$candidates = $vs->search( $post_id, $top_n );

		if ( is_wp_error( $candidates ) ) {
			return new \WP_Error(
				$candidates->get_error_code(),
				$candidates->get_error_message(),
				[ 'status' => $this->error_code_to_http_status( $candidates->get_error_code() ) ]
			);
		}

		$response = new \WP_REST_Response( [
			'success'    => true,
			'post_id'    => $post_id,
			'post_title' => get_the_title( $post ),
			'top_n'      => $top_n,
			'count'      => count( $candidates ),
			'candidates' => $candidates,
		], 200 );

		// Prevent caching of search results — they reflect live DB state.
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Handle GET /wp-json/arcio/v1/stats
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function handle_stats( \WP_REST_Request $request ): \WP_REST_Response {
		$stats = Arcio_Vector_Search::get_index_stats();

		$coverage_pct = $stats['total_posts'] > 0
			? round( ( $stats['indexed'] / $stats['total_posts'] ) * 100, 1 )
			: 0.0;

		return new \WP_REST_Response( [
			'success'            => true,
			'total_posts'        => $stats['total_posts'],
			'indexed'            => $stats['indexed'],
			'stale'              => $stats['stale'],
			'missing'            => $stats['missing'],
			'coverage_pct'       => $coverage_pct,
			'max_in_memory_limit' => ARCIO_VECTOR_MAX_IN_MEMORY,
			'embedding_model'    => Arcio_Vector_Search::EMBEDDING_MODEL,
			'api_configured'     => true, // Managed relay — always configured.
		], 200 );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Map internal WP_Error codes to semantically correct HTTP status codes.
	 *
	 * @param string $error_code WP_Error code string.
	 * @return int HTTP status code.
	 */
	private function error_code_to_http_status( string $error_code ): int {
		$map = [
			'post_not_found'      => 404,
			'post_not_published'  => 422,
			'post_protected'      => 422,
			'no_api_key'          => 503,
			'index_too_large'     => 507,
			'gemini_api_error'    => 502,
			'gemini_parse_error'  => 502,
		];

		return $map[ $error_code ] ?? 500;
	}
}
