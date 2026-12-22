// Round 7: a link password is kept as typed.
const { test, expect, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, createPeople, removePeople, removePosts } = require( './seed' );

test.describe( 'Round 7: link passwords', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.afterAll( () => {
		clearReview();
		removePosts();
		removePeople();
	} );

	test( 'a password with markup characters opens its link', () => {
		clearReview();
		removePosts();
		const postId = createDraft( 'Spring menu announcement' );
		const { id } = createLink( postId, [ '--password=a<b%41 x' ] );
		const ok = wpEval( `$a = new AryanX\\Axle\\Review\\Access( new AryanX\\Axle\\Review\\Links(), new AryanX\\Axle\\Review\\Events() ); $l = ( new AryanX\\Axle\\Review\\Links() )->get( ${ id } ); echo true === $a->check_password( $l, 'a<b%41 x' ) ? 'yes' : 'no';` );
		expect( ok ).toBe( 'yes' );
	} );
} );
