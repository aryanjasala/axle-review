// Round 7: a dead launch does not hold its posts back.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createPeople, removePeople, removePosts, decide } = require( './seed' );

const php = ( code ) => wpEval( code );
const linkOf = ( postId ) => Number( php( `echo AryanX\\Axle\\Review\\Plugin::instance()->links()->for_post( ${ postId } )[0]['id'];` ) );
const statusOf = ( id ) => php( `echo get_post_status( ${ id } );` );

test.describe( 'Round 7: launches that are over', () => {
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

	test( 'a deleted draft does not hold the rest of its launch', () => {
		const a = createDraft( 'One' );
		const b = createDraft( 'Two' );
		const c = createDraft( 'Three' );
		wp( 'axle-review', 'launch', 'create', 'Spring', String( a ), String( b ), String( c ), '--user=admin' );
		decide( linkOf( a ), 'approved', 'Leela Rao', '' );
		decide( linkOf( b ), 'approved', 'Leela Rao', '' );

		wp( 'post', 'update', String( a ), '--post_status=publish' );
		expect( statusOf( a ) ).toBe( 'draft' );

		wp( 'post', 'delete', String( c ), '--force' );
		wp( 'post', 'update', String( a ), '--post_status=publish' );
		expect( statusOf( a ) ).toBe( 'publish' );
	} );

	test( 'an expired launch does not hold its posts', () => {
		const a = createDraft( 'One' );
		const b = createDraft( 'Two' );
		wp( 'axle-review', 'launch', 'create', 'Old news', String( a ), String( b ), '--user=admin' );
		decide( linkOf( a ), 'approved', 'Leela Rao', '' );

		wp( 'post', 'update', String( a ), '--post_status=publish' );
		expect( statusOf( a ) ).toBe( 'draft' );

		php( 'global $wpdb; $wpdb->update( AryanX\\Axle\\Review\\Schema::launches_table(), array( "expires_at" => gmdate( "Y-m-d H:i:s", time() - 3600 ) ), array( "id" => 1 ) );' );
		wp( 'post', 'update', String( a ), '--post_status=publish' );
		expect( statusOf( a ) ).toBe( 'publish' );
	} );
} );
