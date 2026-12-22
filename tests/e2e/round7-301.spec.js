// Round 7: a merge that keeps live edits keeps the reviewer's Notes on blocks the copy did not change.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, createPeople, seedWorkingCopy, unseedReview, editPost } = require( './seed' );

const php = ( code ) => wpEval( code );
const content = ( id ) => php( `echo get_post( ${ id } )->post_content;` );

test.describe( 'Round 7: notes through a merge', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.afterEach( () => {
		unseedReview();
		createPeople();
	} );

	test( 'a note on a block the copy did not change is still on that block after the merge', () => {
		const { original, copy } = seedWorkingCopy();
		wp( 'option', 'delete', 'axle_review_settings' );
		php( `$p = get_post( ${ copy } ); wp_update_post( array( 'ID' => ${ copy }, 'post_content' => str_replace( '<!-- wp:heading -->', '<!-- wp:heading {"metadata":{"noteId":987654}} -->', $p->post_content ) ) );` );
		editPost( original, 'Every plan has a 14 day trial.', 'Every plan has a 30 day trial.' );

		wp( 'axle-review', 'change', 'publish', String( copy ), '--user=admin' );

		const after = content( original );
		expect( after ).toContain( '30 day' );
		expect( after ).toContain( '15 dollars' );
		expect( after ).toContain( '"noteId":987654' );
	} );
} );
