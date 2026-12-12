<?php
/**
 * Sealed secrets.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Api;

/**
 * Encrypts secrets (SMTP passwords, OAuth client secrets and refresh tokens) for storage in options, so a
 * database copy or backup alone never reveals one. Part of the semver-stable public API (0.5.0).
 *
 * Uses libsodium `crypto_secretbox` (PHP bundles it; WordPress ships sodium_compat). Each context gets its own
 * key, `sodium_crypto_generichash( $context, $master )`, so a value sealed for one context does not open in
 * another. The master key is the wp-config constant `PEGWORK_SECRETS_KEY` (32 bytes, base64) when defined,
 * else it is derived from the wp-config salts (`wp_salt( 'secure_auth' )`, which is SECURE_AUTH_KEY and
 * SECURE_AUTH_SALT). Changing the salts or the constant makes stored secrets unreadable: open() then
 * returns null and the caller asks for them again.
 */
final class Secrets {

	/**
	 * Prefix of a sealed value, naming the format.
	 */
	private const PREFIX = 'pw1:';

	/**
	 * Name of the wp-config constant holding the master key. Private; tests point it at other names, since
	 * a defined constant cannot be changed within one PHP process.
	 *
	 * @var string
	 */
	private static string $constant = 'PEGWORK_SECRETS_KEY';

	/**
	 * Whether secrets can be sealed (libsodium or sodium_compat is loaded).
	 */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_generichash' );
	}

	/**
	 * Whether the master key comes from the wp-config constant rather than the salts.
	 */
	public static function from_constant(): bool {
		return defined( self::$constant ) && is_string( constant( self::$constant ) ) && '' !== constant( self::$constant );
	}

	/**
	 * Encrypts a secret.
	 *
	 * @param string $plain   Secret.
	 * @param string $context What the secret is for, such as `pegwork_mail:smtp_password`. Opening needs the same context.
	 * @return string Sealed value (ASCII), or '' when secrets are not available.
	 */
	public static function seal( string $plain, string $context ): string {
		if ( ! self::available() ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key( $context ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext stored as text.
	}

	/**
	 * Decrypts a sealed secret.
	 *
	 * @param string $sealed  Value from seal().
	 * @param string $context The context it was sealed with.
	 * @return string|null The secret, or null when the value is not one, was sealed for another context or
	 *                     the master key has changed since.
	 */
	public static function open( string $sealed, string $context ): ?string {
		if ( ! self::available() || ! str_starts_with( $sealed, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $sealed, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext stored as text.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::key( $context )
			);
		} catch ( \Throwable $e ) {
			return null;
		}
		return false === $plain ? null : $plain;
	}

	/**
	 * The key for one context.
	 *
	 * @param string $context Context.
	 */
	private static function key( string $context ): string {
		return sodium_crypto_generichash( $context, self::master() );
	}

	/**
	 * The 32-byte master key.
	 */
	private static function master(): string {
		if ( self::from_constant() ) {
			$value   = (string) constant( self::$constant );
			$decoded = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The constant is documented as base64.
			// Any other string still works as key material, hashed to 32 bytes.
			return false !== $decoded && SODIUM_CRYPTO_SECRETBOX_KEYBYTES === strlen( $decoded ) ? $decoded : sodium_crypto_generichash( $value );
		}
		return sodium_crypto_generichash( wp_salt( 'secure_auth' ) );
	}
}
