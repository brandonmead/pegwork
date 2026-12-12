<?php
/**
 * Email transport tests.
 *
 * @package Pegwork
 */

namespace Pegwork\Tests\Integration\Mail;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties.

use MockPHPMailer;
use Pegwork\Mail\Delivery;
use Pegwork\Mail\Log;
use Pegwork\Mail\Mailer;
use Pegwork\Mail\Settings;
use Pegwork\Tests\Support\MailTestCase;
use WP_Error;

require_once dirname( __DIR__, 2 ) . '/Support/MailTestCase.php';

/**
 * SMTP configuration, the mailer swap, and Gmail and Graph sends with recorded responses.
 */
class MailTransportTest extends MailTestCase {

	/**
	 * Last wp_mail_failed message.
	 *
	 * @var string|null
	 */
	private ?string $failure = null;

	/**
	 * Captures wp_mail_failed.
	 */
	public function set_up() {
		parent::set_up();
		$this->failure = null;
		add_action(
			'wp_mail_failed',
			function ( $error ) {
				$this->failure = $error instanceof WP_Error ? $error->get_error_message() : '';
			}
		);
	}

	/**
	 * Sends the standard test message with To, Cc and Bcc.
	 *
	 * @param bool $bcc Whether to add a Bcc recipient.
	 */
	private function send( bool $bcc = true ): bool {
		$headers = array( 'Cc: Board <board@example.org>' );
		if ( $bcc ) {
			$headers[] = 'Bcc: secret@example.org';
		}
		return wp_mail( 'Ann <ann@example.org>', 'Gift receipt', "Thank you.\nLine two.", $headers );
	}

	/**
	 * WordPress default changes nothing about the mailer.
	 */
	public function test_default_transport_leaves_the_mailer_alone() {
		$mailer = new MockPHPMailer( true );
		$mailer->isMail();
		Delivery::configure( $mailer );
		$this->assertSame( 'mail', $mailer->Mailer );
		$this->assertTrue( wp_mail( 'ann@example.org', 'Hi', 'Body' ) );
		$this->assertInstanceOf( MockPHPMailer::class, $GLOBALS['phpmailer'] );
	}

	/**
	 * SMTP: preset connection, password from the sealed secret, 15 s timeout; Other with no encryption turns
	 * opportunistic STARTTLS off and sends no credentials when sign-in is off.
	 */
	public function test_smtp_configuration() {
		$settings              = Settings::get();
		$settings['transport'] = 'smtp';
		$settings['smtp']      = array_merge(
			$settings['smtp'],
			array(
				'preset'   => 'gmail',
				'username' => 'office@example.org',
			)
		);
		Settings::update( $settings );
		Settings::set_secret( 'smtp_password', 'app password' );

		$mailer = new MockPHPMailer( true );
		Delivery::configure( $mailer );
		$this->assertSame( 'smtp', $mailer->Mailer );
		$this->assertSame( array( 'smtp.gmail.com', 587, 'tls', true, true ), array( $mailer->Host, $mailer->Port, $mailer->SMTPSecure, $mailer->SMTPAutoTLS, $mailer->SMTPAuth ) );
		$this->assertSame( array( 'office@example.org', 'app password', 15 ), array( $mailer->Username, $mailer->Password, $mailer->Timeout ) );

		$settings['smtp'] = array_merge(
			$settings['smtp'],
			array(
				'preset'     => 'other',
				'host'       => 'relay.example.org',
				'port'       => 25,
				'encryption' => 'none',
				'auth'       => false,
			)
		);
		Settings::update( $settings );
		$mailer = new MockPHPMailer( true );
		Delivery::configure( $mailer );
		$this->assertSame( array( 'relay.example.org', 25, '', false, false, '', '' ), array( $mailer->Host, $mailer->Port, $mailer->SMTPSecure, $mailer->SMTPAutoTLS, $mailer->SMTPAuth, $mailer->Username, $mailer->Password ) );
	}

	/**
	 * The saved sender replaces WordPress's default; a plugin's own From stays unless forced; Google and
	 * Microsoft always send as the connected account or the saved alias.
	 */
	public function test_from_address_and_name() {
		$this->assertSame( 'wordpress@example.org', Delivery::default_from() );
		$this->assertSame( 'wordpress@example.org', Delivery::from_email( 'wordpress@example.org' ) );

		$settings               = Settings::get();
		$settings['from_email'] = 'office@barn.org';
		$settings['from_name']  = 'Barn Office';
		Settings::update( $settings );
		$this->assertSame( 'office@barn.org', Delivery::from_email( 'wordpress@example.org' ) );
		$this->assertSame( 'shop@plugin.org', Delivery::from_email( 'shop@plugin.org' ) );
		$this->assertSame( 'Barn Office', Delivery::from_name( 'WordPress' ) );
		$this->assertSame( 'Shop', Delivery::from_name( 'Shop' ) );

		$settings['force_from'] = true;
		Settings::update( $settings );
		$this->assertSame( 'office@barn.org', Delivery::from_email( 'shop@plugin.org' ) );
		$this->assertSame( 'Barn Office', Delivery::from_name( 'Shop' ) );

		$this->connect( 'google', 'me@barn.org' );
		$settings               = Settings::get();
		$settings['from_email'] = '';
		$settings['force_from'] = false;
		Settings::update( $settings );
		$this->assertSame( 'me@barn.org', Delivery::from_email( 'shop@plugin.org' ) );
	}

