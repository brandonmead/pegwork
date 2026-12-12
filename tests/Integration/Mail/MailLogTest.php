<?php
/**
 * Email delivery log, privacy, Site Health, notice and CLI tests.
 *
 * @package Pegwork
 */

namespace Pegwork\Tests\Integration\Mail;

use Pegwork\Admin\Email;
use Pegwork\Api\Mail;
use Pegwork\Cli\MailCommand;
use Pegwork\Mail\Health;
use Pegwork\Mail\Log;
use Pegwork\Mail\Privacy;
use Pegwork\Mail\Schema;
use Pegwork\Mail\Settings;
use Pegwork\Tests\Support\MailTestCase;
use WP_Error;

require_once dirname( __DIR__, 2 ) . '/Support/MailTestCase.php';

/**
 * Rows for sent and failed email on every transport, retention, privacy export and erase, Site Health, the
 * failure notice, the log screen and `wp pegwork mail`.
 */
class MailLogTest extends MailTestCase {

	/**
	 * Logs a failure as wp_mail() reports one.
	 *
	 * @param string $to      Recipient.
	 * @param string $message Error.
	 */
	private function fail_mail( string $to, string $message = 'SMTP Error: Could not connect to SMTP host.' ): void {
		$error = new WP_Error(
			'wp_mail_failed',
			$message,
			array(
				'to'      => array( $to ),
				'subject' => 'Receipt',
				'headers' => array(),
			)
		);
		do_action( 'wp_mail_failed', $error ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as wp_mail() does.
	}

	/**
	 * Inserts a row at a time.
	 *
	 * @param string $to     Recipients.
	 * @param int    $time   Unix time.
	 * @param string $status Status.
	 */
	private function row( string $to, int $time, string $status = 'sent' ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture.
			Schema::table(),
			array(
				'created_at'   => gmdate( 'Y-m-d H:i:s', $time ),
				'to_addresses' => $to,
				'subject'      => 'Old',
				'transport'    => 'default',
				'status'       => $status,
				'error'        => '',
				'source'       => '',
			)
		);
	}

