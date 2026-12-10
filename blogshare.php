<?php
/**
 * Plugin Name:       Blog Share
 * Description:       Share existing posts to social accounts with AI-written, platform-tuned teasers that link back to the post. Facebook Pages, Instagram, and LinkedIn Pages.
 * Version:           0.2.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Thoroughbred Innovations
 * License:           GPL-2.0-or-later
 * Text Domain:       blogshare
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BLOGSHARE_VERSION', '0.2.0' );
define( 'BLOGSHARE_FILE', __FILE__ );
define( 'BLOGSHARE_DIR', plugin_dir_path( __FILE__ ) );
define( 'BLOGSHARE_URL', plugin_dir_url( __FILE__ ) );

require_once BLOGSHARE_DIR . 'includes/class-crypto.php';
require_once BLOGSHARE_DIR . 'includes/class-settings.php';
require_once BLOGSHARE_DIR . 'includes/class-accounts.php';
require_once BLOGSHARE_DIR . 'includes/class-share-log.php';
require_once BLOGSHARE_DIR . 'includes/class-teaser-generator.php';
require_once BLOGSHARE_DIR . 'includes/networks/interface-network.php';
require_once BLOGSHARE_DIR . 'includes/networks/class-share-result.php';
require_once BLOGSHARE_DIR . 'includes/networks/class-network-registry.php';
require_once BLOGSHARE_DIR . 'includes/networks/class-meta-client.php';
require_once BLOGSHARE_DIR . 'includes/networks/class-meta-connection.php';
require_once BLOGSHARE_DIR . 'includes/networks/class-facebook.php';
require_once BLOGSHARE_DIR . 'includes/networks/class-instagram.php';
require_once BLOGSHARE_DIR . 'includes/networks/class-linkedin-client.php';
require_once BLOGSHARE_DIR . 'includes/networks/class-linkedin-connection.php';
require_once BLOGSHARE_DIR . 'includes/networks/class-linkedin.php';
require_once BLOGSHARE_DIR . 'includes/class-share-service.php';
require_once BLOGSHARE_DIR . 'includes/class-settings-page.php';
require_once BLOGSHARE_DIR . 'includes/class-editor-box.php';
require_once BLOGSHARE_DIR . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( 'BlogShare\\Share_Log', 'install' ) );

add_action( 'plugins_loaded', array( 'BlogShare\\Plugin', 'instance' ) );
