<?php
/**
 * Minimal LinkedIn client: OAuth token calls and the versioned REST API
 * (https://api.linkedin.com/rest/...). LinkedIn retires each monthly API
 * version about a year after release, so bump VERSION (or use the
 * "blogshare_linkedin_api_version" filter) at least once a year.
 *
 * @package BlogShare
 */

namespace BlogShare\Networks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LinkedIn_Client {

	const VERSION   = '202611';
	const API_BASE  = 'https://api.linkedin.com/rest/';
	const OAUTH     = 'https://www.linkedin.com/oauth/v2/';
	const POST_BASE = 'https://www.linkedin.com/feed/update/';

	/**
	 * API version header value (YYYYMM).
	 *
	 * @return string
	 */
	public static function version() {
		return (string) apply_filters( 'blogshare_linkedin_api_version', self::VERSION );
	}

	/**
	 * POST to the OAuth token endpoint (code exchange or refresh).
	 *
	 * @param array $body Form fields.
	 * @return array|\WP_Error Decoded JSON.
	 */
	public static function token_request( array $body ) {
		$response = wp_remote_post(
			self::OAUTH . 'accessToken',
			array(
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'blogshare_linkedin_bad_response', __( 'LinkedIn returned an unreadable response.', 'blogshare' ) );
		}
		if ( isset( $data['error'] ) || empty( $data['access_token'] ) ) {
			$message = isset( $data['error_description'] ) ? $data['error_description'] : ( isset( $data['error'] ) ? $data['error'] : __( 'No access token returned.', 'blogshare' ) );
			return new \WP_Error( 'blogshare_linkedin_oauth', 'LinkedIn: ' . $message );
		}
		return $data;
	}

	/**
	 * GET a REST resource.
	 *
	 * @param string $path  Path after /rest/, e.g. "organizationAcls".
	 * @param array  $query Query args (values are sent as given, so pre-encode where needed).
	 * @param string $token Access token.
	 * @return array|\WP_Error Decoded JSON.
	 */
	public static function get( $path, array $query, $token ) {
		$url = self::API_BASE . ltrim( $path, '/' );
		if ( $query ) {
			$url = add_query_arg( $query, $url );
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 30,
				'headers' => self::headers( $token ),
			)
		);
		$result   = self::handle( $response );
		return is_wp_error( $result ) ? $result : $result['data'];
	}

	/**
	 * POST JSON to a REST resource.
	 *
	 * @param string $path  Path after /rest/, e.g. "posts".
	 * @param array  $body  JSON body.
	 * @param string $token Access token.
	 * @return array|\WP_Error array( 'data' => decoded body, 'id' => x-restli-id header ).
	 */
	public static function post( $path, array $body, $token ) {
		$headers                 = self::headers( $token );
		$headers['Content-Type'] = 'application/json';
		return self::handle(
			wp_remote_post(
				self::API_BASE . ltrim( $path, '/' ),
				array(
					'timeout' => 60,
					'headers' => $headers,
					'body'    => wp_json_encode( $body ),
				)
			)
		);
	}

	/**
	 * Upload raw bytes to an upload URL returned by the Images API.
	 *
	 * @param string $url          Upload URL.
	 * @param string $bytes        File contents.
	 * @param string $content_type MIME type.
	 * @param string $token        Access token.
	 * @return true|\WP_Error
	 */
	public static function upload( $url, $bytes, $content_type, $token ) {
		$response = wp_remote_request(
			$url,
			array(
				'method'  => 'PUT',
				'timeout' => 120,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => $content_type,
				),
				'body'    => $bytes,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status code */
			return new \WP_Error( 'blogshare_linkedin_upload', sprintf( __( 'LinkedIn image upload failed (HTTP %d).', 'blogshare' ), $code ) );
		}
		return true;
	}

	/**
	 * Escape text for LinkedIn's "little" text format used by post commentary.
	 * Reserved characters are backslash-escaped so they show as typed, except
	 * that #word hashtags are turned into LinkedIn hashtag templates.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function little_text( $text ) {
		$parts = preg_split( '/(?<![\p{L}\p{N}_])#(\p{L}[\p{L}\p{N}_]*)/u', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				$out .= '{hashtag|\\#|' . self::escape_little( $part ) . '}';
			} else {
				$out .= self::escape_little( $part );
			}
		}
		return $out;
	}

	/**
	 * Backslash-escape every reserved little-format character.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function escape_little( $text ) {
		return preg_replace( '/([\\\\|{}@\[\]()<>#*_~])/', '\\\\$1', $text );
	}

	/**
	 * Standard REST headers.
	 *
	 * @param string $token Access token.
	 * @return array
	 */
	private static function headers( $token ) {
		return array(
			'Authorization'             => 'Bearer ' . $token,
			'LinkedIn-Version'          => self::version(),
			'X-Restli-Protocol-Version' => '2.0.0',
		);
	}

	/**
	 * Decode a REST response and turn LinkedIn errors into WP_Error.
	 *
	 * @param array|\WP_Error $response HTTP response.
	 * @return array|\WP_Error array( 'data' => array, 'id' => string ).
	 */
	private static function handle( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$data = '' === $raw ? array() : json_decode( $raw, true );
		if ( $code >= 400 || ! is_array( $data ) ) {
			$message = is_array( $data ) && isset( $data['message'] ) ? $data['message'] : __( 'Unknown LinkedIn error.', 'blogshare' );
			if ( 401 === $code ) {
				$message .= ' ' . __( 'Reconnect LinkedIn under Settings > Blog Share.', 'blogshare' );
			}
			return new \WP_Error( 'blogshare_linkedin_error', sprintf( 'LinkedIn: %s (HTTP %d)', $message, $code ), $data );
		}
		return array(
			'data' => $data,
			'id'   => (string) wp_remote_retrieve_header( $response, 'x-restli-id' ),
		);
	}
}
