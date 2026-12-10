<?php
/**
 * Records every share attempt in its own table. This is the data source for
 * the later SuiteDash client dashboard: post title, post link, platform,
 * success. Listen to the "blogshare_share_recorded" action to push each row
 * somewhere else.
 *
 * @package BlogShare
 */

namespace BlogShare;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Share_Log {

	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'blogshare_db_version';

	/**
	 * Table name with prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'blogshare_shares';
	}

	/**
	 * Create or upgrade the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				post_id bigint(20) unsigned NOT NULL,
				post_title text NOT NULL,
				post_url varchar(2048) NOT NULL,
				network varchar(50) NOT NULL,
				account_key varchar(191) NOT NULL,
				account_name varchar(255) NOT NULL,
				success tinyint(1) NOT NULL DEFAULT 0,
				remote_id varchar(191) NOT NULL DEFAULT '',
				remote_url varchar(2048) NOT NULL DEFAULT '',
				message longtext NOT NULL,
				error text NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				synced_at datetime NULL DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY post_id (post_id),
				KEY network (network),
				KEY created_at (created_at)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Install the table if the plugin was updated without reactivation.
	 */
	public static function maybe_install() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Store one share attempt.
	 *
	 * @param \WP_Post     $post    Shared post.
	 * @param array        $account Account it was shared to.
	 * @param string       $message Text that was posted.
	 * @param Share_Result $result  Outcome.
	 * @return int Row id.
	 */
	public static function record( \WP_Post $post, array $account, $message, Share_Result $result ) {
		global $wpdb;
		$row = array(
			'post_id'      => $post->ID,
			'post_title'   => get_the_title( $post ),
			'post_url'     => get_permalink( $post ),
			'network'      => $account['network'],
			'account_key'  => $account['key'],
			'account_name' => $account['name'],
			'success'      => $result->success ? 1 : 0,
			'remote_id'    => $result->remote_id,
			'remote_url'   => $result->remote_url,
			'message'      => (string) $message,
			'error'        => $result->error,
			'user_id'      => get_current_user_id(),
			'created_at'   => current_time( 'mysql', true ),
		);
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row['id'] = (int) $wpdb->insert_id;

		/**
		 * Fires after a share attempt is recorded (successful or not).
		 * Future SuiteDash sync hooks in here.
		 *
		 * @param array $row Logged row.
		 */
		do_action( 'blogshare_share_recorded', $row );

		return $row['id'];
	}

	/**
	 * Recent share attempts for a post, newest first.
	 *
	 * @param int $post_id Post id.
	 * @param int $limit   Max rows.
	 * @return array
	 */
	public static function for_post( $post_id, $limit = 20 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d ORDER BY id DESC LIMIT %d", $post_id, $limit ), ARRAY_A );
	}
}
