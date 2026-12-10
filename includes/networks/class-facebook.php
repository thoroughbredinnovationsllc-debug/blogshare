<?php
/**
 * Facebook Page link posts.
 *
 * @package BlogShare
 */

namespace BlogShare\Networks;

use BlogShare\Accounts;
use BlogShare\Share_Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Facebook implements Network {

	public function id() {
		return 'facebook';
	}

	public function label() {
		return __( 'Facebook', 'blogshare' );
	}

	public function teaser_guidelines() {
		return implode(
			"\n",
			array(
				'Platform: a Facebook Page post. The post link is attached separately and shows as a preview card under your text, so do NOT include any URL.',
				'Open with a hook in the first line (it is what shows before "See more"): a surprising fact, a relatable problem, or a direct question.',
				'40 to 90 words. Short paragraphs or line breaks for easy reading on mobile.',
				'Conversational and warm. Tease the payoff of the article without giving it all away, so people click.',
				'End with a clear call to action to read the full post, or a question that invites comments.',
				'At most 1 or 2 emojis and at most 2 hashtags, only if they fit naturally.',
			)
		);
	}

	public function max_length() {
		return 5000;
	}

	public function share_blocker( \WP_Post $post ) {
		return 'publish' === $post->post_status ? '' : __( 'The post must be published first.', 'blogshare' );
	}

	public function compose( $teaser, \WP_Post $post ) {
		return trim( (string) $teaser );
	}

	public function share( \WP_Post $post, array $account, $message ) {
		$response = Meta_Client::post(
			$account['remote_id'] . '/feed',
			array(
				'message' => $message,
				'link'    => get_permalink( $post ),
			),
			Accounts::token( $account )
		);
		if ( is_wp_error( $response ) ) {
			return Share_Result::fail( $response->get_error_message() );
		}
		if ( empty( $response['id'] ) ) {
			return Share_Result::fail( __( 'Facebook did not return a post id.', 'blogshare' ) );
		}
		return Share_Result::ok( $response['id'], 'https://www.facebook.com/' . rawurlencode( $response['id'] ) );
	}
}
