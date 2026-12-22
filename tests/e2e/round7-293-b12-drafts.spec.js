// Round 7: the draft list of Make a launch scrolls and says how many it shows.
const { test, expect } = require( './utils' );
const { installFixture, clearReview, createDraft, createPeople, removePeople, removePosts } = require( './seed' );

test.describe( 'Round 7: launch draft list', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.afterAll( () => {
		clearReview();
		removePosts();
		removePeople();
	} );

	test( 'the drafts sit in a scrolling box with a note', async ( { page } ) => {
		clearReview();
		removePosts();
		createDraft( 'One' );
		createDraft( 'Two' );

		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		await expect( page.locator( '.axle-rv-drafts' ) ).toBeVisible();
		await expect( page.getByText( 'drafts edited most recently that you can share' ) ).toBeVisible();
	} );
} );
