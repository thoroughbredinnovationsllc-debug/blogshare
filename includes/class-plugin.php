<?php
/**
 * Plugin bootstrap.
 *
 * @package BlogShare
 */

namespace BlogShare;

use BlogShare\Networks\LinkedIn_Connection;
use BlogShare\Networks\Meta_Connection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/**
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		if ( is_admin() ) {
			Share_Log::maybe_install();
			Settings_Page::init();
			Editor_Box::init();
			Meta_Connection::init();
			LinkedIn_Connection::init();
		}
	}

	/**
	 * Capability needed to connect accounts and share posts. Admins only by default.
	 *
	 * @return string
	 */
	public static function capability() {
		return (string) apply_filters( 'blogshare_capability', 'manage_options' );
	}
}
