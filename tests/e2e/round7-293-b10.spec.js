// Round 7: a custom field conflict shows both values.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, createPeople, seedLivePost, unseedReview } = require( './seed' );

test.describe( 'Round 7: field conflicts', () => {
	test.beforeAll( () => {
		installFixture();
		createPeople();
	} );

	test.afterEach( () => {
		unseedReview();
		createPeople();
	} );

	test( 'the plan lists the live and the copy value of a field both sides changed', () => {
		const { post } = seedLivePost();
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true}', '--format=json' );
		wp( 'post', 'meta', 'update', String( post ), 'price_note', 'base' );
		const copy = Number( wp( 'axle-review', 'change', 'request', String( post ), '--porcelain', '--user=admin' ) );
		wp( 'post', 'meta', 'update', String( copy ), 'price_note', 'from the copy' );
		wp( 'post', 'meta', 'update', String( post ), 'price_note', 'from the live page' );

		const out = wpEval( `$p = AryanX\\Axle\\Review\\Plugin::instance()->changes()->plan( get_post( ${ copy } ), get_post( ${ post } ) ); echo wp_json_encode( $p['conflicts'] );` );
		const conflict = JSON.parse( out ).find( ( item ) => item.id === 'field:price_note' );
		expect( conflict.live ).toBe( 'from the live page' );
		expect( conflict.copy ).toBe( 'from the copy' );
	} );
} );
