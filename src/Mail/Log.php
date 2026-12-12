<?php
/**
 * Email delivery log.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Mail;

use WP_Error;

/**
 * Records every wp_mail() call that reaches PHPMailer, whatever the transport (including WordPress default),
 * from `wp_mail_succeeded` and `wp_mail_failed`: time (UTC), recipients (To, Cc and Bcc addresses), subject,
 * transport, result, error and source (filter `pegwork_mail_source`). Message bodies are never stored.
 * A daily cron deletes rows older than `pegwork_mail_log_days` (default 30; 0 turns logging off).
 */
final class Log {

	/**
	 * Prune cron hook.
	 */
	public const PRUNE_HOOK = 'pegwork_mail_log_prune';

	/**
	 * Default retention in days.
	 */
	public const DAYS = 30;

	/**
	 * Most rows query() returns.
	 */
	public const MAX_LIMIT = 500;

	/**
	 * Rows deleted per prune query.
	 */
	private const BATCH = 1000;

	/**
	 * Hooks logging and the prune job, and schedules the job daily unless it is pending.
	 */
	public static function register(): void {
		if ( has_action( 'wp_mail_succeeded', array( self::class, 'succeeded' ) ) ) {
			return;
		}
		add_action( 'wp_mail_succeeded', array( self::class, 'succeeded' ) );
		add_action( 'wp_mail_failed', array( self::class, 'failed' ) );
		add_action( self::PRUNE_HOOK, array( self::class, 'cron' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	/**
	 * Schedules the prune job unless it is pending. Hooked to init.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK );
		}
	}

	/**
	 * Retention in days; 0 turns logging off.
	 */
	public static function days(): int {
		/**
		 * Filters how many days the email delivery log keeps rows. 0 turns logging off (and the next daily
		 * prune empties the log).
		 *
		 * @param int $days Days, default 30.
		 */
		return max( 0, (int) apply_filters( 'pegwork_mail_log_days', self::DAYS ) );
	}

	/**
	 * Logs a sent email. Hooked to wp_mail_succeeded.
	 *
	 * @param mixed $mail_data wp_mail() data: to, subject, message, headers, attachments.
	 */
	public static function succeeded( $mail_data ): void {
		self::record( is_array( $mail_data ) ? $mail_data : array(), 'sent', '' );
	}

	/**
	 * Logs a failed email. Hooked to wp_mail_failed.
	 *
	 * @param mixed $error WP_Error with the PHPMailer message and the wp_mail() data.
	 */
	public static function failed( $error ): void {
		if ( ! $error instanceof WP_Error ) {
			return;
		}
		$data = $error->get_error_data();
		self::record( is_array( $data ) ? $data : array(), 'failed', $error->get_error_message() );
	}

	/**
	 * Inserts a row.
	 *
	 * @param array<string, mixed> $mail_data wp_mail() data.
	 * @param string               $status    `sent` or `failed`.
	 * @param string               $error     Error message.
	 */
	public static function record( array $mail_data, string $status, string $error ): void {
		global $wpdb;
		if ( 0 === self::days() ) {
			return;
		}

		/**
		 * Filters the source recorded with an email in the delivery log, such as `forms` or `barncrm-receipt`.
		 * Add the filter just before calling wp_mail() and remove it after.
		 *
		 * @param string               $source    Source, default ''.
		 * @param array<string, mixed> $mail_data wp_mail() data: to, subject, message, headers, attachments.
		 */
		$source = (string) apply_filters( 'pegwork_mail_source', '', $mail_data );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Own log table; no WordPress API for it.
		$wpdb->insert(
			Schema::table(),
			array(
				'created_at'   => gmdate( 'Y-m-d H:i:s' ),
				'to_addresses' => implode( ', ', self::recipients( $mail_data ) ),
				'subject'      => mb_substr( (string) ( $mail_data['subject'] ?? '' ), 0, 255 ),
				'transport'    => Settings::transport(),
				'status'       => 'sent' === $status ? 'sent' : 'failed',
				'error'        => mb_substr( $error, 0, 1000 ),
				'source'       => mb_substr( sanitize_text_field( $source ), 0, 64 ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * The To, Cc and Bcc addresses of a wp_mail() call, without display names.
	 *
	 * The hooks get only the headers wp_mail() did not parse, so Cc and Bcc come from the global
	 * PHPMailer, which still holds this message's recipients when its To list matches; otherwise (a hook
	 * fired by other code) from Cc and Bcc lines left in the data.
	 *
	 * @param array<string, mixed> $mail_data wp_mail() data.
	 * @return string[]
	 */
	public static function recipients( array $mail_data ): array {
		$to = $mail_data['to'] ?? array();
		$to = self::addresses( is_array( $to ) ? $to : explode( ',', (string) $to ) );

		global $phpmailer;
		if ( $phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer ) {
			$mailer_to = array_column( $phpmailer->getToAddresses(), 0 );
			if ( array_map( 'strtolower', $mailer_to ) === array_map( 'strtolower', $to ) ) {
				return array_values( array_unique( array_merge( $to, array_column( $phpmailer->getCcAddresses(), 0 ), array_column( $phpmailer->getBccAddresses(), 0 ) ) ) );
			}
		}

		$list    = array();
		$headers = $mail_data['headers'] ?? array();
		$headers = is_array( $headers ) ? $headers : explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
		foreach ( $headers as $header ) {
			if ( ! is_string( $header ) || ! str_contains( $header, ':' ) ) {
				continue;
			}
			list( $name, $content ) = explode( ':', $header, 2 );
			if ( in_array( strtolower( trim( $name ) ), array( 'cc', 'bcc' ), true ) ) {
				$list = array_merge( $list, explode( ',', $content ) );
			}
		}
		return array_values( array_unique( array_merge( $to, self::addresses( $list ) ) ) );
	}

	/**
	 * Addresses without display names, as wp_mail() splits `Name <address>`.
	 *
	 * @param array<int, mixed> $entries Entries.
	 * @return string[]
	 */
	private static function addresses( array $entries ): array {
		$addresses = array();
		foreach ( $entries as $address ) {
			$address = trim( (string) $address );
			if ( preg_match( '/<(.+)>/', $address, $matches ) ) {
				$address = trim( $matches[1] );
			}
			if ( '' !== $address ) {
				$addresses[] = $address;
			}
		}
		return $addresses;
	}

	/**
	 * Reads log rows, newest first.
	 *
	 * @param array<string, mixed> $args `status` (`sent`, `failed` or '' for both; default ''), `limit` (1 to 500;
	 *                                   default 50), `offset` (default 0), `since` (Unix time; default 0).
	 * @return array<int, array{id: int, created_at: string, to: string[], subject: string, transport: string, status: string, error: string, source: string}>
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;
		$status = in_array( $args['status'] ?? '', array( 'sent', 'failed' ), true ) ? $args['status'] : '';
		$limit  = max( 1, min( self::MAX_LIMIT, (int) ( $args['limit'] ?? 50 ) ) );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$since  = gmdate( 'Y-m-d H:i:s', max( 0, (int) ( $args['since'] ?? 0 ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own log table, read on demand.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, created_at, to_addresses, subject, transport, status, error, source FROM %i WHERE created_at >= %s AND ( %s = \'\' OR status = %s ) ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
				Schema::table(),
				$since,
				$status,
				$status,
				$limit,
				$offset
			),
			ARRAY_A
		);

		return array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Counts log rows.
	 *
	 * @param string $status `sent`, `failed` or '' (both).
	 * @param int    $since  Unix time; only rows from then on.
	 */
	public static function count( string $status = '', int $since = 0 ): int {
		global $wpdb;
		$status = in_array( $status, array( 'sent', 'failed' ), true ) ? $status : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own log table, read on demand.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE created_at >= %s AND ( %s = \'\' OR status = %s )',
				Schema::table(),
				gmdate( 'Y-m-d H:i:s', max( 0, $since ) ),
				$status,
				$status
			)
		);
	}

	/**
	 * Cron callback.
	 */
	public static function cron(): void {
		self::prune( time() );
	}

	/**
	 * Deletes rows past the retention (every row when logging is off).
	 *
	 * @param int $now Unix time.
	 * @return int Rows deleted.
	 */
	public static function prune( int $now ): int {
		global $wpdb;
		$days    = self::days();
		$cutoff  = 0 === $days ? '9999-12-31 23:59:59' : gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
		$deleted = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own log table.
			$batch    = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s LIMIT %d', Schema::table(), $cutoff, self::BATCH ) );
			$deleted += $batch;
		} while ( self::BATCH === $batch );
		return $deleted;
	}

	/**
	 * Rows sent to an address (To, Cc or Bcc), newest first, for the personal data exporter.
	 *
	 * @param string $email  Address.
	 * @param int    $limit  Rows.
	 * @param int    $offset Rows to skip.
	 * @return array<int, array{id: int, created_at: string, to: string[], subject: string, transport: string, status: string, error: string, source: string}>
	 */
	public static function by_address( string $email, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return array();
		}
		// An exact item of the ", " separated list: a@x.org must not match ba@x.org.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own log table, read on demand.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, created_at, to_addresses, subject, transport, status, error, source FROM %i WHERE FIND_IN_SET( %s, REPLACE( LOWER( to_addresses ), \', \', \',\' ) ) > 0 ORDER BY id DESC LIMIT %d OFFSET %d',
				Schema::table(),
				$email,
				max( 1, $limit ),
				max( 0, $offset )
			),
			ARRAY_A
		);
		return array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Deletes rows by ID.
	 *
	 * @param int[] $ids Row IDs.
	 * @return int Rows deleted.
	 */
	public static function delete( array $ids ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Own log table; one %d per ID.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', Schema::table(), ...$ids ) );
	}

	/**
	 * Shapes a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array{id: int, created_at: string, to: string[], subject: string, transport: string, status: string, error: string, source: string}
	 */
	private static function row( array $row ): array {
		$to = array_values( array_filter( array_map( 'trim', explode( ',', (string) $row['to_addresses'] ) ) ) );
		return array(
			'id'         => (int) $row['id'],
			'created_at' => (string) $row['created_at'],
			'to'         => $to,
			'subject'    => (string) $row['subject'],
			'transport'  => (string) $row['transport'],
			'status'     => (string) $row['status'],
			'error'      => (string) $row['error'],
			'source'     => (string) $row['source'],
		);
	}
}
