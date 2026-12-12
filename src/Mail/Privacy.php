<?php
/**
 * Personal data exporter and eraser for the email delivery log.
 *
 * @package Pegwork
 */

declare( strict_types=1 );

namespace Pegwork\Mail;

/**
 * Registers the delivery log with Tools > Export Personal Data and Erase Personal Data, matched by recipient
 * address (To, Cc or Bcc). The eraser deletes the matching rows. Adds suggested text to Settings > Privacy.
 */
final class Privacy {

	/**
	 * Exporter and eraser ID.
	 */
	public const ID = 'pegwork-mail-log';

	/**
	 * Rows per exporter or eraser page.
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Hooks the exporter, eraser and policy text. Safe to call more than once.
	 */
	public static function register(): void {
		if ( ! has_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) ) ) {
			add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
			add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
			add_action( 'admin_init', array( self::class, 'policy' ) );
		}
	}

	/**
	 * Adds the exporter.
	 *
	 * @param mixed $exporters Exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function exporters( $exporters ): array {
		$exporters             = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Pegwork email delivery log', 'pegwork' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param mixed $erasers Erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function erasers( $erasers ): array {
		$erasers             = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Pegwork email delivery log', 'pegwork' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Exports one page of the emails logged to an address.
	 *
	 * @param string $email Address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$rows = Log::by_address( (string) $email, self::PAGE_SIZE, ( max( 1, (int) $page ) - 1 ) * self::PAGE_SIZE );
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'pegwork-mail-log',
				'group_label' => __( 'Emails sent', 'pegwork' ),
				'item_id'     => 'pegwork-mail-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Time', 'pegwork' ),
						'value' => get_date_from_gmt( $row['created_at'], 'Y-m-d H:i:s' ),
					),
					array(
						'name'  => __( 'Recipients', 'pegwork' ),
						'value' => implode( ', ', $row['to'] ),
					),
					array(
						'name'  => __( 'Subject', 'pegwork' ),
						'value' => $row['subject'],
					),
					array(
						'name'  => __( 'Result', 'pegwork' ),
						'value' => 'sent' === $row['status'] ? __( 'Sent', 'pegwork' ) : __( 'Failed', 'pegwork' ),
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PAGE_SIZE,
		);
	}

	/**
	 * Deletes one batch of the rows logged to an address. Each call starts from the first remaining row.
	 *
	 * @param string $email Address.
	 * @param int    $page  Page (unused: the previous batch is gone).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		unset( $page );
		$rows    = Log::by_address( (string) $email, self::PAGE_SIZE );
		$removed = Log::delete( array_column( $rows, 'id' ) );
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $rows ) < self::PAGE_SIZE || 0 === $removed,
		);
	}

	/**
	 * Adds suggested privacy policy text. Hooked to admin_init.
	 */
	public static function policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = __( 'When this site sends you an email, it keeps a delivery record for up to 30 days: the time, your email address, the subject and whether it was sent. The message itself is not stored. If the site sends email through Google or Microsoft, the message passes through that provider.', 'pegwork' );
		wp_add_privacy_policy_content( __( 'Pegwork email', 'pegwork' ), wp_kses_post( '<p>' . esc_html( $text ) . '</p>' ) );
	}
}
