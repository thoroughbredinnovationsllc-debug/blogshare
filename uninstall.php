<?php
/**
 * Removes stored settings and tokens. The share log table is kept on purpose,
 * because it is the record of work done for clients; define
 * BLOGSHARE_DELETE_LOG_ON_UNINSTALL as true in wp-config.php to drop it too.
 *
 * @package BlogShare
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'blogshare_settings' );
delete_option( 'blogshare_accounts' );
delete_option( 'blogshare_linkedin_auth' );
delete_post_meta_by_key( '_blogshare_teasers' );

if ( defined( 'BLOGSHARE_DELETE_LOG_ON_UNINSTALL' ) && BLOGSHARE_DELETE_LOG_ON_UNINSTALL ) {
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}blogshare_shares" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	delete_option( 'blogshare_db_version' );
}
