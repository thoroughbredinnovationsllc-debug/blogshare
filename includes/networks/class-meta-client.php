<?php
/**
 * Minimal Meta Graph API client shared by the Facebook and Instagram modules.
 *
 * @package BlogShare
 */

namespace BlogShare\Networks;

use BlogShare\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Meta_Client {

	const API_VERSION = 'v26.0';

	/**
	 * Graph API base URL.
	 *
	 * @return string
	 */
	public static function base() {
		return 'https://graph.facebook.com/' . apply_filters( 'blogshare_meta_api_version', self::API_VERSION ) . '/';
	}

	/**
	 * GET request.
	 *
	 * @param string $path  Path relative to the version, e.g. "me/accounts".
	 * @param array  $query Query args.
	 * @param string $token Access token, or '' for none.
	 * @return array|\WP_Error Decoded JSON.
	 */
	public static function get( $path, array $query = array(), $token = '' ) {
		$query = self::auth( $query, $token );
		$url   = add_query_arg( array_map( 'rawurlencode', $query ), self::base() . ltrim( $path, '/' ) );
		return self::handle( wp_remote_get( $url, array( 'timeout' => 30 ) ) );
	}

	/**
	 * POST request with form body.
	 *
	 * @param string $path  Path relative to the version.
	 * @param array  $body  Form fields.
	 * @param string $token Access token.
	 * @return array|\WP_Error Decoded JSON.
	 */
	public static function post( $path, array $body, $token ) {
		return self::handle(
			wp_remote_post(
				self::base() . ltrim( $path, '/' ),
				array(
					'timeout' => 60,
					'body'    => self::auth( $body, $token ),
				)
			)
		);
	}

	/**
	 * Add the access token and appsecret_proof.
	 *
	 * @param array  $args  Args.
	 * @param string $token Token.
	 * @return array
	 */
	private static function auth( array $args, $token ) {
		if ( '' === $token ) {
			return $args;
		}
		$args['access_token'] = $token;
		$secret               = Settings::get( 'meta_app_secret' );
		if ( '' !== $secret ) {
			$args['appsecret_proof'] = hash_hmac( 'sha256', $token, $secret );
		}
		return $args;
	}

	/**
	 * Decode a response and turn Graph errors into WP_Error.
	 *
	 * @param array|\WP_Error $response HTTP response.
	 * @return array|\WP_Error
	 */
	private static function handle( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'blogshare_meta_bad_response', __( 'Meta returned an unreadable response.', 'blogshare' ) );
		}
		if ( isset( $data['error'] ) ) {
			$message = isset( $data['error']['message'] ) ? $data['error']['message'] : __( 'Unknown Meta error.', 'blogshare' );
			$code    = isset( $data['error']['code'] ) ? (int) $data['error']['code'] : 0;
			return new \WP_Error( 'blogshare_meta_error', sprintf( 'Meta: %s (code %d)', $message, $code ), $data['error'] );
		}
		return $data;
	}
}
