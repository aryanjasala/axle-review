// Round 7: scheduling one approved post does not stale the approval of its launch.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createPeople, removePeople, removePosts, decide } = require( './seed' );

const php = ( code ) => wpEval( code );
const linkOf = ( postId ) => Number( php( `echo AryanX\\Axle\\Review\\Plugin::instance()->links()->for_post( ${ postId } )[0]['id'];` ) );
const statusOf = ( id ) => php( `echo get_post_status( ${ id } );` );

test.describe( 'Round 7: scheduling inside a launch', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.beforeEach( () => {
		clearReview();
		removePosts();
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true}', '--format=json' );
	} );

	test.afterAll( () => {
		clearReview();
		removePosts();
		removePeople();
	} );

	test( 'a second approved post can still be scheduled', () => {
		const a = createDraft( 'One' );
		const b = createDraft( 'Two' );
		wp( 'axle-review', 'launch', 'create', 'Spring', String( a ), String( b ), '--user=admin' );
		decide( linkOf( a ), 'approved', 'Leela Rao', '' );
		decide( linkOf( b ), 'approved', 'Leela Rao', '' );

		wp( 'post', 'update', String( a ), '--post_status=future', '--post_date=2035-01-05 09:00:00', '--edit_date=1' );
		expect( statusOf( a ) ).toBe( 'future' );
		wp( 'post', 'update', String( b ), '--post_status=future', '--post_date=2035-01-05 09:00:00', '--edit_date=1' );
		expect( statusOf( b ) ).toBe( 'future' );
	} );
} );
