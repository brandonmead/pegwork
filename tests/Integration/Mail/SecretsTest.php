<?php
/**
 * Sealed secrets tests.
 *
 * @package Pegwork
 */

namespace Pegwork\Tests\Integration\Mail;

use Pegwork\Api\Secrets;
use ReflectionProperty;
use WP_UnitTestCase;

/**
 * Pegwork\Api\Secrets seals per context with a key from the salts or PEGWORK_SECRETS_KEY.
 */
class SecretsTest extends WP_UnitTestCase {

	/**
	 * Restores the master key constant name.
	 */
	public function tear_down() {
		$this->use_constant( 'PEGWORK_SECRETS_KEY' );
		parent::tear_down();
	}

	/**
	 * Points Secrets at another constant name.
	 *
	 * @param string $name Constant name.
	 */
	private function use_constant( string $name ): void {
		$property = new ReflectionProperty( Secrets::class, 'constant' );
		$property->setAccessible( true );
		$property->setValue( null, $name );
	}

	/**
	 * Round trip; the sealed value hides the secret and differs each time; another context does not open it.
	 */
	public function test_seal_and_open_per_context() {
		$this->assertTrue( Secrets::available() );
		$sealed = Secrets::seal( 'hunter2 app password', 'pegwork_mail:smtp_password' );

		$this->assertStringStartsWith( 'pw1:', $sealed );
		$this->assertStringNotContainsString( 'hunter2', $sealed );
		$this->assertNotSame( $sealed, Secrets::seal( 'hunter2 app password', 'pegwork_mail:smtp_password' ) );
		$this->assertSame( 'hunter2 app password', Secrets::open( $sealed, 'pegwork_mail:smtp_password' ) );
		$this->assertNull( Secrets::open( $sealed, 'pegwork_mail:google_refresh' ) );
	}

	/**
	 * Garbage and tampered values do not open.
	 */
	public function test_rejects_garbage_and_tampering() {
		$this->assertNull( Secrets::open( '', 'x' ) );
		$this->assertNull( Secrets::open( 'plain text', 'x' ) );
		$this->assertNull( Secrets::open( 'pw1:not base64!', 'x' ) );
		$sealed   = Secrets::seal( 'secret', 'x' );
		$tampered = substr_replace( $sealed, 'A' === $sealed[20] ? 'B' : 'A', 20, 1 );
		$this->assertNull( Secrets::open( $tampered, 'x' ) );
	}

	/**
	 * The wp-config constant replaces the salts as master key: values sealed under one key do not open under
	 * the other (the screen then asks for them again).
	 */
	public function test_key_change_makes_secrets_unreadable() {
		$from_salts = Secrets::seal( 'secret', 'ctx' );
		$this->assertFalse( Secrets::from_constant() );

		define( 'PEGWORK_TEST_SECRETS_KEY_A', base64_encode( str_repeat( 'a', 32 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test key.
		define( 'PEGWORK_TEST_SECRETS_KEY_B', 'not base64 but still key material' );
		$this->use_constant( 'PEGWORK_TEST_SECRETS_KEY_A' );
		$this->assertTrue( Secrets::from_constant() );
		$this->assertNull( Secrets::open( $from_salts, 'ctx' ) );
		$from_a = Secrets::seal( 'secret', 'ctx' );
		$this->assertSame( 'secret', Secrets::open( $from_a, 'ctx' ) );

		$this->use_constant( 'PEGWORK_TEST_SECRETS_KEY_B' );
		$this->assertNull( Secrets::open( $from_a, 'ctx' ) );
		$this->assertSame( 'secret', Secrets::open( Secrets::seal( 'secret', 'ctx' ), 'ctx' ) );

		$this->use_constant( 'PEGWORK_SECRETS_KEY' );
		$this->assertSame( 'secret', Secrets::open( $from_salts, 'ctx' ) );
	}
}
