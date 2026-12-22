// Round 7: the gate waits for one approval from every required team.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, createPeople, removePeople, removePosts, decide } = require( './seed' );

const statusOf = ( id ) => wpEval( `echo get_post_status( ${ id } );` );

test.describe( 'Round 7: approval from each team', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.afterAll( () => {
		clearReview();
		removePosts();
		removePeople();
	} );

	test( 'two approvals from one team do not open the gate', () => {
		clearReview();
		removePosts();
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true,"gate_teams":["Legal","Client"]}', '--format=json' );
		const id = createDraft( 'Spring menu announcement' );
		const legal = createLink( id, [ '--label=Legal' ] );
		const more = createLink( id, [ '--label=legal' ] );
		const client = createLink( id, [ '--label=Client' ] );

		decide( legal.id, 'approved', 'Leela Rao', '' );
		decide( more.id, 'approved', 'Sam Lee', '' );
		wp( 'post', 'update', String( id ), '--post_status=publish' );
		expect( statusOf( id ) ).toBe( 'draft' );

		decide( client.id, 'approved', 'Omar Ali', '' );
		wp( 'post', 'update', String( id ), '--post_status=publish' );
		expect( statusOf( id ) ).toBe( 'publish' );
	} );
} );
