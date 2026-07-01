<?php
/**
 * Link health utilities for the Arcio plugin.
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Arcio_Link_Health
 *
 * Provides methods for analysing the internal-link health of a site:
 *  - orphaned posts (no incoming applied links)
 *  - over-linked posts (too many outgoing applied links)
 *  - anchor-text diversity stats
 */
class Arcio_Link_Health {

	/** @var string Full suggestions table name including prefix. */
	private string $table;

	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'arcio_suggestions';
	}

	/**
	 * Return published posts that have no applied incoming internal links.
	 *
	 * @param int $limit Maximum number of posts to return.
	 * @return WP_Post[]
	 */
	public function get_orphaned_posts( int $limit = 50 ): array {
		global $wpdb;

		$post_types     = arcio_get_post_types();

		// IDs that already have at least one applied incoming link.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$linked_ids = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare( "SELECT DISTINCT target_post_id FROM `{$this->table}` WHERE status = %s", 'applied' )
		);
		$query_args = [
			'post_status'    => 'publish',
			'post_type'      => $post_types,
			'posts_per_page' => $limit,
			'fields'         => 'all',
		];

		if ( ! empty( $linked_ids ) ) {
			$query_args['post__not_in'] = array_map( 'intval', $linked_ids ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- bounded result set, acceptable for admin-only operation
		}

		$query = new WP_Query( $query_args );

		return $query->posts;
	}

	/**
	 * Return the count of published posts that have no applied incoming internal links.
	 *
	 * @return int
	 */
	public function get_orphaned_posts_count(): int {
		global $wpdb;

		$post_types     = arcio_get_post_types();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$linked_ids = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare( "SELECT DISTINCT target_post_id FROM `{$this->table}` WHERE status = %s", 'applied' )
		);
		$query_args = [
			'post_status'    => 'publish',
			'post_type'      => $post_types,
			'posts_per_page' => -1,
			'fields'         => 'ids',
		];

		if ( ! empty( $linked_ids ) ) {
			$query_args['post__not_in'] = array_map( 'intval', $linked_ids ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- bounded result set, acceptable for admin-only operation
		}

		$query = new WP_Query( $query_args );

		return count( $query->posts );
	}

	/**
	 * Return source posts that have more than $threshold applied outgoing links.
	 *
	 * @param int $threshold Minimum number of links to be considered over-linked.
	 * @return array Array of objects with source_post_id and link_count properties.
	 */
	public function get_over_linked_posts( int $threshold = 10 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source_post_id, COUNT(*) AS link_count FROM `{$this->table}` WHERE status = 'applied' GROUP BY source_post_id HAVING COUNT(*) > %d ORDER BY link_count DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$threshold
			)
		);
	}
	/**
	 * Return anchor text usage statistics for applied suggestions.
	 *
	 * @return array Array of objects with anchor_text, usage_count, is_overused.
	 */
	public function get_anchor_text_stats(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT anchor_text, COUNT(*) AS usage_count FROM `{$this->table}` WHERE status = %s GROUP BY anchor_text ORDER BY usage_count DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'applied'
			)
		);
		foreach ( $rows as &$row ) {
			$row->is_overused = ( (int) $row->usage_count > 3 );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Return a summary array with top-level health metrics.
	 *
	 * @return array{
	 *     orphaned_count: int,
	 *     over_linked_count: int,
	 *     overused_anchors: int,
	 *     total_applied: int
	 * }
	 */
	public function get_link_health_summary(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_applied = (int) $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT COUNT(*) FROM `{$this->table}` WHERE status = %s", 'applied' )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$overused_anchors = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (SELECT anchor_text FROM `{$this->table}` WHERE status = %s GROUP BY anchor_text HAVING COUNT(*) > 3) AS sub", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'applied'
			)
		);
		return [
			'orphaned_count'    => $this->get_orphaned_posts_count(),
			'over_linked_count' => count( $this->get_over_linked_posts() ),
			'overused_anchors'  => $overused_anchors,
			'total_applied'     => $total_applied,
		];
	}
}
