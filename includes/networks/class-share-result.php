<?php
/**
 * Outcome of one share attempt.
 *
 * @package BlogShare
 */

namespace BlogShare;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Share_Result {

	/** @var bool */
	public $success = false;

	/** @var string Id of the created post on the network. */
	public $remote_id = '';

	/** @var string Public URL of the created post, if known. */
	public $remote_url = '';

	/** @var string Error message when it failed. */
	public $error = '';

	/**
	 * @param string $remote_id  Created post id.
	 * @param string $remote_url Created post URL.
	 * @return self
	 */
	public static function ok( $remote_id, $remote_url = '' ) {
		$result             = new self();
		$result->success    = true;
		$result->remote_id  = (string) $remote_id;
		$result->remote_url = (string) $remote_url;
		return $result;
	}

	/**
	 * @param string $error Error message.
	 * @return self
	 */
	public static function fail( $error ) {
		$result        = new self();
		$result->error = (string) $error;
		return $result;
	}
}
