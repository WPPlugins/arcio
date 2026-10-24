<?php
/**
 * Arcio_Vector_Search — Two-stage semantic search for internal linking candidates.
 *
 * Stage 1 (this class): Generate embeddings for each post using the Gemini
 *   gemini-embedding-2 model (768 dimensions), store them in a custom DB table, and retrieve
 *   the top-N most semantically similar posts via cosine similarity.
 *
 * Stage 2 (caller): Pass the top-N candidates with their excerpts to the
 *   analysis LLM (Gemini Flash) to select the best link target with reasoning.
 *
 * This two-stage approach keeps cost flat regardless of library size: the
 * embedding step is ~$0.0003 per post (one-time), and cosine similarity runs
 * entirely in PHP with no additional API calls.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'ARCIO_VECTOR_MAX_IN_MEMORY' ) ) {
	/**
	 * Maximum number of embeddings to load into memory for cosine similarity.
	 * Sites exceeding this limit should migrate to a dedicated vector DB.
	 */
	define( 'ARCIO_VECTOR_MAX_IN_MEMORY', 10000 );
}

class Arcio_Vector_Search {

	// -------------------------------------------------------------------------
	// Constants
	// -------------------------------------------------------------------------

	/** Custom table base name (without WP prefix). */
	const TABLE_BASE = 'arcio_embeddings';

	/**
	 * Gemini embedding model the relay uses. Stored rows record the model that
	 * produced them; rows from any other model are re-embedded in the
	 * background by Arcio_Embedding_Migration and skipped by search until then.
	 * Must match the relay's EMBED_MODEL.
	 */
	const EMBEDDING_MODEL = 'gemini-embedding-2';

	/** Vector size requested from the relay (same size as the old model). */
	const EMBEDDING_DIMENSIONS = 768;

	/** Transient key prefix for cached per-post embeddings. */
	const TRANSIENT_PREFIX = 'arcio_emb_';

	/** Transient TTL in seconds (7 days). */
	const TRANSIENT_TTL = 604800;

	/**
	 * Maximum words of post content to include when building the embed text.
	 * Keeps token usage predictable; title provides the headline signal.
	 */
	const CONTENT_WORD_LIMIT = 300;

	/**
	 * Maximum words for the plain-text excerpt returned with each candidate.
	 * 60 words gives the LLM enough context without bloating the prompt.
	 */
	const EXCERPT_WORD_LIMIT = 60;

	// -------------------------------------------------------------------------
	// Bootstrap — register WP hooks
	// -------------------------------------------------------------------------

	/**
	 * Register WordPress hooks. Call once from the main plugin bootstrap.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		// Re-embed posts asynchronously when they are published or updated.
		add_action( 'save_post', [ static::class, 'on_save_post' ], 10, 3 );

		// Cron callback for the async embed job.
		add_action( 'arcio_async_embed_post', [ static::class, 'on_async_embed_post' ] );

		// Clean up embeddings when a post is permanently deleted.
		add_action( 'before_delete_post', [ static::class, 'on_before_delete_post' ] );

		// Purge stale embeddings when a post leaves the publish status
		// (unpublish, trash, revert to draft, etc.).
		add_action( 'transition_post_status', [ static::class, 'on_transition_post_status' ], 10, 3 );
	}

	// -------------------------------------------------------------------------
	// WP hook callbacks
	// -------------------------------------------------------------------------

	/**
	 * Schedule an async embed job when a post is saved/updated.
	 *
	 * Runs asynchronously via WP-Cron so the Gemini API call never blocks
	 * the editor save. Only processes published posts and pages.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @param bool     $update  Whether this is an update to an existing post.
	 * @return void
	 */
	public static function on_save_post( int $post_id, \WP_Post $post, bool $update ): void {
		// Skip revisions, autosaves, and non-published posts.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( ! in_array( $post->post_type, [ 'post', 'page' ], true ) ) {
			return;
		}

		// Password-protected posts must never be embedded or sent to the relay —
		// their content is gated in WP but a stored embedding/excerpt would bypass
		// that gate. Purge any embedding left from before the password was set.
		if ( 'publish' !== $post->post_status || '' !== $post->post_password ) {
			if ( '' !== $post->post_password ) {
				( new self() )->delete_embedding( $post_id );
			}
			return;
		}

