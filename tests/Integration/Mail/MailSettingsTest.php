<?php
/**
 * Email settings and screen tests.
 *
 * @package Pegwork
 */

namespace Pegwork\Tests\Integration\Mail;

use Pegwork\Admin\Email;
use Pegwork\Mail\Settings;
use Pegwork\Tests\Support\MailTestCase;
use ReflectionProperty;
use RuntimeException;
use WPDieException;

require_once dirname( __DIR__, 2 ) . '/Support/MailTestCase.php';

/**
 * Settings sanitizing, secret handling (constants win, empty keeps the stored value, never echoed) and the
 * Pegwork > Email screen.
 */
class MailSettingsTest extends MailTestCase {

	/**
	 * Restores the secret constant names.
	 */
	public function tear_down() {
		$property = new ReflectionProperty( Settings::class, 'constants' );
		$property->setValue(
			null,
			array(
				'smtp_password'           => 'PEGWORK_MAIL_SMTP_PASSWORD',
				'google_client_secret'    => 'PEGWORK_MAIL_GOOGLE_CLIENT_SECRET',
				'microsoft_client_secret' => 'PEGWORK_MAIL_MICROSOFT_CLIENT_SECRET',
			)
		);
		parent::tear_down();
	}

	/**
	 * Posts the settings form.
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @param string|null          $nonce  Nonce, or null for a valid one.
	 * @return string Redirect location.
	 */
	private function save( array $fields, ?string $nonce = null ): string {
		$fields   = array_merge(
			array(
				'action'   => Email::SAVE,
				'_wpnonce' => $nonce ?? wp_create_nonce( Email::SAVE ),
			),
			$fields
		);
		$_POST    = wp_slash( $fields );
		$_REQUEST = wp_slash( $fields );
		try {
			Email::handle_save();
		} catch ( RuntimeException $e ) {
			return substr( $e->getMessage(), strlen( 'redirect:' ) );
		}
		$this->fail( 'The handler did not redirect.' );
	}

	/**
	 * Renders a tab of the screen.
	 *
	 * @param string $tab settings or log.
	 */
	private function render( string $tab = 'settings' ): string {
		$_GET = 'log' === $tab ? array( 'tab' => 'log' ) : array();
		ob_start();
		Email::render();
		return (string) ob_get_clean();
	}

	/**
	 * Upgrades start on WordPress default with nothing changed.
	 */
	public function test_defaults() {
		$this->assertSame( 'default', Settings::transport() );
		$this->assertSame( 'default', \Pegwork\Api\Mail::transport() );
		$this->assertSame( '', Settings::problem() );
	}

	/**
	 * Invalid values are refused with a message and keep the current value; valid ones are normalized.
	 */
	public function test_sanitize() {
		list( $out, $errors ) = Settings::sanitize(
			array(
				'transport'  => 'smtp',
				'from_email' => 'not an email',
				'from_name'  => ' <b>Barn</b> Office ',
				'force_from' => '1',
				'smtp'       => array(
					'preset'     => 'other',
					'host'       => 'smtp.example.org/evil',
					'port'       => '70000',
					'encryption' => 'ssl',
					'auth'       => '1',
					'username'   => 'office@example.org',
				),
				'microsoft'  => array(
					'client_id' => 'abc',
					'tenant'    => '../evil',
				),
			),
			Settings::defaults()
		);
		$this->assertCount( 4, $errors );
		$this->assertSame( 'smtp', $out['transport'] );
		$this->assertSame( '', $out['from_email'] );
		$this->assertSame( 'Barn Office', $out['from_name'] );
		$this->assertTrue( $out['force_from'] );
		$this->assertSame( '', $out['smtp']['host'] );
		$this->assertSame( 587, $out['smtp']['port'] );
		$this->assertSame( 'ssl', $out['smtp']['encryption'] );
		$this->assertSame( 'common', $out['microsoft']['tenant'] );

		list( $out, $errors ) = Settings::sanitize(
			array(
				'transport'  => 'bogus',
				'from_email' => 'office@example.org',
				'smtp'       => array(
					'host' => 'SMTP.Example.ORG',
					'port' => '465',
				),
				'microsoft'  => array( 'tenant' => '72F988BF-86F1-41AF-91AB-2D7CD011DB47' ),
			),
			Settings::defaults()
		);
		$this->assertSame( array(), $errors );
		$this->assertSame( 'default', $out['transport'] );
		$this->assertSame( 'office@example.org', $out['from_email'] );
		$this->assertSame( 'smtp.example.org', $out['smtp']['host'] );
		$this->assertSame( 465, $out['smtp']['port'] );
		$this->assertFalse( $out['smtp']['auth'] );
		$this->assertSame( '72f988bf-86f1-41af-91ab-2d7cd011db47', $out['microsoft']['tenant'] );

		foreach ( array( 'organizations', 'consumers', 'contoso.onmicrosoft.com' ) as $tenant ) {
			$this->assertTrue( Settings::valid_tenant( $tenant ), $tenant );
		}
		foreach ( array( 'a/b', 'contoso', '10.0.0.1', 'x?y' ) as $tenant ) {
			$this->assertFalse( Settings::valid_tenant( $tenant ), $tenant );
		}
	}

