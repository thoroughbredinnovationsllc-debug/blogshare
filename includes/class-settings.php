<?php
/**
 * Plugin settings stored in a single non-autoloaded option.
 * Secret fields are encrypted at rest with Crypto.
 *
 * @package BlogShare
 */

namespace BlogShare;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {

	const OPTION = 'blogshare_settings';

	/** Fields that are stored encrypted. */
	const SECRET_FIELDS = array( 'anthropic_api_key', 'meta_app_secret', 'linkedin_client_secret' );

	const DEFAULT_MODEL = 'claude-sonnet-5-5';

	/**
	 * Raw stored settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $stored ) ? $stored : array(),
			array(
				'anthropic_api_key'      => '',
				'anthropic_model'        => self::DEFAULT_MODEL,
				'meta_app_id'            => '',
				'meta_app_secret'        => '',
				'meta_config_id'         => '',
				'linkedin_client_id'     => '',
				'linkedin_client_secret' => '',
				'brand_voice'            => '',
			)
		);
	}

	/**
	 * Read a setting. Secret fields are returned decrypted.
	 *
	 * @param string $key Setting name.
	 * @return string
	 */
	public static function get( $key ) {
		if ( 'anthropic_api_key' === $key && defined( 'BLOGSHARE_ANTHROPIC_API_KEY' ) && '' !== BLOGSHARE_ANTHROPIC_API_KEY ) {
			return (string) BLOGSHARE_ANTHROPIC_API_KEY;
		}
		if ( 'meta_app_secret' === $key && defined( 'BLOGSHARE_META_APP_SECRET' ) && '' !== BLOGSHARE_META_APP_SECRET ) {
			return (string) BLOGSHARE_META_APP_SECRET;
		}
		if ( 'linkedin_client_secret' === $key && defined( 'BLOGSHARE_LINKEDIN_CLIENT_SECRET' ) && '' !== BLOGSHARE_LINKEDIN_CLIENT_SECRET ) {
			return (string) BLOGSHARE_LINKEDIN_CLIENT_SECRET;
		}
		$all   = self::all();
		$value = isset( $all[ $key ] ) ? (string) $all[ $key ] : '';
		return in_array( $key, self::SECRET_FIELDS, true ) ? Crypto::decrypt( $value ) : $value;
	}

	/**
	 * Whether a secret is set (from wp-config or the database), without decrypting it for display.
	 *
	 * @param string $key Secret name.
	 * @return bool
	 */
	public static function has( $key ) {
		return '' !== self::get( $key );
	}

	/**
	 * Whether a secret is supplied by a wp-config.php constant.
	 *
	 * @param string $key Secret name.
	 * @return bool
	 */
	public static function from_constant( $key ) {
		$map = array(
			'anthropic_api_key'      => 'BLOGSHARE_ANTHROPIC_API_KEY',
			'meta_app_secret'        => 'BLOGSHARE_META_APP_SECRET',
			'linkedin_client_secret' => 'BLOGSHARE_LINKEDIN_CLIENT_SECRET',
		);
		return isset( $map[ $key ] ) && defined( $map[ $key ] ) && '' !== constant( $map[ $key ] );
	}

	/**
	 * Save settings. Empty secret inputs keep the existing secret.
	 *
	 * @param array $input Unsanitized input.
	 */
	public static function save( array $input ) {
		$current = self::all();

		foreach ( array( 'anthropic_model', 'meta_app_id', 'meta_config_id', 'linkedin_client_id' ) as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$current[ $field ] = sanitize_text_field( wp_unslash( $input[ $field ] ) );
			}
		}
		if ( isset( $input['brand_voice'] ) ) {
			$current['brand_voice'] = sanitize_textarea_field( wp_unslash( $input['brand_voice'] ) );
		}
		if ( '' === $current['anthropic_model'] ) {
			$current['anthropic_model'] = self::DEFAULT_MODEL;
		}

		foreach ( self::SECRET_FIELDS as $field ) {
			$value = isset( $input[ $field ] ) ? trim( sanitize_text_field( wp_unslash( $input[ $field ] ) ) ) : '';
			if ( '' !== $value ) {
				$current[ $field ] = Crypto::encrypt( $value );
			}
			if ( ! empty( $input[ 'clear_' . $field ] ) ) {
				$current[ $field ] = '';
			}
		}

		update_option( self::OPTION, $current, false );
	}
}
