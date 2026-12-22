// Round 7: the went-live snapshot is kept for reviewed posts only.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, createPeople, removePeople, removePosts } = require( './seed' );

const hasSnapshot = ( id ) => wpEval( `echo metadata_exists( 'post', ${ id }, '_axr_went_live' ) ? 'yes' : 'no';` );

test.describe( 'Round 7: went-live snapshots', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.afterAll( () => {
		clearReview();
		removePosts();
		removePeople();
	} );

	test( 'only a post with a review link is snapshotted when it goes live', () => {
		clearReview();
		removePosts();
		const plain = createDraft( 'No review here' );
		const reviewed = createDraft( 'Spring menu announcement' );
		createLink( reviewed, [ '--label=Legal' ] );

		wp( 'post', 'update', String( plain ), '--post_status=publish' );
		wp( 'post', 'update', String( reviewed ), '--post_status=publish' );

		expect( hasSnapshot( plain ) ).toBe( 'no' );
		expect( hasSnapshot( reviewed ) ).toBe( 'yes' );
	} );
} );
