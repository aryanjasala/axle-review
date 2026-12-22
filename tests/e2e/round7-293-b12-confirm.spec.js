// Round 7: Revoke launch asks first.
const { test, expect, wp } = require( './utils' );
const { installFixture, clearReview, createDraft, createPeople, removePeople, removePosts } = require( './seed' );

test.describe( 'Round 7: revoke a launch', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.afterAll( () => {
		clearReview();
		removePosts();
		removePeople();
	} );

	test( 'the link asks before it revokes', async ( { page } ) => {
		clearReview();
		removePosts();
		const a = createDraft( 'One' );
		const b = createDraft( 'Two' );
		wp( 'axle-review', 'launch', 'create', 'Spring', String( a ), String( b ), '--user=admin' );

		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		await page.locator( '#axle-rv-launches' ).getByRole( 'link', { name: 'Revoke', exact: true } ).click();
		await expect( page.getByText( 'Revoke this launch?' ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( page.getByText( 'Revoke this launch?' ) ).toHaveCount( 0 );
		await expect( page.locator( '#axle-rv-launches' ).getByRole( 'link', { name: 'Revoke', exact: true } ) ).toBeVisible();
	} );
} );
