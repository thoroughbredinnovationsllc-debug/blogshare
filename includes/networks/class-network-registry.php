<?php
/**
 * Holds the available network modules.
 *
 * @package BlogShare
 */

namespace BlogShare\Networks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Network_Registry {

	/** @var Network[]|null */
	private static $networks = null;

	/**
	 * All networks keyed by id.
	 *
	 * @return Network[]
	 */
	public static function all() {
		if ( null === self::$networks ) {
			/**
			 * Filter the list of network modules.
			 *
			 * @param Network[] $networks Network instances.
			 */
			$list           = apply_filters( 'blogshare_networks', array( new Facebook(), new Instagram(), new LinkedIn() ) );
			self::$networks = array();
			foreach ( $list as $network ) {
				if ( $network instanceof Network ) {
					self::$networks[ $network->id() ] = $network;
				}
			}
		}
		return self::$networks;
	}

	/**
	 * One network by id, or null.
	 *
	 * @param string $id Network id.
	 * @return Network|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}
}