	/**
	 * Google and Microsoft replace the global mailer with Pegwork's, on WordPress 6.7 (PHPMailer) and 6.8+
	 * (WP_PHPMailer) alike.
	 */
	public function test_mailer_swap() {
		$this->connect( 'google' );
		$this->respond( 'https://oauth2.googleapis.com/token', 200, $this->tokens( 'at-1' ) );
		$this->respond( 'https://gmail.googleapis.com/', 200, array( 'id' => 'm1' ) );
		$this->assertTrue( $this->send() );

		$mailer = $GLOBALS['phpmailer'];
		$this->assertInstanceOf( Mailer::class, $mailer );
		$this->assertSame( Delivery::MAILER, $mailer->Mailer );
		$this->assertSame( class_exists( 'WP_PHPMailer', false ) ? 'WP_PHPMailer' : 'PHPMailer\PHPMailer\PHPMailer', get_parent_class( $mailer ) );
		$this->assertTrue( method_exists( $mailer, 'pegworkapiSend' ) );
	}

	/**
	 * Gmail: refresh, then send the raw MIME with To, Cc, Subject and an explicit Bcc header; the token is
	 * cached for the next send.
	 */
	public function test_gmail_send() {
		$this->connect( 'google' );
		$this->respond( 'https://oauth2.googleapis.com/token', 200, $this->tokens( 'at-1' ) );
		$this->respond( 'https://gmail.googleapis.com/', 200, array( 'id' => 'm1' ) );
		$this->respond( 'https://gmail.googleapis.com/', 200, array( 'id' => 'm2' ) );

		$this->assertTrue( $this->send() );
		$this->assertCount( 2, $this->requests );
		list( $token, $send ) = $this->requests;
		$this->assertSame( 'https://oauth2.googleapis.com/token', $token['url'] );
		$this->assertSame( 'refresh_token', $token['body']['grant_type'] );
		$this->assertSame( 'refresh-abc', $token['body']['refresh_token'] );
		$this->assertSame( 'client-secret-xyz', $token['body']['client_secret'] );
		$this->assertSame( 15, $token['timeout'] );

		$this->assertSame( 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send', $send['url'] );
		$this->assertSame( 'Bearer at-1', $send['headers']['Authorization'] );
		$this->assertSame( 'application/json', $send['headers']['Content-Type'] );
		$mime = $this->mime( $send );
		$this->assertMatchesRegularExpression( '/^To: Ann <ann@example\.org>\r$/m', $mime );
		$this->assertMatchesRegularExpression( '/^Cc: Board <board@example\.org>\r$/m', $mime );
		$this->assertMatchesRegularExpression( '/^Bcc: secret@example\.org\r$/m', $mime );
		$this->assertMatchesRegularExpression( '/^Subject: Gift receipt\r$/m', $mime );
		$this->assertMatchesRegularExpression( '/^From: .*<office@example\.org>\r$/m', $mime );
		$this->assertStringContainsString( "\r\n\r\nThank you.", $mime );

		// Cached token: no second refresh.
		$this->assertTrue( $this->send( false ) );
		$this->assertCount( 3, $this->requests );
		$this->assertStringNotContainsString( 'Bcc:', $this->mime( $this->requests[2] ) );

		$rows = Log::query();
		$this->assertSame( array( 'sent', 'sent' ), array_column( $rows, 'status' ) );
		$this->assertSame( array( 'ann@example.org', 'board@example.org', 'secret@example.org' ), $rows[1]['to'] );
		$this->assertSame( 'google', $rows[0]['transport'] );
	}

	/**
	 * A 401 forgets the cached token, refreshes and sends once more.
	 */
	public function test_401_refreshes_and_retries() {
		$this->connect( 'google' );
		$this->respond( 'https://oauth2.googleapis.com/token', 200, $this->tokens( 'at-1' ) );
		$this->respond( 'https://gmail.googleapis.com/', 401, array( 'error' => array( 'message' => 'Invalid Credentials' ) ) );
		$this->respond( 'https://oauth2.googleapis.com/token', 200, $this->tokens( 'at-2' ) );
		$this->respond( 'https://gmail.googleapis.com/', 200, array( 'id' => 'm1' ) );

		$this->assertTrue( $this->send() );
		$this->assertCount( 4, $this->requests );
		$this->assertSame( 'Bearer at-2', $this->requests[3]['headers']['Authorization'] );
		$this->assertNull( $this->failure );
	}

	/**
	 * `invalid_grant` marks the connection "needs signing in again" and fails the send with the provider's
	 * text, which reaches wp_mail_failed and the log; no token is logged.
	 */
	public function test_invalid_grant_needs_signin() {
		$this->connect( 'google' );
		$this->respond(
			'https://oauth2.googleapis.com/token',
			400,
			array(
				'error'             => 'invalid_grant',
				'error_description' => 'Token has been expired or revoked.',
			)
		);

		$this->assertFalse( $this->send() );
		$this->assertStringContainsString( 'Token has been expired or revoked.', (string) $this->failure );
		$this->assertTrue( Settings::get()['status']['needs_signin'] );
		$this->assertStringContainsString( 'needs signing in again', Settings::problem() );

		$row = Log::query()[0];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertStringContainsString( 'Token has been expired or revoked.', $row['error'] );
		$this->assertStringNotContainsString( 'refresh-abc', $row['error'] );
	}

	/**
	 * Graph without Bcc: MIME, base64, text/plain, 202. A provider error's message reaches wp_mail_failed.
	 */
	public function test_graph_mime_send_and_error_text() {
		$this->connect( 'microsoft' );
		$this->respond( 'https://login.microsoftonline.com/common/oauth2/v2.0/token', 200, $this->tokens( 'at-1', 'refresh-rotated' ) );
		$this->respond( 'https://graph.microsoft.com/', 202 );

		$this->assertTrue( $this->send( false ) );
		list( $token, $send ) = $this->requests;
		$this->assertSame( 'offline_access https://graph.microsoft.com/Mail.Send openid email', $token['body']['scope'] );
		$this->assertSame( 'refresh-rotated', Settings::secret( 'microsoft_refresh' ) );
		$this->assertSame( 'https://graph.microsoft.com/v1.0/me/sendMail', $send['url'] );
		$this->assertSame( 'text/plain', $send['headers']['Content-Type'] );
		$mime = $this->mime( $send );
		$this->assertMatchesRegularExpression( '/^To: Ann <ann@example\.org>\r$/m', $mime );
		$this->assertMatchesRegularExpression( '/^Cc: Board <board@example\.org>\r$/m', $mime );
		$this->assertMatchesRegularExpression( '/^Subject: Gift receipt\r$/m', $mime );
		$this->assertStringNotContainsString( 'Bcc', $mime );

		$this->respond(
			'https://graph.microsoft.com/',
			403,
			array(
				'error' => array(
					'code'    => 'ErrorSendAsDenied',
					'message' => 'The user account which was used to submit this request does not have the right to send mail on behalf of the specified sending account.',
				),
			)
		);
		$this->assertFalse( $this->send( false ) );
		$this->assertSame( 'Microsoft refused the email: The user account which was used to submit this request does not have the right to send mail on behalf of the specified sending account.', $this->failure );
	}

	/**
	 * Graph with Bcc: the JSON message form, with bccRecipients (Graph's MIME send does not document Bcc).
	 */
	public function test_graph_bcc_uses_json() {
		$this->connect( 'microsoft' );
		$settings                        = Settings::get();
		$settings['microsoft']['tenant'] = 'organizations';
		Settings::update( $settings );
		$this->respond( 'https://login.microsoftonline.com/organizations/oauth2/v2.0/token', 200, $this->tokens( 'at-1' ) );
		$this->respond( 'https://graph.microsoft.com/', 202 );

		$this->assertTrue( $this->send() );
		$send = $this->requests[1];
		$this->assertSame( 'application/json', $send['headers']['Content-Type'] );
		$json = json_decode( (string) $send['body'], true );
		$this->assertSame( 'Gift receipt', $json['message']['subject'] );
		$this->assertSame( 'Text', $json['message']['body']['contentType'] );
		$this->assertSame( "Thank you.\nLine two.", $json['message']['body']['content'] );
		$this->assertSame(
			array(
				array(
					'emailAddress' => array(
						'address' => 'ann@example.org',
						'name'    => 'Ann',
					),
				),
			),
			$json['message']['toRecipients']
		);
		$this->assertSame( 'board@example.org', $json['message']['ccRecipients'][0]['emailAddress']['address'] );
		$this->assertSame( array( array( 'emailAddress' => array( 'address' => 'secret@example.org' ) ) ), $json['message']['bccRecipients'] );
		$this->assertSame( 'office@example.org', $json['message']['from']['emailAddress']['address'] );
	}

	/**
	 * Without a connected account the send fails, never falling back to WordPress default.
	 */
	public function test_no_connection_fails_without_fallback() {
		$this->connect( 'google' );
		Settings::set_secret( 'google_refresh', null );
		$this->assertFalse( $this->send() );
		$this->assertStringContainsString( 'No account is connected', (string) $this->failure );
		$this->assertSame( array(), $this->requests );
	}
}
