<?php
/**
 * Encrypts secrets (API keys, access tokens) before they are stored in the database.
 *
 * Uses libsodium secretbox (XSalsa20-Poly1305). The key comes from the
 * BLOGSHARE_ENCRYPTION_KEY constant when defined in wp-config.php, otherwise
 * it is derived from the site's WordPress salts. Changing the key or the
 * salts makes stored secrets unreadable, so accounts must then be reconnected.
 *
 * @package BlogShare
 */

namespace BlogShare;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Crypto {

	const PREFIX = 'bs1:';

	/**
	 * Encrypt a plain string. Returns an empty string for empty input.
	 *
	 * @param string $plain Secret to encrypt.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		return self::PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a value made by encrypt(). Returns an empty string when the
	 * value is empty, malformed, or was encrypted with a different key.
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		return false === $plain ? '' : $plain;
	}

	/**
	 * 32-byte encryption key.
	 *
	 * @return string
	 */
	private static function key() {
		if ( defined( 'BLOGSHARE_ENCRYPTION_KEY' ) && '' !== BLOGSHARE_ENCRYPTION_KEY ) {
			$material = (string) BLOGSHARE_ENCRYPTION_KEY;
		} else {
			$material = wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		}
		return sodium_crypto_generichash( 'blogshare|' . $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
