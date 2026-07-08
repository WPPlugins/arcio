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
 *   - Calls Gemini 2.5 Flash Lite for chat completions
 *   - Calls Gemini text-embedding-004 for vector embeddings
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
	 * @param string $model      Ignored — relay always uses Gemini 2.5 Flash Lite.
	 * @param int    $max_tokens Maximum tokens in the completion.
	 * @return array|WP_Error OpenRouter-shaped response array, or WP_Error on failure.
	 */
	public function chat_completion( array $messages, string $model = '', int $max_tokens = 1000 ): array|\WP_Error {
		$payload = [
			'messages'   => $messages,
			'max_tokens' => $max_tokens,
			'install_id' => $this->get_install_id(),
		];

		$json_payload = wp_json_encode( $payload );
		$headers = array_merge(
			[ 'Content-Type' => 'application/json' ],
			$this->get_auth_headers( $json_payload )
		);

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
	 */
	public function get_embedding( string $text ): array|\WP_Error {
		$payload = [
			'text'       => $text,
			'install_id' => $this->get_install_id(),
		];

		$json_payload = wp_json_encode( $payload );
		$headers = array_merge(
			[ 'Content-Type' => 'application/json' ],
			$this->get_auth_headers( $json_payload )
		);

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

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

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

		if ( 429 === (int) $code ) {
			return new \WP_Error(
				'relay_rate_limited',
				__( 'Monthly analysis limit reached. Please upgrade your Arcio plan for more analyses.', 'arcio' )
			);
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
		if ( empty( $data['choices'][0]['message']['content'] ) ) {
			return new \WP_Error(
				'relay_empty_response',
				__( 'Arcio service returned an empty response.', 'arcio' )
			);
		}

		return $data;
	}
}
