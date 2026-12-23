// Round 8: a team list on one post replaces the site list.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, removePosts, decide } = require( './seed' );

const statusOf = ( id ) => wpEval( `echo get_post_status( ${ id } );` );

test.describe( 'Round 8: team list per post', () => {
	test.beforeAll( () => installFixture() );

	test.afterAll( () => {
		clearReview();
		removePosts();
	} );

	test( 'the gate waits for the teams named on the post', () => {
		clearReview();
		removePosts();
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true,"gate_teams":["Legal"]}', '--format=json' );
		const id = createDraft( 'Autumn menu announcement' );
		wp( 'axle-review', 'review', 'teams', String( id ), 'Brand' );
		const legal = createLink( id, [ '--label=Legal' ] );
		const brand = createLink( id, [ '--label=Brand' ] );

		decide( legal.id, 'approved', 'Leela Rao', '' );
		wp( 'post', 'update', String( id ), '--post_status=publish' );
		expect( statusOf( id ) ).toBe( 'draft' );

		decide( brand.id, 'approved', 'Sam Lee', '' );
		wp( 'post', 'update', String( id ), '--post_status=publish' );
		expect( statusOf( id ) ).toBe( 'publish' );
	} );
} );
