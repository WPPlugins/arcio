<?php
defined('ABSPATH') || exit;

class Arcio_Linker {

	/**
	 * Apply a single suggestion by inserting a hyperlink into the source post content.
	 *
	 * @param int  $suggestion_id
	 * @return true|WP_Error
	 */
	public function apply_suggestion( int $suggestion_id ): true|WP_Error {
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

		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'permission_denied', __( 'You do not have permission to edit this post.', 'arcio' ) );
		}

		if ( 'approved' !== $suggestion->status ) {
			return new WP_Error( 'approval_required', __( 'Approve this suggestion before applying it.', 'arcio' ) );
		}

		$target_post = get_post( (int) $suggestion->target_post_id );
		if ( ! Arcio_Indexer::is_eligible( $post ) ) {
			return new WP_Error( 'source_invalid', __( 'The source post is no longer eligible for linking.', 'arcio' ) );
		}
		if ( ! Arcio_Indexer::is_eligible( $target_post ) || $post->ID === $target_post->ID ) {
			return new WP_Error( 'target_invalid', __( 'Target post no longer exists or is not published.', 'arcio' ) );
		}

		// Check guardrails before proceeding.
		if ( ! $this->passes_guardrails( (int) $suggestion->source_post_id, (int) $suggestion->target_post_id, $post->post_content ) ) {
			return new WP_Error( 'guardrail_blocked', __( 'Link blocked by guardrail settings.', 'arcio' ) );
		}

		// Ensure the anchor text still exists in the current content (case-insensitive because LLMs occasionally alter casing).
		if ( '' === trim( $suggestion->anchor_text ) ) {
			return new WP_Error( 'anchor_not_found', __( 'Anchor text no longer exists in post content.', 'arcio' ) );
		}

		$target_url = get_permalink( (int) $suggestion->target_post_id );

		$verify = $this->verify_insertion_guardrails( $post->post_content, $suggestion->anchor_text, $target_url, (array) $suggestion );
		if ( is_wp_error( $verify ) ) {
			return $verify;
		}

		$new_content = $this->insert_link_dom( $post->post_content, $suggestion->anchor_text, $target_url, (array) $suggestion );

		$update_result = $this->save_link_change( $post, $new_content );

		if ( is_wp_error( $update_result ) ) {
			return $update_result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$changed = $wpdb->update(
			$wpdb->prefix . 'arcio_suggestions',
			[
				'status'     => 'applied',
				'applied_at' => current_time( 'mysql' ),
			],
			[ 'id' => $suggestion_id, 'status' => 'approved' ],
			[ '%s', '%s' ],
			[ '%d', '%s' ]
		);
		if ( 1 !== $changed ) {
			return new WP_Error( 'history_failed', __( 'The post changed but the suggestion history could not be updated. Review the post before trying again.', 'arcio' ) );
		}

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
	public function verify_insertion_guardrails( string $post_content, string $anchor_text, string $target_url, array $context = [] ): true|WP_Error {
		if ( preg_match( $this->link_pattern( $anchor_text, $target_url ), $post_content ) ) {
			return new WP_Error( 'duplicate_link', __( 'This phrase already links to that destination.', 'arcio' ) );
		}
		$new_content = $this->insert_link_dom( $post_content, $anchor_text, $target_url, $context );

		if ( $new_content === $post_content ) {
			return new WP_Error(
				'anchor_not_found',
				__( 'No unambiguous whole phrase remains in editable text. Review the post and analyze it again.', 'arcio' )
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
	 * Only wrap complete phrases in editable text. Never reserialize the rest
	 * of the HTML or Gutenberg comments. Context can resolve repeated phrases.
	 */
	public function insert_link_dom( string $html, string $anchor_text, string $url, array $context = [] ): string {
		$anchor = trim( $anchor_text );
		$href   = esc_url( $url );
		if ( '' === $anchor || '' === $href || str_contains( $anchor, '<' ) ) {
			return $html;
		}

		$word    = '[\p{L}\p{M}\p{N}_]';
		$pattern = '~' . ( preg_match( '~^' . $word . '~u', $anchor ) ? '(?<!' . $word . ')' : '' )
			. preg_quote( $anchor, '~' )
			. ( preg_match( '~' . $word . '$~u', $anchor ) ? '(?!' . $word . ')' : '' ) . '~iu';
		$blocked = [ 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'code', 'pre', 'script', 'style', 'textarea', 'button', 'select', 'svg', 'math', 'template', 'noscript' ];
		$parts   = wp_html_split( $html );
		$stack   = [];
		$hits    = [];
		$before  = trim( (string) ( $context['context_before'] ?? '' ) );
		$after   = trim( (string) ( $context['context_after'] ?? '' ) );

		foreach ( $parts as $index => $part ) {
			if ( '' === $part ) {
				continue;
			}
			if ( '<' === $part[0] ) {
				if ( preg_match( '~^<(/?)([a-z][a-z0-9:-]*)\b~i', $part, $tag ) ) {
					$name = strtolower( $tag[2] );
					if ( '/' === $tag[1] ) {
						if ( end( $stack ) === $name ) {
							array_pop( $stack );
						}
					} elseif ( in_array( $name, $blocked, true ) && ! str_ends_with( $part, '/>' ) ) {
						$stack[] = $name;
					}
				}
				continue;
			}
			if ( $stack || ! preg_match_all( $pattern, $part, $matches, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}

			foreach ( $matches[0] as [ $text, $offset ] ) {
				$left  = substr( $part, 0, $offset );
				$right = substr( $part, $offset + strlen( $text ) );
				// Never change shortcode attributes or the spelling of an entity.
				if ( preg_match( '~\[[^\]]*$~u', $left ) || preg_match( '~&(?:#x?)?[\w]*$~i', $left ) && preg_match( '~^\w*;~', $right ) ) {
					continue;
				}
				$score = (int) ( '' !== $before && str_ends_with( rtrim( $left ), $before ) )
					+ (int) ( '' !== $after && str_starts_with( ltrim( $right ), $after ) );
				$hits[] = [ $index, $offset, $text, $score ];
			}
		}

		if ( ! $hits ) {
			return $html;
		}
		usort( $hits, static fn( $a, $b ) => $b[3] <=> $a[3] );
		if ( isset( $hits[1] ) && $hits[0][3] === $hits[1][3] ) {
			return $html;
		}
		[ $index, $offset, $text ] = $hits[0];
		$link = '<a href="' . $href . '">' . $text . '</a>';
		$parts[ $index ] = substr_replace( $parts[ $index ], $link, $offset, strlen( $text ) );
		return implode( '', $parts );
	}

	/**
	 * Let WordPress create revisions and run its filters. If content_save_pre
	 * (including KSES) would alter other text, veto the save before the write.
	 * Restrict the check to this one post so revisions still work normally.
	 */
	private function save_link_change( WP_Post $post, string $content ): true|WP_Error {
		if ( function_exists( 'wp_check_post_lock' ) && wp_check_post_lock( $post->ID ) ) {
			return new WP_Error( 'editing', __( 'Another user is editing this post. Try again after they finish.', 'arcio' ) );
		}
		$blocked = false;
		$guard   = static function ( $empty, $values ) use ( $post, $content, &$blocked ) {
			if ( (int) ( $values['ID'] ?? 0 ) !== $post->ID ) {
				return $empty;
			}
			foreach ( [ 'post_content' => $content, 'post_title' => $post->post_title, 'post_excerpt' => $post->post_excerpt ] as $field => $expected ) {
				if ( wp_unslash( $values[ $field ] ?? '' ) !== $expected ) {
					$blocked = true;
					return true;
				}
			}
			return $empty;
		};
		add_filter( 'wp_insert_post_empty_content', $guard, PHP_INT_MAX, 2 );
		try {
			$updated = wp_update_post(
				[
					'ID'           => $post->ID,
					'post_content' => wp_slash( $content ),
				],
				true
			);
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $guard, PHP_INT_MAX );
		}
		if ( $blocked ) {
			return new WP_Error( 'edit_filtered', __( 'WordPress would change other content during this save. No link edit was made. Review the post in the editor.', 'arcio' ) );
		}
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		if ( ! $updated || get_post_field( 'post_content', $post->ID, 'raw' ) !== $content ) {
			return new WP_Error( 'edit_unverified', __( 'The saved post differs from the requested edit. Check the post and its revisions before trying again.', 'arcio' ) );
		}
		return true;
	}

	/** Match only the plain anchor Arcio writes, preserving case and any surrounding edits. */
	private function link_pattern( string $anchor, string $url ): string {
		return '~<a href="' . preg_quote( esc_url( $url ), '~' ) . '">((?i:' . preg_quote( trim( $anchor ), '~' ) . '))</a>~u';
	}

	/**
	 * Revert an applied suggestion by removing the inserted hyperlink from post content.
	 *
	 * @param int  $suggestion_id
	 * @return true|WP_Error
	 */
	public function revert_suggestion( int $suggestion_id ): true|WP_Error {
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

		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'permission_denied', __( 'You do not have permission to edit this post.', 'arcio' ) );
		}

		$target_url  = ! empty( $suggestion->target_url )
			? $suggestion->target_url
			: get_permalink( (int) $suggestion->target_post_id );

		if ( ! $target_url ) {
			return new WP_Error( 'revert_failed', __( 'The original destination is unavailable. Check the post revision.', 'arcio' ) );
		}
		$pattern = $this->link_pattern( $suggestion->anchor_text, $target_url );
		if ( 1 !== preg_match_all( $pattern, $post->post_content ) ) {
			return new WP_Error( 'revert_failed', __( 'The applied link changed or appears more than once. Review it manually before reverting.', 'arcio' ) );
		}
		$new_content = preg_replace( $pattern, '$1', $post->post_content, 1 );

		if ( ! is_string( $new_content ) || $new_content === $post->post_content
			|| $this->insert_link_dom( $new_content, $suggestion->anchor_text, $target_url, (array) $suggestion ) !== $post->post_content ) {
			return new WP_Error( 'revert_failed', __( 'Could not find the link to revert.', 'arcio' ) );
		}

		$update_result = $this->save_link_change( $post, $new_content );

		if ( is_wp_error( $update_result ) ) {
			return $update_result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$changed = $wpdb->update(
			$wpdb->prefix . 'arcio_suggestions',
			[ 'status' => 'approved', 'applied_at' => null ],
			[ 'id' => $suggestion_id, 'status' => 'applied' ],
			[ '%s', '%s' ],
			[ '%d', '%s' ]
		);
		if ( 1 !== $changed ) {
			return new WP_Error( 'history_failed', __( 'The post changed but the suggestion history could not be updated. Review the post before trying again.', 'arcio' ) );
		}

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
