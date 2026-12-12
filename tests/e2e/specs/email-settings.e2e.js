/**
 * Pegwork > Email by keyboard: choose SMTP with the Gmail preset, save, fields keep their values and the
 * password never reaches the page; send test emails (one delivered, one failed) through the e2e mail
 * catcher; the delivery log and its Failed filter; the failure notice; axe at 1280 and 782 px.
 *
 * Needs tests/e2e/mu-plugins/pegwork-e2e-mail.php (catcher switch, reset).
 */
const { test, expect, request: requestFactory } = require( '@playwright/test' );
const { baseURL, authFile } = require( '../utils/env' );
const { restNonce, restUrl } = require( '../utils/records' );
const { expectNoSeriousA11yViolations } = require( '../utils/a11y' );

test.describe.configure( { mode: 'serial' } );

const SCREEN = '/wp-admin/admin.php?page=pegwork-email';
const LOG = SCREEN + '&tab=log';
const AXE = { exclude: [ '#wpadminbar', '#adminmenuwrap' ] };
const PASSWORD = 'e2e-app-password-7731';

let admin;

async function adminCall( method, route, data ) {
	const res = await admin.fetch( restUrl( route ), {
		method,
		headers: { 'X-WP-Nonce': await restNonce( admin ) },
		data,
	} );
	if ( ! res.ok() ) {
		throw new Error(
			`${ method } ${ route } failed: ${ res.status() } ${ await res.text() }`
		);
	}
	return res.json();
}

test.beforeAll( async () => {
	admin = await requestFactory.newContext( {
		baseURL,
		storageState: authFile,
	} );
	await adminCall( 'POST', '/pegwork-e2e/v1/email/reset' );
	await adminCall( 'POST', '/pegwork-e2e/v1/email/catch', { on: true } );
} );

test.afterAll( async () => {
	await adminCall( 'POST', '/pegwork-e2e/v1/email/catch', { on: false } );
	await adminCall( 'POST', '/pegwork-e2e/v1/email/reset' );
	await admin.dispose();
} );

test( 'SMTP settings by keyboard keep their values and never show the password', async ( {
	page,
} ) => {
	await page.setViewportSize( { width: 1280, height: 900 } );
	await page.goto( SCREEN );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Pegwork Email' } )
	).toBeVisible();

	const wpDefault = page.getByRole( 'radio', { name: 'WordPress default' } );
	await expect( wpDefault ).toBeChecked();
	// The SMTP fields show only once SMTP is chosen.
	await expect(
		page.getByRole( 'heading', { name: 'SMTP server' } )
	).toBeHidden();

	await wpDefault.focus();
	await page.keyboard.press( 'ArrowDown' );
	const smtp = page.getByRole( 'radio', { name: 'SMTP' } );
	await expect( smtp ).toBeChecked();
	await expect(
		page.getByRole( 'heading', { name: 'SMTP server' } )
	).toBeVisible();

	const provider = page.getByLabel( 'Provider' );
	await provider.focus();
	await provider.selectOption( 'gmail' );
	await expect( page.getByText( 'Uses smtp.gmail.com' ) ).toBeVisible();
	await expect( page.getByLabel( 'Host' ) ).toBeHidden();

	const username = page.getByLabel( 'Username', { exact: true } );
	const password = page.getByLabel( 'Password', { exact: true } );
	await page.keyboard.press( 'Tab' );
	await expect( username ).toBeFocused();
	await page.keyboard.type( 'office@example.org' );
	await page.keyboard.press( 'Tab' );
	await expect( password ).toBeFocused();
	await page.keyboard.type( PASSWORD );
	await page.keyboard.press( 'Enter' );

	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Settings saved.'
	);
	await expect( smtp ).toBeChecked();
	await expect( page.getByLabel( 'Provider' ) ).toHaveValue( 'gmail' );
	await expect( username ).toHaveValue( 'office@example.org' );
	await expect( password ).toHaveValue( '' );
	await expect( page.getByText( 'Saved (replace)' ) ).toBeVisible();
	expect( await page.content() ).not.toContain( PASSWORD );

	for ( const width of [ 1280, 782 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		await expectNoSeriousA11yViolations( page, AXE );
	}
	await page.setViewportSize( { width: 1280, height: 900 } );
} );

