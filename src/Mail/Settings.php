<?php
/**
 * Email delivery settings.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Mail;

use Pegwork\Api\Secrets;

/**
 * Reads and writes the email settings (docs/email-delivery-design.md section 6).
 *
 * `pegwork_mail` (autoloaded) holds everything but secrets. `pegwork_mail_secrets` (not autoloaded) holds the
 * sealed secrets (Pegwork\Api\Secrets, context `pegwork_mail:<name>`). A secret may instead come from a
 * wp-config constant, which then wins.
 */
final class Settings {

	/**
	 * Settings option.
	 */
	public const OPTION = 'pegwork_mail';

	/**
	 * Sealed secrets option.
	 */
	public const SECRETS = 'pegwork_mail_secrets';

	/**
	 * Transports.
	 */
	public const TRANSPORTS = array( 'default', 'smtp', 'google', 'microsoft' );

	/**
	 * SMTP encryption values: none, STARTTLS (PHPMailer `tls`), SSL/TLS on connect (PHPMailer `ssl`).
	 */
	public const ENCRYPTIONS = array( 'none', 'tls', 'ssl' );

	/**
	 * SMTP presets; `other` takes host, port, encryption and authentication from the settings.
	 */
	public const PRESETS = array(
		'gmail'     => array(
			'host'       => 'smtp.gmail.com',
			'port'       => 587,
			'encryption' => 'tls',
			'auth'       => true,
		),
		'microsoft' => array(
			'host'       => 'smtp.office365.com',
			'port'       => 587,
			'encryption' => 'tls',
			'auth'       => true,
		),
		'other'     => null,
	);

	/**
	 * Secret names.
	 */
	public const SECRET_NAMES = array( 'smtp_password', 'google_client_secret', 'google_refresh', 'microsoft_client_secret', 'microsoft_refresh' );

	/**
	 * The wp-config constants that win over a stored secret. Private; tests point them at other names, since a
	 * defined constant cannot be undefined within one PHP process.
	 *
	 * @var array<string, string>
	 */
	private static array $constants = array(
		'smtp_password'           => 'PEGWORK_MAIL_SMTP_PASSWORD',
		'google_client_secret'    => 'PEGWORK_MAIL_GOOGLE_CLIENT_SECRET',
		'microsoft_client_secret' => 'PEGWORK_MAIL_MICROSOFT_CLIENT_SECRET',
	);

	/**
	 * Default settings: WordPress default sending, unchanged behavior.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'transport'  => 'default',
			'from_email' => '',
			'from_name'  => '',
			'force_from' => false,
			'smtp'       => array(
				'preset'     => 'other',
				'host'       => '',
				'port'       => 587,
				'encryption' => 'tls',
				'auth'       => true,
				'username'   => '',
			),
			'google'     => array(
				'client_id' => '',
				'account'   => '',
			),
			'microsoft'  => array(
				'client_id' => '',
				'tenant'    => 'common',
				'account'   => '',
			),
			'status'     => array(
				'needs_signin'  => false,
				'last_error'    => '',
				'last_error_at' => 0,
			),
		);
	}

	/**
	 * The stored settings over the defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored   = get_option( self::OPTION, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$settings = self::defaults();
		foreach ( $settings as $key => $default ) {
			if ( ! array_key_exists( $key, $stored ) ) {
				continue;
			}
			$settings[ $key ] = is_array( $default ) ? array_merge( $default, is_array( $stored[ $key ] ) ? $stored[ $key ] : array() ) : $stored[ $key ];
		}
		if ( ! in_array( $settings['transport'], self::TRANSPORTS, true ) ) {
			$settings['transport'] = 'default';
		}
		return $settings;
	}

	/**
	 * Saves the settings (autoloaded: wp_mail() reads them on every send).
	 *
	 * @param array<string, mixed> $settings Settings, as from get().
	 */
	public static function update( array $settings ): void {
		update_option( self::OPTION, $settings, true );
	}

	/**
	 * The selected transport: default, smtp, google or microsoft.
	 */
	public static function transport(): string {
		return (string) self::get()['transport'];
	}

