// Round 8: the launches list pages through every launch.
const { test, expect, wp } = require( './utils' );
const { installFixture, clearReview, createDraft, removePosts } = require( './seed' );

test.describe( 'Round 8: launches table', () => {
	test.beforeAll( () => installFixture() );

	test.afterAll( () => {
		clearReview();
		removePosts();
	} );

	test( 'older launches are on the next page', async ( { page } ) => {
		clearReview();
		removePosts();
		const a = String( createDraft( 'One' ) );
		const b = String( createDraft( 'Two' ) );
		for ( let i = 1; i <= 21; i++ ) {
			wp( 'axle-review', 'launch', 'create', `Launch ${ i }`, a, b, '--user=admin' );
		}

		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		const section = page.locator( '#axle-rv-launches' );
		await expect( section.getByRole( 'cell', { name: 'Launch 1', exact: true } ) ).toHaveCount( 0 );
		await section.locator( 'a.next' ).click();
		await expect( section.getByRole( 'cell', { name: 'Launch 1', exact: true } ) ).toBeVisible();
	} );
} );
