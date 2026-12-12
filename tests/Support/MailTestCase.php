<?php
/**
 * Base test case for email delivery.
 *
 * @package Pegwork
 */

namespace Pegwork\Tests\Support;

use MockPHPMailer;
use Pegwork\Mail\Schema;
use Pegwork\Mail\Settings;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Starts each test with default email settings, an administrator, recorded HTTP requests answered from a
 * queue of canned responses (pre_http_request), and redirects captured as exceptions. Restores the test
 * suite's mock mailer afterwards, since the Google and Microsoft transports replace the global one.
 */
abstract class MailTestCase extends WP_UnitTestCase {

	/**
	 * Requests made: url, method, headers, body.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	protected array $requests = array();

	/**
	 * Canned responses, in order: url prefix, code, body.
	 *
	 * @var array<int, array{0: string, 1: int, 2: string}>
	 */
	protected array $responses = array();

	/**
	 * Resets settings and hooks the HTTP and redirect captures.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Settings::SECRETS );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test reset of the log table.
		foreach ( array( 'google', 'microsoft' ) as $provider ) {
			delete_transient( 'pegwork_mail_token_' . $provider );
		}

		$this->requests  = array();
		$this->responses = array();
		add_filter( 'pre_http_request', array( $this, 'http' ), 10, 3 );
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( 'redirect:' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test signal, never printed.
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Restores the mock mailer and request globals.
	 */
	public function tear_down() {
		$mailer = new MockPHPMailer( true );

		$mailer::$validator   = static function ( $email ) {
			return (bool) is_email( $email );
		};
		$GLOBALS['phpmailer'] = $mailer; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the test suite's mailer.
		$_POST                = array();
		$_GET                 = array();
		$_REQUEST             = array();
		parent::tear_down();
	}

	/**
	 * Queues a canned response for the next request whose URL starts with the prefix.
	 *
	 * @param string       $prefix URL prefix.
	 * @param int          $code   HTTP status.
	 * @param array|string $body   Body (arrays are JSON encoded).
	 */
	protected function respond( string $prefix, int $code, $body = '' ): void {
		$this->responses[] = array( $prefix, $code, is_array( $body ) ? (string) wp_json_encode( $body ) : $body );
	}

	/**
	 * Answers requests from the queue and records them. Hooked to pre_http_request.
	 *
	 * @param mixed  $preempt Preempt value.
	 * @param array  $args    Request arguments.
	 * @param string $url     URL.
	 * @return array Response.
	 */
	public function http( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'     => $url,
			'method'  => $args['method'] ?? 'GET',
			'headers' => $args['headers'] ?? array(),
			'body'    => $args['body'] ?? '',
			'timeout' => $args['timeout'] ?? null,
		);
		foreach ( $this->responses as $i => $response ) {
			if ( str_starts_with( $url, $response[0] ) ) {
				unset( $this->responses[ $i ] );
				return array(
					'headers'  => array(),
					'body'     => $response[2],
					'response' => array(
						'code'    => $response[1],
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		}
		$this->fail( 'Unexpected HTTP request: ' . $url );
	}

	/**
	 * Selects a Google or Microsoft transport with a client and a connected account.
	 *
	 * @param string $provider google or microsoft.
	 * @param string $account  Connected address.
	 */
	protected function connect( string $provider, string $account = 'office@example.org' ): void {
		$settings                           = Settings::get();
		$settings['transport']              = $provider;
		$settings[ $provider ]['client_id'] = 'client-123';
		$settings[ $provider ]['account']   = $account;
		Settings::update( $settings );
		Settings::set_secret( $provider . '_client_secret', 'client-secret-xyz' );
		Settings::set_secret( $provider . '_refresh', 'refresh-abc' );
	}

	/**
	 * A token endpoint response.
	 *
	 * @param string      $access  Access token.
	 * @param string|null $refresh Refresh token, if any.
	 * @param string      $email   Account address for an ID token, '' for none.
	 * @return array<string, mixed>
	 */
	protected function tokens( string $access, ?string $refresh = null, string $email = '' ): array {
		$tokens = array(
			'access_token' => $access,
			'expires_in'   => 3599,
			'token_type'   => 'Bearer',
		);
		if ( null !== $refresh ) {
			$tokens['refresh_token'] = $refresh;
		}
		if ( '' !== $email ) {
			$payload            = rtrim( strtr( base64_encode( (string) wp_json_encode( array( 'email' => $email ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test JWT.
			$tokens['id_token'] = 'eyJhbGciOiJub25lIn0.' . $payload . '.sig';
		}
		return $tokens;
	}

	/**
	 * Decodes the MIME message of a recorded Gmail or Graph MIME request.
	 *
	 * @param array<string, mixed> $request Recorded request.
	 */
	protected function mime( array $request ): string {
		if ( str_contains( (string) $request['url'], 'gmail' ) ) {
			$raw = json_decode( (string) $request['body'], true )['raw'];
			return (string) base64_decode( strtr( $raw, '-_', '+/' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test decode.
		}
		return (string) base64_decode( (string) $request['body'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test decode.
	}
}