	/**
	 * The provider of an OAuth transport, or null for default and SMTP.
	 *
	 * @param string|null $transport Transport; the selected one when null.
	 */
	public static function provider( ?string $transport = null ): ?string {
		$transport = $transport ?? self::transport();
		return in_array( $transport, array( 'google', 'microsoft' ), true ) ? $transport : null;
	}

	/**
	 * Sanitizes a settings form submission over the current settings. Secrets are handled separately.
	 *
	 * @param array<string, mixed> $input   Unslashed form values.
	 * @param array<string, mixed> $current Current settings.
	 * @return array{0: array<string, mixed>, 1: string[]} Settings, and messages for values that were refused
	 *                                                    (those keep their current value).
	 */
	public static function sanitize( array $input, array $current ): array {
		$out    = $current;
		$errors = array();

		$transport        = sanitize_key( (string) ( $input['transport'] ?? '' ) );
		$out['transport'] = in_array( $transport, self::TRANSPORTS, true ) ? $transport : $current['transport'];

		$from = trim( (string) ( $input['from_email'] ?? '' ) );
		if ( '' === $from || is_email( $from ) ) {
			$out['from_email'] = '' === $from ? '' : sanitize_email( $from );
		} else {
			$errors[] = __( 'The From address is not a valid email address, so it was not changed.', 'pegwork' );
		}
		$out['from_name']  = sanitize_text_field( (string) ( $input['from_name'] ?? '' ) );
		$out['force_from'] = ! empty( $input['force_from'] );

		$smtp                  = is_array( $input['smtp'] ?? null ) ? $input['smtp'] : array();
		$preset                = sanitize_key( (string) ( $smtp['preset'] ?? '' ) );
		$out['smtp']           = $current['smtp'];
		$out['smtp']['preset'] = array_key_exists( $preset, self::PRESETS ) ? $preset : $current['smtp']['preset'];

		$host = strtolower( trim( (string) ( $smtp['host'] ?? '' ) ) );
		if ( '' === $host || self::valid_host( $host ) ) {
			$out['smtp']['host'] = $host;
		} else {
			$errors[] = __( 'The SMTP host is not a valid host name or IP address, so it was not changed.', 'pegwork' );
		}
		$port = trim( (string) ( $smtp['port'] ?? '' ) );
		if ( '' !== $port && ctype_digit( $port ) && (int) $port >= 1 && (int) $port <= 65535 ) {
			$out['smtp']['port'] = (int) $port;
		} elseif ( '' !== $port ) {
			$errors[] = __( 'The SMTP port must be a number from 1 to 65535, so it was not changed.', 'pegwork' );
		}
		$encryption                = sanitize_key( (string) ( $smtp['encryption'] ?? '' ) );
		$out['smtp']['encryption'] = in_array( $encryption, self::ENCRYPTIONS, true ) ? $encryption : $current['smtp']['encryption'];
		$out['smtp']['auth']       = ! empty( $smtp['auth'] );
		$out['smtp']['username']   = sanitize_text_field( (string) ( $smtp['username'] ?? '' ) );

		foreach ( array( 'google', 'microsoft' ) as $provider ) {
			$values    = is_array( $input[ $provider ] ?? null ) ? $input[ $provider ] : array();
			$client_id = trim( sanitize_text_field( (string) ( $values['client_id'] ?? '' ) ) );
			if ( $client_id !== $current[ $provider ]['client_id'] && '' !== $current[ $provider ]['account'] ) {
				// Another app: the stored sign-in belongs to the old one.
				$out[ $provider ]['account'] = '';
			}
			$out[ $provider ]['client_id'] = $client_id;
		}
		$tenant = trim( (string) ( $input['microsoft']['tenant'] ?? '' ) );
		if ( '' === $tenant ) {
			$out['microsoft']['tenant'] = 'common';
		} elseif ( self::valid_tenant( $tenant ) ) {
			$out['microsoft']['tenant'] = strtolower( $tenant );
		} else {
			$errors[] = __( 'The Microsoft tenant must be common, organizations, consumers, a tenant ID or a domain name, so it was not changed.', 'pegwork' );
		}

		return array( $out, $errors );
	}

