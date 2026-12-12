<?php
/**
 * Site Health test for email delivery.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Mail;

use Pegwork\Admin\Email;

/**
 * Adds a Site Health test (Tools > Site Health):
 *
 * - critical: the selected transport cannot send (a missing or unreadable secret, a connection that needs
 *   signing in again), or the last 5 emails all failed;
 * - recommended: WordPress default sending with nothing else configuring the mailer (no other plugin hooks
 *   phpmailer_init or pre_wp_mail, and wp_mail() is core's), since that mail usually fails SPF/DKIM/DMARC
 *   alignment;
 * - good otherwise.
 */
final class Health {

	/**
	 * Test ID.
	 */
	public const TEST = 'pegwork_mail';

	/**
	 * Consecutive failures that make the test critical.
	 */
	public const FAILURES = 5;

	/**
	 * Hooks the test. Safe to call more than once.
	 */
	public static function register(): void {
		if ( ! has_filter( 'site_status_tests', array( self::class, 'tests' ) ) ) {
			add_filter( 'site_status_tests', array( self::class, 'tests' ) );
		}
	}

	/**
	 * Adds the test. Hooked to site_status_tests.
	 *
	 * @param mixed $tests Tests by kind.
	 * @return mixed
	 */
	public static function tests( $tests ) {
		if ( is_array( $tests ) ) {
			$tests['direct'][ self::TEST ] = array(
				'label' => __( 'Pegwork email delivery', 'pegwork' ),
				'test'  => array( self::class, 'run' ),
			);
		}
		return $tests;
	}

	/**
	 * Runs the test.
	 *
	 * @return array<string, mixed>
	 */
	public static function run(): array {
		$settings  = Settings::get();
		$transport = $settings['transport'];
		$problem   = Settings::problem( $settings );
		if ( '' !== $problem ) {
			return self::result( 'critical', __( 'Pegwork cannot send email with the selected method', 'pegwork' ), $problem );
		}

		$last = Log::query( array( 'limit' => self::FAILURES ) );
		if ( self::FAILURES === count( $last ) && array( 'failed' ) === array_values( array_unique( array_column( $last, 'status' ) ) ) ) {
			return self::result(
				'critical',
				/* translators: %d: number of emails. */
				sprintf( __( 'The last %d emails failed to send', 'pegwork' ), self::FAILURES ),
				/* translators: %s: error message. */
				sprintf( __( 'The most recent error was: %s', 'pegwork' ), '' !== $last[0]['error'] ? $last[0]['error'] : __( 'none recorded', 'pegwork' ) )
			);
		}

		if ( 'default' === $transport ) {
			if ( self::other_mailer() ) {
				return self::result( 'good', __( 'Email is sent by WordPress with another plugin configuring the mailer', 'pegwork' ), __( 'Pegwork is set to WordPress default sending, and another plugin configures how email is sent.', 'pegwork' ) );
			}
			return self::result(
				'recommended',
				__( 'Email is sent with the server\'s default mailer', 'pegwork' ),
				__( 'Emails from this site (form notifications, automation emails) are sent by the web server. They are not signed for your organization\'s domain, so they often fail SPF, DKIM and DMARC checks and land in spam or are dropped. Send them through your Google Workspace, Gmail, Microsoft 365 or Outlook.com account, or another SMTP server, on Pegwork > Email.', 'pegwork' )
			);
		}

		$labels = array(
			'smtp'      => __( 'an SMTP server', 'pegwork' ),
			'google'    => __( 'Google', 'pegwork' ),
			'microsoft' => __( 'Microsoft', 'pegwork' ),
		);
		return self::result(
			'good',
			/* translators: %s: transport, such as Google. */
			sprintf( __( 'Pegwork sends email through %s', 'pegwork' ), $labels[ $transport ] ?? $transport ),
			__( 'The selected sending method is configured. Pegwork > Email shows the delivery log.', 'pegwork' )
		);
	}

	/**
	 * Whether something other than Pegwork configures or replaces the mailer.
	 */
	public static function other_mailer(): bool {
		global $wp_filter;
		foreach ( array( 'phpmailer_init', 'pre_wp_mail' ) as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'] ?? null;
					if ( ! ( is_array( $function ) && is_string( $function[0] ?? null ) && str_starts_with( $function[0], 'Pegwork\\' ) ) ) {
						return true;
					}
				}
			}
		}
		$wp_mail = new \ReflectionFunction( 'wp_mail' );
		return ! str_ends_with( str_replace( '\\', '/', (string) $wp_mail->getFileName() ), WPINC . '/pluggable.php' );
	}

	/**
	 * A Site Health result.
	 *
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Label.
	 * @param string $description Description (plain text).
	 * @return array<string, mixed>
	 */
	private static function result( string $status, string $label, string $description ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Email', 'pegwork' ),
				'color' => 'good' === $status ? 'blue' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => 'good' === $status ? '' : '<p><a href="' . esc_url( Email::url() ) . '">' . esc_html__( 'Open Pegwork > Email', 'pegwork' ) . '</a></p>',
			'test'        => self::TEST,
		);
	}
}