test( 'test emails reach the log, failures are filtered and noticed', async ( {
	page,
} ) => {
	await page.goto( SCREEN );
	// Back to WordPress default, so the catcher (not a real SMTP server) answers.
	await page.getByRole( 'radio', { name: 'WordPress default' } ).check();
	await page.getByRole( 'button', { name: 'Save Changes' } ).click();
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Settings saved.'
	);

	const to = page.getByLabel( 'Send to' );
	await to.fill( 'donor@example.org' );
	await to.press( 'Enter' );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Test email sent to donor@example.org with WordPress default.'
	);

	await page.getByLabel( 'Send to' ).fill( 'fail@example.org' );
	await page.getByLabel( 'Send to' ).press( 'Enter' );
	await expect(
		page.locator( '.notice-error.is-dismissible' )
	).toContainText(
		'The test email failed: Mailbox unavailable (e2e mail catcher).'
	);
	// The failure notice shows on Pegwork screens.
	await expect(
		page.getByText( '1 email failed to send in the last 24 hours.' )
	).toBeVisible();

	const caught = await adminCall( 'GET', '/pegwork-e2e/v1/email/caught' );
	expect( caught.map( ( mail ) => mail.to[ 0 ] ) ).toEqual( [
		'donor@example.org',
		'fail@example.org',
	] );

	await page.getByRole( 'link', { name: 'Delivery log' } ).click();
	const table = page.locator( 'table.pegwork-log' );
	await expect( table.locator( 'tbody tr' ) ).toHaveCount( 2 );
	await expect(
		page.getByRole( 'link', { name: 'All (2)' } )
	).toHaveAttribute( 'aria-current', 'page' );

	await page.getByRole( 'link', { name: 'Failed (1)' } ).click();
	await expect( table.locator( 'tbody tr' ) ).toHaveCount( 1 );
	await expect( table ).toContainText( 'fail@example.org' );
	await expect( table ).toContainText( 'Mailbox unavailable' );
	await expect( table ).toContainText( '(source: test)' );
	await expect( table ).not.toContainText( 'donor@example.org' );

	for ( const width of [ 1280, 782 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		await page.goto( LOG );
		await expectNoSeriousA11yViolations( page, AXE );
		const overflow = await page.evaluate(
			() => document.documentElement.scrollWidth - window.innerWidth
		);
		expect( overflow ).toBeLessThanOrEqual( 0 );
	}
	await page.setViewportSize( { width: 1280, height: 900 } );
} );

test( 'Google setup checklist shows with links and a Copy button for the redirect URI', async ( {
	page,
	context,
} ) => {
	await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	await page.setViewportSize( { width: 1280, height: 900 } );
	await page.goto( SCREEN );

	const steps = page.locator( 'details.pegwork-setup-steps' );
	await expect( steps ).toBeHidden();
	await page.getByRole( 'radio', { name: 'Google' } ).check();
	await expect( steps ).toBeVisible();
	await expect( steps ).toHaveAttribute( 'open', '' );
	await expect(
		steps.getByText( 'Google setup steps', { exact: true } )
	).toBeVisible();
	await expect( steps.locator( 'li' ) ).toHaveCount( 5 );
	for ( const path of [
		'projectcreate',
		'apis/library/gmail.googleapis.com',
		'auth/overview',
		'auth/audience',
		'auth/clients/create',
	] ) {
		const link = steps.locator(
			`a[href="https://console.cloud.google.com/${ path }"]`
		);
		await expect( link ).toHaveAttribute( 'target', '_blank' );
		await expect( link ).toHaveAttribute( 'rel', 'noopener noreferrer' );
	}

	const google = page.locator( '[data-pegwork-transport="google"]' );
	const copy = google.getByRole( 'button', { name: 'Copy' } );
	await expect( copy ).toBeVisible();
	await copy.click();
	await expect( google.getByRole( 'status' ) ).toHaveText(
		'Copied to the clipboard.'
	);
	const uri = await google.getByLabel( 'Redirect URI' ).inputValue();
	expect( await page.evaluate( () => navigator.clipboard.readText() ) ).toBe(
		uri
	);

	// The checklist collapses and expands by keyboard.
	await steps.locator( 'summary' ).focus();
	await page.keyboard.press( 'Enter' );
	await expect( steps ).not.toHaveAttribute( 'open', '' );
	await page.keyboard.press( 'Enter' );
	await expect( steps ).toHaveAttribute( 'open', '' );

	// Other methods do not show it.
	await page.getByRole( 'radio', { name: 'WordPress default' } ).check();
	await expect( steps ).toBeHidden();
	await page.getByRole( 'radio', { name: 'Google' } ).check();

	for ( const width of [ 1280, 782 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		await expectNoSeriousA11yViolations( page, AXE );
	}
	await page.setViewportSize( { width: 1280, height: 900 } );
} );
