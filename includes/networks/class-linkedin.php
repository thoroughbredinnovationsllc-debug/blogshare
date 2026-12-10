<?php
/**
 * LinkedIn Page (organization) article posts: the teaser as commentary plus
 * a link card for the blog post. LinkedIn's API does not read the page to
 * build the card, so the title, description, and featured image are sent
 * with the post.
 *
 * @package BlogShare
 */

namespace BlogShare\Networks;

use BlogShare\Share_Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LinkedIn implements Network {

	const COMMENTARY_LIMIT = 3000;

	/** Image types LinkedIn accepts for a link card thumbnail. */
	const IMAGE_TYPES = array( 'image/jpeg', 'image/png', 'image/gif' );

	public function id() {
		return 'linkedin';
	}

	public function label() {
		return __( 'LinkedIn', 'blogshare' );
	}

	public function teaser_guidelines() {
		return implode(
			"\n",
			array(
				'Platform: a LinkedIn company Page post. The article link is attached separately as a preview card under your text, so do NOT include any URL.',
				'The first two lines (about 200 characters) show before "see more": open with a sharp, professional hook, such as an insight, a common mistake, or a clear business benefit.',
				'80 to 180 words. Short paragraphs separated by blank lines. No markdown: no asterisks, no bold, no headings.',
				'Professional but human, written for business owners and decision makers. Share one or two concrete takeaways from the article, then invite readers to read the full post.',
				'End with a question or a clear call to action, then a blank line and 3 to 5 relevant hashtags.',
				'At most 1 or 2 emojis, or none.',
			)
		);
	}

	public function max_length() {
		return self::COMMENTARY_LIMIT;
	}

	public function share_blocker( \WP_Post $post ) {
		return 'publish' === $post->post_status ? '' : __( 'The post must be published first.', 'blogshare' );
	}

	public function compose( $teaser, \WP_Post $post ) {
		$teaser = trim( (string) $teaser );
		if ( mb_strlen( $teaser ) > self::COMMENTARY_LIMIT ) {
			$teaser = rtrim( mb_substr( $teaser, 0, self::COMMENTARY_LIMIT - 1 ) ) . '…';
		}
		return $teaser;
	}

	public function share( \WP_Post $post, array $account, $message ) {
		$token = LinkedIn_Connection::access_token( $account );
		if ( is_wp_error( $token ) ) {
			return Share_Result::fail( $token->get_error_message() );
		}
		$author = 'urn:li:organization:' . $account['remote_id'];

		$article     = array(
			'source' => get_permalink( $post ),
			'title'  => self::clip( wp_strip_all_tags( get_the_title( $post ) ), 400 ),
		);
		$description = self::description( $post );
		if ( '' !== $description ) {
			$article['description'] = $description;
		}
		// The thumbnail is optional: if the upload fails, post without it.
		$image = self::upload_featured_image( $post, $author, $token );
		if ( ! is_wp_error( $image ) && '' !== $image ) {
			$article['thumbnail'] = $image;
		}

		$response = LinkedIn_Client::post(
			'posts',
			array(
				'author'                    => $author,
				'commentary'                => LinkedIn_Client::little_text( $message ),
				'visibility'                => 'PUBLIC',
				'distribution'              => array(
					'feedDistribution'               => 'MAIN_FEED',
					'targetEntities'                 => array(),
					'thirdPartyDistributionChannels' => array(),
				),
				'content'                   => array( 'article' => $article ),
				'lifecycleState'            => 'PUBLISHED',
				'isReshareDisabledByAuthor' => false,
			),
			$token
		);
		if ( is_wp_error( $response ) ) {
			return Share_Result::fail( $response->get_error_message() );
		}
		if ( '' === $response['id'] ) {
			return Share_Result::fail( __( 'LinkedIn did not return a post id.', 'blogshare' ) );
		}
		return Share_Result::ok( $response['id'], LinkedIn_Client::POST_BASE . $response['id'] . '/' );
	}

	/**
	 * Upload the featured image with the Images API.
	 *
	 * @param \WP_Post $post   Post.
	 * @param string   $owner  Organization URN.
	 * @param string   $token  Access token.
	 * @return string|\WP_Error Image URN, or '' when the post has no usable image.
	 */
	private static function upload_featured_image( \WP_Post $post, $owner, $token ) {
		$image_id = get_post_thumbnail_id( $post );
		if ( ! $image_id ) {
			return '';
		}
		$mime = get_post_mime_type( $image_id );
		$file = get_attached_file( $image_id );
		if ( ! in_array( $mime, self::IMAGE_TYPES, true ) || ! $file || ! is_readable( $file ) ) {
			return '';
		}
		$init = LinkedIn_Client::post(
			'images?action=initializeUpload',
			array( 'initializeUploadRequest' => array( 'owner' => $owner ) ),
			$token
		);
		if ( is_wp_error( $init ) ) {
			return $init;
		}
		if ( empty( $init['data']['value']['uploadUrl'] ) || empty( $init['data']['value']['image'] ) ) {
			return new \WP_Error( 'blogshare_linkedin_upload', __( 'LinkedIn did not return an image upload URL.', 'blogshare' ) );
		}
		$bytes = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		if ( false === $bytes ) {
			return '';
		}
		$uploaded = LinkedIn_Client::upload( $init['data']['value']['uploadUrl'], $bytes, $mime, $token );
		return is_wp_error( $uploaded ) ? $uploaded : (string) $init['data']['value']['image'];
	}

	/**
	 * Short description for the link card: the excerpt, or the start of the post.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function description( \WP_Post $post ) {
		$text = has_excerpt( $post ) ? $post->post_excerpt : strip_shortcodes( $post->post_content );
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		return self::clip( $text, 200 );
	}

	/**
	 * Cut text to a length with an ellipsis.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max characters.
	 * @return string
	 */
	private static function clip( $text, $max ) {
		return mb_strlen( $text ) > $max ? rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…' : $text;
	}
}
