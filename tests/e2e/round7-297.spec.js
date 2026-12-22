// Round 7: a post armed to publish when approved goes live only if it is approved when the time comes.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, createPeople, removePeople, removePosts, decide, editPost } = require( './seed' );

const statusOf = ( id ) => wpEval( `echo get_post_status( ${ id } );` );
const fire = ( id ) => wpEval( `do_action( 'axle_review_publish_when_approved', ${ id } );` );
const armedFor = ( id ) => wpEval( `echo metadata_exists( 'post', ${ id }, '_axr_publish_at' ) ? 'yes' : 'no';` );

test.describe( 'Round 7: publish when approved', () => {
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

	test( 'an approved post goes live when the time comes', () => {
		const id = createDraft( 'Spring menu announcement' );
		const link = createLink( id, [ '--label=Legal' ] );
		decide( link.id, 'approved', 'Leela Rao', '' );

		wp( 'axle-review', 'publish', 'arm', String( id ), '--at=+2 days', '--user=admin' );
		expect( armedFor( id ) ).toBe( 'yes' );

		fire( id );
		expect( statusOf( id ) ).toBe( 'publish' );
		expect( armedFor( id ) ).toBe( 'no' );
	} );

	test( 'an edit after approval stops it, and the post stays a draft', () => {
		const id = createDraft( 'Spring menu announcement' );
		const link = createLink( id, [ '--label=Legal' ] );
		decide( link.id, 'approved', 'Leela Rao', '' );
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true,"gate_min_approvals":1}', '--format=json' );

		wp( 'axle-review', 'publish', 'arm', String( id ), '--at=+2 days', '--user=admin' );
		editPost( id, 'Saturday mornings', 'Saturday mornings from 9 to 11 am' );

		fire( id );
		expect( statusOf( id ) ).toBe( 'draft' );
		expect( armedFor( id ) ).toBe( 'no' );
	} );

	test( 'a post nobody approved is not published', () => {
		const id = createDraft( 'Spring menu announcement' );
		createLink( id, [ '--label=Legal' ] );

		wp( 'axle-review', 'publish', 'arm', String( id ), '--at=+2 days', '--user=admin' );
		fire( id );
		expect( statusOf( id ) ).toBe( 'draft' );
	} );
} );