	/**
	 * Whether a string is a host name or an IP address.
	 *
	 * @param string $host Host.
	 */
	public static function valid_host( string $host ): bool {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		return strlen( $host ) <= 253 && 1 === preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/i', $host );
	}

	/**
	 * Whether a string is a Microsoft tenant: common, organizations, consumers, a tenant ID (GUID) or a
	 * domain name. It becomes a path segment of the fixed sign-in URL, so nothing else is allowed.
	 *
	 * @param string $tenant Tenant.
	 */
	public static function valid_tenant( string $tenant ): bool {
		$tenant = strtolower( $tenant );
		if ( in_array( $tenant, array( 'common', 'organizations', 'consumers' ), true ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $tenant ) ) {
			return true;
		}
		return str_contains( $tenant, '.' ) && false === filter_var( $tenant, FILTER_VALIDATE_IP ) && self::valid_host( $tenant );
	}

	/**
	 * The SMTP connection to use: the preset's, or the settings' for `other`.
	 *
	 * @param array<string, mixed>|null $settings Settings; the stored ones when null.
	 * @return array{host: string, port: int, encryption: string, auth: bool, username: string}
	 */
	public static function smtp( ?array $settings = null ): array {
		$smtp   = ( $settings ?? self::get() )['smtp'];
		$preset = self::PRESETS[ $smtp['preset'] ] ?? null;
		$config = array(
			'host'       => (string) $smtp['host'],
			'port'       => (int) $smtp['port'],
			'encryption' => (string) $smtp['encryption'],
			'auth'       => (bool) $smtp['auth'],
			'username'   => (string) $smtp['username'],
		);
		return null === $preset ? $config : array_merge( $config, $preset );
	}

	/**
	 * The wp-config constant name for a secret, or null when it has none.
	 *
	 * @param string $name Secret name.
	 */
	public static function constant_name( string $name ): ?string {
		return self::$constants[ $name ] ?? null;
	}

	/**
	 * Where a secret comes from: `constant`, `saved`, `unreadable` (sealed with a key that has since changed)
	 * or `missing`.
	 *
	 * @param string $name Secret name.
	 */
	public static function secret_state( string $name ): string {
		$constant = self::constant_name( $name );
		if ( null !== $constant && defined( $constant ) && is_string( constant( $constant ) ) && '' !== constant( $constant ) ) {
			return 'constant';
		}
		$sealed = self::sealed()[ $name ] ?? '';
		if ( ! is_string( $sealed ) || '' === $sealed ) {
			return 'missing';
		}
		return null === Secrets::open( $sealed, self::context( $name ) ) ? 'unreadable' : 'saved';
	}

	/**
	 * A secret: the wp-config constant when defined, else the stored one.
	 *
	 * @param string $name Secret name.
	 * @return string|null Null when missing or unreadable.
	 */
	public static function secret( string $name ): ?string {
		$constant = self::constant_name( $name );
		if ( null !== $constant && defined( $constant ) && is_string( constant( $constant ) ) && '' !== constant( $constant ) ) {
			return (string) constant( $constant );
		}
		$sealed = self::sealed()[ $name ] ?? '';
		if ( ! is_string( $sealed ) || '' === $sealed ) {
			return null;
		}
		$plain = Secrets::open( $sealed, self::context( $name ) );
		return null === $plain || '' === $plain ? null : $plain;
	}

	/**
	 * Stores a secret sealed, or deletes it.
	 *
	 * @param string      $name  Secret name.
	 * @param string|null $value Secret; null or '' deletes it.
	 * @return bool False when it could not be sealed (no libsodium).
	 */
	public static function set_secret( string $name, ?string $value ): bool {
		$sealed = self::sealed();
		if ( null === $value || '' === $value ) {
			unset( $sealed[ $name ] );
		} else {
			$box = Secrets::seal( $value, self::context( $name ) );
			if ( '' === $box ) {
				return false;
			}
			$sealed[ $name ] = $box;
		}
		update_option( self::SECRETS, $sealed, false );
		return true;
	}

