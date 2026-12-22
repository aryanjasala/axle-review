// Round 7: the launch hub and the lookup of launches for a post.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createPeople, removePeople, removePosts } = require( './seed' );

const php = ( code ) => wpEval( code );

test.describe( 'Round 7: launch hub', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.afterAll( () => {
		clearReview();
		removePosts();
		removePeople();
	} );

	test( 'the lookup finds the launch of a post', () => {
		clearReview();
		removePosts();
		const a = createDraft( 'One' );
		const b = createDraft( 'Two' );
		wp( 'axle-review', 'launch', 'create', 'Spring', String( a ), String( b ), '--user=admin' );

		const found = php( `echo count( ( new AryanX\\Axle\\Review\\Launches( new AryanX\\Axle\\Review\\Links(), AryanX\\Axle\\Review\\Plugin::instance()->approvals() ) )->for_post( ${ a } ) );` );
		expect( found ).toBe( '1' );
	} );
} );
