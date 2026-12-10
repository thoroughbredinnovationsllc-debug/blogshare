<?php
/**
 * Writes platform-tuned teasers with Claude (Anthropic Messages API).
 *
 * Raw HTTP through wp_remote_post is used instead of the Composer SDK so the
 * plugin installs as a plain zip with no build step.
 *
 * @package BlogShare
 */

namespace BlogShare;

use BlogShare\Networks\Network;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Teaser_Generator {

	const ENDPOINT    = 'https://api.anthropic.com/v1/messages';
	const API_VERSION = '2026-10-21';

	/**
	 * Generate a teaser for one network.
	 *
	 * @param \WP_Post $post    Post.
	 * @param Network  $network Network.
	 * @return string|\WP_Error
	 */
	public static function generate( \WP_Post $post, Network $network ) {
		$api_key = Settings::get( 'anthropic_api_key' );
		if ( '' === $api_key ) {
			return new \WP_Error( 'blogshare_no_ai_key', __( 'Add your Anthropic API key under Settings > Blog Share.', 'blogshare' ) );
		}

		$body = array(
			'model'         => Settings::get( 'anthropic_model' ),
			'max_tokens'    => 16000,
			'output_config' => array( 'effort' => 'low' ),
			'system'        => self::system_prompt( $network ),
			'messages'      => array(
				array(
					'role'    => 'user',
					'content' => self::post_brief( $post ),
				),
			),
		);

		$headers = array(
			'content-type'      => 'application/json',
			'x-api-key'         => $api_key,
			'anthropic-version' => self::API_VERSION,
		);

		// Server-side refusal fallback for the current Sonnet/Opus models.
		if ( preg_match( '/^claude-(sonnet-5-5|opus-5-5|opus-5|fable-5-[12])$/', $body['model'] ) ) {
			$headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
			$body['fallbacks']         = 'default';
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 90,
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);
		return self::parse_response( $response );
	}

	/**
	 * Pull the teaser text out of a Messages API response.
	 *
	 * @param array|\WP_Error $response HTTP response.
	 * @return string|\WP_Error
	 */
	public static function parse_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'blogshare_ai_bad_response', __( 'The AI service returned an unreadable response.', 'blogshare' ) );
		}
		if ( isset( $data['error'] ) ) {
			$message = isset( $data['error']['message'] ) ? $data['error']['message'] : __( 'Unknown error.', 'blogshare' );
			return new \WP_Error( 'blogshare_ai_error', 'Anthropic: ' . $message );
		}
		if ( isset( $data['stop_reason'] ) && 'refusal' === $data['stop_reason'] ) {
			return new \WP_Error( 'blogshare_ai_refusal', __( 'The AI declined to write a teaser for this post. Write one by hand.', 'blogshare' ) );
		}
		$text = '';
		foreach ( isset( $data['content'] ) ? (array) $data['content'] : array() as $block ) {
			if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
				$text .= $block['text'];
			}
		}
		$text = trim( $text );
		if ( '' === $text ) {
			return new \WP_Error( 'blogshare_ai_empty', __( 'The AI returned an empty teaser. Try again.', 'blogshare' ) );
		}
		return $text;
	}

	/**
	 * System prompt for one network.
	 *
	 * @param Network $network Network.
	 * @return string
	 */
	private static function system_prompt( Network $network ) {
		$prompt = "You are a social media copywriter for a business blog. You write a teaser that makes people want to read the full article, tuned to one platform.\n\n"
			. $network->teaser_guidelines() . "\n\n"
			. 'Hard limit: ' . (int) $network->max_length() . " characters.\n"
			. "Stay accurate to the article: no invented facts, numbers, quotes, or promises.\n"
			. 'Reply with the teaser text only: no preamble, no quotes around it, no notes, no options.';

		$voice = Settings::get( 'brand_voice' );
		if ( '' !== $voice ) {
			$prompt .= "\n\nBrand voice notes from the site owner:\n" . $voice;
		}

		/**
		 * Filter the system prompt used to write a teaser.
		 *
		 * @param string  $prompt  Prompt.
		 * @param Network $network Network.
		 */
		return apply_filters( 'blogshare_teaser_system_prompt', $prompt, $network );
	}

	/**
	 * The article given to the model.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function post_brief( \WP_Post $post ) {
		$content = wp_strip_all_tags( strip_shortcodes( $post->post_content ) );
		$content = trim( preg_replace( "/\n{3,}/", "\n\n", $content ) );
		$excerpt = has_excerpt( $post ) ? wp_strip_all_tags( $post->post_excerpt ) : '';

		$brief  = "Write the teaser for this article.\n\n";
		$brief .= 'Title: ' . get_the_title( $post ) . "\n";
		$brief .= 'Site: ' . get_bloginfo( 'name' ) . "\n";
		if ( '' !== $excerpt ) {
			$brief .= 'Excerpt: ' . $excerpt . "\n";
		}
		$brief .= "\nArticle:\n" . $content;
		return $brief;
	}
}
