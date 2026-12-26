<?php
/**
 * Arcio_Relay_Client — Managed AI client for the Arcio plugin.
 *
 * Replaces the BYOK OpenRouter client. All AI calls are proxied through
 * Arcio's managed relay server at getarcio.com, keeping the Gemini API
 * key off every customer's installation entirely.
 *
 * The relay server:
 *   - Validates Freemius license on each request (server-side quota guard)
 *   - Calls a Gemini Flash-Lite model for chat completions
 *   - Calls Gemini gemini-embedding-2 (768 dimensions) for vector embeddings
 *   - Returns OpenRouter-compatible response shapes so all downstream
 *     parsing code in Arcio_Analyzer and Arcio_Indexer works unchanged
 *
 * @package Arcio
 */

defined( 'ABSPATH' ) || exit;

class Arcio_Relay_Client {

	// -------------------------------------------------------------------------
	// Configuration
	// -------------------------------------------------------------------------

	/**
	 * Base URL of the Arcio relay REST API.
	 * Uses the ?rest_route= format to bypass LiteSpeed and other caching layers
	 * that may intercept the /wp-json/ pretty-permalink path.
	 */
	const RELAY_BASE = 'https://getarcio.com/?rest_route=/arcio-relay/v1/';

	/** HTTP timeout for chat completion requests (seconds). */
	const CHAT_TIMEOUT = 60;

	/** HTTP timeout for embedding requests (seconds). */
	const EMBED_TIMEOUT = 30;

	/** Transient key for the relay connection status (10-minute cache). */
	const STATUS_TRANSIENT = 'arcio_relay_status';

	/**
	 * Option holding the latest account-wide usage reported by the relay
	 * (X-Arcio-Usage-* response headers). Absent until the relay sends them.
	 */
	const ACCOUNT_USAGE_OPTION = 'arcio_account_usage';

	/**
	 * Billing unit for the current PHP request. One unit = one analysis
	 * (one claimed quota credit). Every chat call made while a unit is open
	 * carries its id, so the relay can count analyses instead of raw calls.
	 *
	 * @var array{id:string,purpose:string}|null
	 */
	private static ?array $billing_unit = null;

	// -------------------------------------------------------------------------
	// Singleton
	// -------------------------------------------------------------------------

	private static ?self $instance = null;

	private function __construct() {}

	/**
	 * Return the shared singleton instance.
	 *
	 * @return self
	 */
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	// -------------------------------------------------------------------------
	// Compatibility shim — satisfies callers that check get_api_key()
	// -------------------------------------------------------------------------

	/**
	 * Returns a non-empty sentinel so callers that guard on `empty($key)` proceed.
	 * The actual Gemini API key is held on the relay server, never distributed.
	 *
	 * @return string
	 */
	public function get_api_key(): string {
		return 'managed';
	}

	/** Skipping Freemius setup leaves the site without the installation needed by the relay. */
	public static function is_connected(): bool {
		if ( ! function_exists( 'arcio_fs' ) || ! arcio_fs()->is_registered() ) {
			return false;
		}
		$install = arcio_fs()->get_site();
		return $install && ! empty( $install->id ) && ! empty( $install->secret_key );
	}

	private static function connection_error(): WP_Error {
		return new WP_Error(
			'arcio_connection_required',
			__( 'Connect this site to the free Arcio service from the Arcio dashboard before processing posts.', 'arcio' )
		);
	}

	// -------------------------------------------------------------------------
	// Billing units (one per analysis)
	// -------------------------------------------------------------------------

	/**
	 * Open a billing unit. Called by Arcio_Usage::claim_quota() after a
	 * credit is claimed locally.
	 *
	 * @param string $purpose Short label, e.g. 'analysis'.
	 * @return string The unit id.
	 */
	public static function begin_billing_unit( string $purpose = 'analysis' ): string {
		self::$billing_unit = [
			'id'      => wp_generate_uuid4(),
			'remote'  => false,
			'purpose' => sanitize_key( $purpose ),
		];
		return self::$billing_unit['id'];
	}