	/**
	 * WordPress default sends are logged with To, Cc and Bcc, the subject and the source filter; failures
	 * with the error. Bodies are never stored.
	 */
	public function test_logs_sent_and_failed() {
		$source = static fn() => 'forms';
		add_filter( 'pegwork_mail_source', $source );
		$this->assertTrue( wp_mail( array( 'Ann <ann@example.org>', 'bob@example.org' ), '<b>Hi</b>', 'Secret body text', array( 'Cc: cc@example.org', 'Bcc: Hidden <bcc@example.org>' ) ) );
		remove_filter( 'pegwork_mail_source', $source );
		$this->fail_mail( 'carl@example.org' );

		$rows = Mail::log();
		$this->assertCount( 2, $rows );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertSame( 'SMTP Error: Could not connect to SMTP host.', $rows[0]['error'] );
		$this->assertSame( array( 'ann@example.org', 'bob@example.org', 'cc@example.org', 'bcc@example.org' ), $rows[1]['to'] );
		$this->assertSame( array( '<b>Hi</b>', 'default', 'sent', 'forms' ), array( $rows[1]['subject'], $rows[1]['transport'], $rows[1]['status'], $rows[1]['source'] ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $rows[1]['created_at'] );
		$this->assertSame( array( 'failed' ), array_column( Mail::log( array( 'status' => 'failed' ) ), 'status' ) );
		$this->assertCount( 1, Mail::log( array( 'limit' => 1 ) ) );

		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE to_addresses LIKE %s OR subject LIKE %s OR error LIKE %s', Schema::table(), '%Secret body%', '%Secret body%', '%Secret body%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test check.
	}

	/**
	 * The daily prune deletes rows past retention; 0 days turns logging off and empties the log.
	 */
	public function test_prune_and_logging_off() {
		$now = time();
		$this->row( 'old@example.org', $now - 31 * DAY_IN_SECONDS );
		$this->row( 'new@example.org', $now - 29 * DAY_IN_SECONDS );
		$this->assertSame( 1, Log::prune( $now ) );
		$this->assertSame( array( array( 'new@example.org' ) ), array_column( Mail::log(), 'to' ) );
		$this->assertNotFalse( wp_next_scheduled( Log::PRUNE_HOOK ) );

		$off = static fn() => 0;
		add_filter( 'pegwork_mail_log_days', $off );
		wp_mail( 'x@example.org', 'S', 'B' );
		$this->assertCount( 1, Mail::log() );
		$this->assertSame( 1, Log::prune( $now ) );
		$this->assertSame( array(), Mail::log() );
		remove_filter( 'pegwork_mail_log_days', $off );
	}

	/**
	 * Export and erase match the exact recipient address, never a longer one containing it.
	 */
	public function test_privacy_export_and_erase() {
		$this->assertArrayHasKey( Privacy::ID, apply_filters( 'wp_privacy_personal_data_exporters', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertArrayHasKey( Privacy::ID, apply_filters( 'wp_privacy_personal_data_erasers', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$now = time();
		$this->row( 'Ann@Example.org, bob@example.org', $now );
		$this->row( 'joann@example.org', $now );
		$this->row( 'bob@example.org, ann@example.org', $now, 'failed' );

		$export = Privacy::export( 'ann@example.org' );
		$this->assertTrue( $export['done'] );
		$this->assertCount( 2, $export['data'] );
		$this->assertSame( 'Emails sent', $export['data'][0]['group_label'] );
		$this->assertSame( 'Failed', $export['data'][0]['data'][3]['value'] );

		$erase = Privacy::erase( 'ann@example.org' );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertTrue( $erase['done'] );
		$this->assertSame( array( array( 'joann@example.org' ) ), array_column( Mail::log(), 'to' ) );
	}

	/**
	 * Site Health: recommended on WordPress default alone, good when another plugin configures the mailer
	 * or a method works, critical for a missing secret, a needed sign-in or 5 failures in a row.
	 */
	public function test_site_health() {
		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertSame( array( Health::class, 'run' ), $tests['direct'][ Health::TEST ]['test'] );
		$this->assertSame( 'recommended', Health::run()['status'] );
		$this->assertStringContainsString( 'page=pegwork-email', Health::run()['actions'] );

		$other = static function () {};
		add_action( 'phpmailer_init', $other );
		$this->assertSame( 'good', Health::run()['status'] );
		remove_action( 'phpmailer_init', $other );

		$settings              = Settings::get();
		$settings['transport'] = 'smtp';
		$settings['smtp']      = array_merge(
			$settings['smtp'],
			array(
				'preset'   => 'gmail',
				'username' => 'me@gmail.com',
			)
		);
		Settings::update( $settings );
		$result = Health::run();
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'SMTP password is not set', $result['description'] );

		Settings::set_secret( 'smtp_password', 'pw' );
		$this->assertSame( 'good', Health::run()['status'] );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->fail_mail( 'a@example.org', 'Error ' . $i );
		}
		$result = Health::run();
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'Error 4', $result['description'] );

		$this->connect( 'microsoft' );
		Settings::set_status( true, 'AADSTS70008: expired' );
		$result = Health::run();
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'needs signing in again', $result['description'] );
	}

	/**
	 * Pegwork screens show failures in the last 24 hours and a needed sign-in; other screens do not.
	 */
	public function test_failure_notice() {
		$notice = static function ( string $screen ): string {
			set_current_screen( $screen );
			ob_start();
			Email::failure_notice();
			return (string) ob_get_clean();
		};
		$this->assertSame( '', $notice( 'toplevel_page_pegwork' ) );

		$this->row( 'old@example.org', time() - 2 * DAY_IN_SECONDS, 'failed' );
		$this->fail_mail( 'a@example.org' );
		$html = $notice( 'pegwork_page_pegwork-modules' );
		$this->assertStringContainsString( '1 email failed to send in the last 24 hours.', $html );
		$this->assertStringContainsString( 'tab=log&#038;status=failed', $html );
		$this->assertSame( '', $notice( 'dashboard' ) );

		$this->connect( 'google' );
		Settings::set_status( true, 'expired' );
		$this->assertStringContainsString( 'needs signing in again', $notice( 'toplevel_page_pegwork' ) );
		set_current_screen( 'front' );
	}

	/**
	 * The log tab lists rows escaped, filters failed ones, and counts both.
	 */
	public function test_log_screen() {
		wp_mail( 'ann@example.org', '<script>alert(1)</script>', 'B' );
		$this->fail_mail( 'bob@example.org', 'Bad <em>thing</em>' );

		$_GET = array( 'tab' => 'log' );
		ob_start();
		Email::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'All (2)', $html );
		$this->assertStringContainsString( 'Failed (1)', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringContainsString( 'Bad &lt;em&gt;thing&lt;/em&gt;', $html );

		$_GET = array(
			'tab'    => 'log',
			'status' => 'failed',
		);
		ob_start();
		Email::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'bob@example.org', $html );
		$this->assertStringNotContainsString( 'ann@example.org', $html );
		$this->assertStringContainsString( 'class="current" aria-current="page">Failed (1)', $html );
	}

	/**
	 * The test email and `wp pegwork mail status` and `log`.
	 */
	public function test_test_email_and_cli() {
		$result = Email::send_test( 'office@example.org' );
		$this->assertSame( 'Test email sent to office@example.org with WordPress default. Check that it arrived, and not in spam.', $result );
		$this->assertSame( 'test', Mail::log()[0]['source'] );

		$this->fail_mail( 'bob@example.org' );
		$status = MailCommand::status_data();
		$this->assertSame( array( 'default', '1', '1', '' ), array( $status['transport'], $status['failed_24h'], $status['sent_24h'], $status['problem'] ) );

		$settings              = Settings::get();
		$settings['transport'] = 'smtp';
		$settings['smtp']      = array_merge(
			$settings['smtp'],
			array(
				'host'     => 'smtp.example.org',
				'username' => 'u',
			)
		);
		Settings::update( $settings );
		Settings::set_secret( 'smtp_password', 'pw-secret' );
		$status = MailCommand::status_data();
		$this->assertSame( 'smtp.example.org:587', $status['smtp_host'] );
		$this->assertSame( 'saved', $status['smtp_password'] );
		$this->assertStringNotContainsString( 'pw-secret', (string) wp_json_encode( $status ) );

		$items = MailCommand::log_items( array( 'failed' => true ) );
		$this->assertCount( 1, $items );
		$this->assertSame( 'bob@example.org', $items[0]['to'] );
		$this->assertCount( 2, MailCommand::log_items( array( 'limit' => '5' ) ) );
	}
}
