<?php
/**
 * Orchestrates teaser generation and sharing across networks.
 *
 * @package BlogShare
 */

namespace BlogShare;

use BlogShare\Networks\Network_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Share_Service {

	const TEASER_META = '_blogshare_teasers';

	/**
	 * Networks used by a set of accounts, keyed by network id.
	 *
	 * @param string[] $account_keys Account keys.
	 * @return array Network id => list of accounts.
	 */
	public static function group_by_network( array $account_keys ) {
		$groups = array();
		foreach ( $account_keys as $key ) {
			$account = Accounts::get( $key );
			if ( $account && Network_Registry::get( $account['network'] ) ) {
				$groups[ $account['network'] ][] = $account;
			}
		}
		return $groups;
	}

	/**
	 * Write a teaser for each network that the chosen accounts belong to.
	 *
	 * @param \WP_Post $post         Post.
	 * @param string[] $network_ids  Networks.
	 * @return array Network id => array( 'teaser' => string, 'error' => string ).
	 */
	public static function generate_teasers( \WP_Post $post, array $network_ids ) {
		$out   = array();
		$saved = self::saved_teasers( $post->ID );
		foreach ( array_unique( $network_ids ) as $network_id ) {
			$network = Network_Registry::get( $network_id );
			if ( ! $network ) {
				continue;
			}
			$blocker = $network->share_blocker( $post );
			if ( '' !== $blocker ) {
				$out[ $network_id ] = array(
					'teaser' => '',
					'error'  => $blocker,
				);
				continue;
			}
			$teaser             = Teaser_Generator::generate( $post, $network );
			$out[ $network_id ] = is_wp_error( $teaser )
				? array(
					'teaser' => '',
					'error'  => $teaser->get_error_message(),
				)
				: array(
					'teaser' => $teaser,
					'error'  => '',
				);
			if ( ! is_wp_error( $teaser ) ) {
				$saved[ $network_id ] = $teaser;
			}
		}
		update_post_meta( $post->ID, self::TEASER_META, $saved );
		return $out;
	}

	/**
	 * Share to the chosen accounts with the given teasers.
	 *
	 * @param \WP_Post $post         Post.
	 * @param string[] $account_keys Accounts.
	 * @param array    $teasers      Network id => teaser text.
	 * @return array List of results for display.
	 */
	public static function share( \WP_Post $post, array $account_keys, array $teasers ) {
		$saved = array_merge( self::saved_teasers( $post->ID ), array_map( 'strval', $teasers ) );
		update_post_meta( $post->ID, self::TEASER_META, $saved );

		$results = array();
		foreach ( self::group_by_network( $account_keys ) as $network_id => $accounts ) {
			$network = Network_Registry::get( $network_id );
			$teaser  = isset( $teasers[ $network_id ] ) ? trim( (string) $teasers[ $network_id ] ) : '';

			foreach ( $accounts as $account ) {
				$message = '';
				$blocker = $network->share_blocker( $post );
				if ( '' !== $blocker ) {
					$result = Share_Result::fail( $blocker );
				} elseif ( '' === $teaser ) {
					$result = Share_Result::fail( __( 'The teaser is empty.', 'blogshare' ) );
				} else {
					$message = $network->compose( $teaser, $post );
					try {
						$result = $network->share( $post, $account, $message );
					} catch ( \Throwable $e ) {
						$result = Share_Result::fail( $e->getMessage() );
					}
				}

				Share_Log::record( $post, $account, $message, $result );

				$results[] = array(
					'network'    => $network->label(),
					'account'    => $account['name'],
					'success'    => $result->success,
					'remote_url' => $result->remote_url,
					'error'      => $result->error,
				);
			}
		}
		return $results;
	}

	/**
	 * Teasers last generated or edited for a post.
	 *
	 * @param int $post_id Post id.
	 * @return array Network id => teaser.
	 */
	public static function saved_teasers( $post_id ) {
		$saved = get_post_meta( $post_id, self::TEASER_META, true );
		return is_array( $saved ) ? $saved : array();
	}
}
