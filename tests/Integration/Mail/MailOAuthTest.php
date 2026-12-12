<?php
/**
 * Google and Microsoft sign-in tests.
 *
 * @package Pegwork
 */

namespace Pegwork\Tests\Integration\Mail;

use Pegwork\Admin\Email;
use Pegwork\Mail\OAuth;
use Pegwork\Mail\Settings;
use Pegwork\Tests\Support\MailTestCase;
use RuntimeException;
use WP_Error;
use WPDieException;

require_once dirname( __DIR__, 2 ) . '/Support/MailTestCase.php';

/**
 * Authorization code flow with PKCE: the sign-in URL, the callback (bad, reused and good state), disconnect.
 */
class MailOAuthTest extends MailTestCase {

	/**
	 * Saves a client for a provider and selects it, without a connection.
	 *
	 * @param string $provider google or microsoft.
	 */
	private function client( string $provider ): void {
		$this->connect( $provider );
		Settings::set_secret( $provider . '_refresh', null );
		$settings                         = Settings::get();
		$settings[ $provider ]['account'] = '';
		Settings::update( $settings );
	}

	/**
	 * Query arguments of a URL.
	 *
	 * @param string $url URL.
	 * @return array<string, string>
	 */
	private function query( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return $query;
	}

	/**
	 * The pending sign-in of the current user.
	 *
	 * @return array<string, string>
	 */
	private function pending(): array {
		return (array) get_transient( 'pegwork_mail_oauth_' . get_current_user_id() );
	}

