<?php
/**
 * Facebook Login flow. One login imports every Facebook Page the user
 * manages, plus the Instagram professional account linked to each Page.
 * Page tokens made from a long-lived user token do not expire, so posting
 * keeps working until the user changes their password or removes the app.
 *
 * @package BlogShare
 */

namespace BlogShare\Networks;

use BlogShare\Accounts;
use BlogShare\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Meta_Connection {

	const GROUP        = 'meta';
	const STATE_PREFIX = 'blogshare_meta_state_';

	/** Permissions requested when no Login for Business configuration id is set. */
	const SCOPES = array(
		'pages_show_list',
		'pages_read_engagement',
		'pages_manage_posts',
		'instagram_basic',
		'instagram_content_publish',
		'business_management',
	);

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_post_blogshare_meta_connect', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_blogshare_meta_callback', array( __CLASS__, 'callback' ) );
		add_action( 'admin_post_blogshare_meta_disconnect', array( __CLASS__, 'disconnect' ) );
	}

	/**
	 * The redirect URI to add under "Valid OAuth Redirect URIs" in the Meta app.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=blogshare_meta_callback' );
	}

	/**
	 * Whether the Meta app id and secret are set.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== Settings::get( 'meta_app_id' ) && Settings::has( 'meta_app_secret' );
	}

	/**
	 * Send the admin to the Facebook login dialog.
	 */
	public static function start() {
		self::guard( 'blogshare_meta_connect' );
		if ( ! self::is_configured() ) {
			self::back( 'error', __( 'Enter the Meta App ID and App Secret first.', 'blogshare' ) );
		}

		$state = wp_generate_password( 32, false );
		set_transient( self::STATE_PREFIX . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );

		$args      = array(
			'client_id'     => Settings::get( 'meta_app_id' ),
			'redirect_uri'  => self::redirect_uri(),
			'state'         => $state,
			'response_type' => 'code',
		);
		$config_id = Settings::get( 'meta_config_id' );
		if ( '' !== $config_id ) {
			$args['config_id']                      = $config_id;
			$args['override_default_response_type'] = 'true';
		} else {
			$args['scope'] = implode( ',', self::SCOPES );
		}

		$url = add_query_arg( array_map( 'rawurlencode', $args ), 'https://www.facebook.com/' . Meta_Client::API_VERSION . '/dialog/oauth' );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external Facebook URL.
		exit;
	}

	/**
	 * Handle the redirect back from Facebook.
	 */
	public static function callback() {
		if ( ! current_user_can( \BlogShare\Plugin::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to connect accounts.', 'blogshare' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth "state" is the CSRF check.
		$state    = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$expected = get_transient( self::STATE_PREFIX . get_current_user_id() );
		delete_transient( self::STATE_PREFIX . get_current_user_id() );
		if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
			self::back( 'error', __( 'The Facebook login expired or did not match. Please try again.', 'blogshare' ) );
		}
		if ( isset( $_GET['error'] ) ) {
			$reason = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : sanitize_text_field( wp_unslash( $_GET['error'] ) );
			self::back( 'error', sprintf( /* translators: %s: reason */ __( 'Facebook login was cancelled: %s', 'blogshare' ), $reason ) );
		}
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable

		$result = self::import_accounts( $code );
		if ( is_wp_error( $result ) ) {
			self::back( 'error', $result->get_error_message() );
		}
		self::back(
			'success',
			sprintf(
				/* translators: 1: number of Facebook Pages, 2: number of Instagram accounts */
				__( 'Connected %1$d Facebook Page(s) and %2$d Instagram account(s).', 'blogshare' ),
				$result['facebook'],
				$result['instagram']
			)
		);
	}

	/**
	 * Exchange the code, then store every Page and linked Instagram account.
	 *
	 * @param string $code OAuth code.
	 * @return array|\WP_Error Counts per network.
	 */
	public static function import_accounts( $code ) {
		$app_id = Settings::get( 'meta_app_id' );
		$secret = Settings::get( 'meta_app_secret' );

		$short = Meta_Client::get(
			'oauth/access_token',
			array(
				'client_id'     => $app_id,
				'client_secret' => $secret,
				'redirect_uri'  => self::redirect_uri(),
				'code'          => $code,
			)
		);
		if ( is_wp_error( $short ) ) {
			return $short;
		}

		$long = Meta_Client::get(
			'oauth/access_token',
			array(
				'grant_type'        => 'fb_exchange_token',
				'client_id'         => $app_id,
				'client_secret'     => $secret,
				'fb_exchange_token' => $short['access_token'],
			)
		);
		if ( is_wp_error( $long ) ) {
			return $long;
		}
		$user_token = $long['access_token'];

		$accounts = array();
		$counts   = array(
			'facebook'  => 0,
			'instagram' => 0,
		);
		$after    = '';
		do {
			$query = array(
				'fields' => 'id,name,access_token,link,instagram_business_account{id,username}',
				'limit'  => '100',
			);
			if ( '' !== $after ) {
				$query['after'] = $after;
			}
			$page = Meta_Client::get( 'me/accounts', $query, $user_token );
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			foreach ( (array) $page['data'] as $fb_page ) {
				if ( empty( $fb_page['access_token'] ) ) {
					continue;
				}
				$accounts[] = array(
					'network'   => 'facebook',
					'remote_id' => $fb_page['id'],
					'name'      => $fb_page['name'],
					'token'     => $fb_page['access_token'],
					'extra'     => array( 'link' => isset( $fb_page['link'] ) ? $fb_page['link'] : '' ),
				);
				++$counts['facebook'];

				if ( ! empty( $fb_page['instagram_business_account']['id'] ) ) {
					$ig         = $fb_page['instagram_business_account'];
					$accounts[] = array(
						'network'   => 'instagram',
						'remote_id' => $ig['id'],
						'name'      => isset( $ig['username'] ) ? '@' . $ig['username'] : $fb_page['name'],
						'token'     => $fb_page['access_token'],
						'extra'     => array(
							'page_id'   => $fb_page['id'],
							'page_name' => $fb_page['name'],
						),
					);
					++$counts['instagram'];
				}
			}
			$after = ! empty( $page['paging']['next'] ) && ! empty( $page['paging']['cursors']['after'] ) ? $page['paging']['cursors']['after'] : '';
		} while ( '' !== $after );

		if ( empty( $accounts ) ) {
			return new \WP_Error( 'blogshare_meta_no_pages', __( 'Facebook login worked, but no Pages were shared with the app. Reconnect and select the Pages to use.', 'blogshare' ) );
		}

		Accounts::replace_group( self::GROUP, $accounts );
		return $counts;
	}

	/**
	 * Remove all Meta accounts.
	 */
	public static function disconnect() {
		self::guard( 'blogshare_meta_disconnect' );
		Accounts::remove_group( self::GROUP );
		self::back( 'success', __( 'Disconnected all Facebook and Instagram accounts.', 'blogshare' ) );
	}

	/**
	 * Capability and nonce check for admin-post actions.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( \BlogShare\Plugin::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to manage accounts.', 'blogshare' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Return to the settings page with a notice.
	 *
	 * @param string $type    "success" or "error".
	 * @param string $message Notice.
	 */
	private static function back( $type, $message ) {
		set_transient( 'blogshare_notice_' . get_current_user_id(), array( $type, $message ), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'options-general.php?page=blogshare' ) );
		exit;
	}
}
