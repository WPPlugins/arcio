<?php
/**
 * Arcio_Usage — monthly analysis quota tracking.
 *
 * Free plan:    up to FREE_MONTHLY_LIMIT analyses per calendar month.
 * Paid plans:   per-plan monthly caps driven by the Freemius plan slug.
 *               Starter = 100, Growth = 500, Pro = 1 000, Scale = 5 000.
 */
defined( 'ABSPATH' ) || exit;

class Arcio_Usage {

	/**
	 * Number of analyses a free-plan site may run per calendar month.
	 */
	const FREE_MONTHLY_LIMIT = 10;

	/**
	 * Monthly analysis limits keyed by Freemius plan slug.
	 * Plans not listed here fall back to FREE_MONTHLY_LIMIT.
	 */
	const PLAN_LIMITS = [
		'starter' => 100,
		'growth'  => 500,
		'pro'     => 1000,
		'scale'   => 5000,
	];

	// -------------------------------------------------------------------------
	// Internal helpers
	// -------------------------------------------------------------------------

	/**
	 * Return the WordPress option key for the current calendar month's counter.
	 * Format: arcio_monthly_count_YYYY_MM
	 *
	 * @return string
	 */
	public static function get_month_key(): string {
		return 'arcio_monthly_count_' . gmdate( 'Y_m' );
	}

	/**
	 * Whether the site has an active paid Arcio license.
	 *
	 * @return bool
	 */
	public static function is_premium(): bool {
		static $result = null;
		if ( $result === null ) {
			$result = function_exists( 'arcio_fs' ) && arcio_fs()->can_use_premium_code__premium_only();
		}
		return $result;
	}

	/**
	 * Return the monthly analysis limit for the current plan.
	 *
	 * Free users get FREE_MONTHLY_LIMIT. Paid users get the limit defined in
	 * PLAN_LIMITS for their plan slug. Falls back to FREE_MONTHLY_LIMIT if the
	 * plan slug is not recognised (e.g. during a plan transition).
	 *
	 * @return int
	 */
	public static function get_plan_limit(): int {
		if ( ! self::is_premium() ) {
			return self::FREE_MONTHLY_LIMIT;
		}

		if ( function_exists( 'arcio_fs' ) ) {
			$plan = arcio_fs()->get_plan();
			if ( $plan && ! empty( $plan->name ) ) {
				$slug = strtolower( $plan->name );
				if ( isset( self::PLAN_LIMITS[ $slug ] ) ) {
					return self::PLAN_LIMITS[ $slug ];
				}
			}
		}

		// Fallback: unrecognised paid plan — grant the highest defined limit.
		return max( self::PLAN_LIMITS );
	}

	// -------------------------------------------------------------------------
	// Public API
	// -------------------------------------------------------------------------

	/**
	 * How many posts have been analyzed in the current calendar month.
	 *
	 * @return int
	 */
	public static function get_monthly_count(): int {
		return (int) get_option( self::get_month_key(), 0 );
	}

	/**
	 * How many analyses remain this month for the current plan.
	 *
	 * @return int
	 */
	public static function get_remaining(): int {
		return max( 0, self::get_plan_limit() - self::get_monthly_count() );
	}

	/**
	 * Whether another analysis may run right now.
	 *
	 * @return bool
	 */
	public static function can_analyze(): bool {
		return self::get_monthly_count() < self::get_plan_limit();
	}

	/**
	 * Atomically claim a quota slot if below the plan limit. Use this BEFORE
	 * initiating API calls to prevent concurrency/race conditions going over limit.
	 *
	 * @return bool True if quota was claimed (incremented), false if limit reached.
	 */
	public static function claim_quota(): bool {
		global $wpdb;
		$key   = self::get_month_key();
		$limit = self::get_plan_limit();

		if ( get_option( $key ) === false ) {
			// Ensures the row exists for the atomic query to target.
			add_option( $key, 0, '', false );
		}

		// Atomic conditional update prevents bypassing quota across concurrent threads.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
				$key,
				$limit
			)
		);

		if ( $updated ) {
			wp_cache_delete( $key, 'options' );
			return true;
		}

		return false;
	}

	/**
	 * Refund a previously claimed quota (e.g. if an API call forcefully fails).
	 */
	public static function refund_quota(): void {
		global $wpdb;
		$key = self::get_month_key();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = option_value - 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) > 0",
				$key
			)
		);

		wp_cache_delete( $key, 'options' );
	}

	/**
	 * Return a human-readable summary of the current quota status.
	 * Used by the dashboard UI.
	 *
	 * @return array {
	 *     @type bool   is_premium     Whether the site is on a paid plan.
	 *     @type int    limit          Monthly limit (FREE_MONTHLY_LIMIT or PHP_INT_MAX).
	 *     @type int    used           Analyses run this month.
	 *     @type int    remaining      Analyses left this month.
	 *     @type bool   limit_reached  Whether the monthly cap has been hit.
	 *     @type string upgrade_url    Freemius upgrade URL (empty for premium).
	 * }
	 */
	public static function get_quota_summary(): array {
		$is_premium = self::is_premium();
		$used       = self::get_monthly_count();
		$remaining  = self::get_remaining();

		return [
			'is_premium'    => $is_premium,
			'limit'         => self::get_plan_limit(),
			'used'          => $used,
			'remaining'     => $remaining,
			'limit_reached' => $used >= self::get_plan_limit(),
			'upgrade_url'   => ( ! $is_premium && function_exists( 'arcio_fs' ) )
				? arcio_fs()->get_upgrade_url()
				: 'https://getarcio.com/pricing/',
		];
	}
}
