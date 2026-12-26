<?php
/**
 * Post indexer for the Arcio plugin.
 *
 * Sends full post content to the LLM and stores a structured semantic
 * summary in wp_arcio_post_index, used by the two-pass analyzer
 * to find topically relevant link targets.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

class Arcio_Indexer {

	private Arcio_Relay_Client $openrouter;
	private string $model;
	private string $table;

	public function __construct() {
		global $wpdb;

		$this->openrouter = Arcio_Relay_Client::get_instance();
		// Model is fixed to Gemini 2.5 Flash Lite on the relay; stored option ignored.
		$this->model      = 'gemini-2.5-flash-lite';
		$this->table      = $wpdb->prefix . 'arcio_post_index';
	}

	// -----------------------------------------------------------------------
	// Public API
	// -----------------------------------------------------------------------

	/** Only user-enabled public content can be sent for indexing or analysis. */
	public static function is_eligible( ?WP_Post $post ): bool {
		return $post && 'publish' === $post->post_status && '' === $post->post_password
			&& in_array( $post->post_type, arcio_get_post_types(), true );
	}

	/** Prepare a summary only. Indexing is separate from metered analysis. */
	public function index_post( int $post_id ): true|WP_Error {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'arcio' ) );
		}

		if ( ! $post_id || ! self::is_eligible( $post ) ) {
			return new WP_Error( 'not_published', __( 'Post is not published.', 'arcio' ) );
		}

		// Prepare plain-text content for the LLM (strip blocks, shortcodes, HTML).
		$content = strip_shortcodes( $post->post_content );
		$content = wp_strip_all_tags( $content );
		$content = trim( preg_replace( '/\s+/', ' ', $content ) );

		// Cap at ~4 000 words to stay within typical context limits.
		$words = explode( ' ', $content );
		if ( count( $words ) > 4000 ) {
			$content = implode( ' ', array_slice( $words, 0, 4000 ) );
		}

		$title = get_the_title( $post );
		Arcio_Logger::log(
			"Indexer: Processing post $post_id",
			sprintf( 'Model: %s | Content length: %s words', $this->model, count( $words ) )
		);

		$messages = $this->build_index_prompt( $content, $title );
		$response = $this->openrouter->chat_completion( $messages, $this->model, 900 );

		if ( is_wp_error( $response ) ) {
			Arcio_Logger::log(
				"Indexer: FAILED post $post_id",
				sprintf( 'Error: [%s] %s', $response->get_error_code(), $response->get_error_message() )
			);
			return $response;
		}

		$json = $response['choices'][0]['message']['content'] ?? '';
		$data = $this->parse_index_response( $json );

		if ( is_wp_error( $data ) ) {
			Arcio_Logger::log(
				"Indexer: Parse FAILED post $post_id",
				$data->get_error_message()
			);
			return $data;
		}

		$topic_count    = count( (array) json_decode( $data['topics'] ?? '[]', true ) );
		$entity_count   = count( (array) json_decode( $data['key_entities'] ?? '[]', true ) );
		$question_count = count( (array) json_decode( $data['questions_answered'] ?? '[]', true ) );
		Arcio_Logger::log(
			"Indexer: SUCCESS post $post_id",
			sprintf( 'Topics: %d | Entities: %d | Questions: %d', $topic_count, $entity_count, $question_count )
		);

		return $this->save_index_entry( $post_id, $data, $post->post_modified );
	}

	/**
	 * Return index coverage stats across all configured post types.
	 *
	 * @return array{ total: int, indexed: int, stale: int, not_indexed: int }
	 */
	public function get_index_stats(): array {
		global $wpdb;

		$all_ids = $this->get_all_published_ids();
		$total   = count( $all_ids );

		if ( empty( $all_ids ) ) {
			return [ 'total' => 0, 'indexed' => 0, 'stale' => 0, 'not_indexed' => 0 ];
		}

		$placeholders = implode( ',', array_fill( 0, count( $all_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				"SELECT pi.post_id, pi.post_modified AS indexed_modified, p.post_modified AS live_modified FROM `{$this->table}` pi INNER JOIN `{$wpdb->posts}` p ON p.ID = pi.post_id WHERE pi.post_id IN ({$placeholders})",
				$all_ids
			)
		);
		$indexed = 0;
		$stale   = 0;

		foreach ( $rows as $row ) {
			if ( $row->indexed_modified < $row->live_modified ) {
				$stale++;
			} else {
				$indexed++;
			}
		}

		return [
			'total'       => $total,
			'indexed'     => $indexed,
			'stale'       => $stale,
			'not_indexed' => $total - $indexed - $stale,
		];
	}

	/**
	 * Return up to $limit post IDs that need indexing (unindexed first, then stale).
	 *
	 * @param int $limit
	 * @return int[]
	 */
	public function get_posts_needing_index( int $limit = 10 ): array {
		global $wpdb;

		$all_ids = $this->get_all_published_ids();
		if ( empty( $all_ids ) ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $all_ids ), '%d' ) );

		// IDs with a fresh (non-stale) index entry.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$fresh_ids = array_map( 'intval', (array) $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				"SELECT pi.post_id FROM `{$this->table}` pi INNER JOIN `{$wpdb->posts}` p ON p.ID = pi.post_id WHERE pi.post_id IN ({$placeholders}) AND pi.post_modified >= p.post_modified",
				$all_ids
			)
		) );
		$needs_index = array_values( array_diff( $all_ids, $fresh_ids ) );

		if ( $limit > 0 ) {
			$needs_index = array_slice( $needs_index, 0, $limit );
		}

		return $needs_index;
	}

	/**
	 * Return true if a post needs indexing — either because it has never been
	 * indexed, or because the post was modified after the last index run.
	 *
	 * @param int $post_id
	 * @return bool
	 */
	public function post_needs_index( int $post_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$fresh = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT pi.post_id FROM `{$this->table}` pi INNER JOIN `{$wpdb->posts}` p ON p.ID = pi.post_id WHERE pi.post_id = %d AND pi.post_modified >= p.post_modified",
				$post_id
			)
		);
		return $fresh === null;
	}

	/**
	 * Return the full index row for a specific post, or null if not indexed.
	 *
	 * @param int $post_id
	 * @return object|null
	 */
	public function get_index_entry( int $post_id ): ?object {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT * FROM `{$this->table}` WHERE post_id = %d", $post_id )
		) ?: null;
	}
	/**
	 * Return all indexed post IDs (fresh or stale).
	 *
	 * @return int[]
	 */
	public function get_all_indexed_post_ids(): array {
		global $wpdb;
		$types = arcio_get_post_types();
		if ( ! $types ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live index membership can change during an analysis.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT i.post_id FROM {$wpdb->prefix}arcio_post_index i JOIN {$wpdb->posts} p ON p.ID = i.post_id
			WHERE p.post_status = %s AND p.post_password = '' AND p.post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ")",
			array_merge( [ 'publish' ], $types )
		) ) );
	}

	/** A single check without loading the entire site index. */
	public function has_target( int $source_id ): bool {
		global $wpdb;
		$types = arcio_get_post_types();
		if ( ! $types ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live index membership can change during an analysis.
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM {$wpdb->prefix}arcio_post_index i JOIN {$wpdb->posts} p ON p.ID = i.post_id
			WHERE i.post_id <> %d AND p.post_status = %s AND p.post_password = '' AND p.post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") LIMIT 1",
			array_merge( [ $source_id, 'publish' ], $types )
		) );
	}

	/**
	 * Find candidate posts from the index whose content is topically related
	 * to $topic_needed, excluding $exclude_post_id.
	 *
	 * Uses keyword matching across summary, topics and key_entities columns.
	 *
	 * @param string $topic_needed   Description of the topic the target post should cover.
	 * @param int    $exclude_post_id Source post ID to exclude.
	 * @param int    $limit          Max candidates to return.
	 * @return object[]
	 */
	public function get_candidate_posts( string $topic_needed, int $exclude_post_id, int $limit = 15 ): array {
		global $wpdb;

		$terms = $this->extract_search_terms( $topic_needed );
		$types = arcio_get_post_types();
		if ( ! $types ) {
			return [];
		}
		$format = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$select = "SELECT i.* FROM {$this->table} i JOIN {$wpdb->posts} p ON p.ID = i.post_id
			WHERE i.post_id <> %d AND p.post_status = 'publish' AND p.post_password = '' AND p.post_type IN ($format)";

		if ( empty( $terms ) ) {
			// No meaningful terms — fall back to returning all indexed posts.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (array) $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->prepare( "$select LIMIT %d", array_merge( [ $exclude_post_id ], $types, [ $limit ] ) )
			);
		}
		// Build OR conditions across all three searchable columns.
		$conditions = [];
		$args       = [];

		foreach ( $terms as $term ) {
			$like          = '%' . $wpdb->esc_like( $term ) . '%';
			$conditions[]  = '(topics LIKE %s OR summary LIKE %s OR key_entities LIKE %s OR questions_answered LIKE %s)';
			$args[]        = $like;
			$args[]        = $like;
			$args[]        = $like;
			$args[]        = $like;
		}

		$args = array_merge( [ $exclude_post_id ], $types, $args );
		$args[] = $limit;

		$where = implode( ' OR ', $conditions );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return (array) $wpdb->get_results(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"$select AND ({$where}) LIMIT %d",
				$args
			)
		);
	}
	/**
	 * Check whether a post has a fresh (non-stale) index entry.
	 *
	 * @param int $post_id
	 * @return bool
	 */
	public function is_indexed( int $post_id ): bool {
		global $wpdb;

		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		$entry = $this->get_index_entry( $post_id );
		if ( ! $entry ) {
			return false;
		}

		return $entry->post_modified >= $post->post_modified;
	}

	// -----------------------------------------------------------------------
	// Private helpers
	// -----------------------------------------------------------------------

	/**
	 * Build the LLM messages for indexing a post.
	 *
	 * @param string $content Plain-text post content.
	 * @param string $title   Post title.
	 * @return array
	 */
	private function build_index_prompt( string $content, string $title ): array {
		$system = 'You are a content analyst building a semantic index for an internal linking system on a WordPress website.' . "\n\n"
			. 'Your task: analyze the blog post provided and extract structured metadata that will be used to determine when other posts on the site should link to this one. A thorough, accurate analysis directly improves the quality of internal links across the entire site.' . "\n\n"
			. 'Respond ONLY with a valid JSON object. No explanation, no markdown code blocks, just the raw JSON.' . "\n\n"
			. "Format:\n"
			. "{\n"
			. "  \"summary\": \"A 4-5 line description covering: (1) what the post is specifically about and the core problem or question it addresses, (2) who the intended audience is and what level of knowledge they are assumed to have, (3) what the reader will concretely learn or be able to do after reading, (4) the specific approaches, methods, or tools discussed, and (5) any important nuances, caveats, or unique angles this post takes compared to a generic treatment of the topic.\",\n"
			. "  \"topics\": [\"specific topic phrase 1\", \"specific topic phrase 2\", \"...up to 10 total\"],\n"
			. "  \"intent\": \"informational | commercial | navigational\",\n"
			. "  \"key_entities\": [\"ProperNoun1\", \"ToolName2\", \"BrandName3\", \"...\"],\n"
			. "  \"questions_answered\": [\"Specific question this post directly answers?\", \"...up to 5 total\"]\n"
			. "}\n\n"
			. "Rules:\n"
			. '- summary MUST reflect actual post content — be concrete and specific, not generic. Avoid restating the title.' . "\n"
			. '- topics should be 5-10 specific, searchable phrases that capture what this post genuinely covers. Avoid single generic words.' . "\n"
			. '- intent: informational (teaches or explains something), commercial (reviews, compares, or promotes products/services), navigational (helps readers find resources or tools)' . "\n"
			. '- key_entities: proper nouns, named tools, brands, frameworks, specific named concepts that appear in the post' . "\n"
			. '- questions_answered: 3-5 specific questions a reader would type into a search engine that this post directly and substantively answers. Write them as real questions, not topic headings.' . "\n"
			. '- Return ONLY the JSON object, nothing else';

		$user = "POST TITLE: {$title}\n\nPOST CONTENT:\n{$content}";

		return [
			[ 'role' => 'system', 'content' => $system ],
			[ 'role' => 'user',   'content' => $user ],
		];
	}

	/**
	 * Parse and validate the LLM index response.
	 *
	 * @param string $json
	 * @return array|WP_Error
	 */
	private function parse_index_response( string $json ): array|WP_Error {
		$json = trim( $json );
		if ( preg_match( '/^```(?:json)?\s*(.*?)\s*```$/isD', $json, $matches ) ) {
			$json = $matches[1];
		}
		$reply = json_decode( $json );
		if ( ! is_object( $reply ) || ! is_string( $reply->summary ?? null ) ) {
			return new WP_Error( 'parse_failed', __( 'The service did not return a usable summary. Please retry indexing.', 'arcio' ) );
		}

		$data    = (array) $reply;
		$summary = sanitize_textarea_field( $data['summary'] );
		if ( '' === trim( $summary ) || ! is_string( $data['intent'] ?? 'informational' ) ) {
			return new WP_Error( 'arcio_invalid_index', __( 'The summary was incomplete. Please retry indexing.', 'arcio' ) );
		}
		foreach ( [ 'topics', 'key_entities', 'questions_answered' ] as $field ) {
			if ( array_key_exists( $field, $data ) && ( ! is_array( $data[ $field ] ) || array_filter( $data[ $field ], static fn( $item ) => ! is_string( $item ) ) ) ) {
				return new WP_Error( 'arcio_invalid_index', __( 'The summary was incomplete. Please retry indexing.', 'arcio' ) );
			}
		}

		$topics             = array_map( 'sanitize_text_field', (array) ( $data['topics'] ?? [] ) );
		$key_entities       = array_map( 'sanitize_text_field', (array) ( $data['key_entities'] ?? [] ) );
		$questions_answered = array_map( 'sanitize_text_field', (array) ( $data['questions_answered'] ?? [] ) );

		$intent_raw = sanitize_key( $data['intent'] ?? 'informational' );
		$intent     = in_array( $intent_raw, [ 'informational', 'commercial', 'navigational' ], true )
			? $intent_raw
			: 'informational';

		return [
			'summary'            => $summary,
			'topics'             => wp_json_encode( $topics ),
			'intent'             => $intent,
			'key_entities'       => wp_json_encode( $key_entities ),
			'questions_answered' => wp_json_encode( $questions_answered ),
		];
	}

	/**
	 * Upsert an index entry for a post.
	 *
	 * @param int    $post_id
	 * @param array  $data          Parsed index data.
	 * @param string $post_modified The post's post_modified datetime.
	 * @return true|WP_Error
	 */
	private function save_index_entry( int $post_id, array $data, string $post_modified ): true|WP_Error {
		global $wpdb;

		$row = [
			'post_id'            => $post_id,
			'summary'            => $data['summary'],
			'topics'             => $data['topics'],
			'intent'             => $data['intent'],
			'key_entities'       => $data['key_entities'],
			'questions_answered' => $data['questions_answered'],
			'indexed_at'         => current_time( 'mysql' ),
			'post_modified'      => $post_modified,
		];

		$formats = [ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$existing = $wpdb->get_row(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare( "SELECT post_id, post_modified FROM `{$this->table}` WHERE post_id = %d", $post_id )
		);
		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->update(
				$this->table,
				$row,
				[ 'post_id' => $post_id ],
				$formats,
				[ '%d' ]
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->insert( $this->table, $row, $formats );
		}

		if ( false === $result ) {
			return new WP_Error( 'db_error', __( 'Failed to save index entry.', 'arcio' ) );
		}

		if ( ! $existing || $existing->post_modified !== $post_modified ) {
			// A refreshed summary alone must not mark changed content as analyzed.
			delete_post_meta( $post_id, '_arcio_analyzed' );
		}
		return true;
	}

	/**
	 * Return IDs of all published posts of the configured post types.
	 *
	 * @return int[]
	 */
	private function get_all_published_ids(): array {
		$post_types     = arcio_get_post_types();

		$query = new WP_Query( [
			'post_status'    => 'publish',
			'has_password'   => false,
			'post_type'      => $post_types,
			'posts_per_page' => -1,
			'fields'         => 'ids',
		] );

		return array_map( 'intval', $query->posts );
	}

	/**
	 * Extract meaningful search terms from a topic description string.
	 *
	 * Strips common stop words and short tokens.
	 *
	 * @param string $text
	 * @return string[]
	 */
	public function extract_search_terms( string $text ): array {
		static $stop_words = [
			'the', 'a', 'an', 'and', 'or', 'but', 'in', 'on', 'at', 'to', 'for',
			'of', 'with', 'is', 'are', 'was', 'be', 'by', 'how', 'what', 'why',
			'when', 'where', 'that', 'this', 'it', 'its', 'from', 'as', 'about',
			'into', 'through', 'during', 'before', 'after', 'above', 'below',
			'between', 'should', 'would', 'could', 'which', 'their', 'there',
			'than', 'then', 'they', 'will', 'have', 'has', 'had', 'not', 'also',
		];

		$words = preg_split( '/[\s\-_,\.]+/', strtolower( $text ) );
		$terms = [];

		foreach ( $words as $word ) {
			$word = preg_replace( '/[^a-z0-9]/', '', $word );
			if ( strlen( $word ) > 3 && ! in_array( $word, $stop_words, true ) ) {
				$terms[] = $word;
			}
		}

		return array_values( array_unique( $terms ) );
	}
}
