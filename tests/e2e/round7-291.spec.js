// Round 7: a reminder that cannot be emailed keeps the old link working.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, createPeople, removePeople, removePosts } = require( './seed' );

const sql = ( query ) => wp( 'db', 'query', query, '--skip-column-names' );

test.describe( 'Round 7: failed reminder email', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.beforeEach( () => {
		clearReview();
		removePosts();
	} );

	test.afterAll( () => {
		clearReview();
		removePosts();
		removePeople();
	} );

	test( 'the link and the reminder survive a failed send', () => {
		const postId = createDraft( 'Spring menu announcement' );
		const { id } = createLink( postId, [ '--label=Legal', '--email=legal@example.com' ] );
		sql( `UPDATE wp_axle_review_links SET review_by = DATE_ADD( UTC_TIMESTAMP(), INTERVAL 20 HOUR ), created_at = DATE_SUB( UTC_TIMESTAMP(), INTERVAL 3 HOUR ) WHERE id = ${ id }` );
		const before = sql( `SELECT token_hash FROM wp_axle_review_links WHERE id = ${ id }` );

		const sent = wpEval( `add_filter( 'pre_wp_mail', '__return_false' ); echo ( new AryanX\\Axle\\Review\\Reminders( new AryanX\\Axle\\Review\\Links(), new AryanX\\Axle\\Review\\Events() ) )->send_due();` );
		expect( sent ).toBe( '0' );
		expect( sql( `SELECT token_hash FROM wp_axle_review_links WHERE id = ${ id }` ) ).toBe( before );
		expect( sql( `SELECT reminded_at IS NULL FROM wp_axle_review_links WHERE id = ${ id }` ) ).toBe( '1' );
	} );
} );
