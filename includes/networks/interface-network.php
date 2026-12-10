<?php
/**
 * Contract every social network module implements. To add a platform later
 * (LinkedIn, Bluesky, Threads, ...), write a class with this interface and
 * register it on the "blogshare_networks" filter.
 *
 * @package BlogShare
 */

namespace BlogShare\Networks;

use BlogShare\Share_Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Network {

	/**
	 * Unique id, e.g. "facebook". Stored with accounts and in the share log.
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human name, e.g. "Facebook".
	 *
	 * @return string
	 */
	public function label();

	/**
	 * Instructions for the AI on how to write a teaser for this platform.
	 *
	 * @return string
	 */
	public function teaser_guidelines();

	/**
	 * Maximum length of the final message, in characters.
	 *
	 * @return int
	 */
	public function max_length();

	/**
	 * Why this post cannot be shared here, or an empty string if it can.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public function share_blocker( \WP_Post $post );

	/**
	 * Turn the (possibly edited) teaser into the exact text that will be posted,
	 * e.g. by adding the post URL.
	 *
	 * @param string   $teaser Teaser.
	 * @param \WP_Post $post   Post.
	 * @return string
	 */
	public function compose( $teaser, \WP_Post $post );

	/**
	 * Publish to one connected account.
	 *
	 * @param \WP_Post $post    Post being shared.
	 * @param array    $account Account from BlogShare\Accounts.
	 * @param string   $message Final text from compose().
	 * @return Share_Result
	 */
	public function share( \WP_Post $post, array $account, $message );
}
