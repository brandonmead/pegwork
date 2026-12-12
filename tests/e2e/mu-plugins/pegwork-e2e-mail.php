<?php
/**
 * Plugin Name: Pegwork E2E email catcher
 * Description: Test-only mail catcher for the Pegwork > Email browser tests. While switched on (POST pegwork-e2e/v1/email/catch), short-circuits wp_mail() (pre_wp_mail, last, overriding the forms and automation helpers) so nothing leaves the test site, keeps the caught emails in an option, and reports each as delivered (wp_mail_succeeded) or, for addresses starting with "fail@", as failed (wp_mail_failed), so the delivery log records them. Admin-only REST routes switch it, read the caught emails, and reset email settings and the log. Not shipped.
 *
 * @package Pegwork
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Test helper: clears the log table, fires core mail hooks.

add_filter(
	'pre_wp_mail',
	static function ( $result, $atts ) {
		// Last, and overriding: the forms and automation helpers short-circuit every email earlier.
		if ( ! get_option( 'pegwork_e2e_email_catch' ) ) {
			return $result;
		}
		$to       = is_array( $atts['to'] ) ? $atts['to'] : explode( ',', (string) $atts['to'] );
		$caught   = (array) get_option( 'pegwork_e2e_email_caught', array() );
		$caught[] = array(
			'to'      => array_map( 'trim', $to ),
			'subject' => (string) $atts['subject'],
		);
		update_option( 'pegwork_e2e_email_caught', $caught, false );

		$data = array(
			'to'          => $to,
			'subject'     => $atts['subject'],
			'message'     => $atts['message'],
			'headers'     => $atts['headers'],
			'attachments' => $atts['attachments'],
		);
		foreach ( $to as $address ) {
			if ( str_starts_with( strtolower( trim( $address ) ), 'fail@' ) ) {
				do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Mailbox unavailable (e2e mail catcher).', $data ) );
				return false;
			}
		}
		do_action( 'wp_mail_succeeded', $data );
		return true;
	},
	PHP_INT_MAX,
	2
);

add_action(
	'rest_api_init',
	static function () {
		$admin = static fn() => current_user_can( 'manage_options' );

		// Switches the catcher on or off.
		register_rest_route(
			'pegwork-e2e/v1',
			'/email/catch',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $request ) {
					update_option( 'pegwork_e2e_email_catch', rest_sanitize_boolean( $request['on'] ) ? 1 : 0 );
					return rest_ensure_response( true );
				},
			)
		);

		// The caught emails, oldest first.
		register_rest_route(
			'pegwork-e2e/v1',
			'/email/caught',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static fn() => rest_ensure_response( array_values( (array) get_option( 'pegwork_e2e_email_caught', array() ) ) ),
			)
		);

		// Forgets caught emails, email settings, secrets and the delivery log.
		register_rest_route(
			'pegwork-e2e/v1',
			'/email/reset',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function () {
					global $wpdb;
					delete_option( 'pegwork_e2e_email_caught' );
					delete_option( 'pegwork_mail' );
					delete_option( 'pegwork_mail_secrets' );
					$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'pegwork_mail_log' ) );
					return rest_ensure_response( true );
				},
			)
		);
	}
);
