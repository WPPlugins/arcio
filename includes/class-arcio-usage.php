<?php
/**
 * Arcio_Usage — monthly analysis quota tracking.
 *
 * Free plan:    up to FREE_MONTHLY_LIMIT analyses per calendar month.
 * Paid plans:   per-plan monthly caps driven by the Freemius plan slug.
 *               Starter = 100, Growth = 500, Pro = 1 000, Scale = 5 000.
 *
 * The counter here is per site. Plans are sold as a pool shared across all
 * sites on a license, which only the relay can enforce. When the relay
 * reports account-wide usage (see Arcio_Relay_Client::capture_usage_headers)
 * that figure is shown and also blocks new analyses once it hits the limit.
 * With older relays nothing changes: the per-site counter is used alone.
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
			$result = function_exists( 'arcio_fs' ) && arcio_fs()->can_use_premium_code();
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

	/**
	 * Account-wide usage last reported by the relay, if fresh.
	 *
	 * @param int $max_age Maximum age of the report in seconds.
	 * @return array{used:int,limit:int,scope:string,reset:string}|null
	 */
	public static function get_account_usage( int $max_age = DAY_IN_SECONDS ): ?array {
		$data = get_option( Arcio_Relay_Client::ACCOUNT_USAGE_OPTION );
		if ( ! is_array( $data ) || ! isset( $data['used'], $data['limit'], $data['month'], $data['updated_at'] ) ) {
			return null;
		}
		// Only trust figures from this month and within $max_age.
		if ( gmdate( 'Y_m' ) !== $data['month'] || ( time() - (int) $data['updated_at'] ) > $max_age ) {
			return null;
		}
		if ( (int) $data['limit'] <= 0 ) {
			return null;
		}
		return [
			'used'  => (int) $data['used'],
			'limit' => (int) $data['limit'],
			'scope' => (string) ( $data['scope'] ?? 'install' ),
			'reset' => (string) ( $data['reset'] ?? '' ),
		];
	}

	/**
	 * Whether the relay told us, within the last hour, that the shared
	 * account pool is used up. The short window means a stale report cannot
	 * block a site for long (for example after an upgrade on another site);
	 * the relay stays the final judge either way.
	 *
	 * @return bool
	 */
	public static function account_limit_reached(): bool {
		$account = self::get_account_usage( HOUR_IN_SECONDS );
		return null !== $account && $account['used'] >= $account['limit'];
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
		return self::get_monthly_count() < self::get_plan_limit() && ! self::account_limit_reached();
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

		if ( self::account_limit_reached() ) {
			return false;
		}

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
			// Tag the relay calls of this analysis so the relay can count it once.
			Arcio_Relay_Client::begin_billing_unit( 'analysis' );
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
		Arcio_Relay_Client::end_billing_unit();
	}

	/**
	 * Return a human-readable summary of the current quota status.
	 * Used by the dashboard UI.
	 *
	 * @return array {
	 *     @type bool   is_premium     Whether the site is on a paid plan.
	 *     @type int    limit          Monthly limit for the plan.
	 *     @type int    used           Analyses run this month (account-wide when the relay reports it).
	 *     @type int    remaining      Analyses left this month.
	 *     @type bool   limit_reached  Whether the monthly cap has been hit.
	 *     @type string upgrade_url    Freemius upgrade URL (empty for premium).
	 * }
	 */
	public static function get_quota_summary(): array {
		$is_premium = self::is_premium();
		$limit      = self::get_plan_limit();
		$used       = self::get_monthly_count();
		$scope      = 'site';
		$account    = self::get_account_usage();

		if ( null !== $account ) {
			// Prefer the relay's account-wide figures when available.
			$limit = $account['limit'];
			$used  = max( $used, $account['used'] );
			$scope = ( 'license' === $account['scope'] ) ? 'account' : 'site';
		}

		return [
			'is_premium'    => $is_premium,
			'limit'         => $limit,
			'used'          => $used,
			'remaining'     => max( 0, $limit - $used ),
			'limit_reached' => $used >= $limit,
			'scope'         => $scope,
			'upgrade_url'   => ( ! $is_premium && function_exists( 'arcio_fs' ) )
				? arcio_fs()->get_upgrade_url()
				: 'https://getarcio.com/#pricing',
		];
	}
}