	/**
	 * Presets fix host, port and encryption; Other uses the saved ones.
	 */
	public function test_presets() {
		$settings         = Settings::defaults();
		$settings['smtp'] = array_merge(
			$settings['smtp'],
			array(
				'preset'   => 'gmail',
				'host'     => 'ignored.example.org',
				'port'     => 25,
				'username' => 'me@gmail.com',
			)
		);
		$smtp             = Settings::smtp( $settings );
		$this->assertSame( array( 'smtp.gmail.com', 587, 'tls', true ), array( $smtp['host'], $smtp['port'], $smtp['encryption'], $smtp['auth'] ) );
		$settings['smtp']['preset'] = 'microsoft';
		$this->assertSame( 'smtp.office365.com', Settings::smtp( $settings )['host'] );
		$settings['smtp']['preset'] = 'other';
		$this->assertSame( array( 'ignored.example.org', 25 ), array( Settings::smtp( $settings )['host'], Settings::smtp( $settings )['port'] ) );
	}

	/**
	 * Saving seals the password; it never reaches the page; an empty field keeps it; a constant wins.
	 */
	public function test_save_seals_secrets_and_never_echoes_them() {
		$location = $this->save(
			array(
				'transport'     => 'smtp',
				'smtp'          => array(
					'preset'   => 'gmail',
					'username' => 'office@example.org',
					'auth'     => '1',
				),
				'smtp_password' => 'abcd efgh ijkl mnop',
			)
		);
		$this->assertSame( Email::url(), $location );
		$this->assertSame( 'abcd efgh ijkl mnop', Settings::secret( 'smtp_password' ) );
		$this->assertSame( 'saved', Settings::secret_state( 'smtp_password' ) );
		$stored = get_option( Settings::SECRETS );
		$this->assertStringNotContainsString( 'abcd efgh', (string) wp_json_encode( $stored ) );
		$this->assertStringNotContainsString( 'abcd', (string) wp_json_encode( get_option( Settings::OPTION ) ) );

		$html = $this->render();
		$this->assertStringNotContainsString( 'abcd efgh', $html );
		$this->assertStringContainsString( 'Saved (replace)', $html );
		$this->assertStringContainsString( 'Settings saved.', $html );
		$this->assertMatchesRegularExpression( '/<input type="password" name="smtp_password"[^>]*value=""/', $html );

		// Empty keeps the stored value; other fields change.
		$this->save(
			array(
				'transport'     => 'smtp',
				'from_name'     => 'Barn Office',
				'smtp'          => array(
					'preset'   => 'gmail',
					'username' => 'office@example.org',
					'auth'     => '1',
				),
				'smtp_password' => '',
			)
		);
		$this->assertSame( 'abcd efgh ijkl mnop', Settings::secret( 'smtp_password' ) );
		$this->assertSame( 'Barn Office', Settings::get()['from_name'] );

		// A wp-config constant wins, the field is replaced by a note, and posted values are ignored.
		define( 'PEGWORK_TEST_SMTP_PASSWORD', 'from-wp-config' );
		$property = new ReflectionProperty( Settings::class, 'constants' );
		$property->setValue( null, array_merge( $property->getValue(), array( 'smtp_password' => 'PEGWORK_TEST_SMTP_PASSWORD' ) ) );
		$this->assertSame( 'constant', Settings::secret_state( 'smtp_password' ) );
		$this->assertSame( 'from-wp-config', Settings::secret( 'smtp_password' ) );
		$this->save(
			array(
				'transport'     => 'smtp',
				'smtp_password' => 'posted',
			)
		);
		$this->assertSame( 'from-wp-config', Settings::secret( 'smtp_password' ) );
		$html = $this->render();
		$this->assertStringContainsString( 'Set in wp-config.php (PEGWORK_TEST_SMTP_PASSWORD)', $html );
		$this->assertStringNotContainsString( 'from-wp-config', $html );
		$this->assertStringNotContainsString( 'name="smtp_password"', $html );
	}

