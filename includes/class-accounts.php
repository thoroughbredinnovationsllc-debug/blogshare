<?php
/**
 * Connected social accounts. Every network stores its accounts here in the
 * same shape, so later networks (LinkedIn, Bluesky, ...) need no new storage.
 *
 * Account shape:
 *   key        string  "{network}:{remote_id}", unique.
 *   network    string  Network id, e.g. "facebook".
 *   remote_id  string  Id of the page/profile on that network.
 *   name       string  Display name.
 *   token      string  Encrypted access token (use Accounts::token()).
 *   extra      array   Network-specific, non-secret data.
 *   group      string  Optional id of the login that created it, so a
 *                      reconnect can replace all accounts from that login.
 *
 * @package BlogShare
 */

namespace BlogShare;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Accounts {

	const OPTION = 'blogshare_accounts';

	/**
	 * All accounts keyed by account key.
	 *
	 * @param string $network Optional network id filter.
	 * @return array
	 */
	public static function all( $network = '' ) {
		$accounts = get_option( self::OPTION, array() );
		$accounts = is_array( $accounts ) ? $accounts : array();
		if ( '' === $network ) {
			return $accounts;
		}
		return array_filter(
			$accounts,
			static function ( $account ) use ( $network ) {
				return $account['network'] === $network;
			}
		);
	}

	/**
	 * One account by key, or null.
	 *
	 * @param string $key Account key.
	 * @return array|null
	 */
	public static function get( $key ) {
		$accounts = self::all();
		return isset( $accounts[ $key ] ) ? $accounts[ $key ] : null;
	}

	/**
	 * Decrypted access token of an account.
	 *
	 * @param array $account Account.
	 * @return string
	 */
	public static function token( array $account ) {
		return Crypto::decrypt( isset( $account['token'] ) ? $account['token'] : '' );
	}

	/**
	 * Replace every account of a group with a new set (used after a reconnect).
	 *
	 * @param string $group    Group id.
	 * @param array  $accounts List of accounts with a plain-text "token".
	 */
	public static function replace_group( $group, array $accounts ) {
		$all = array_filter(
			self::all(),
			static function ( $account ) use ( $group ) {
				return ! isset( $account['group'] ) || $account['group'] !== $group;
			}
		);
		foreach ( $accounts as $account ) {
			$key         = $account['network'] . ':' . $account['remote_id'];
			$all[ $key ] = array(
				'key'          => $key,
				'network'      => $account['network'],
				'remote_id'    => (string) $account['remote_id'],
				'name'         => (string) $account['name'],
				'token'        => Crypto::encrypt( $account['token'] ),
				'extra'        => isset( $account['extra'] ) ? (array) $account['extra'] : array(),
				'group'        => $group,
				'connected_at' => time(),
			);
		}
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Give every account of a group a new access token, keeping everything
	 * else (used when a network refreshes an expiring token).
	 *
	 * @param string $group Group id.
	 * @param string $token New plain-text token.
	 * @param array  $extra Extra fields to merge into each account's "extra".
	 */
	public static function update_group_token( $group, $token, array $extra = array() ) {
		$all = self::all();
		foreach ( $all as $key => $account ) {
			if ( isset( $account['group'] ) && $account['group'] === $group ) {
				$all[ $key ]['token'] = Crypto::encrypt( $token );
				$all[ $key ]['extra'] = array_merge( (array) $account['extra'], $extra );
			}
		}
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Remove one account.
	 *
	 * @param string $key Account key.
	 */
	public static function remove( $key ) {
		$all = self::all();
		unset( $all[ $key ] );
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Remove every account of a group.
	 *
	 * @param string $group Group id.
	 */
	public static function remove_group( $group ) {
		self::replace_group( $group, array() );
	}
}
