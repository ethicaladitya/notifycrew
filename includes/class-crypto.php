<?php
/**
 * Encryption at rest for saved credentials (webhook URLs, tokens).
 *
 * @package Aditya\NotifyCrew
 */

namespace Aditya\NotifyCrew;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Crypto
 *
 * Sodium secretbox keyed from AUTH_KEY. A value saved before the site's keys changed decrypts to ''.
 */
class Crypto {

	/**
	 * Encrypt a setting value.
	 *
	 * @param string $value Plain text value.
	 * @return string
	 */
	public static function encrypt( string $value ): string {
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $value, $nonce, self::key() );
		return base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a setting value.
	 *
	 * @param string $encoded Encrypted value.
	 * @return string Plain text, or '' when it can't be decrypted.
	 */
	public static function decrypt( string $encoded ): string {
		try {
			$decoded = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $decoded ) {
				return '';
			}
			$nonce  = substr( $decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = substr( $decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
			return false !== $plain ? $plain : '';
		} catch ( \Exception $e ) {
			return '';
		}
	}

	/**
	 * 32-byte key derived from the site's AUTH_KEY.
	 *
	 * @return string
	 */
	private static function key(): string {
		$key = defined( 'AUTH_KEY' ) ? AUTH_KEY : wp_salt();
		return substr( hash( 'sha256', $key, true ), 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
