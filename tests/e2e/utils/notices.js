const { expect } = require( '@playwright/test' );

/**
 * Core's inline editor notices, on either markup: the components Notice
 * (`.components-notice`, WordPress 6.x) or the notices package's InlineNotices
 * (`.notices-inline-notices__notice`, WordPress 7.2 and later).
 */
const NOTICE = '.components-notice, .notices-inline-notices__notice';

/**
 * All inline editor notices on the page.
 *
 * @param {import('@playwright/test').Page} page
 * @return {import('@playwright/test').Locator} The notices.
 */
function editorNotices( page ) {
	return page.locator( NOTICE );
}

/**
 * Expects an inline editor notice whose text includes `message`, and that the
 * message itself is visible. WordPress 7.2 shows a save failure as a short
 * summary ("Publishing failed. ...") with the server's message under "Show
 * details", hidden until opened, so this opens it when that button is there.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string|RegExp}                   message Text in one element of the notice.
 * @return {Promise<import('@playwright/test').Locator>} The notice.
 */
async function expectEditorNotice( page, message ) {
	const notice = editorNotices( page ).filter( { hasText: message } ).first();
	await expect( notice ).toBeVisible();
	const details = notice.getByRole( 'button', { name: 'Show details' } );
	if ( await details.count() ) {
		await details.click();
	}
	await expect( notice.getByText( message ).first() ).toBeVisible();
	return notice;
}

module.exports = { NOTICE, editorNotices, expectEditorNotice };