	/**
	 * A secret sealed under old salts is reported unreadable and must be entered again.
	 */
	public function test_unreadable_secret() {
		update_option( Settings::SECRETS, array( 'smtp_password' => 'pw1:' . base64_encode( str_repeat( 'x', 60 ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test value.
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

		$this->assertSame( 'unreadable', Settings::secret_state( 'smtp_password' ) );
		$this->assertNull( Settings::secret( 'smtp_password' ) );
		$this->assertStringContainsString( 'can no longer be read', Settings::problem() );
		$this->assertStringContainsString( 'Enter it again', $this->render() );
	}

	/**
	 * A different client ID drops the connection made with the old one.
	 */
	public function test_client_change_disconnects() {
		$this->connect( 'google' );
		$this->save(
			array(
				'transport' => 'google',
				'google'    => array( 'client_id' => 'client-123' ),
			)
		);
		$this->assertSame( 'saved', Settings::secret_state( 'google_refresh' ) );
		$this->assertSame( 'office@example.org', Settings::get()['google']['account'] );

		$this->save(
			array(
				'transport' => 'google',
				'google'    => array( 'client_id' => 'client-456' ),
			)
		);
		$this->assertSame( 'missing', Settings::secret_state( 'google_refresh' ) );
		$this->assertSame( '', Settings::get()['google']['account'] );
	}

	/**
	 * Bad nonce and missing capability die before anything is saved.
	 */
	public function test_save_requires_nonce_and_capability() {
		try {
			$this->save( array( 'transport' => 'smtp' ), 'bad' );
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'default', Settings::transport() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( WPDieException::class );
		$this->save( array( 'transport' => 'smtp' ) );
	}

	/**
	 * The Google checklist sits in the Google section only, links open safely in a new tab, is open until
	 * connected, and the redirect URI input carries the strings the Copy button needs.
	 */
	public function test_google_setup_checklist() {
		$html = $this->render();
		$this->assertSame( 1, substr_count( $html, 'class="pegwork-setup-steps"' ) );
		$this->assertStringContainsString( '<details class="pegwork-setup-steps" open><summary>Google setup steps</summary>', $html );
		preg_match( '/<div data-pegwork-transport="google">.*?(?=<div data-pegwork-transport="microsoft">)/s', $html, $google );
		$this->assertStringContainsString( 'pegwork-setup-steps', $google[0] );
		preg_match( '/<div data-pegwork-transport="microsoft">.*/s', $html, $microsoft );
		$this->assertStringNotContainsString( 'pegwork-setup-steps', $microsoft[0] );
		$this->assertStringNotContainsString( 'console.cloud.google.com', $microsoft[0] );

		foreach ( array(
			'projectcreate',
			'apis/library/gmail.googleapis.com',
			'auth/overview',
			'auth/audience',
			'auth/clients/create',
		) as $path ) {
			$this->assertSame( 1, preg_match( '#<a href="https://console\.cloud\.google\.com/' . preg_quote( $path, '#' ) . '" (?=[^>]*rel="noopener noreferrer")(?=[^>]*target="_blank")#', $html ), $path );
		}
		$this->assertStringContainsString( '(opens in a new tab)', $html );
		$this->assertSame( 0, preg_match( '/<a (?![^>]*rel="noopener noreferrer")[^>]*target="_blank"/', $html ) );
		$this->assertStringContainsString( 'data-pegwork-copy="Copy"', $html );
		$this->assertStringContainsString( 'data-pegwork-copied="Copied to the clipboard."', $html );
		$this->assertStringContainsString( 'Press <strong>Sign in with Google</strong>.', $html );

		$this->connect( 'google' );
		$this->assertStringNotContainsString( '<details class="pegwork-setup-steps" open>', $this->render() );
		$this->assertStringContainsString( '<details class="pegwork-setup-steps">', $this->render() );
	}

	/**
	 * The screen is a Pegwork submenu, with labelled fields, the redirect URI and the Testing trap.
	 */
	public function test_screen_markup() {
		$this->connect( 'microsoft' );
		$html = $this->render();
		$this->assertStringContainsString( '<legend class="screen-reader-text">Sending method</legend>', $html );
		$this->assertStringContainsString( 'value="' . admin_url( 'admin-post.php' ) . '"', $html );
		$this->assertStringContainsString( '&quot;In production&quot;', $html );
		$this->assertStringContainsString( 'Connected as office@example.org.', $html );
		$this->assertStringContainsString( 'name="microsoft[tenant]"', $html );
		$this->assertStringNotContainsString( 'client-secret-xyz', $html );
		$this->assertStringNotContainsString( 'refresh-abc', $html );
		$this->assertStringNotContainsString( 'id="_wpnonce"', $html );
		preg_match_all( '/<(?:input|select) (?![^>]*type="(?:hidden|submit)")[^>]*id="([^"]+)"/', $html, $inputs );
		$this->assertGreaterThan( 15, count( $inputs[1] ) );
		foreach ( $inputs[1] as $id ) {
			$this->assertStringContainsString( 'for="' . $id . '"', $html, "Label for #$id" );
		}
	}
}
