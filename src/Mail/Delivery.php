<?php
/**
 * Email transports.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Mail;

/**
 * Routes wp_mail() through the selected transport (docs/email-delivery-design.md section 3). wp_mail() stays
 * the single entry point, so every caller, `wp_mail_failed` and `wp_mail_succeeded` work unchanged.
 *
 * - WordPress default: nothing changes but the From name and address, when set.
 * - SMTP: phpmailer_init switches PHPMailer to SMTP with the saved connection.
 * - Google and Microsoft: pre_wp_mail (before wp_mail() creates its mailer) replaces the global `$phpmailer`
 *   with Pegwork\Mail\Mailer, and phpmailer_init selects its `pegworkapi` mailer (ApiSend).
 *
 * There is deliberately no fallback to WordPress default when a provider fails: that would send mail that
 * fails SPF/DKIM alignment without anyone noticing. The failure is logged and fires wp_mail_failed.
 */
final class Delivery {

	/**
	 * PHPMailer `Mailer` value that makes postSend() call Mailer::pegworkapiSend().
	 */
	public const MAILER = 'pegworkapi';

	/**
	 * SMTP timeout in seconds.
	 */
	public const SMTP_TIMEOUT = 15;

	/**
	 * Hooks the transports. Safe to call more than once.
	 */
	public static function register(): void {
		if ( has_action( 'phpmailer_init', array( self::class, 'configure' ) ) ) {
			return;
		}
		// Late, so a filter that short-circuits wp_mail() earlier leaves the mailer alone.
		add_filter( 'pre_wp_mail', array( self::class, 'swap' ), 999 );
		add_action( 'phpmailer_init', array( self::class, 'configure' ) );
		add_filter( 'wp_mail_from', array( self::class, 'from_email' ), 20 );
		add_filter( 'wp_mail_from_name', array( self::class, 'from_name' ), 20 );
	}

	/**
	 * Puts Pegwork's mailer in the global `$phpmailer` when a Google or Microsoft transport is selected, so
	 * wp_mail() uses it. Hooked to pre_wp_mail; never short-circuits.
	 *
	 * @param mixed $result Short-circuit value from earlier filters.
	 * @return mixed The same value.
	 */
	public static function swap( $result ) {
		global $phpmailer;
		if ( null !== $result || null === Settings::provider() || $phpmailer instanceof Mailer ) {
			return $result;
		}
		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		if ( is_readable( ABSPATH . WPINC . '/class-wp-phpmailer.php' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
		}
		$phpmailer = new Mailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_mail() reuses the global mailer; this is how a transport replaces it.

		$phpmailer::$validator = static function ( $email ) {
			return (bool) is_email( $email );
		};
		return $result;
	}

	/**
	 * Configures PHPMailer for the selected transport. Hooked to phpmailer_init.
	 *
	 * @param mixed $phpmailer PHPMailer instance.
	 */
	public static function configure( $phpmailer ): void {
		if ( ! $phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer ) {
			return;
		}
		$transport = Settings::transport();
		if ( 'smtp' === $transport ) {
			$smtp = Settings::smtp();
			$phpmailer->isSMTP();
			// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties.
			$phpmailer->Host        = $smtp['host'];
			$phpmailer->Port        = $smtp['port'];
			$phpmailer->SMTPSecure  = 'none' === $smtp['encryption'] ? '' : $smtp['encryption'];
			$phpmailer->SMTPAutoTLS = 'none' !== $smtp['encryption'];
			$phpmailer->SMTPAuth    = $smtp['auth'];
			$phpmailer->Username    = $smtp['auth'] ? $smtp['username'] : '';
			$phpmailer->Password    = $smtp['auth'] ? (string) Settings::secret( 'smtp_password' ) : '';
			$phpmailer->Timeout     = self::SMTP_TIMEOUT;
			// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			return;
		}
		if ( null !== Settings::provider( $transport ) && $phpmailer instanceof Mailer ) {
			$phpmailer->Mailer = self::MAILER; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		}
	}

	/**
	 * The From address. The saved one replaces WordPress's default `wordpress@<site>`, and any other when
	 * "Use for every email" is on. For Google and Microsoft it is always used (the connected account when no
	 * address is saved), since the provider sends only as that account or its send-as aliases. Hooked to
	 * wp_mail_from, priority 20.
	 *
	 * @param mixed $email From address so far.
	 * @return mixed
	 */
	public static function from_email( $email ) {
		$settings = Settings::get();
		$provider = Settings::provider( $settings['transport'] );
		$ours     = (string) $settings['from_email'];
		if ( '' === $ours && null !== $provider ) {
			$ours = (string) $settings[ $provider ]['account'];
		}
		if ( '' === $ours ) {
			return $email;
		}
		if ( null !== $provider || $settings['force_from'] || self::default_from() === $email ) {
			return $ours;
		}
		return $email;
	}

	/**
	 * The From name: the saved one replaces WordPress's default `WordPress`, and any other when "Use for
	 * every email" is on. Hooked to wp_mail_from_name, priority 20.
	 *
	 * @param mixed $name From name so far.
	 * @return mixed
	 */
	public static function from_name( $name ) {
		$settings = Settings::get();
		$ours     = (string) $settings['from_name'];
		if ( '' === $ours ) {
			return $name;
		}
		return $settings['force_from'] || 'WordPress' === $name ? $ours : $name;
	}

	/**
	 * WordPress's default From address, `wordpress@` and the site's host without `www.`, as wp_mail() builds it.
	 */
	public static function default_from(): string {
		$host = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );
		return 'wordpress@' . ( str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host );
	}
}