	/**
	 * Google: fixed endpoint, redirect URI without a query string, PKCE S256, offline access with consent.
	 */
	public function test_google_sign_in_url() {
		$this->client( 'google' );
		$url = OAuth::start( 'google' );
		$this->assertIsString( $url );
		$this->assertStringStartsWith( 'https://accounts.google.com/o/oauth2/v2/auth?', $url );

		$query   = $this->query( $url );
		$pending = $this->pending();
		$this->assertSame( 'client-123', $query['client_id'] );
		$this->assertSame( admin_url( 'admin-post.php' ), $query['redirect_uri'] );
		$this->assertStringNotContainsString( '?', $query['redirect_uri'] );
		$this->assertSame( 'code', $query['response_type'] );
		$this->assertSame( 'openid email https://www.googleapis.com/auth/gmail.send', $query['scope'] );
		$this->assertSame( array( 'offline', 'consent', 'S256' ), array( $query['access_type'], $query['prompt'], $query['code_challenge_method'] ) );
		$this->assertSame( $pending['state'], $query['state'] );
		$this->assertSame( 43, strlen( $pending['state'] ) );
		$this->assertSame( rtrim( strtr( base64_encode( hash( 'sha256', $pending['verifier'], true ) ), '+/', '-_' ), '=' ), $query['code_challenge'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE check.
		$this->assertSame( 'google', $pending['provider'] );
	}

	/**
	 * Microsoft: the tenant in the fixed login URL, Graph scopes with offline access.
	 */
	public function test_microsoft_sign_in_url() {
		$this->client( 'microsoft' );
		$settings                        = Settings::get();
		$settings['microsoft']['tenant'] = 'consumers';
		Settings::update( $settings );

		$url = OAuth::start( 'microsoft' );
		$this->assertStringStartsWith( 'https://login.microsoftonline.com/consumers/oauth2/v2.0/authorize?', $url );
		$this->assertSame( 'offline_access https://graph.microsoft.com/Mail.Send openid email', $this->query( $url )['scope'] );
		$this->assertSame( 'query', $this->query( $url )['response_mode'] );
	}

	/**
	 * Without a client ID and secret there is nothing to sign in to; the Connect button redirects to the
	 * provider once there is.
	 */
	public function test_start_needs_client_and_connect_redirects() {
		$this->assertInstanceOf( WP_Error::class, OAuth::start( 'google' ) );

		$this->client( 'google' );
		$fields   = array( '_wpnonce' => wp_create_nonce( Email::CONNECT ) );
		$_POST    = $fields;
		$_REQUEST = $fields;
		try {
			Email::handle_connect();
			$this->fail( 'No redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringStartsWith( 'redirect:https://accounts.google.com/o/oauth2/v2/auth?', $e->getMessage() );
		}
	}

	/**
	 * A wrong or missing state is refused and makes no request; the pending sign-in survives it.
	 */
	public function test_bad_state_is_refused() {
		$this->client( 'google' );
		OAuth::start( 'google' );

		$result = OAuth::finish(
			array(
				'state' => 'forged',
				'code'  => 'c',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pegwork_mail_oauth_state', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
		$this->assertNotEmpty( $this->pending() );

		// Another user's pending sign-in does not count.
		$state = $this->pending()['state'];
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			'pegwork_mail_oauth_state',
			OAuth::finish(
				array(
					'state' => $state,
					'code'  => 'c',
				)
			)->get_error_code()
		);
	}

	/**
	 * Success exchanges the code with the verifier, stores the refresh token sealed and the account from the
	 * ID token; the same state cannot be used again.
	 */
	public function test_success_stores_sealed_refresh_token_and_rejects_reuse() {
		$this->client( 'microsoft' );
		OAuth::start( 'microsoft' );
		$pending = $this->pending();
		$this->respond( 'https://login.microsoftonline.com/common/oauth2/v2.0/token', 200, $this->tokens( 'at-1', 'refresh-new', 'Board@Barn.org' ) );

		$result = OAuth::finish(
			array(
				'state' => $pending['state'],
				'code'  => 'auth-code',
			)
		);
		$this->assertSame( 'Connected to Board@Barn.org. Emails will be sent through this account while its sign-in method is selected.', $result );
		$body = $this->requests[0]['body'];
		$this->assertSame( array( 'authorization_code', 'auth-code', $pending['verifier'], admin_url( 'admin-post.php' ), 'client-secret-xyz' ), array( $body['grant_type'], $body['code'], $body['code_verifier'], $body['redirect_uri'], $body['client_secret'] ) );
		$this->assertSame( 'refresh-new', Settings::secret( 'microsoft_refresh' ) );
		$this->assertStringNotContainsString( 'refresh-new', (string) wp_json_encode( get_option( Settings::SECRETS ) ) );
		$this->assertSame( 'Board@Barn.org', Settings::get()['microsoft']['account'] );
		$this->assertFalse( Settings::get()['status']['needs_signin'] );
		$this->assertSame( '', Settings::problem() );

		$again = OAuth::finish(
			array(
				'state' => $pending['state'],
				'code'  => 'auth-code',
			)
		);
		$this->assertSame( 'pegwork_mail_oauth_state', $again->get_error_code() );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * A refused consent, or a response without a refresh token, does not connect.
	 */
	public function test_denied_and_missing_refresh_token() {
		$this->client( 'google' );
		OAuth::start( 'google' );
		$denied = OAuth::finish(
			array(
				'state'             => $this->pending()['state'],
				'error'             => 'access_denied',
				'error_description' => '',
			)
		);
		$this->assertSame( 'Sign-in did not complete: access_denied', $denied->get_error_message() );

		OAuth::start( 'google' );
		$this->respond( 'https://oauth2.googleapis.com/token', 200, $this->tokens( 'at', null, 'me@example.org' ) );
		$missing = OAuth::finish(
			array(
				'state' => $this->pending()['state'],
				'code'  => 'c',
			)
		);
		$this->assertSame( 'pegwork_mail_oauth_refresh', $missing->get_error_code() );
		$this->assertSame( 'missing', Settings::secret_state( 'google_refresh' ) );
	}

	/**
	 * The admin-post.php callback needs manage_options, ignores requests without state, and redirects to the
	 * screen with the result.
	 */
	public function test_callback_endpoint() {
		$_GET = array();
		OAuth::callback(); // No state: not ours, returns quietly.

		$this->client( 'google' );
		OAuth::start( 'google' );
		$this->respond( 'https://oauth2.googleapis.com/token', 200, $this->tokens( 'at', 'r', 'me@example.org' ) );
		$_GET = array(
			'state' => $this->pending()['state'],
			'code'  => 'c',
		);
		try {
			OAuth::callback();
			$this->fail( 'No redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirect:' . Email::url(), $e->getMessage() );
		}
		$this->assertSame( 'me@example.org', Settings::get()['google']['account'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( WPDieException::class );
		OAuth::callback();
	}

	/**
	 * Disconnect revokes the Google token and forgets the connection.
	 */
	public function test_disconnect() {
		$this->connect( 'google' );
		$this->respond( 'https://oauth2.googleapis.com/revoke', 200 );
		$fields   = array(
			'provider' => 'google',
			'_wpnonce' => wp_create_nonce( Email::DISCONNECT ),
		);
		$_POST    = $fields;
		$_REQUEST = $fields;
		try {
			Email::handle_disconnect();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirect:' . Email::url(), $e->getMessage() );
		}
		$this->assertSame( 'https://oauth2.googleapis.com/revoke', $this->requests[0]['url'] );
		$this->assertSame( 'refresh-abc', $this->requests[0]['body']['token'] );
		$this->assertSame( 'missing', Settings::secret_state( 'google_refresh' ) );
		$this->assertSame( '', Settings::get()['google']['account'] );
		$this->assertStringContainsString( 'no account is connected', Settings::problem() );
	}
}
