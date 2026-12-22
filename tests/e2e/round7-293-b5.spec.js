// Round 7: "Publish the change anyway" replaces everything, custom fields included.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, createPeople, seedLivePost, unseedReview, editPost } = require( './seed' );

const php = ( code ) => wpEval( code );

test.describe( 'Round 7: publish anyway', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.afterEach( () => {
		unseedReview();
		createPeople();
	} );

	test( 'a custom field only the live page changed goes back to the copy value', () => {
		const { post } = seedLivePost();
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true}', '--format=json' );
		wp( 'post', 'meta', 'update', String( post ), 'price_note', 'base' );
		const copy = Number( wp( 'axle-review', 'change', 'request', String( post ), '--porcelain', '--user=admin' ) );
		editPost( copy, '12 dollars', '15 dollars' );
		wp( 'post', 'meta', 'update', String( post ), 'price_note', 'live edit' );
		editPost( post, 'Every plan has a 14 day trial.', 'Every plan has a 30 day trial.' );

		wp( 'axle-review', 'change', 'publish', String( copy ), '--overwrite', '--user=admin' );

		expect( php( `echo get_post_meta( ${ post }, 'price_note', true );` ) ).toBe( 'base' );
		expect( php( `echo get_post( ${ post } )->post_content;` ) ).toContain( '14 day' );
	} );
} );
