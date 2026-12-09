// Regenerates .wordpress-org/screenshot-N.png (readme.txt "== Screenshots ==" and README.md).
// Run on demand: npm run screenshots
const fs = require( 'fs' );
const { test, expect, wp, wpEval, openEditor } = require( './utils' );
const { STORAGE_STATE } = require( './utils/config' );
const { prepareSite, shot } = require( './utils/media' );
const { seedReview, unseedReview, seedWorkingCopy } = require( './seed' );

/** Opens the Share for review panel in the document sidebar. */
async function openSharePanel( page ) {
	await page.evaluate( () => {
		window.wp.data.dispatch( 'core/edit-post' ).openGeneralSidebar( 'edit-post/document' );
		if ( ! window.wp.data.select( 'core/editor' ).isEditorPanelOpened( 'axle-review/axle-review-share' ) ) {
			window.wp.data.dispatch( 'core/editor' ).toggleEditorPanelOpened( 'axle-review/axle-review-share' );
		}
	} );
	await expect( page.locator( '.axle-rv-share .axle-rv-link' ).first() ).toBeVisible();
}

test.describe( 'Screenshots', () => {
	let context;
	let page;
	let seeded;

	test.beforeAll( async ( { browser } ) => {
		test.setTimeout( 120_000 );
		prepareSite( 'Bean There Coffee' );
		seeded = await seedReview();
		context = await browser.newContext( { storageState: STORAGE_STATE, viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 } );
		page = await context.newPage();
	} );

	test.afterAll( async () => {
		await context.close();
		unseedReview();
	} );

	test( '1: the Share for review panel', async () => {
		await openEditor( page, seeded.menu );
		await openSharePanel( page );
		await page.getByRole( 'button', { name: 'Create a review link' } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Create a review link' } );
		await dialog.getByLabel( 'Label' ).fill( 'Agency' );
		await dialog.getByLabel( 'Review by (optional)' ).fill( wpEval( 'echo wp_date( "Y-m-d", time() + 3 * DAY_IN_SECONDS );' ) );
		await dialog.getByRole( 'button', { name: 'More options' } ).click();
		await dialog.getByLabel( 'Opens' ).selectOption( '1' );
		await dialog.getByRole( 'button', { name: 'Create link' } ).click();
		await expect( page.locator( '.axle-rv-new-url' ) ).toBeVisible();
		await page.locator( '.axle-rv-share' ).evaluate( ( panel ) => panel.scrollIntoView() );
		await shot( page, 1 );
	} );

	test( '2: a reviewer leaving a note', async ( { browser } ) => {
		const reviewer = await browser.newContext( { storageState: { cookies: [], origins: [] }, viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 } );
		const tab = await reviewer.newPage();
		await tab.goto( seeded.agency.url );
		await tab.getByRole( 'button', { name: 'Leave a note' } ).click();
		const block = tab.locator( '[data-axle-rv-block="2"]' );
		await block.scrollIntoViewIfNeeded();
		await block.click();
		const dialog = tab.getByRole( 'dialog', { name: 'Leave a note' } );
		await dialog.getByLabel( 'Your name' ).fill( 'Studio Kite' );
		await dialog.getByLabel( 'Your note' ).fill( 'Can we add the cut-off time for next-day delivery here?' );
		await block.hover();
		await shot( tab, 2, { keepHover: true } );
		await reviewer.close();
	} );

	test( '3: Dashboard > Notes', async () => {
		await page.goto( '/wp-admin/index.php?page=axle-review-notes' );
		await expect( page.locator( '.axle-rv-inbox tbody tr' ) ).toHaveCount( 3 );
		await shot( page, 3 );
	} );

	test( '4: the gate before publishing', async () => {
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true}', '--format=json' );
		await openEditor( page, seeded.menu );
		await page.getByRole( 'button', { name: 'Publish', exact: true } ).first().click();
		await expect( page.locator( '.axle-rv-gate-panel .axle-rv-override' ) ).toBeVisible();
		await page.locator( '.axle-rv-gate-panel' ).getByLabel( 'Reason to publish with open notes' ).fill( 'Legal confirmed the shipping terms by phone.' );
		await shot( page, 4 );
		wp( 'option', 'delete', 'axle_review_settings' );
	} );

	test( '5: Dashboard > Notes > Review links', async () => {
		// Legal has two days left; the founder's review is overdue and was never opened.
		wp( 'db', 'query', "UPDATE wp_axle_review_links SET review_by = DATE_ADD( UTC_TIMESTAMP(), INTERVAL 2 DAY ) WHERE label = 'Legal review'" );
		wp( 'db', 'query', "UPDATE wp_axle_review_links SET review_by = DATE_SUB( UTC_TIMESTAMP(), INTERVAL 5 HOUR ) WHERE label = 'Founder' AND decision = ''" );
		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		await expect( page.locator( '.axle-rv-links tbody tr' ).first() ).toBeVisible();
		await shot( page, 5 );
	} );

	test( '7: the code page a reviewer sees', async ( { browser } ) => {
		const reviewer = await browser.newContext( { storageState: { cookies: [], origins: [] }, viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2 } );
		const tab = await reviewer.newPage();
		await tab.goto( seeded.legal.url );
		await tab.getByRole( 'button', { name: /Email me a code/ } ).click();
		await expect( tab.getByLabel( 'Code' ) ).toBeVisible();
		await shot( tab, 7 );
		await reviewer.close();
	} );

	test( '8: a working copy, ready to publish as a change', async () => {
		const copy = seedWorkingCopy();
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":false}', '--format=json' );
		await openEditor( page, copy.copy );
		await openSharePanel( page );
		await expect( page.locator( '.axle-rv-change__publish' ) ).toBeVisible();
		await page.locator( '.axle-rv-share' ).evaluate( ( panel ) => panel.scrollIntoView() );
		await shot( page, 8 );
		wp( 'option', 'delete', 'axle_review_settings' );
	} );

	test( '6: Settings > Writing > Review', async () => {
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true,"gate_post_types":["post"]}', '--format=json' );
		await page.goto( '/wp-admin/options-writing.php#axle-review' );
		await page.locator( '#axle-review' ).scrollIntoViewIfNeeded();
		await page.evaluate( () => window.scrollBy( 0, -60 ) );
		await shot( page, 6 );
		wp( 'option', 'delete', 'axle_review_settings' );
		expect( fs.existsSync( require( 'path' ).join( __dirname, '..', '..', '.wordpress-org', 'screenshot-6.png' ) ) ).toBe( true );
	} );
} );
