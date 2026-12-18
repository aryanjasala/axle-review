// Round 5: approvals that cover slug, terms and fields, what went live next to what was approved, and launches.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, createPeople, removePeople, removePosts, decide, editPost } = require( './seed' );

const NO_COOKIES = { storageState: { cookies: [], origins: [] } };
const php = ( code ) => wpEval( code );
const status = ( id ) => JSON.parse( wp( 'axle-review', 'review', 'status', String( id ), '--format=json' ) );
const linkOf = ( postId ) => Number( php( `echo AryanX\\Axle\\Review\\Plugin::instance()->links()->for_post( ${ postId } )[0]['id'];` ) );

test.describe( 'Round 5', () => {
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

	test( 'an approval notices a changed slug, category and SEO description, and is fresh again when they are put back', () => {
		const id = createDraft( 'Spring menu announcement' );
		const link = createLink( id, [ '--label=Legal' ] );
		expect( decide( link.id, 'approved', 'Leela Rao', 'Fine.' ) ).toBe( 'ok' );
		expect( status( id ).decisions[ 0 ].edited ).toBe( false );

		const slug = php( `echo get_post( ${ id } )->post_name;` );
		php( `wp_update_post( array( 'ID' => ${ id }, 'post_name' => 'spring-menu-new' ) );` );
		let state = status( id ).decisions[ 0 ];
		expect( state.edited ).toBe( true );
		expect( state.changes.meta ).toContain( 'Link (slug)' );

		php( `wp_update_post( array( 'ID' => ${ id }, 'post_name' => ${ JSON.stringify( slug ) } ) );` );
		expect( status( id ).decisions[ 0 ].edited ).toBe( false );

		php( `wp_set_object_terms( ${ id }, array( 'Offers' ), 'category' );` );
		state = status( id ).decisions[ 0 ];
		expect( state.edited ).toBe( true );
		expect( state.changes.meta ).toContain( 'Categories' );

		php( `wp_set_object_terms( ${ id }, array(), 'category' ); update_post_meta( ${ id }, '_yoast_wpseo_metadesc', 'Buy now' );` );
		state = status( id ).decisions[ 0 ];
		expect( state.edited ).toBe( true );
		expect( state.changes.meta ).toContain( 'SEO description' );
	} );

	test( 'after publishing, the report shows the text that went live without approval', () => {
		const id = createDraft( 'Spring menu announcement' );
		const link = createLink( id, [ '--label=Legal' ] );
		expect( decide( link.id, 'approved', 'Leela Rao', 'Fine.' ) ).toBe( 'ok' );

		editPost( id, 'Saturday mornings', 'Saturday mornings from 9 to 11 am' );
		wp( 'post', 'update', String( id ), '--post_status=publish' );

		const report = JSON.parse( wp( 'axle-review', 'review', 'went-live', String( id ), '--format=json' ) );
		expect( report.live.source ).toBe( 'recorded' );
		expect( report.approvals ).toHaveLength( 1 );
		expect( report.approvals[ 0 ].reviewer ).toBe( 'Leela Rao' );
		expect( report.approvals[ 0 ].same ).toBe( false );
		const changed = report.approvals[ 0 ].rows.find( ( row ) => 'changed' === row.state );
		expect( changed.live ).toContain( 'from 9 to 11 am' );
		expect( changed.approved ).not.toContain( 'from 9 to 11 am' );
	} );

	test( 'a post published as approved reports no difference', () => {
		const id = createDraft( 'Spring menu announcement' );
		const link = createLink( id, [ '--label=Legal' ] );
		decide( link.id, 'approved', 'Leela Rao', '' );
		wp( 'post', 'update', String( id ), '--post_status=publish' );

		const report = JSON.parse( wp( 'axle-review', 'review', 'went-live', String( id ), '--format=json' ) );
		expect( report.approvals[ 0 ].same ).toBe( true );
	} );

	test( 'a launch has one address, and the gate holds every post until all of them are approved', async ( { browser } ) => {
		const first = createDraft( 'Landing page', undefined, 'page' );
		const second = createDraft( 'Spring menu announcement' );
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true}', '--format=json' );

		const made = wp( 'axle-review', 'launch', 'create', 'Spring launch', String( first ), String( second ), '--expires=7', '--user=admin' );
		const url = made.match( /https?:\/\/\S+axle_review_launch=\S+/ )[ 0 ];

		// One page lists both drafts, and each opens on its own review link.
		const context = await browser.newContext( NO_COOKIES );
		const page = await context.newPage();
		await page.goto( url );
		await expect( page.getByRole( 'heading', { name: 'Spring launch' } ) ).toBeVisible();
		await expect( page.getByText( 'Landing page' ) ).toBeVisible();
		await expect( page.getByText( 'Spring menu announcement' ) ).toBeVisible();
		await expect( page.getByText( '0 of 2 approved' ) ).toBeVisible();
		await page.getByRole( 'link', { name: 'Open' } ).first().click();
		await expect( page.getByRole( 'heading', { name: /Landing page|Spring menu announcement/ } ).first() ).toBeVisible();
		await context.close();

		// One approved post is not enough.
		decide( linkOf( first ), 'approved', 'Leela Rao', '' );
		wp( 'post', 'update', String( first ), '--post_status=publish' );
		expect( php( `echo get_post_status( ${ first } );` ) ).toBe( 'draft' );

		// Once every post is approved, they can go out, one by one.
		decide( linkOf( second ), 'approved', 'Leela Rao', '' );
		wp( 'post', 'update', String( first ), '--post_status=publish' );
		expect( php( `echo get_post_status( ${ first } );` ) ).toBe( 'publish' );

		const state = JSON.parse( wp( 'axle-review', 'launch', 'status', '1', '--format=json' ) );
		expect( state.map( ( item ) => item.post ) ).toEqual( [ first, second ] );
	} );

	test( 'a revoked launch stops opening', async ( { browser } ) => {
		const a = createDraft( 'One' );
		const b = createDraft( 'Two' );
		const made = wp( 'axle-review', 'launch', 'create', 'Gone soon', String( a ), String( b ), '--user=admin' );
		const url = made.match( /https?:\/\/\S+axle_review_launch=\S+/ )[ 0 ];
		wp( 'axle-review', 'launch', 'revoke', '1' );

		const context = await browser.newContext( NO_COOKIES );
		const page = await context.newPage();
		const response = await page.goto( url );
		expect( response.status() ).toBe( 404 );
		await expect( page.getByText( 'This link has expired' ) ).toBeVisible();
		await context.close();
	} );
} );
