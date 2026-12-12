<?php
/**
 * Email delivery: read access.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Api;

use Pegwork\Mail\Log;
use Pegwork\Mail\Settings;

/**
 * Read access to Pegwork's email delivery (Pegwork > Email). Part of the semver-stable public API (0.5.0).
 * Send email with wp_mail() as usual: Pegwork routes it through the selected transport and logs it. Tag an
 * email's log row with the `pegwork_mail_source` filter; change retention with `pegwork_mail_log_days`.
 */
final class Mail {

	/**
	 * The selected transport: `default` (WordPress default), `smtp`, `google` or `microsoft`.
	 */
	public static function transport(): string {
		return Settings::transport();
	}

	/**
	 * Reads the delivery log, newest first.
	 *
	 * @param array<string, mixed> $args `status` (`sent`, `failed` or '' for both; default ''), `limit` (1 to 500;
	 *                                   default 50), `offset` (default 0), `since` (Unix time; default 0).
	 * @return array<int, array{id: int, created_at: string, to: string[], subject: string, transport: string, status: string, error: string, source: string}>
	 *         `created_at` is UTC (`Y-m-d H:i:s`); `to` holds the To, Cc and Bcc addresses.
	 */
	public static function log( array $args = array() ): array {
		return Log::query( $args );
	}
}
