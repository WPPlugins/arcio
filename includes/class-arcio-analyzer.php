<?php
/**
 * Two-pass internal link analyzer.
 *
 * Pass 1 — Opportunity detection: reads the source post in isolation and
 *           identifies phrases that would benefit from a link, along with a
 *           description of what the ideal target post should cover.
 *
 * Pass 2 — Target selection: for each opportunity, fetches semantically
 *           relevant candidates from the post index and asks the LLM to
 *           choose the best match. The LLM receives:
 *             - the source post's own index summary (reader context)
 *             - the full paragraph containing the anchor text
 *             - candidate posts with summary, topics, and questions_answered
 *           Confidence is blended: LLM score (60%) + structural keyword
 *           overlap score (40%) for reliable threshold filtering.
 *
 * If no posts have been indexed yet, analysis is blocked and a WP_Error
 * directs the user to the Post Index page first.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

class Arcio_Analyzer {

	private Arcio_Relay_Client $openrouter;
	private string $model;
	private int    $max_suggestions;
	private float  $confidence_threshold;

	public function __construct( Arcio_Relay_Client $openrouter ) {
		$this->openrouter           = $openrouter;
		$this->model                = 'gemini-2.5-flash-lite'; // Fixed on managed relay.
		$this->max_suggestions      = (int)   get_option( 'arcio_max_suggestions', 5 );
		$this->confidence_threshold = (float) get_option( 'arcio_confidence_threshold', 0.7 );
	}

	// -----------------------------------------------------------------------
	// Public entry point
	// -----------------------------------------------------------------------

	/**
	 * Run the two-pass analysis for a post and return validated suggestions.
	 *
	 * @param int $post_id
	 * @return array|WP_Error
	 */
	public function analyze_post( int $post_id ): array|WP_Error {
		Arcio_Logger::log( "Starting Analysis for Post ID: {$post_id}" );

		$post = get_post( $post_id );

		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'arcio' ) );
		}

		if ( 'publish' !== $post->post_status ) {
			return new WP_Error( 'post_not_published', __( 'Post is not published.', 'arcio' ) );
		}

		// Gate on index coverage — refuse to guess from titles alone.
		$indexer     = new Arcio_Indexer();
		$indexed_ids = array_diff( $indexer->get_all_indexed_post_ids(), [ $post_id ] );

		if ( empty( $indexed_ids ) ) {
			$all_indexed = $indexer->get_all_indexed_post_ids();

			if ( empty( $all_indexed ) ) {
				$message = __( 'No posts have been indexed yet. Please go to Arcio → Post Index and index your content before running analysis.', 'arcio' );
			} else {
				$message = __( 'This is the only indexed post on your site. Analysis needs at least one other indexed post to suggest link targets. Process or index more posts first.', 'arcio' );
			}

			return new WP_Error( 'no_index', $message );
		}

		// Fetch the source post's own index entry for reader context in Pass 2.
		$source_index = $indexer->get_index_entry( $post_id );

		// Prepare source content: strip shortcodes, remove existing links.
		$content = strip_shortcodes( $post->post_content );
		$content = preg_replace( '/<a\s[^>]*href[^>]*>(.*?)<\/a>/is', '$1', $content );

		// ── Pass 1: identify linking opportunities ────────────────────────
		$opportunities = $this->pass1_find_opportunities( $content, $post_id );

		if ( is_wp_error( $opportunities ) ) {
			Arcio_Logger::log( "Pass 1 Failed for Post ID: {$post_id}", $opportunities->get_error_message() );
			return $opportunities;
		}

		Arcio_Logger::log( "Pass 1 Completed for Post ID: {$post_id}", "Found " . count( $opportunities ) . " opportunities." );

		if ( empty( $opportunities ) ) {
			return [
				'suggestions' => [],
				'notice'      => __(
					'Analysis complete but no linking opportunities found. This can happen with very short posts or posts that don\'t reference topics covered elsewhere on your site.', 'arcio'
				),
			];
		}

		// Enrich each opportunity with its full paragraph context before Pass 2.
		foreach ( $opportunities as &$opportunity ) {
			$opportunity['paragraph_context'] = $this->extract_paragraph_context(
				$content,
				$opportunity['anchor_text']
			);
		}
		unset( $opportunity );

		// ── Pass 2: select best target for each opportunity ───────────────
		$suggestions  = [];
		$seen_anchors = [];

		foreach ( $opportunities as $opportunity ) {
			$anchor = $opportunity['anchor_text'];

			if ( isset( $seen_anchors[ $anchor ] ) ) {
				continue;
			}

			$result = $this->pass2_select_target( $opportunity, $post_id, $source_index );

			if ( $result !== null ) {
				$linker   = new Arcio_Linker();
				$is_valid = $linker->verify_insertion_guardrails( $post->post_content, $result['anchor_text'], $result['target_url'] );

				if ( is_wp_error( $is_valid ) ) {
					Arcio_Logger::log( "Pass 2 Dropped Suggestion: {$result['anchor_text']}", $is_valid->get_error_message() );
					continue;
				}

				$seen_anchors[ $anchor ] = true;
				$suggestions[]           = $result;
			}

			if ( count( $suggestions ) >= $this->max_suggestions ) {
				break;
			}
		}

		Arcio_Logger::log( "Pass 2 Completed for Post ID: {$post_id}", "Selected " . count( $suggestions ) . " suggestions." );

		$result = [ 'suggestions' => $suggestions ];

		if ( empty( $suggestions ) && ! empty( $opportunities ) ) {
			$result['notice'] = __(
				'Found linking opportunities but no indexed posts matched with sufficient confidence. This improves as more posts are indexed.', 'arcio'
			);
		}

		return $result;
	}

	/**
	 * Persist suggestions to the database.
	 *
	 * @param array  $suggestions
	 * @param int    $source_post_id
	 * @param string $model
	 * @return int Number of rows inserted.
	 */
	public function save_suggestions( array $suggestions, int $source_post_id, string $model ): int {
		global $wpdb;

		$table = $wpdb->prefix . 'arcio_suggestions';
		$count = 0;

		foreach ( $suggestions as $suggestion ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$existing = $wpdb->get_var(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE source_post_id = %d AND target_post_id = %d AND anchor_text = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$source_post_id,
					$suggestion['target_post_id'],
					$suggestion['anchor_text']
				)
			);
			if ( $existing ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$result = $wpdb->insert(
				$table,
				[
					'source_post_id'  => $source_post_id,
					'target_post_id'  => $suggestion['target_post_id'],
					'anchor_text'     => $suggestion['anchor_text'],
					'context_before'  => $suggestion['context_before'] ?? '',
					'context_after'   => $suggestion['context_after']  ?? '',
					'paragraph_index' => $suggestion['paragraph_index'] ?? 0,
					'confidence'      => $suggestion['confidence'],
					'status'          => 'pending',
					'model_used'      => $model,
					'reason'          => $suggestion['reason'] ?? '',
				],
				[ '%d', '%d', '%s', '%s', '%s', '%d', '%f', '%s', '%s', '%s' ]
			);

			if ( false !== $result ) {
				$count++;
			}
		}

		return $count;
	}

	// -----------------------------------------------------------------------
	// Pass 1 — Opportunity detection
	// -----------------------------------------------------------------------

	/**
	 * Send the source post to the LLM and identify linking opportunity phrases.
	 * No target posts are referenced in this pass.
	 *
	 * @param string $content
	 * @param int    $source_post_id
	 * @return array|WP_Error
	 */
	private function pass1_find_opportunities( string $content, int $source_post_id ): array|WP_Error {
		$max = $this->max_suggestions;

		$system = "You are an SEO specialist analyzing a blog post to identify internal linking opportunities.\n\n"
			. "Your task: read the source post carefully and identify specific phrases where a contextual internal link would genuinely help the reader. For each phrase, describe in detail what the ideal linked post should cover — think about what information the reader would naturally want to explore further at that exact moment in the text.\n\n"
			. "Respond ONLY with a valid JSON array. No explanation, no markdown code blocks, just the raw JSON.\n\n"
			. "Format:\n"
			. "[\n"
			. "  {\n"
			. "    \"anchor_text\": \"exact phrase from the source post\",\n"
			. "    \"topic_needed\": \"detailed description of what the target post should specifically cover to serve the reader at this point in the article\",\n"
			. "    \"paragraph_index\": 2,\n"
			. "    \"context_before\": \"up to 60 chars of text immediately before anchor\",\n"
			. "    \"context_after\": \"up to 60 chars of text immediately after anchor\"\n"
			. "  }\n"
			. "]\n\n"
			. "Rules:\n"
			. "- anchor_text MUST be an exact substring of the source post content (case-sensitive)\n"
			. "- topic_needed must be specific and actionable — describe the ideal target post in detail, not just a category name\n"
			. "- Maximum {$max} opportunities\n"
			. "- Prefer natural anchor text of 2-6 words\n"
			. "- Strongly prefer phrases that introduce a concept for the first time in the post — first mentions are the highest-value link placement\n"
			. "- Do not suggest phrases that are already hyperlinks in the source post\n"
			. "- Prioritise phrases where a link would provide the most value to the reader\n"
			. "- If no genuinely good opportunities exist, return an empty array: []\n"
			. '- Return ONLY the JSON array, nothing else';

		$user = "SOURCE POST ID: {$source_post_id}\n\nSOURCE POST CONTENT:\n{$content}";

		$messages = [
			[ 'role' => 'system', 'content' => $system ],
			[ 'role' => 'user',   'content' => $user ],
		];

		$response = $this->openrouter->chat_completion( $messages, $this->model, 1000 );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$json = $response['choices'][0]['message']['content'] ?? '';

		return $this->parse_opportunities_json( $json );
	}

	/**
	 * Parse and lightly validate the Pass-1 JSON response.
	 *
	 * @param string $json
	 * @return array
	 */
	private function parse_opportunities_json( string $json ): array {
		$json  = trim( $json );
		$items = json_decode( $json, true );

		if ( ! is_array( $items ) ) {
			if ( preg_match( '/\[.*\]/s', $json, $matches ) ) {
				$items = json_decode( $matches[0], true );
			}
		}

		if ( ! is_array( $items ) ) {
			return [];
		}

		$valid = [];

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			if ( empty( $item['anchor_text'] ) || ! is_string( $item['anchor_text'] ) ) {
				continue;
			}

			if ( empty( $item['topic_needed'] ) ) {
				continue;
			}

			$valid[] = [
				'anchor_text'     => $item['anchor_text'],
				'topic_needed'    => sanitize_text_field( (string) $item['topic_needed'] ),
				'paragraph_index' => max( 0, (int) ( $item['paragraph_index'] ?? 0 ) ),
				'context_before'  => substr( (string) ( $item['context_before'] ?? '' ), 0, 60 ),
				'context_after'   => substr( (string) ( $item['context_after']  ?? '' ), 0, 60 ),
			];
		}

		return $valid;
	}

	// -----------------------------------------------------------------------
	// Pass 2 — Target selection
	// -----------------------------------------------------------------------

	/**
	 * Select the best target post for one linking opportunity.
	 *
	 * The LLM receives:
	 *   - the source post's index summary (reader context)
	 *   - the full paragraph containing the anchor text
	 *   - up to 15 candidate posts with summary, topics, and questions_answered
	 *
	 * Confidence is blended: LLM score (60%) + structural keyword overlap (40%).
	 *
	 * @param array       $opportunity    Single item from parse_opportunities_json() + paragraph_context.
	 * @param int         $source_post_id
	 * @param object|null $source_index   Index entry for the source post (may be null if not yet indexed).
	 * @return array|null
	 */
	private function pass2_select_target( array $opportunity, int $source_post_id, ?object $source_index ): ?array {
		$indexer    = new Arcio_Indexer();
		$candidates = $indexer->get_candidate_posts(
			$opportunity['topic_needed'],
			$source_post_id,
			15
		);

		if ( empty( $candidates ) ) {
			return null;
		}

		// Build candidate blocks including questions_answered.
		$candidate_lines = [];

		foreach ( $candidates as $candidate ) {
			$post = get_post( (int) $candidate->post_id );

			if ( ! $post || 'publish' !== $post->post_status ) {
				continue;
			}

			$title     = get_the_title( $post );
			$url       = get_permalink( $post->ID );
			$topics    = implode( ', ', (array) json_decode( $candidate->topics    ?? '[]', true ) );
			$questions = implode( "\n  - ", (array) json_decode( $candidate->questions_answered ?? '[]', true ) );

			$block  = "{$candidate->post_id} | {$title} | {$url}";
			$block .= "\nSummary: {$candidate->summary}";
			$block .= "\nTopics: {$topics}";

			if ( ! empty( $questions ) ) {
				$block .= "\nQuestions this post answers:\n  - {$questions}";
			}

			$candidate_lines[] = $block;
		}

		if ( empty( $candidate_lines ) ) {
			return null;
		}

		$candidates_text   = implode( "\n\n---\n\n", $candidate_lines );
		$anchor            = $opportunity['anchor_text'];
		$topic             = $opportunity['topic_needed'];
		$paragraph_context = $opportunity['paragraph_context'] ?? '';
		$source_summary    = $source_index ? $source_index->summary : '';

		$system = "You are selecting the single best internal link target for a specific anchor text in a blog post.\n\n"
			. "Your goal is to identify the candidate post whose actual content would be most genuinely useful to a reader who clicks the anchor text in context. You have been provided with:\n"
			. "1. What the SOURCE post is about — so you understand the reader's starting point and knowledge level\n"
			. "2. The full paragraph surrounding the anchor text — so you understand exactly what the reader is thinking about at that moment\n"
			. "3. Candidate posts with summaries, topics, and the specific questions each post answers\n\n"
			. "Title similarity alone is NOT sufficient. The candidate post must substantively address what the reader needs at that moment in the source article.\n\n"
			. "Respond ONLY with a valid JSON object. No explanation, no markdown code blocks.\n\n"
			. "If a good match exists:\n"
			. "{\n"
			. "  \"target_post_id\": 42,\n"
			. "  \"target_url\": \"https://example.com/post/\",\n"
			. "  \"confidence\": 0.91,\n"
			. "  \"reason\": \"A precise explanation of why this post is the right match — reference the specific content in the candidate post that serves the reader's need at this point in the source article\"\n"
			. "}\n\n"
			. "If no candidate genuinely matches:\n"
			. "{\"target_post_id\": null}\n\n"
			. "Rules:\n"
			. "- Only select a post if there is substantive topical alignment between what the reader needs and what the post covers\n"
			. "- confidence must be between 0.0 and 1.0\n"
			. "- reason must explain the specific connection — reference what the candidate post actually covers, not just its title\n"
			. "- Prefer candidates whose \"questions_answered\" directly addresses the reader's implied question at the anchor point\n"
			. '- Return ONLY the JSON object, nothing else';

		$user_parts = [];

		if ( ! empty( $source_summary ) ) {
			$user_parts[] = "SOURCE POST CONTEXT (what the reader is currently reading about):\n{$source_summary}";
		}

		$user_parts[] = "ANCHOR TEXT: \"{$anchor}\"";
		$user_parts[] = "TOPIC NEEDED: \"{$topic}\"";

		if ( ! empty( $paragraph_context ) ) {
			$user_parts[] = "FULL PARAGRAPH CONTAINING ANCHOR:\n{$paragraph_context}";
		}

		$user_parts[] = "CANDIDATE POSTS:\n\n{$candidates_text}";

		$user = implode( "\n\n", $user_parts );

		$messages = [
			[ 'role' => 'system', 'content' => $system ],
			[ 'role' => 'user',   'content' => $user ],
		];

		$response = $this->openrouter->chat_completion( $messages, $this->model, 500 );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$json = $response['choices'][0]['message']['content'] ?? '';

		return $this->parse_target_selection( $json, $opportunity, $candidates );
	}

	/**
	 * Parse and validate the Pass-2 JSON response, then apply structural
	 * confidence blending before threshold filtering.
	 *
	 * @param string   $json
	 * @param array    $opportunity The opportunity that triggered this pass.
	 * @param object[] $candidates  The candidate rows from the index (for structural scoring).
	 * @return array|null
	 */
	private function parse_target_selection( string $json, array $opportunity, array $candidates ): ?array {
		$json = trim( $json );
		$data = json_decode( $json, true );

		if ( ! is_array( $data ) ) {
			if ( preg_match( '/\{.*\}/s', $json, $matches ) ) {
				$data = json_decode( $matches[0], true );
			}
		}

		if ( ! is_array( $data ) || empty( $data['target_post_id'] ) ) {
			return null;
		}

		$target_post_id = (int) $data['target_post_id'];

		if ( $target_post_id <= 0 ) {
			return null;
		}

		// Verify the target post still exists and is published.
		$target_post = get_post( $target_post_id );

		if ( ! $target_post || 'publish' !== $target_post->post_status ) {
			return null;
		}

		// Ignore any LLM-supplied URL entirely — the site's own permalink is
		// authoritative (a prefix check on home_url() could be defeated by
		// lookalike hosts such as example.com.attacker.tld).
		$target_url = get_permalink( $target_post_id );

		$llm_confidence = isset( $data['confidence'] ) ? (float) $data['confidence'] : 0.0;
		$llm_confidence = max( 0.0, min( 1.0, $llm_confidence ) );

		// Find the target's index entry from the candidates array (no extra DB query).
		$target_index = null;

		foreach ( $candidates as $candidate ) {
			if ( (int) $candidate->post_id === $target_post_id ) {
				$target_index = $candidate;
				break;
			}
		}

		// Compute structural keyword overlap score (40% weight).
		$structural_score = $target_index
			? $this->compute_structural_score( $opportunity['topic_needed'], $target_index )
			: 0.5; // Neutral fallback if index entry not found in candidates.

		// Blended confidence: LLM 60%, structural 40%.
		$blended_confidence = round( ( $llm_confidence * 0.6 ) + ( $structural_score * 0.4 ), 4 );

		if ( $blended_confidence < $this->confidence_threshold ) {
			return null;
		}

		return [
			'anchor_text'     => sanitize_text_field( $opportunity['anchor_text'] ),
			'target_post_id'  => $target_post_id,
			'target_url'      => $target_url,
			'paragraph_index' => (int) ( $opportunity['paragraph_index'] ?? 0 ),
			'context_before'  => sanitize_text_field( $opportunity['context_before'] ?? '' ),
			'context_after'   => sanitize_text_field( $opportunity['context_after']  ?? '' ),
			'confidence'      => $blended_confidence,
			'reason'          => sanitize_text_field( $data['reason'] ?? '' ),
		];
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	/**
	 * Extract the full paragraph surrounding an anchor text from post content.
	 *
	 * Strips HTML tags, then walks outward from the anchor position to find
	 * natural paragraph boundaries. Falls back to a 600-char window if no
	 * paragraph break is found nearby.
	 *
	 * @param string $content     Raw post content (may contain HTML).
	 * @param string $anchor_text Exact anchor phrase to locate.
	 * @return string Plain-text paragraph, or the anchor alone on failure.
	 */
	private function extract_paragraph_context( string $content, string $anchor_text ): string {
		$pos = stripos( $content, $anchor_text );

		if ( false === $pos ) {
			return $anchor_text;
		}

		// Grab a generous window then strip HTML.
		$window_start = max( 0, $pos - 800 );
		$window_end   = min( strlen( $content ), $pos + strlen( $anchor_text ) + 800 );
		$window       = substr( $content, $window_start, $window_end - $window_start );
		$plain        = wp_strip_all_tags( $window );
		$plain        = trim( preg_replace( '/[ \t]+/', ' ', $plain ) );

		// Find anchor in the plain-text window (position may shift after tag stripping).
		$plain_pos = stripos( $plain, $anchor_text );

		if ( false === $plain_pos ) {
			// Anchor shifted due to stripped tags — return the full plain-text window.
			return $plain;
		}

		$before_anchor = substr( $plain, 0, $plain_pos );
		$after_anchor  = substr( $plain, $plain_pos + strlen( $anchor_text ) );

		// Walk back to paragraph start (double newline or start of string).
		$para_start_pos = strrpos( $before_anchor, "\n\n" );
		$start          = ( false !== $para_start_pos ) ? $para_start_pos + 2 : 0;

		// Walk forward to paragraph end (double newline or end of string).
		$para_end_pos = strpos( $after_anchor, "\n\n" );
		$end_length   = ( false !== $para_end_pos ) ? $para_end_pos : strlen( $after_anchor );

		$paragraph = substr( $before_anchor, $start )
			. $anchor_text
			. substr( $after_anchor, 0, $end_length );

		return trim( $paragraph );
	}

	/**
	 * Compute a structural confidence score based on keyword overlap between
	 * the opportunity's topic_needed and a candidate's index fields.
	 *
	 * Fields are weighted by specificity:
	 *   topics           → weight 3  (most direct topical signal)
	 *   questions_answered → weight 2.5 (direct answer signal)
	 *   summary          → weight 2  (general content signal)
	 *   key_entities     → weight 1  (entity presence, lower signal)
	 *
	 * @param string $topic_needed   The topic description from Pass 1.
	 * @param object $index_entry    A row from wp_arcio_post_index.
	 * @return float Score between 0.0 and 1.0.
	 */
	private function compute_structural_score( string $topic_needed, object $index_entry ): float {
		$indexer = new Arcio_Indexer();
		$terms   = $indexer->extract_search_terms( $topic_needed );

		if ( empty( $terms ) ) {
			return 0.5;
		}

		$topics_text    = strtolower( $index_entry->topics             ?? '' );
		$questions_text = strtolower( $index_entry->questions_answered ?? '' );
		$summary_text   = strtolower( $index_entry->summary            ?? '' );
		$entities_text  = strtolower( $index_entry->key_entities       ?? '' );

		$score_sum  = 0.0;
		$max_weight = 3.0; // Max weight per term.

		foreach ( $terms as $term ) {
			$weight = 0.0;

			if ( strpos( $topics_text,    $term ) !== false ) $weight = max( $weight, 3.0 );
			if ( strpos( $questions_text, $term ) !== false ) $weight = max( $weight, 2.5 );
			if ( strpos( $summary_text,   $term ) !== false ) $weight = max( $weight, 2.0 );
			if ( strpos( $entities_text,  $term ) !== false ) $weight = max( $weight, 1.0 );

			$score_sum += $weight;
		}

		$max_possible = count( $terms ) * $max_weight;

		return $max_possible > 0 ? min( 1.0, $score_sum / $max_possible ) : 0.5;
	}
}
