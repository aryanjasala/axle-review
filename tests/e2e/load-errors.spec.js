// The editor says when review links or live page changes fail to load, and keeps quiet when only a refresh fails.
const { test, expect, openEditor } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, createPeople, removePeople, removePosts, seedWorkingCopy } = require( './seed' );

const LINKS_FAILED = 'The review links could not be loaded. Reload the editor to try again.';
const CHANGES_FAILED = 'Live page changes could not be loaded. Reload the editor to try again.';
const ACTIVITY_FAILED = 'The activity could not be loaded. Reload the editor to try again.';

// The route after /axle-review/v1/, from a pretty address or a ?rest_route= one.
const routeOf = ( url ) => ( decodeURIComponent( url.href ).match( /\/axle-review\/v1\/([^?&#]+)/ ) || [] )[ 1 ];

/**
 * From now on, GET requests to these routes fail with a 500, as they would on a server with a PHP error.
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {...string}                       routes Routes after /axle-review/v1/, such as "links".
 * @return {Promise<string[]>} The routes that failed so far, one entry per request.
 */
async function breakRoutes( page, ...routes ) {
	const failed = [];
	await page.route(
		( url ) => routes.includes( routeOf( url ) ),
		( route ) => {
			if ( 'GET' !== route.request().method() ) {
				return route.continue();
			}
			failed.push( routeOf( new URL( route.request().url() ) ) );
			return route.fulfill( { status: 500, json: { code: 'axr_e2e_broken', message: 'Broken for the test.', data: { status: 500 } } } );
		}
	);
	return failed;
}

async function openSharePanel( page ) {
	await page.evaluate( () => {
		window.wp.data.dispatch( 'core/edit-post' ).openGeneralSidebar( 'edit-post/document' );
		if ( ! window.wp.data.select( 'core/editor' ).isEditorPanelOpened( 'axle-review/axle-review-share' ) ) {
			window.wp.data.dispatch( 'core/editor' ).toggleEditorPanelOpened( 'axle-review/axle-review-share' );
		}
	} );
}

test.describe( 'Load errors in the editor', () => {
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

	test( 'the Share panel and the pre-publish checks say when the review links fail to load', async ( { page } ) => {
		const postId = createDraft();
		createLink( postId, [ '--label=Legal' ] );
		const failed = await breakRoutes( page, 'links' );

		await openEditor( page, postId );
		await openSharePanel( page );
		const share = page.locator( '.axle-rv-share' );
		await expect( share.getByText( LINKS_FAILED ) ).toBeVisible();
		await expect( share ).not.toContainText( 'Broken for the test.' );

		// Before publishing, the check for unanswered reviews says it could not look.
		await page.getByRole( 'button', { name: 'Publish', exact: true } ).click();
		await expect( page.locator( '.axle-rv-review-by-panel' ).getByText( LINKS_FAILED ) ).toBeVisible();
		expect( failed.length ).toBeGreaterThanOrEqual( 2 );
	} );

	test( 'a working copy says when its change or its gate fails to load', async ( { page } ) => {
		const { copy } = seedWorkingCopy();
		await breakRoutes( page, 'changes' );
		await openEditor( page, copy );
		await openSharePanel( page );
		const share = page.locator( '.axle-rv-share' );
		await expect( share.getByText( CHANGES_FAILED ) ).toBeVisible();
		// The rest of the panel still works.
		await expect( share.locator( '.axle-rv-link' ) ).toHaveCount( 1 );

		// The change loads, the publish gate does not.
		await page.unrouteAll();
		await breakRoutes( page, 'gate' );
		await openEditor( page, copy );
		await openSharePanel( page );
		await expect( share.getByText( 'A change to "Pricing"' ) ).toBeVisible();
		await expect( share.getByText( CHANGES_FAILED ) ).toBeVisible();
	} );

	test( "a link's activity says when it fails to load, instead of saying nobody opened it", async ( { page } ) => {
		const postId = createDraft();
		const legal = createLink( postId, [ '--label=Legal' ] );
		await breakRoutes( page, `links/${ legal.id }/activity` );

		await openEditor( page, postId );
		await openSharePanel( page );
		const link = page.locator( '.axle-rv-link' );
		const activity = link.getByRole( 'button', { name: 'Activity' } );
		await activity.click();
		await expect( link.getByText( ACTIVITY_FAILED ) ).toBeVisible();
		await expect( link ).not.toContainText( 'Nobody has opened this link yet.' );

		// A site can word the notice its own way.
		await page.evaluate( () => window.wp.hooks.addFilter( 'axleReview.loadErrorMessage', 'axr-e2e', ( message, part ) => ( 'activity' === part ? 'Activity is down. Ask the site team.' : message ) ) );
		await activity.click();
		await activity.click();
		await expect( link.getByText( 'Activity is down. Ask the site team.' ) ).toBeVisible();
	} );

	test( 'a refresh that fails keeps the last links and review state on screen, with no error', async ( { page } ) => {
		const postId = createDraft();
		createLink( postId, [ '--label=Legal' ] );
		createLink( postId, [ '--label=Founder' ] );
		await openEditor( page, postId );
		await openSharePanel( page );
		const share = page.locator( '.axle-rv-share' );
		await expect( share.locator( '.axle-rv-link' ) ).toHaveCount( 2 );
		await expect( share.locator( '.axle-rv-state__text' ) ).toBeVisible();

		const failed = await breakRoutes( page, 'links', 'review' );

		// Saving reads the review state again.
		await page.evaluate( async () => {
			window.wp.data.dispatch( 'core/editor' ).editPost( { title: 'Spring menu, second draft' } );
			await window.wp.data.dispatch( 'core/editor' ).savePost();
		} );
		await expect.poll( () => failed.filter( ( route ) => 'review' === route ).length ).toBeGreaterThan( 0 );

		// Revoking a link reads the links again.
		await share.locator( '.axle-rv-link' ).filter( { hasText: 'Legal' } ).getByRole( 'button', { name: 'Revoke' } ).click();
		await page.getByRole( 'dialog', { name: 'Revoke this link' } ).getByRole( 'button', { name: 'Revoke link' } ).click();
		await expect.poll( () => failed.filter( ( route ) => 'links' === route ).length ).toBeGreaterThan( 0 );

		await expect( share.locator( '.axle-rv-link' ) ).toHaveCount( 2 );
		await expect( share.locator( '.axle-rv-state__text' ) ).toBeVisible();
		await expect( share ).not.toContainText( 'could not be loaded' );
		await expect( share ).not.toContainText( 'Broken for the test.' );
	} );
} );
