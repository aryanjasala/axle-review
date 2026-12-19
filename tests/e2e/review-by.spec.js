// A review-by date on a link, with one reminder.
const { test, expect, wp, wpEval, openEditor, appPasswordClient } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, mail, createPeople, removePeople, removePosts } = require( './seed' );

const NO_COOKIES = { storageState: { cookies: [], origins: [] } };
const sql = ( query ) => wp( 'db', 'query', query, '--skip-column-names' );
const siteDay = ( days ) => wpEval( `echo wp_date( 'Y-m-d', time() + ${ days } * DAY_IN_SECONDS );` );
const lastLinkId = () => Number( sql( 'SELECT MAX(id) FROM wp_axle_review_links' ) );
const runReminders = () => wp( 'cron', 'event', 'run', 'axle_review_reminders' );
const toLegal = () => mail().filter( ( item ) => item.to === 'legal@example.com' );

async function openSharePanel( page ) {
	await page.evaluate( () => {
		window.wp.data.dispatch( 'core/edit-post' ).openGeneralSidebar( 'edit-post/document' );
		if ( ! window.wp.data.select( 'core/editor' ).isEditorPanelOpened( 'axle-review/axle-review-share' ) ) {
			window.wp.data.dispatch( 'core/editor' ).toggleEditorPanelOpened( 'axle-review/axle-review-share' );
		}
	} );
}

/**
 * Moves a link's review-by time and creation time, so a test need not wait.
 *
 * @param {number} id       Link ID.
 * @param {number} byHours  Review-by, in hours from now (negative for the past).
 * @param {number} agoHours Created this many hours ago.
 */
function shiftLink( id, byHours, agoHours = 3 ) {
	sql( `UPDATE wp_axle_review_links SET review_by = DATE_ADD( UTC_TIMESTAMP(), INTERVAL ${ byHours } HOUR ), created_at = DATE_SUB( UTC_TIMESTAMP(), INTERVAL ${ agoHours } HOUR ) WHERE id = ${ id }` );
}

test.describe( 'Review-by date', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.beforeEach( () => {
		clearReview();
		removePosts();
	} );

	test.afterAll( () => {
		clearReview();
		removePosts();
		removePeople();
	} );

	test( 'a reviewer who has not answered gets one reminder with a new link, the day before', async ( { browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		const { id, url } = createLink( postId, [ '--label=Legal', '--email=legal@example.com', `--review-by=${ siteDay( 5 ) }` ] );
		expect( sql( `SELECT review_by IS NOT NULL FROM wp_axle_review_links WHERE id = ${ id }` ) ).toBe( '1' );

		// Five days out: nothing yet.
		runReminders();
		expect( toLegal() ).toHaveLength( 0 );

		// Within a day of the date, with no answer: one reminder.
		shiftLink( id, 20 );
		runReminders();
		const sent = toLegal();
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].subject ).toContain( 'Reminder: please review "Spring menu announcement" by' );
		const fresh = sent[ 0 ].message.match( /(https?:\S+axle_review=\S+)/ )[ 1 ];
		expect( fresh ).not.toBe( url );
		expect( sql( `SELECT COUNT(*) FROM wp_axle_review_events WHERE link_id = ${ id } AND type = 'reminder'` ) ).toBe( '1' );

		// Only one.
		runReminders();
		expect( toLegal() ).toHaveLength( 1 );

		// The reminder's link opens the code step; the old one no longer works.
		const context = await browser.newContext( NO_COOKIES );
		const page = await context.newPage();
		await page.goto( fresh );
		await expect( page ).toHaveTitle( /Check your email/ );
		await page.goto( url );
		await expect( page ).toHaveTitle( /does not open/ );
		await context.close();
	} );

	test( 'no reminder for a link without an address, one that was answered, or one made in the last hour', async () => {
		const postId = createDraft( 'Spring menu announcement' );
		const open = createLink( postId, [ '--label=Anyone', `--review-by=${ siteDay( 2 ) }` ] );
		const answered = createLink( postId, [ '--label=Legal', '--email=legal@example.com', `--review-by=${ siteDay( 2 ) }` ] );
		const fresh = createLink( postId, [ '--label=Press', '--email=press@example.com', `--review-by=${ siteDay( 2 ) }` ] );
		shiftLink( open.id, 5 );
		shiftLink( answered.id, 5 );
		shiftLink( fresh.id, 5, 0 );
		sql( `UPDATE wp_axle_review_links SET decision = 'approved', decided_at = UTC_TIMESTAMP() WHERE id = ${ answered.id }` );

		runReminders();
		expect( mail().filter( ( item ) => item.subject.includes( 'Reminder' ) ) ).toHaveLength( 0 );
	} );

	test( 'a date that has passed, or comes after the link expires, is refused', async () => {
		const postId = createDraft( 'Spring menu announcement' );
		const admin = await appPasswordClient( 'admin', 'axle-rv-review-by' );
		const past = await admin.call( 'POST', '/axle-review/v1/links', { post: postId, review_by: siteDay( -1 ) } );
		expect( past.status ).toBe( 400 );
		expect( past.body.code ).toBe( 'axle_review_review_by_past' );
		const late = await admin.call( 'POST', '/axle-review/v1/links', { post: postId, expires: 86400, review_by: siteDay( 5 ) } );
		expect( late.status ).toBe( 400 );
		expect( late.body.code ).toBe( 'axle_review_review_by_late' );
		await admin.dispose();
		await expect( async () => wp( 'axle-review', 'link', 'create', String( postId ), '--review-by=tomorrow', '--user=admin' ) ).rejects.toThrow( /not a date/ );
	} );

	test( 'the editor sets the date, and shows who has not answered in time before publishing', async ( { page } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		await openEditor( page, postId );
		await openSharePanel( page );
		await page.getByRole( 'button', { name: 'Create a review link' } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Create a review link' } );
		await dialog.getByLabel( 'Label' ).fill( 'Legal' );
		await dialog.getByLabel( 'Review by (optional)' ).fill( siteDay( 2 ) );
		await dialog.getByRole( 'button', { name: 'Create link' } ).click();
		await expect( page.getByLabel( 'Review link', { exact: true } ) ).toHaveValue( /axle_review=/ );
		await expect( page.locator( '.axle-rv-link' ).first() ).toContainText( 'Review by' );

		// The date passes with no answer.
		shiftLink( lastLinkId(), -2 );
		await openEditor( page, postId );
		await openSharePanel( page );
		await expect( page.locator( '.axle-rv-link__review-by' ).first() ).toContainText( 'Overdue: review by' );
		await expect( page.locator( '.axle-rv-link__review-by' ).first() ).toContainText( 'never opened' );

		await page.getByRole( 'button', { name: 'Publish', exact: true } ).first().click();
		const panel = page.locator( '.axle-rv-review-by-panel' );
		await expect( panel ).toContainText( 'Reviews not answered' );
		await expect( panel ).toContainText( 'Legal' );
		await expect( panel ).toContainText( 'never opened' );

		// And on Dashboard > Notes > Review links.
		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		await expect( page.locator( '.column-status' ).filter( { hasText: 'Overdue' } ).first() ).toContainText( 'never opened' );
	} );
} );
