<?php
/**
 * LinkedIn sign-in (OAuth 2.0 authorization code flow). One sign-in imports
 * every LinkedIn Page (organization) the member administers.
 *
 * LinkedIn access tokens last about 60 days. Apps that LinkedIn has approved
 * for programmatic refresh also get a refresh token (about a year); when one
 * is present the plugin renews the access token automatically. Otherwise the
 * admin reconnects before the expiry date shown on the settings page.
 *
 * @package BlogShare
 */

namespace BlogShare\Networks;

use BlogShare\Accounts;
use BlogShare\Crypto;
use BlogShare\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LinkedIn_Connection {

	const GROUP        = 'linkedin';
	const AUTH_OPTION  = 'blogshare_linkedin_auth';
	const STATE_PREFIX = 'blogshare_li_state_';

	/** Renew the access token when it has less than this many seconds left. */
	const REFRESH_MARGIN = 604800; // 7 days.

	/** Page roles that may post. */
	const POSTING_ROLES = array( 'ADMINISTRATOR', 'CONTENT_ADMINISTRATOR' );

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_post_blogshare_linkedin_connect', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_blogshare_linkedin_callback', array( __CLASS__, 'callback' ) );
		add_action( 'admin_post_blogshare_linkedin_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_notices', array( __CLASS__, 'expiry_notice' ) );
	}

	/**
	 * Warn admins on every admin screen when the LinkedIn sign-in is about to
	 * expire or has expired, so a reconnect is not missed.
	 */
	public static function expiry_notice() {
		if ( ! current_user_can( \BlogShare\Plugin::capability() ) || ( isset( $GLOBALS['plugin_page'] ) && 'blogshare' === $GLOBALS['plugin_page'] ) ) {
			return;
		}
		$status = self::status();
		if ( ! $status || 'ok' === $status['level'] ) {
			return;
		}
		printf(
			'<div class="notice %1$s"><p><strong>%2$s</strong> %3$s <a href="%4$s">%5$s</a></p></div>',
			esc_attr( 'error' === $status['level'] ? 'notice-error' : 'notice-warning' ),
			esc_html__( 'Blog Share:', 'blogshare' ),
			esc_html( $status['text'] ),
			esc_url( admin_url( 'options-general.php?page=blogshare' ) ),
			esc_html__( 'Open settings', 'blogshare' )
		);
	}

	/**
	 * OAuth scopes. Both come with the Community Management API product.
	 *
	 * @return string[]
	 */
	public static function scopes() {
		return (array) apply_filters( 'blogshare_linkedin_scopes', array( 'rw_organization_admin', 'w_organization_social' ) );
	}

	/**
	 * The redirect URL to add under Auth > Authorized redirect URLs in the LinkedIn app.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=blogshare_linkedin_callback' );
	}

	/**
	 * Whether the LinkedIn client id and secret are set.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== Settings::get( 'linkedin_client_id' ) && Settings::has( 'linkedin_client_secret' );
	}

	/**
	 * Send the admin to LinkedIn's sign-in page.
	 */
	public static function start() {
		self::guard( 'blogshare_linkedin_connect' );
		if ( ! self::is_configured() ) {
			self::back( 'error', __( 'Enter the LinkedIn Client ID and Client Secret first.', 'blogshare' ) );
		}
		$state = wp_generate_password( 32, false );
		set_transient( self::STATE_PREFIX . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );
		wp_redirect( self::authorize_url( $state ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external LinkedIn URL.
		exit;
	}

	/**
	 * LinkedIn authorization URL.
	 *
	 * @param string $state CSRF state.
	 * @return string
	 */
	public static function authorize_url( $state ) {
		$args = array(
			'response_type' => 'code',
			'client_id'     => Settings::get( 'linkedin_client_id' ),
			'redirect_uri'  => self::redirect_uri(),
			'state'         => $state,
			'scope'         => implode( ' ', self::scopes() ),
		);
		return add_query_arg( array_map( 'rawurlencode', $args ), LinkedIn_Client::OAUTH . 'authorization' );
	}

	/**
	 * Handle the redirect back from LinkedIn.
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
			self::back( 'error', __( 'The LinkedIn sign-in expired or did not match. Please try again.', 'blogshare' ) );
		}
		if ( isset( $_GET['error'] ) ) {
			$reason = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : sanitize_text_field( wp_unslash( $_GET['error'] ) );
			self::back( 'error', sprintf( /* translators: %s: reason */ __( 'LinkedIn sign-in was cancelled: %s', 'blogshare' ), $reason ) );
		}
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable

		$count = self::import_accounts( $code );
		if ( is_wp_error( $count ) ) {
			self::back( 'error', $count->get_error_message() );
		}
		/* translators: %d: number of LinkedIn Pages */
		self::back( 'success', sprintf( __( 'Connected %d LinkedIn Page(s).', 'blogshare' ), $count ) );
	}

	/**
	 * Exchange the code for tokens, then store every Page the member can post to.
	 *
	 * @param string $code OAuth code.
	 * @return int|\WP_Error Number of Pages connected.
	 */
	public static function import_accounts( $code ) {
		$tokens = LinkedIn_Client::token_request(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => self::redirect_uri(),
				'client_id'     => Settings::get( 'linkedin_client_id' ),
				'client_secret' => Settings::get( 'linkedin_client_secret' ),
			)
		);
		if ( is_wp_error( $tokens ) ) {
			return $tokens;
		}
		$token = $tokens['access_token'];

		$org_ids = array();
		$start   = 0;
		do {
			$page = LinkedIn_Client::get(
				'organizationAcls',
				array(
					'q'     => 'roleAssignee',
					'state' => 'APPROVED',
					'count' => 100,
					'start' => $start,
				),
				$token
			);
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			$elements = isset( $page['elements'] ) ? (array) $page['elements'] : array();
			$fetched  = count( $elements );
			foreach ( $elements as $acl ) {
				$urn = isset( $acl['organizationTarget'] ) ? $acl['organizationTarget'] : ( isset( $acl['organization'] ) ? $acl['organization'] : '' );
				if ( isset( $acl['role'] ) && in_array( $acl['role'], self::POSTING_ROLES, true ) && preg_match( '/^urn:li:organization:(\d+)$/', $urn, $m ) ) {
					$org_ids[ $m[1] ] = true;
				}
			}
			$start += 100;
		} while ( $fetched >= 100 && $start < 1000 );

		if ( empty( $org_ids ) ) {
			return new \WP_Error( 'blogshare_linkedin_no_pages', __( 'LinkedIn sign-in worked, but this member is not an admin or content admin of any LinkedIn Page.', 'blogshare' ) );
		}

		$accounts = array();
		foreach ( array_keys( $org_ids ) as $org_id ) {
			$org        = LinkedIn_Client::get( 'organizations/' . $org_id, array(), $token );
			$name       = ! is_wp_error( $org ) && ! empty( $org['localizedName'] ) ? $org['localizedName'] : sprintf( /* translators: %s: id */ __( 'LinkedIn Page %s', 'blogshare' ), $org_id );
			$vanity     = ! is_wp_error( $org ) && ! empty( $org['vanityName'] ) ? $org['vanityName'] : '';
			$accounts[] = array(
				'network'   => 'linkedin',
				'remote_id' => (string) $org_id,
				'name'      => $name,
				'token'     => $token,
				'extra'     => array(
					'urn'  => 'urn:li:organization:' . $org_id,
					'link' => '' !== $vanity ? 'https://www.linkedin.com/company/' . $vanity . '/' : '',
				),
			);
		}

		Accounts::replace_group( self::GROUP, $accounts );
		self::save_auth( $tokens );
		return count( $accounts );
	}

	/**
	 * A working access token for a LinkedIn account, renewed first when it is
	 * close to expiry and a refresh token is available.
	 *
	 * @param array $account Account.
	 * @return string|\WP_Error
	 */
	public static function access_token( array $account ) {
		$auth = self::auth();
		$now  = time();
		if ( $auth['expires_at'] && $auth['expires_at'] - $now < self::REFRESH_MARGIN && self::can_refresh( $auth ) ) {
			$refreshed = self::refresh( $auth );
			if ( ! is_wp_error( $refreshed ) ) {
				return $refreshed;
			}
			if ( $auth['expires_at'] <= $now ) {
				return $refreshed;
			}
		}
		if ( $auth['expires_at'] && $auth['expires_at'] <= $now ) {
			return new \WP_Error( 'blogshare_linkedin_expired', __( 'The LinkedIn sign-in has expired. Reconnect LinkedIn under Settings > Blog Share.', 'blogshare' ) );
		}
		return Accounts::token( $account );
	}

	/**
	 * Swap the refresh token for a new access token and store it.
	 *
	 * @param array $auth Stored auth data.
	 * @return string|\WP_Error New access token.
	 */
	private static function refresh( array $auth ) {
		$tokens = LinkedIn_Client::token_request(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => Crypto::decrypt( $auth['refresh'] ),
				'client_id'     => Settings::get( 'linkedin_client_id' ),
				'client_secret' => Settings::get( 'linkedin_client_secret' ),
			)
		);
		if ( is_wp_error( $tokens ) ) {
			return $tokens;
		}
		Accounts::update_group_token( self::GROUP, $tokens['access_token'] );
		self::save_auth( $tokens, $auth );
		return $tokens['access_token'];
	}

	/**
	 * Store token lifetimes and the (encrypted) refresh token.
	 *
	 * @param array $tokens   Token response.
	 * @param array $previous Previous auth data, kept when the response omits a refresh token.
	 */
	private static function save_auth( array $tokens, array $previous = array() ) {
		$now  = time();
		$auth = array(
			'expires_at'         => $now + ( isset( $tokens['expires_in'] ) ? (int) $tokens['expires_in'] : 60 * DAY_IN_SECONDS ),
			'refresh'            => isset( $previous['refresh'] ) ? $previous['refresh'] : '',
			'refresh_expires_at' => isset( $previous['refresh_expires_at'] ) ? (int) $previous['refresh_expires_at'] : 0,
		);
		if ( ! empty( $tokens['refresh_token'] ) ) {
			$auth['refresh']            = Crypto::encrypt( $tokens['refresh_token'] );
			$auth['refresh_expires_at'] = isset( $tokens['refresh_token_expires_in'] ) ? $now + (int) $tokens['refresh_token_expires_in'] : 0;
		}
		update_option( self::AUTH_OPTION, $auth, false );
	}

	/**
	 * Stored auth data.
	 *
	 * @return array
	 */
	public static function auth() {
		$auth = get_option( self::AUTH_OPTION, array() );
		return wp_parse_args(
			is_array( $auth ) ? $auth : array(),
			array(
				'expires_at'         => 0,
				'refresh'            => '',
				'refresh_expires_at' => 0,
			)
		);
	}

	/**
	 * Whether a usable refresh token is stored.
	 *
	 * @param array $auth Auth data.
	 * @return bool
	 */
	private static function can_refresh( array $auth ) {
		return '' !== $auth['refresh'] && ( ! $auth['refresh_expires_at'] || $auth['refresh_expires_at'] > time() );
	}

	/**
	 * One-line status for the settings page, or '' when nothing is connected.
	 *
	 * @return array array( 'level' => 'ok'|'warning'|'error', 'text' => string ), or empty.
	 */
	public static function status() {
		if ( ! Accounts::all( 'linkedin' ) ) {
			return array();
		}
		$auth = self::auth();
		$now  = time();
		if ( self::can_refresh( $auth ) ) {
			$until = $auth['refresh_expires_at'];
			$text  = $until
				/* translators: %s: date */
				? sprintf( __( 'LinkedIn renews its sign-in automatically until %s. Reconnect before then.', 'blogshare' ), wp_date( get_option( 'date_format' ), $until ) )
				: __( 'LinkedIn renews its sign-in automatically.', 'blogshare' );
			$level = $until && $until - $now < 30 * DAY_IN_SECONDS ? 'warning' : 'ok';
			return array(
				'level' => $level,
				'text'  => $text,
			);
		}
		if ( $auth['expires_at'] <= $now ) {
			return array(
				'level' => 'error',
				'text'  => __( 'The LinkedIn sign-in has expired. Click Connect LinkedIn to sign in again.', 'blogshare' ),
			);
		}
		$days = (int) floor( ( $auth['expires_at'] - $now ) / DAY_IN_SECONDS );
		return array(
			'level' => $days < 14 ? 'warning' : 'ok',
			/* translators: 1: date, 2: number of days */
			'text'  => sprintf( __( 'The LinkedIn sign-in expires on %1$s (in %2$d days). Click Connect LinkedIn again before then.', 'blogshare' ), wp_date( get_option( 'date_format' ), $auth['expires_at'] ), $days ),
		);
	}

	/**
	 * Remove all LinkedIn accounts and tokens.
	 */
	public static function disconnect() {
		self::guard( 'blogshare_linkedin_disconnect' );
		Accounts::remove_group( self::GROUP );
		delete_option( self::AUTH_OPTION );
		self::back( 'success', __( 'Disconnected all LinkedIn Pages.', 'blogshare' ) );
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