	/**
	 * Records the connection status of the selected OAuth transport.
	 *
	 * @param bool   $needs_signin Whether the refresh token was refused (sign in again).
	 * @param string $error        Last error message, '' to clear.
	 */
	public static function set_status( bool $needs_signin, string $error ): void {
		$settings           = self::get();
		$settings['status'] = array(
			'needs_signin'  => $needs_signin,
			'last_error'    => $error,
			'last_error_at' => '' === $error ? 0 : time(),
		);
		self::update( $settings );
	}

	/**
	 * Why the selected transport cannot send, or '' when it is configured. Used by the screen and Site Health.
	 *
	 * @param array<string, mixed>|null $settings Settings; the stored ones when null.
	 */
	public static function problem( ?array $settings = null ): string {
		$settings = $settings ?? self::get();
		switch ( $settings['transport'] ) {
			case 'smtp':
				$smtp = self::smtp( $settings );
				if ( '' === $smtp['host'] ) {
					return __( 'SMTP is selected but no SMTP host is set.', 'pegwork' );
				}
				if ( $smtp['auth'] && '' === $smtp['username'] ) {
					return __( 'SMTP sign-in is on but no username is set.', 'pegwork' );
				}
				return $smtp['auth'] ? self::secret_problem( 'smtp_password', __( 'SMTP password', 'pegwork' ) ) : '';
			case 'google':
			case 'microsoft':
				$provider = $settings['transport'];
				$label    = 'google' === $provider ? __( 'Google', 'pegwork' ) : __( 'Microsoft', 'pegwork' );
				if ( '' === $settings[ $provider ]['client_id'] ) {
					/* translators: %s: Google or Microsoft. */
					return sprintf( __( '%s sign-in is selected but no client ID is set.', 'pegwork' ), $label );
				}
				$secret = self::secret_problem( $provider . '_client_secret', __( 'client secret', 'pegwork' ) );
				if ( '' !== $secret ) {
					return $secret;
				}
				if ( ! empty( $settings['status']['needs_signin'] ) ) {
					/* translators: %s: Google or Microsoft. */
					return sprintf( __( 'The %s account connection needs signing in again: the provider no longer accepts it.', 'pegwork' ), $label );
				}
				$refresh = self::secret_state( $provider . '_refresh' );
				if ( 'unreadable' === $refresh ) {
					/* translators: %s: Google or Microsoft. */
					return sprintf( __( 'The %s account connection can no longer be read because the site\'s secret keys changed. Sign in again.', 'pegwork' ), $label );
				}
				if ( 'missing' === $refresh || '' === $settings[ $provider ]['account'] ) {
					/* translators: %s: Google or Microsoft. */
					return sprintf( __( '%s sign-in is selected but no account is connected yet.', 'pegwork' ), $label );
				}
				return '';
		}
		return '';
	}

	/**
	 * Why a secret is unusable, or ''.
	 *
	 * @param string $name  Secret name.
	 * @param string $label What it is, for the message.
	 */
	private static function secret_problem( string $name, string $label ): string {
		$state = self::secret_state( $name );
		if ( 'missing' === $state ) {
			/* translators: %s: secret name, such as SMTP password. */
			return sprintf( __( 'The %s is not set.', 'pegwork' ), $label );
		}
		if ( 'unreadable' === $state ) {
			/* translators: %s: secret name, such as SMTP password. */
			return sprintf( __( 'The saved %s can no longer be read because the site\'s secret keys (the wp-config salts or PEGWORK_SECRETS_KEY) changed. Enter it again.', 'pegwork' ), $label );
		}
		return '';
	}

	/**
	 * The sealed secrets option.
	 *
	 * @return array<string, string>
	 */
	private static function sealed(): array {
		$sealed = get_option( self::SECRETS, array() );
		return is_array( $sealed ) ? $sealed : array();
	}

	/**
	 * Sealing context of a secret.
	 *
	 * @param string $name Secret name.
	 */
	private static function context( string $name ): string {
		return 'pegwork_mail:' . $name;
	}
}