		// Schedule a one-off cron event to embed this post.
		// Using schedule_single_event means it fires as soon as WP-Cron next runs
		// (typically on the next page load) rather than blocking the current request.
		if ( ! wp_next_scheduled( 'arcio_async_embed_post', [ $post_id ] ) ) {
			wp_schedule_single_event( time(), 'arcio_async_embed_post', [ $post_id ] );
		}
	}

	/**
	 * WP-Cron callback: generate and store the embedding for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function on_async_embed_post( int $post_id ): void {
		$instance = new self();
		$result   = $instance->store_embedding( $post_id );

		if ( is_wp_error( $result ) ) {
			// Log the error but don't re-schedule — the next save_post will retry.
			if ( class_exists( 'Arcio_Logger' ) ) {
				Arcio_Logger::log(
					"Vector Search: embed failed for post {$post_id}",
					$result->get_error_message()
				);
			}
		}
	}

	/**
	 * Remove the embedding when a post is permanently deleted.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function on_before_delete_post( int $post_id ): void {
		$instance = new self();
		$instance->delete_embedding( $post_id );
	}

	/**
	 * Purge the embedding when a post transitions out of the publish status,
	 * so unpublished/trashed content can no longer surface in search results.
	 *
	 * @param string   $new_status New post status.
	 * @param string   $old_status Old post status.
	 * @param \WP_Post $post       Post object.
	 * @return void
	 */
	public static function on_transition_post_status( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'publish' === $old_status && 'publish' !== $new_status ) {
			( new self() )->delete_embedding( $post->ID );
		}
	}

	// -------------------------------------------------------------------------
	// Database schema
	// -------------------------------------------------------------------------

	/**
	 * Create the embeddings table on plugin activation.
	 *
	 * Uses dbDelta so it is safe to call on updates as well.
	 *
	 * @return void
	 */
	public static function create_table(): void {
		global $wpdb;

		$table   = $wpdb->prefix . self::TABLE_BASE;
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id     BIGINT(20) UNSIGNED NOT NULL,
			embedding   LONGTEXT             NOT NULL,
			model       VARCHAR(64)          NOT NULL DEFAULT '',
			checksum    VARCHAR(32)          NOT NULL DEFAULT '',
			created_at  DATETIME             NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at  DATETIME             NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE  KEY  post_id (post_id)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Drop the embeddings table on plugin uninstall.
	 *
	 * @return void
	 */
	public static function drop_table(): void {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_BASE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}

	// -------------------------------------------------------------------------
	// Embedding generation
	// -------------------------------------------------------------------------

	/**
	 * Call the Gemini embedding API and return a float array.
	 *
	 * The text sent to Gemini is the post title followed by the first
	 * CONTENT_WORD_LIMIT words of the post body (HTML-stripped). This keeps
	 * token usage predictable regardless of post length.
	 *
	 * @param string $text Plain text to embed.
	 * @return float[]|WP_Error 768-element float array, or WP_Error on failure.
	 */
	public function get_embedding( string $text ): array|\WP_Error {
		// Embeddings are proxied through the Arcio managed relay — the Gemini
		// API key never leaves getarcio.com.
		return Arcio_Relay_Client::get_instance()->get_embedding( $text );
	}

	/**
	 * Build the text string to embed for a given post.
	 *
	 * Format: "{title}\n\n{first N words of plain-text content}"
	 *
	 * @param int $post_id Post ID.
	 * @return string|WP_Error
	 */
	public function build_embed_text( int $post_id ): string|\WP_Error {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return new \WP_Error( 'post_not_found', "Post {$post_id} not found." );
		}

		// Never build embed text for password-protected posts — this guard sits
		// on the shared path so no embed route can leak protected content.
		if ( '' !== $post->post_password ) {
			return new \WP_Error( 'post_protected', "Post {$post_id} is password-protected and cannot be embedded." );
		}

		$title   = wp_strip_all_tags( get_the_title( $post ) );
		$content = wp_strip_all_tags( strip_shortcodes( $post->post_content ) );
		$content = preg_replace( '/\s+/', ' ', $content );
		$words   = explode( ' ', trim( $content ) );

		if ( count( $words ) > self::CONTENT_WORD_LIMIT ) {
			$words = array_slice( $words, 0, self::CONTENT_WORD_LIMIT );
		}

		return $title . "\n\n" . implode( ' ', $words );
	}

	/**
	 * Generate an embedding for a post and persist it to the DB.
	 *
	 * Uses a content checksum to skip re-embedding when the post body hasn't
	 * changed — saves API calls on minor edits (e.g. fixing a typo in meta).
	 *
	 * @param int $post_id Post ID.
	 * @return true|WP_Error
	 */
	public function store_embedding( int $post_id ): true|\WP_Error {
		global $wpdb;

		$text = $this->build_embed_text( $post_id );

		if ( is_wp_error( $text ) ) {
			return $text;
		}

		$checksum = md5( $text );
		$table    = $wpdb->prefix . self::TABLE_BASE;

		// Check if an up-to-date embedding already exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, checksum, model FROM `{$table}` WHERE post_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id
			)
		);

		if ( $existing && $existing->checksum === $checksum && self::EMBEDDING_MODEL === $existing->model ) {
			// Content and model unchanged, so the embedding is still valid.
			return true;
		}

		// Generate fresh embedding from Gemini.
		$embedding = $this->get_embedding( $text );

		if ( is_wp_error( $embedding ) ) {
			return $embedding;
		}

		// Never mix vector sizes in one index (cosine similarity would
		// silently compare partial vectors).
		if ( count( $embedding ) !== self::EMBEDDING_DIMENSIONS ) {
			return new \WP_Error(
				'embedding_dimension_mismatch',
				sprintf(
					/* translators: 1: received size, 2: expected size */
					__( 'The Arcio service returned an embedding of size %1$d; expected %2$d. The relay may need an update.', 'arcio' ),
					count( $embedding ),
					self::EMBEDDING_DIMENSIONS
				)
			);
		}

		$embedding_json = wp_json_encode( $embedding );

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				[
					'embedding'  => $embedding_json,
					'model'      => self::EMBEDDING_MODEL,
					'checksum'   => $checksum,
					'updated_at' => current_time( 'mysql', true ),
				],
				[ 'post_id' => $post_id ],
				[ '%s', '%s', '%s', '%s' ],
				[ '%d' ]
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$table,
				[
					'post_id'    => $post_id,
					'embedding'  => $embedding_json,
					'model'      => self::EMBEDDING_MODEL,
					'checksum'   => $checksum,
					'created_at' => current_time( 'mysql', true ),
					'updated_at' => current_time( 'mysql', true ),
				],
				[ '%d', '%s', '%s', '%s', '%s', '%s' ]
			);
		}

		// Bust the transient cache for this post.
		delete_transient( self::TRANSIENT_PREFIX . $post_id );

		return true;
	}

	/**
	 * Remove the stored embedding for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function delete_embedding( int $post_id ): void {
		global $wpdb;

		$table = $wpdb->prefix . self::TABLE_BASE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, [ 'post_id' => $post_id ], [ '%d' ] );
		delete_transient( self::TRANSIENT_PREFIX . $post_id );
	}

	// -------------------------------------------------------------------------
	// Semantic search
	// -------------------------------------------------------------------------

	/**
	 * Find the top-N posts most semantically similar to the given post.
	 *
	 * Workflow:
	 * 1. Get (or generate) the query post's embedding.
	 * 2. Load all other embeddings from the DB.
	 * 3. Compute cosine similarity between the query and each candidate.
	 * 4. Return the top-N results sorted by descending similarity score.
	 *
	 * @param int $post_id The post to find link candidates for.
	 * @param int $top_n   Number of candidates to return (default 25).
	 * @return array[]|WP_Error Array of candidate arrays, or WP_Error.
	 *   Each candidate: [ 'post_id' => int, 'score' => float, 'title' => string, 'excerpt' => string ]
	 */
	public function search( int $post_id, int $top_n = 25 ): array|\WP_Error {
		global $wpdb;

		$table = $wpdb->prefix . self::TABLE_BASE;

		// Guard against loading too many embeddings into memory.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE model = %s", self::EMBEDDING_MODEL ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( $total > ARCIO_VECTOR_MAX_IN_MEMORY ) {
			return new \WP_Error(
				'index_too_large',
				sprintf(
					/* translators: 1: current index size, 2: max in-memory limit */
					__( 'The vector index has %1$d embeddings, which exceeds the in-memory limit of %2$d. Consider migrating to a dedicated vector database (e.g. pgvector or Pinecone) for sites this large.', 'arcio' ),
					$total,
					ARCIO_VECTOR_MAX_IN_MEMORY
				)
			);
		}

		// Retrieve or generate the query embedding.
		$query_embedding = $this->get_cached_embedding( $post_id );

		if ( is_wp_error( $query_embedding ) ) {
			return $query_embedding;
		}

		// Load all other embeddings made by the current model (vectors from
		// different models are not comparable).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, embedding FROM `{$table}` WHERE post_id != %d AND model = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id,
				self::EMBEDDING_MODEL
			)
		);

		if ( empty( $rows ) ) {
			return [];
		}

		// Compute cosine similarity for each candidate.
		$scores = [];

		foreach ( $rows as $row ) {
			$candidate_embedding = json_decode( $row->embedding, true );

			if ( ! is_array( $candidate_embedding ) || empty( $candidate_embedding ) ) {
				continue;
			}

			$scores[ (int) $row->post_id ] = $this->cosine_similarity( $query_embedding, $candidate_embedding );
		}

		// Sort descending by score and take top-N.
		arsort( $scores );
		$top_ids = array_slice( array_keys( $scores ), 0, $top_n, true );

		// Build the result array with title and excerpt.
		$results = [];

		foreach ( $top_ids as $candidate_post_id ) {
			$candidate_post = get_post( (int) $candidate_post_id );

			if ( ! $candidate_post || 'publish' !== $candidate_post->post_status || '' !== $candidate_post->post_password ) {
				continue;
			}

			$results[] = [
				'post_id' => (int) $candidate_post_id,
				'score'   => round( $scores[ $candidate_post_id ], 6 ),
				'title'   => get_the_title( $candidate_post ),
				'excerpt' => $this->build_excerpt( $candidate_post ),
			];
		}

		return $results;
	}

	/**
	 * Return the embedding for a post, using a transient cache to avoid
	 * re-generating on every request.
	 *
	 * If no stored embedding exists, generate one on the fly and cache it.
	 *
	 * @param int $post_id Post ID.
	 * @return float[]|WP_Error
	 */
	private function get_cached_embedding( int $post_id ): array|\WP_Error {
		global $wpdb;

		$cache_key = self::TRANSIENT_PREFIX . $post_id;
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) && ! empty( $cached ) ) {
			return $cached;
		}

		// Try to load from DB.
		$table = $wpdb->prefix . self::TABLE_BASE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT embedding FROM `{$table}` WHERE post_id = %d AND model = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id,
				self::EMBEDDING_MODEL
			)
		);

		if ( $row ) {
			$embedding = json_decode( $row->embedding, true );

			if ( is_array( $embedding ) && ! empty( $embedding ) ) {
				set_transient( $cache_key, $embedding, self::TRANSIENT_TTL );
				return $embedding;
			}
		}

		// No stored embedding — generate and persist it once, then read it back
		// (a single relay call instead of the previous embed-then-re-embed).
		$stored = $this->store_embedding( $post_id );

		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT embedding FROM `{$table}` WHERE post_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id
			)
		);

		$embedding = $row ? json_decode( $row->embedding, true ) : null;

		if ( ! is_array( $embedding ) || empty( $embedding ) ) {
			return new \WP_Error( 'embedding_missing', "Embedding for post {$post_id} could not be generated." );
		}

		set_transient( $cache_key, $embedding, self::TRANSIENT_TTL );

		return $embedding;
	}

	/**
	 * Build a short plain-text excerpt from a post for use in LLM context.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string Up to EXCERPT_WORD_LIMIT words of plain text.
	 */
	private function build_excerpt( \WP_Post $post ): string {
		$content = wp_strip_all_tags( strip_shortcodes( $post->post_content ) );
		$content = preg_replace( '/\s+/', ' ', $content );
		$words   = explode( ' ', trim( $content ) );

		if ( count( $words ) > self::EXCERPT_WORD_LIMIT ) {
			$words = array_slice( $words, 0, self::EXCERPT_WORD_LIMIT );
		}

		return implode( ' ', $words );
	}

	// -------------------------------------------------------------------------
	// Cosine similarity
	// -------------------------------------------------------------------------

	/**
	 * Compute the cosine similarity between two embedding vectors.
	 *
	 * Cosine similarity measures the angle between two vectors in high-dimensional
	 * space. A score of 1.0 means identical direction (maximally similar), 0.0
	 * means orthogonal (unrelated), and -1.0 means opposite direction.
	 *
	 * Formula: cos(θ) = (A · B) / (|A| × |B|)
	 *
	 * Where:
	 *   A · B = dot product (sum of element-wise products)
	 *   |A|   = magnitude of A (Euclidean norm = sqrt of sum of squares)
	 *
	 * For unit-normalised embeddings (which Gemini produces), |A| = |B| = 1,
	 * so the formula reduces to a simple dot product. We compute magnitudes
	 * anyway for safety in case embeddings are not normalised.
	 *
	 * @param float[] $a First embedding vector (768 floats).
	 * @param float[] $b Second embedding vector (768 floats).
	 * @return float Similarity score between -1.0 and 1.0.
	 */
	public function cosine_similarity( array $a, array $b ): float {
		$dot    = 0.0;
		$mag_a  = 0.0;
		$mag_b  = 0.0;
		$length = min( count( $a ), count( $b ) );

		for ( $i = 0; $i < $length; $i++ ) {
			$dot   += $a[ $i ] * $b[ $i ];
			$mag_a += $a[ $i ] * $a[ $i ];
			$mag_b += $b[ $i ] * $b[ $i ];
		}

		$denominator = sqrt( $mag_a ) * sqrt( $mag_b );

		if ( $denominator < 1.0e-10 ) {
			// Avoid division by zero for zero vectors.
			return 0.0;
		}

		return (float) ( $dot / $denominator );
	}

	// -------------------------------------------------------------------------
	// Admin utilities
	// -------------------------------------------------------------------------

	/**
	 * Return index coverage statistics.
	 *
	 * @return array {
	 *   @type int total_posts  Total published posts + pages.
	 *   @type int indexed      Posts with a stored embedding.
	 *   @type int stale        Posts whose content has changed since embedding,
	 *                          or whose embedding came from an older model.
	 *   @type int outdated     Embeddings from an older model (subset of stale).
	 *   @type int missing      Published posts with no embedding at all.
	 * }
	 */
	public static function get_index_stats(): array {
		global $wpdb;

		// Cache briefly — computing staleness re-hashes every indexed post's
		// content, which is too expensive to run on every /stats request.
		$cached = get_transient( 'arcio_vector_stats' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$table = $wpdb->prefix . self::TABLE_BASE;

		// Count all published, non-password-protected posts + pages.
		$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = %s AND post_type IN ('post','page') AND post_password = ''",
				'publish'
			)
		);

		// Count posts with a stored embedding.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$indexed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Detect stale embeddings by comparing checksums.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored_rows = $wpdb->get_results( "SELECT post_id, checksum, model FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$stale    = 0;
		$outdated = 0;

		foreach ( $stored_rows as $row ) {
			// Made by an older model: needs re-embedding regardless of content.
			if ( self::EMBEDDING_MODEL !== $row->model ) {
				$outdated++;
				$stale++;
				continue;
			}

			$post = get_post( (int) $row->post_id );

			if ( ! $post ) {
				continue;
			}

			$instance    = new self();
			$embed_text  = $instance->build_embed_text( (int) $row->post_id );

			if ( is_wp_error( $embed_text ) ) {
				continue;
			}

			if ( md5( $embed_text ) !== $row->checksum ) {
				$stale++;
			}
		}

		$stats = [
			'total_posts' => $total,
			'indexed'     => $indexed,
			'stale'       => $stale,
			'outdated'    => $outdated,
			'missing'     => max( 0, $total - $indexed ),
		];

		set_transient( 'arcio_vector_stats', $stats, 5 * MINUTE_IN_SECONDS );

		return $stats;
	}

	/**
	 * Bulk-index all published posts and pages.
	 *
	 * Intended for use via the admin UI or WP-CLI. Processes posts in batches
	 * to keep memory usage manageable on large sites.
	 *
	 * @param int $batch_size Number of posts to process per batch (default 50).
	 * @return void
	 */
	public static function reindex_all( int $batch_size = 50 ): void {
		// Ensure the embeddings table geometry exists before inserting records.
		self::create_table();

		$instance = new self();
		$page     = 1;

		do {
			$posts = get_posts( [
				'post_type'      => [ 'post', 'page' ],
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => $batch_size,
				'paged'          => $page,
				'fields'         => 'ids',
			] );

			foreach ( $posts as $post_id ) {
				$instance->store_embedding( (int) $post_id );
			}

			$page++;
		} while ( count( $posts ) === $batch_size );
	}
}
