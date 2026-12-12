<?php
/**
 * WP-CLI: wp pegwork mail.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Cli;

use Pegwork\Admin\Email;
use Pegwork\Mail\Log;
use Pegwork\Mail\Settings;
use WP_CLI;
use WP_Error;

use function WP_CLI\Utils\format_items;

/**
 * Sends a test email and reads the email delivery status and log, as Pegwork > Email does.
 */
final class MailCommand {

	/**
	 * Sends a test email with the saved settings.
	 *
	 * ## OPTIONS
	 *
	 * <to>
	 * : Address to send to.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pegwork mail test office@example.org
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 */
	public function test( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI signature.
		$to = sanitize_email( (string) ( $args[0] ?? '' ) );
		if ( ! is_email( $to ) ) {
			WP_CLI::error( 'Give a valid email address.' );
		}
		$result = Email::send_test( $to );
		if ( $result instanceof WP_Error ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( $result );
	}

	/**
	 * Shows the sending method, sender, connection and recent failures.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pegwork mail status
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 */
	public function status( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI signature.
		$status = self::status_data();
		$format = $assoc_args['format'] ?? 'table';
		if ( 'table' === $format ) {
			$items = array();
			foreach ( $status as $key => $value ) {
				$items[] = array(
					'key'   => $key,
					'value' => $value,
				);
			}
			format_items( 'table', $items, array( 'key', 'value' ) );
		} else {
			format_items( $format, array( $status ), array_keys( $status ) );
		}
		if ( '' !== $status['problem'] ) {
			WP_CLI::warning( $status['problem'] );
		}
	}

	/**
	 * The status shown by `wp pegwork mail status`. Secrets appear only as where they come from.
	 *
	 * @return array<string, string>
	 */
	public static function status_data(): array {
		$settings = Settings::get();
		$provider = Settings::provider( $settings['transport'] );
		$problem  = Settings::problem( $settings );
		$status   = array(
			'transport'    => $settings['transport'],
			'from_email'   => $settings['from_email'],
			'from_name'    => $settings['from_name'],
			'force_from'   => $settings['force_from'] ? 'yes' : 'no',
			'account'      => null === $provider ? '' : $settings[ $provider ]['account'],
			'needs_signin' => ! empty( $settings['status']['needs_signin'] ) ? 'yes' : 'no',
			'problem'      => $problem,
			'failed_24h'   => (string) Log::count( 'failed', time() - DAY_IN_SECONDS ),
			'sent_24h'     => (string) Log::count( 'sent', time() - DAY_IN_SECONDS ),
			'log_days'     => (string) Log::days(),
		);
		if ( 'smtp' === $settings['transport'] ) {
			$smtp                    = Settings::smtp( $settings );
			$status['smtp_host']     = $smtp['host'] . ':' . $smtp['port'];
			$status['smtp_password'] = Settings::secret_state( 'smtp_password' );
		}
		return array_map( 'strval', $status );
	}

	/**
	 * Lists logged emails, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--failed]
	 * : Only failed emails.
	 *
	 * [--limit=<n>]
	 * : Most rows to show (1 to 500).
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pegwork mail log --failed --limit=50
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 */
	public function log( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI signature.
		format_items( $assoc_args['format'] ?? 'table', self::log_items( $assoc_args ), array( 'id', 'time', 'to', 'subject', 'transport', 'status', 'error', 'source' ) );
	}

	/**
	 * The rows shown by `wp pegwork mail log`.
	 *
	 * @param array<string, string> $assoc_args `failed`, `limit`.
	 * @return array<int, array<string, mixed>>
	 */
	public static function log_items( array $assoc_args ): array {
		$rows = Log::query(
			array(
				'status' => ! empty( $assoc_args['failed'] ) ? 'failed' : '',
				'limit'  => (int) ( $assoc_args['limit'] ?? 20 ),
			)
		);
		return array_map(
			static fn( array $row ) => array(
				'id'        => $row['id'],
				'time'      => $row['created_at'] . ' UTC',
				'to'        => implode( ', ', $row['to'] ),
				'subject'   => $row['subject'],
				'transport' => $row['transport'],
				'status'    => $row['status'],
				'error'     => $row['error'],
				'source'    => $row['source'],
			),
			$rows
		);
	}
}