	/**
	 * Only a relay that explicitly reserved this unit needs a receipt. Older
	 * relays keep their existing request limits and receive no extra calls.
	 */
	public static function end_billing_unit( bool $complete = false ): bool {
		$unit = self::$billing_unit;
		self::$billing_unit = null;
		if ( empty( $unit['remote'] ) ) {
			return true;
		}
		try {
			return self::get_instance()->finish_remote_unit( $unit, $complete );
		} catch ( \Throwable $e ) {
			Arcio_Logger::log( 'Usage confirmation interrupted', get_class( $e ) );
			return false;
		}
	}

	/** Confirm a saved result or release a failed attempt. The receipt contains no article text. */
	private function finish_remote_unit( array $unit, bool $complete ): bool {
		if ( ! self::is_connected() ) {
			return false;
		}
		$payload = wp_json_encode( [
			'unit_id' => $unit['id'],
			'month'   => $unit['month'],
			'outcome' => $complete ? 'complete' : 'cancel',
		] );
		// A receipt is idempotent. A lost first acknowledgement may be retried once.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$auth = $this->get_auth_headers( $payload );
			if ( ! $auth ) {
				return false;
			}
			$response = wp_remote_post( self::RELAY_BASE . 'usage', [
				'headers'     => [ 'Content-Type' => 'application/json' ] + $auth,
				'body'        => $payload,
				'timeout'     => 5,
				'redirection' => 0,
			] );
			if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) >= 500 ) {
				continue;
			}
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || true !== ( $data['success'] ?? false ) ) {
				return false;
			}
			$this->capture_usage_headers( $response );
			return true;
		}
		return false;
	}

	/**
	 * License and plan identifiers sent to the relay as hints.
	 *
	 * The relay must not trust these: it verifies the install signature and
	 * looks up the license and plan from Freemius itself. They are sent so
	 * the relay can log mismatches and so older relays can ignore them.
	 *
	 * @return array
	 */
	private function get_license_hints(): array {
		$hints = [
			'license_id' => '',
			'plan_id'    => '',
			'plan_name'  => '',
		];
		if ( ! function_exists( 'arcio_fs' ) ) {
			return $hints;
		}
		$fs = arcio_fs();
		if ( method_exists( $fs, '_get_license' ) ) {
			$license = $fs->_get_license();
			if ( is_object( $license ) && ! empty( $license->id ) ) {
				$hints['license_id'] = (string) $license->id;
			}
		}
		if ( method_exists( $fs, 'get_plan' ) ) {
			$plan = $fs->get_plan();
			if ( is_object( $plan ) ) {
				$hints['plan_id']   = ! empty( $plan->id ) ? (string) $plan->id : '';
				$hints['plan_name'] = ! empty( $plan->name ) ? sanitize_key( $plan->name ) : '';
			}
		}
		return $hints;
	}

	/**
	 * Store account-wide usage if the relay reported it.
	 *
	 * Expected headers (all optional; ignored when absent):
	 *   X-Arcio-Usage-Used   analyses used this period across the license
	 *   X-Arcio-Usage-Limit  analyses allowed this period for the plan
	 *   X-Arcio-Usage-Scope  'license' (shared across sites) or 'install'
	 *   X-Arcio-Usage-Reset  ISO 8601 date the counter resets (optional)
	 *
	 * @param array|\WP_Error $response wp_remote_post result.
	 * @return void
	 */
	private function capture_usage_headers( $response ): void {
		if ( is_wp_error( $response ) ) {
			return;
		}
		$month = wp_remote_retrieve_header( $response, 'x-arcio-usage-month' );
		if ( '' !== $month && gmdate( 'Y_m' ) !== $month ) {
			return;
		}
		$used  = wp_remote_retrieve_header( $response, 'x-arcio-usage-used' );
		$limit = wp_remote_retrieve_header( $response, 'x-arcio-usage-limit' );
		if ( ! is_scalar( $used ) || ! is_scalar( $limit ) || ! preg_match( '/^[0-9]+$/D', (string) $used )
			|| ! preg_match( '/^[1-9][0-9]*$/D', (string) $limit ) ) {
			return;
		}
		$scope = sanitize_key( (string) wp_remote_retrieve_header( $response, 'x-arcio-usage-scope' ) );
		$reset = sanitize_text_field( (string) wp_remote_retrieve_header( $response, 'x-arcio-usage-reset' ) );
		update_option(
			self::ACCOUNT_USAGE_OPTION,
			[
				'used'       => max( 0, (int) $used ),
				'limit'      => max( 0, (int) $limit ),
				'scope'      => $scope ? $scope : 'install',
				'reset'      => $reset,
				'month'      => gmdate( 'Y_m' ),
				'updated_at' => time(),
			],
			false
		);
	}

	// -------------------------------------------------------------------------
	// Freemius install authentication
	// -------------------------------------------------------------------------

	/**
	 * Build authentication headers from the Freemius install credentials.
	 *
	 * Each request is signed with the install's secret_key using a date-based
	 * HMAC so the relay server can verify the caller without sharing the
	 * Gemini API key.
	 *
	 * @return array Associative array of HTTP headers (empty if Freemius unavailable).
	 */
	private function get_auth_headers( string $body_json = '' ): array {
		if ( ! function_exists( 'arcio_fs' ) ) {
			Arcio_Logger::log( 'Relay Auth', 'arcio_fs() function not available — cannot build auth headers' );
			return array();
		}

		$install = arcio_fs()->get_site();
		if ( ! $install || empty( $install->id ) || empty( $install->secret_key ) ) {
			Arcio_Logger::log(
				'Relay Auth',
				sprintf(
					'Missing install data — install object: %s | has id: %s | has secret_key: %s',
					$install ? 'yes' : 'null',
					( $install && ! empty( $install->id ) ) ? 'yes' : 'no',
					( $install && ! empty( $install->secret_key ) ) ? 'yes' : 'no'
				)
			);
			return array();
		}

		$install_id = (string) $install->id;
		$secret_key = $install->secret_key;
		$nonce      = time() . '_' . wp_generate_password( 8, false );
		$body_hash  = hash( 'sha256', $body_json );
		$signature  = hash_hmac( 'sha256', $install_id . '|' . $nonce . '|' . $body_hash, $secret_key );

		return array(
			'X-Arcio-Install' => $install_id,
			'X-Arcio-Sig'     => $signature,
			'X-Arcio-Nonce'   => $nonce,
		);
	}

	/**
	 * Get the Freemius install ID (or empty string if unavailable).
	 *
	 * @return string
	 */
	private function get_install_id(): string {
		if ( ! function_exists( 'arcio_fs' ) ) {
			return '';
		}
		$install = arcio_fs()->get_site();
		return ( $install && ! empty( $install->id ) ) ? (string) $install->id : '';
	}

	// -------------------------------------------------------------------------
	// Chat completion
	// -------------------------------------------------------------------------

	/**
	 * Send a chat completion request to the Arcio relay.
	 *
	 * The relay translates this to a Gemini generateContent call and returns
	 * an OpenRouter-compatible response shape so existing parsing code works
	 * without modification:
	 *
	 *   $response['choices'][0]['message']['content']
	 *
	 * @param array  $messages   Array of ['role' => 'system'|'user', 'content' => '...'].
	 * @param string $model      Ignored. The relay picks the Gemini model.
	 * @param int    $max_tokens Maximum tokens in the completion.
	 * @return array|WP_Error OpenRouter-shaped response array, or WP_Error on failure.
	 */
	public function chat_completion( array $messages, string $model = '', int $max_tokens = 1000 ): array|\WP_Error {
		if ( ! self::is_connected() ) {
			return self::connection_error();
		}
		$payload = [
			'messages'   => $messages,
			'max_tokens' => $max_tokens,
			'install_id' => $this->get_install_id(),
			// Newer relays count analyses by billing unit and by license.
			// Older relays ignore these fields.
			'billing'    => [
				'protocol' => 1,
				'month'    => self::$billing_unit['month'] ?? '',
				'unit_id'  => self::$billing_unit['id'] ?? '',
				'purpose'  => self::$billing_unit['purpose'] ?? 'uncharged',
			],
			'license'    => $this->get_license_hints(),
		];

		$json_payload = wp_json_encode( $payload );
		$auth_headers = $this->get_auth_headers( $json_payload );
		if ( empty( $auth_headers ) ) {
			return self::connection_error();
		}
		$headers = array_merge( [ 'Content-Type' => 'application/json' ], $auth_headers );

		$max_retries = 3;
		$retry_delay = 2; // seconds
		
		for ( $attempt = 1; $attempt <= $max_retries; $attempt++ ) {
			$response = wp_remote_post(
				self::RELAY_BASE . 'chat',
				[
					'headers' => $headers,
					'body'    => $json_payload,
					'timeout' => self::CHAT_TIMEOUT,
				]
			);
			
			if ( ! is_wp_error( $response ) ) {
				$code = wp_remote_retrieve_response_code( $response );
				if ( in_array( (int) $code, [ 502, 503, 504 ], true ) && $attempt < $max_retries ) {
					sleep( $retry_delay );
					$retry_delay *= 2; // Exponential backoff (2s, 4s, 8s)
					continue;
				}
			}
			
			break;
		}

		if ( self::$billing_unit && ! is_wp_error( $response ) ) {
			$receipt = wp_remote_retrieve_header( $response, 'x-arcio-reserved-unit' );
			$month   = wp_remote_retrieve_header( $response, 'x-arcio-usage-month' );
			if ( $receipt === self::$billing_unit['id'] && is_string( $month ) && preg_match( '/^\d{4}_\d{2}$/D', $month ) ) {
				self::$billing_unit['remote'] = true;
				self::$billing_unit['month']  = $month;
			}
		}
		$this->capture_usage_headers( $response );

		return $this->parse_relay_response( $response, 'chat' );
	}

	// -------------------------------------------------------------------------
	// Embeddings
	// -------------------------------------------------------------------------

	/**
	 * Generate a text embedding via the Arcio relay.
	 *
	 * @param string $text Plain text to embed (≤ ~2,000 words recommended).
	 * @return float[]|WP_Error 768-element float array, or WP_Error on failure.
	 *                          Error code 'relay_rate_limited' on HTTP 429.
	 */
	public function get_embedding( string $text ): array|\WP_Error {
		if ( ! self::is_connected() ) {
			return self::connection_error();
		}
		$payload = [
			'text'       => $text,
			'install_id' => $this->get_install_id(),
			// Hints for the relay; it decides the model and size.
			'model'      => class_exists( 'Arcio_Vector_Search' ) ? Arcio_Vector_Search::EMBEDDING_MODEL : '',
			'dimensions' => class_exists( 'Arcio_Vector_Search' ) ? Arcio_Vector_Search::EMBEDDING_DIMENSIONS : 768,
			'license'    => $this->get_license_hints(),
		];

		$json_payload = wp_json_encode( $payload );
		$auth_headers = $this->get_auth_headers( $json_payload );
		if ( empty( $auth_headers ) ) {
			return self::connection_error();
		}
		$headers = array_merge( [ 'Content-Type' => 'application/json' ], $auth_headers );

		$max_retries = 3;
		$retry_delay = 2; // seconds
		
		for ( $attempt = 1; $attempt <= $max_retries; $attempt++ ) {
			$response = wp_remote_post(
				self::RELAY_BASE . 'embed',
				[
					'headers' => $headers,
					'body'    => $json_payload,
					'timeout' => self::EMBED_TIMEOUT,
				]
			);

			if ( ! is_wp_error( $response ) ) {
				$code = wp_remote_retrieve_response_code( $response );
				if ( in_array( (int) $code, [ 502, 503, 504 ], true ) && $attempt < $max_retries ) {
					sleep( $retry_delay );
					$retry_delay *= 2; // Exponential backoff
					continue;
				}
			}
			
			break;
		}

		$this->capture_usage_headers( $response );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( 429 === (int) $code ) {
			return new \WP_Error( 'relay_rate_limited', __( 'The Arcio service is rate limiting requests. Please try again later.', 'arcio' ) );
		}

		if ( 200 !== (int) $code ) {
			// Sanitize the relay-supplied message at ingestion — it flows into
			// admin notices, tooltips and logs.
			$msg = ( is_array( $data ) && ! empty( $data['message'] ) && is_string( $data['message'] ) )
				? sanitize_text_field( $data['message'] )
				: sprintf(
					/* translators: %s: HTTP status code */
					__( 'Arcio relay returned HTTP %s.', 'arcio' ),
					$code
				);
			return new \WP_Error( 'relay_embed_error', $msg );
		}

		if ( empty( $data['embedding'] ) || ! is_array( $data['embedding'] ) ) {
			return new \WP_Error(
				'relay_parse_error',
				__( 'Could not parse embedding from relay response.', 'arcio' )
			);
		}

		return array_map( 'floatval', $data['embedding'] );
	}

	// -------------------------------------------------------------------------
	// Internal helpers
	// -------------------------------------------------------------------------

	/**
	 * Parse a relay HTTP response for chat completion.
	 *
	 * @param array|\WP_Error $response wp_remote_post result.
	 * @param string          $endpoint Endpoint name for error context.
	 * @return array|WP_Error
	 */
	private function parse_relay_response( $response, string $endpoint ): array|\WP_Error {
		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'relay_http_error',
				/* translators: %s: error message */
				sprintf( __( 'Could not reach Arcio service: %s', 'arcio' ), $response->get_error_message() )
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		// The relay also uses 429 when Google is unreachable (code 'upstream').
		// That is not a quota problem, so do not tell the user to upgrade.
		if ( 429 === (int) $code && is_array( $data ) && isset( $data['code'] ) && 'upstream' === $data['code'] ) {
			return new \WP_Error(
				'relay_upstream_unavailable',
				__( 'The Arcio AI service is temporarily unavailable. Please try again in a few minutes.', 'arcio' )
			);
		}

		if ( 429 === (int) $code && 'analysis_limit' === ( $data['code'] ?? '' ) ) {
			return new \WP_Error( 'arcio_monthly_limit_reached', Arcio_Usage::limit_message() );
		}

		if ( 429 === (int) $code ) {
			return new \WP_Error(
				'relay_rate_limited',
				Arcio_Usage::account_limit_reached() ? Arcio_Usage::limit_message() : __( 'The Arcio service has reached a request limit. Check your plan and try again later.', 'arcio' )
			);
		}

		if ( 409 === (int) $code ) {
			$reason = $data['code'] ?? '';
			if ( in_array( $reason, [ 'unknown_plan', 'license_sync' ], true ) ) {
				return new \WP_Error( 'relay_plan_sync', __( 'The service could not confirm your plan. Refresh your Arcio account and retry.', 'arcio' ) );
			}
			return new \WP_Error( 'relay_busy', __( 'Another analysis is in progress or the reservation has expired. Please try again shortly.', 'arcio' ) );
		}

		if ( in_array( (int) $code, [ 401, 403 ], true ) ) {
			return new \WP_Error( 'relay_access', __( 'Arcio could not verify this site. Check your Arcio account connection and try again.', 'arcio' ) );
		}

		if ( 200 !== (int) $code ) {
			$msg = ( is_array( $data ) && ! empty( $data['message'] ) && is_string( $data['message'] ) ) ? sanitize_text_field( $data['message'] ) : sprintf(
				/* translators: %1$s: endpoint name, %2$d: HTTP status code */
				__( 'Arcio %1$s service returned HTTP %2$d.', 'arcio' ),
				$endpoint,
				$code
			);
			return new \WP_Error( 'relay_error', $msg );
		}

		// The relay returns a response shaped like OpenRouter so all downstream
		// parsing ($response['choices'][0]['message']['content']) works unchanged.
		if ( ! is_string( $data['choices'][0]['message']['content'] ?? null ) || '' === trim( $data['choices'][0]['message']['content'] ) ) {
			return new \WP_Error(
				'relay_empty_response',
				__( 'Arcio service returned an empty response.', 'arcio' )
			);
		}

		return $data;
	}
}
