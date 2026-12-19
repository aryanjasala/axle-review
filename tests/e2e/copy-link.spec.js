// "Copy link" says "Link copied." only when the browser copied it, and selects the link to copy by hand when it did not.
const { test, expect, openEditor } = require( './utils' );
const { installFixture, clearReview, createDraft, createPeople, removePeople, removePosts } = require( './seed' );

const REFUSED = 'The browser did not allow copying. The link is selected in the field above: copy it from there.';

async function openSharePanel( page ) {
	await page.evaluate( () => {
		window.wp.data.dispatch( 'core/edit-post' ).openGeneralSidebar( 'edit-post/document' );
		if ( ! window.wp.data.select( 'core/editor' ).isEditorPanelOpened( 'axle-review/axle-review-share' ) ) {
			window.wp.data.dispatch( 'core/editor' ).toggleEditorPanelOpened( 'axle-review/axle-review-share' );
		}
	} );
}

/**
 * Opens a draft and creates a link in the editor, so the new link and its Copy button show.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<import('@playwright/test').Locator>} The field with the link.
 */
async function createLinkInEditor( page ) {
	await openEditor( page, createDraft() );
	await openSharePanel( page );
	await page.getByRole( 'button', { name: 'Create a review link' } ).click();
	await page.getByRole( 'dialog', { name: 'Create a review link' } ).getByRole( 'button', { name: 'Create link' } ).click();
	const field = page.getByLabel( 'Review link', { exact: true } );
	await expect( field ).toHaveValue( /axle_review=/ );
	return field;
}

// What the browser does with navigator.clipboard.writeText(), set before the click.
const clipboard = ( page, allow ) =>
	page.evaluate( ( ok ) => {
		window.axrCopied = null;
		Object.defineProperty( window.navigator, 'clipboard', {
			configurable: true,
			value: {
				writeText: ( text ) => {
					if ( ! ok ) {
						return Promise.reject( new DOMException( 'Write permission denied.', 'NotAllowedError' ) );
					}
					window.axrCopied = text;
					return Promise.resolve();
				},
			},
		} );
	}, allow );

test.describe( 'Copy link', () => {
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

	test( 'says "Link copied." when the browser copied the link', async ( { page } ) => {
		const field = await createLinkInEditor( page );
		await clipboard( page, true );
		await page.getByRole( 'button', { name: 'Copy link' } ).click();

		await expect( page.locator( '.components-snackbar' ).getByText( 'Link copied.' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Copied' } ) ).toBeVisible();
		expect( await page.evaluate( () => window.axrCopied ) ).toBe( await field.inputValue() );
	} );

	test( 'says so when the browser refuses, and selects the link to copy by hand', async ( { page } ) => {
		const field = await createLinkInEditor( page );
		await clipboard( page, false );
		await page.getByRole( 'button', { name: 'Copy link' } ).click();

		await expect( page.locator( '.axle-rv-new-url' ).getByText( REFUSED ) ).toBeVisible();
		await expect( page.locator( '.components-snackbar' ).getByText( 'Link copied.' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'button', { name: 'Copy link' } ) ).toBeVisible();

		// The whole link is selected in its field.
		await expect( field ).toBeFocused();
		const url = await field.inputValue();
		expect( await field.evaluate( ( input ) => input.value.slice( input.selectionStart, input.selectionEnd ) ) ).toBe( url );

		// A browser with no clipboard API at all gets the same.
		await page.evaluate( () => Object.defineProperty( window.navigator, 'clipboard', { configurable: true, value: undefined } ) );
		await page.evaluate( () => window.wp.hooks.addFilter( 'axleReview.copyErrorMessage', 'axr-e2e', () => 'Copy it by hand, please.' ) );
		await page.getByRole( 'button', { name: 'Copy link' } ).click();
		await expect( page.locator( '.axle-rv-new-url' ).getByText( 'Copy it by hand, please.' ) ).toBeVisible();
		await expect( page.locator( '.components-snackbar' ).getByText( 'Link copied.' ) ).toHaveCount( 0 );
	} );
} );
