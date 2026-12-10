<?php
/**
 * Instagram professional account image posts. Instagram cannot post a bare
 * link and caption links are not clickable, so the post's featured image is
 * published with a caption that points readers to the article.
 *
 * @package BlogShare
 */

namespace BlogShare\Networks;

use BlogShare\Accounts;
use BlogShare\Share_Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Instagram implements Network {

	const CAPTION_LIMIT = 2200;

	public function id() {
		return 'instagram';
	}

	public function label() {
		return __( 'Instagram', 'blogshare' );
	}

	public function teaser_guidelines() {
		return implode(
			"\n",
			array(
				'Platform: an Instagram feed post caption under the article\'s featured image. Links in captions are NOT clickable, and a "link in bio" line plus the URL will be appended automatically, so do NOT include any URL or "link in bio" text yourself.',
				'The first line is all that shows before "more": make it a scroll-stopping hook of under 125 characters.',
				'60 to 120 words. Line breaks between short thoughts. Friendly, visual, energetic.',
				'Give one or two genuinely useful takeaways from the article so the caption is valuable on its own, then tease that the full post has more.',
				'A few relevant emojis are welcome.',
				'Finish with a blank line and 5 to 10 relevant hashtags (mix broad and niche). Never more than 30.',
			)
		);
	}

	public function max_length() {
		return self::CAPTION_LIMIT;
	}

	public function share_blocker( \WP_Post $post ) {
		if ( 'publish' !== $post->post_status ) {
			return __( 'The post must be published first.', 'blogshare' );
		}
		$image_id = get_post_thumbnail_id( $post );
		if ( ! $image_id ) {
			return __( 'Instagram needs an image. Set a featured image on this post.', 'blogshare' );
		}
		$mime = get_post_mime_type( $image_id );
		if ( 'image/jpeg' !== $mime ) {
			return __( 'Instagram only accepts JPEG images. Use a .jpg featured image.', 'blogshare' );
		}
		return '';
	}

	public function compose( $teaser, \WP_Post $post ) {
		$footer = "\n\n" . sprintf(
			/* translators: %s: post URL */
			__( 'Read the full post: link in bio 👆 %s', 'blogshare' ),
			get_permalink( $post )
		);
		$teaser = trim( (string) $teaser );
		$room   = self::CAPTION_LIMIT - mb_strlen( $footer );
		if ( mb_strlen( $teaser ) > $room ) {
			$teaser = rtrim( mb_substr( $teaser, 0, $room - 1 ) ) . '…';
		}
		return $teaser . $footer;
	}

	public function share( \WP_Post $post, array $account, $message ) {
		$blocker = $this->share_blocker( $post );
		if ( '' !== $blocker ) {
			return Share_Result::fail( $blocker );
		}
		$token     = Accounts::token( $account );
		$image_url = wp_get_attachment_image_url( get_post_thumbnail_id( $post ), 'full' );

		$container = Meta_Client::post(
			$account['remote_id'] . '/media',
			array(
				'image_url' => $image_url,
				'caption'   => $message,
			),
			$token
		);
		if ( is_wp_error( $container ) ) {
			return Share_Result::fail( $container->get_error_message() );
		}
		if ( empty( $container['id'] ) ) {
			return Share_Result::fail( __( 'Instagram did not accept the image.', 'blogshare' ) );
		}

		$ready = $this->wait_until_ready( $container['id'], $token );
		if ( true !== $ready ) {
			return Share_Result::fail( $ready );
		}

		$published = Meta_Client::post( $account['remote_id'] . '/media_publish', array( 'creation_id' => $container['id'] ), $token );
		if ( is_wp_error( $published ) ) {
			return Share_Result::fail( $published->get_error_message() );
		}
		if ( empty( $published['id'] ) ) {
			return Share_Result::fail( __( 'Instagram did not return a post id.', 'blogshare' ) );
		}

		$permalink = '';
		$media     = Meta_Client::get( $published['id'], array( 'fields' => 'permalink' ), $token );
		if ( ! is_wp_error( $media ) && ! empty( $media['permalink'] ) ) {
			$permalink = $media['permalink'];
		}
		return Share_Result::ok( $published['id'], $permalink );
	}

	/**
	 * Poll the media container until Instagram has processed the image.
	 *
	 * @param string $container_id Container id.
	 * @param string $token        Token.
	 * @return true|string True when ready, else an error message.
	 */
	private function wait_until_ready( $container_id, $token ) {
		for ( $attempt = 0; $attempt < 10; $attempt++ ) {
			$status = Meta_Client::get( $container_id, array( 'fields' => 'status_code' ), $token );
			if ( is_wp_error( $status ) ) {
				return $status->get_error_message();
			}
			$code = isset( $status['status_code'] ) ? $status['status_code'] : '';
			if ( 'FINISHED' === $code ) {
				return true;
			}
			if ( in_array( $code, array( 'ERROR', 'EXPIRED' ), true ) ) {
				return sprintf( /* translators: %s: status */ __( 'Instagram could not process the image (%s). Check that the image is public and between 4:5 and 1.91:1.', 'blogshare' ), $code );
			}
			sleep( 2 );
		}
		return __( 'Instagram took too long to process the image. Try again in a minute.', 'blogshare' );
	}
}
