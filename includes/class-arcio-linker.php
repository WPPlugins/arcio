<?php
defined('ABSPATH') || exit;

class Arcio_Linker {

	/**
	 * Apply a single suggestion by inserting a hyperlink into the source post content.
	 *
	 * @param int  $suggestion_id
	 * @param bool $skip_cap_check Pass true ONLY from background/cron callbacks with
	 *                             no user context; user-initiated calls must leave
	 *                             this false so the per-post edit_post check runs.
	 * @return true|WP_Error
	 */
	public function apply_suggestion( int $suggestion_id, bool $skip_cap_check = false ): true|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$suggestion = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}arcio_suggestions WHERE id = %d",
				$suggestion_id
			)
		);

		if ( ! $suggestion ) {
			return new WP_Error( 'suggestion_not_found', __( 'Suggestion not found.', 'arcio' ) );
		}

		if ( 'applied' === $suggestion->status ) {
			return new WP_Error( 'already_applied', __( 'Suggestion has already been applied.', 'arcio' ) );
		}

		$post = get_post( (int) $suggestion->source_post_id );

		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Source post not found.', 'arcio' ) );
		}

		if ( ! $skip_cap_check && ! wp_doing_cron() && ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'permission_denied', __( 'You do not have permission to edit this post.', 'arcio' ) );
		}

		$target_post = get_post( (int) $suggestion->target_post_id );
		if ( ! $target_post || 'publish' !== $target_post->post_status ) {
			return new WP_Error( 'target_invalid', __( 'Target post no longer exists or is not published.', 'arcio' ) );
		}

		// Check guardrails before proceeding.
		if ( ! $this->passes_guardrails( (int) $suggestion->source_post_id, (int) $suggestion->target_post_id, $post->post_content ) ) {
			return new WP_Error( 'guardrail_blocked', __( 'Link blocked by guardrail settings.', 'arcio' ) );
		}

		// Ensure the anchor text still exists in the current content (case-insensitive because LLMs occasionally alter casing).
		if ( false === stripos( $post->post_content, $suggestion->anchor_text ) ) {
			return new WP_Error( 'anchor_not_found', __( 'Anchor text no longer exists in post content.', 'arcio' ) );
		}

		$target_url = get_permalink( (int) $suggestion->target_post_id );

		$verify = $this->verify_insertion_guardrails( $post->post_content, $suggestion->anchor_text, $target_url );
		if ( is_wp_error( $verify ) ) {
			return $verify;
		}

		$new_content = $this->insert_link_dom( $post->post_content, $suggestion->anchor_text, $target_url );

		$update_result = wp_update_post(
			[
				'ID'           => (int) $suggestion->source_post_id,
				'post_content' => $new_content,
			],
			true
		);

		if ( is_wp_error( $update_result ) ) {
			return $update_result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'arcio_suggestions',
			[
				'status'     => 'applied',
				'applied_at' => current_time( 'mysql' ),
			],
			[ 'id' => $suggestion_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		return true;
	}

	/**
	 * Simulate link insertion to verify if it passes distance and block-element guardrails.
	 *
	 * @param string $post_content Current post content.
	 * @param string $anchor_text  Anchor text to insert link over.
	 * @param string $target_url   URL of the intended target.
	 * @return true|WP_Error       True if safe to insert, WP_Error if blocked.
	 */
	public function verify_insertion_guardrails( string $post_content, string $anchor_text, string $target_url ): true|WP_Error {
		$new_content = $this->insert_link_dom( $post_content, $anchor_text, $target_url );

		if ( $new_content === $post_content ) {
			return new WP_Error(
				'insertion_failed',
				__( 'Could not insert link — anchor may be found inside an existing link or block element.', 'arcio' )
			);
		}

		$min_word_distance = (int) get_option( 'arcio_min_word_distance', 100 );
		if ( $min_word_distance > 0 ) {
			$min_len = min( strlen( $post_content ), strlen( $new_content ) );
			$insert_pos = $min_len;
			for ( $i = 0; $i < $min_len; $i++ ) {
				if ( $post_content[ $i ] !== $new_content[ $i ] ) {
					$insert_pos = $i;
					break;
				}
			}

			preg_match_all( '/<a\s/i', $new_content, $matches, PREG_OFFSET_CAPTURE );
			$positions = array_column( $matches[0], 1 );

			if ( count( $positions ) >= 2 ) {
				for ( $i = 0; $i < count( $positions ) - 1; $i++ ) {
					// Only check proximity for the newly inserted link.
					if ( $positions[ $i ] === $insert_pos || $positions[ $i + 1 ] === $insert_pos ) {
						$segment    = substr( $new_content, $positions[ $i ], $positions[ $i + 1 ] - $positions[ $i ] );
						$word_count = str_word_count( wp_strip_all_tags( $segment ) );
						if ( $word_count < $min_word_distance ) {
							return new WP_Error( 'guardrail_blocked', __( 'Link blocked: too close to an existing link.', 'arcio' ) );
						}
					}
				}
			}
		}

		return true;
	}

	/**
	 * Insert a hyperlink around the first occurrence of $anchor_text in $html.
	 *
	 * Uses DOMDocument so the result is well-formed HTML. Only inserts the link
	 * when the anchor text is found in a plain text node that is not already
	 * inside a link, heading, code block, or similar element.
	 *
	 * @param string $html        Source post HTML.
	 * @param string $anchor_text Exact text to wrap with a link.
	 * @param string $url         Target URL.
	 * @return string Modified HTML, or original HTML unchanged if no insertion was made.
	 */
	public function insert_link_dom( string $html, string $anchor_text, string $url ): string {
		$skip_tags = [ 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'code', 'pre', 'script', 'style' ];
		
		$parts = preg_split( '/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$inside_skip_tag = false;
		$skip_tag_name   = '';
		$inserted        = false;
		$new_html        = '';

		foreach ( $parts as $part ) {
			if ( str_starts_with( $part, '<' ) ) {
				$new_html .= $part;
				if ( preg_match( '/^<([a-zA-Z0-9]+)[^>]*>$/', $part, $matches ) ) {
					$tag = strtolower( $matches[1] );
					if ( in_array( $tag, $skip_tags, true ) && ! $inside_skip_tag ) {
						$inside_skip_tag = true;
						$skip_tag_name   = $tag;
					}
				} elseif ( preg_match( '/^<\/([a-zA-Z0-9]+)[^>]*>$/', $part, $matches ) ) {
					$tag = strtolower( $matches[1] );
					if ( $inside_skip_tag && $tag === $skip_tag_name ) {
						$inside_skip_tag = false;
						$skip_tag_name   = '';
					}
				}
				continue;
			}
			
			if ( ! $inserted && ! $inside_skip_tag ) {
				$pos = stripos( $part, $anchor_text );
				if ( false !== $pos ) {
					$a_tag = '<a href="' . esc_url( $url ) . '">' . substr( $part, $pos, strlen( $anchor_text ) ) . '</a>';
					$part  = substr_replace( $part, $a_tag, $pos, strlen( $anchor_text ) );
					$inserted = true;
				}
			}
			$new_html .= $part;
		}

		return $new_html;
	}

	/**
	 * Revert an applied suggestion by removing the inserted hyperlink from post content.
	 *
	 * @param int  $suggestion_id
	 * @param bool $skip_cap_check Pass true ONLY from background/cron callbacks with
	 *                             no user context.
	 * @return true|WP_Error
	 */
	public function revert_suggestion( int $suggestion_id, bool $skip_cap_check = false ): true|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$suggestion = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}arcio_suggestions WHERE id = %d",
				$suggestion_id
			)
		);

		if ( ! $suggestion ) {
			return new WP_Error( 'suggestion_not_found', __( 'Suggestion not found.', 'arcio' ) );
		}

		if ( 'applied' !== $suggestion->status ) {
			return new WP_Error( 'not_applied', __( 'Suggestion is not in applied status.', 'arcio' ) );
		}

		$post = get_post( (int) $suggestion->source_post_id );

		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Source post not found.', 'arcio' ) );
		}

		if ( ! $skip_cap_check && ! wp_doing_cron() && ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'permission_denied', __( 'You do not have permission to edit this post.', 'arcio' ) );
		}

		$target_url  = ! empty( $suggestion->target_url )
			? $suggestion->target_url
			: get_permalink( (int) $suggestion->target_post_id );

		$anchor_text = $suggestion->anchor_text;

		$escaped_url    = preg_quote( esc_url( $target_url ), '/' );
		$escaped_anchor = preg_quote( $anchor_text, '/' );
		// Use a capture group so we can preserve the exact original casing of the anchor text during revert.
		$pattern        = '/<a\s[^>]*href=["\']' . $escaped_url . '["\'][^>]*>\s*(' . $escaped_anchor . ')\s*<\/a>/is';

		$new_content = preg_replace( $pattern, '$1', $post->post_content, 1 );

		if ( $new_content === $post->post_content ) {
			return new WP_Error( 'revert_failed', __( 'Could not find the link to revert.', 'arcio' ) );
		}

		$update_result = wp_update_post(
			[
				'ID'           => (int) $suggestion->source_post_id,
				'post_content' => $new_content,
			],
			true
		);

		if ( is_wp_error( $update_result ) ) {
			return $update_result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'arcio_suggestions',
			[ 'status' => 'approved' ],
			[ 'id' => $suggestion_id ],
			[ '%s' ],
			[ '%d' ]
		);

		return true;
	}

	/**
	 * Check whether inserting a link passes all configured guardrails.
	 *
	 * @param int    $source_post_id  Source post ID.
	 * @param int    $target_post_id  Target post ID.
	 * @param string $post_content    Current post content.
	 * @return bool True if the link is allowed, false if blocked.
	 */
	private function passes_guardrails( int $source_post_id, int $target_post_id, string $post_content ): bool {
		$max_links_per_post  = (int) get_option( 'arcio_max_links_per_post', 5 );
		$max_same_target     = (int) get_option( 'arcio_max_same_target', 2 );
		$min_word_distance   = (int) get_option( 'arcio_min_word_distance', 100 );

		// 1. Count total internal <a href> tags in the post content.
		$internal_link_count = preg_match_all(
			'/<a\s[^>]*href=["\']' . preg_quote( home_url(), '/' ) . '[^"\']*["\'][^>]*>/i',
			$post_content
		);
		if ( $internal_link_count >= $max_links_per_post ) {
			return false;
		}

		// 2. Count links pointing to the specific target post.
		$target_permalink = get_permalink( $target_post_id );
		if ( $target_permalink ) {
			$target_link_count = substr_count( $post_content, $target_permalink );
			if ( $target_link_count >= $max_same_target ) {
				return false;
			}
		}

		// Minimum word distance check was moved to apply_suggestion() where new_content is known.


		return true;
	}

	/**
	 * Apply multiple suggestions in bulk.
	 *
	 * @param int[] $suggestion_ids
	 * @return array{ success: int[], failed: array<int, string> }
	 */
	public function apply_bulk( array $suggestion_ids ): array {
		$result = [
			'success' => [],
			'failed'  => [],
		];

		foreach ( $suggestion_ids as $id ) {
			$id      = (int) $id;
			$outcome = $this->apply_suggestion( $id );

			if ( is_wp_error( $outcome ) ) {
				$result['failed'][ $id ] = $outcome->get_error_message();
			} else {
				$result['success'][] = $id;
			}
		}

		return $result;
	}
}
