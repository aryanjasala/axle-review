// Round 4: notes on selected text, custom fields edited live, lockouts behind a proxy, Undo without unfiltered HTML, reactions, WP-CLI flags.
const { spawnSync } = require( 'child_process' );
const { test, expect, wp, wpEval } = require( './utils' );
const { COMPOSE_DIR } = require( './utils/config' );
const { installFixture, clearReview, createDraft, createLink, mail, createPeople, removePeople, removePosts, decide, editPost, seedLivePost } = require( './seed' );

const NO_COOKIES = { storageState: { cookies: [], origins: [] } };
const post = ( id ) => JSON.parse( wpEval( `$p = get_post( ${ id } ); echo wp_json_encode( $p ? array( 'status' => $p->post_status, 'content' => $p->post_content, 'title' => $p->post_title ) : null );` ) );
const metaOf = ( id, key ) => wpEval( `echo (string) get_post_meta( ${ id }, ${ JSON.stringify( key ) }, true );` );
const requestCopy = ( live ) => Number( wp( 'axle-review', 'change', 'request', String( live ), '--porcelain', '--user=admin' ) );
const codesTo = ( address ) => mail().filter( ( item ) => item.to === address ).map( ( item ) => item.message.match( /\b(\d{6})\b/ )[ 1 ] );

test.describe( 'Round 4 fixes', () => {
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

	test( 'a note on selected text (7.1 and later) does not make an approval out of date', async () => {
		test.skip( '1' !== wpEval( 'echo function_exists( "wp_strip_inline_note_markers" ) ? 1 : 0;' ), 'Notes on selected text arrived in WordPress 7.1.' );
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true,"gate_min_approvals":1}', '--format=json' );
		const postId = createDraft( 'Spring menu announcement' );
		const { id } = createLink( postId, [ '--label=Legal' ] );
		expect( decide( id, 'approved', 'Leela Rao' ) ).toBe( 'ok' );

		// An editor selects a word and adds a note: the editor wraps it in a marker and adds the ID to the block.
		const note = wpEval( `
			$post   = get_post( ${ postId } );
			$note   = wp_insert_comment( array( 'comment_post_ID' => $post->ID, 'comment_type' => 'note', 'comment_content' => 'Is Pune right?', 'comment_approved' => 0, 'user_id' => 1 ) );
			$blocks = parse_blocks( $post->post_content );
			foreach ( $blocks as $i => $block ) {
				if ( 'core/paragraph' === $block['blockName'] && false !== strpos( $block['innerHTML'], 'Pune' ) ) {
					$marked                            = str_replace( 'Pune', '<mark class="wp-note" data-id="' . $note . '">Pune</mark>', $block['innerHTML'] );
					$blocks[ $i ]['innerHTML']         = $marked;
					$blocks[ $i ]['innerContent']      = array( $marked );
					$blocks[ $i ]['attrs']['metadata'] = array( 'noteId' => array( $note ) );
					break;
				}
			}
			kses_remove_filters();
			wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_content' => serialize_blocks( $blocks ) ) ) );
			echo $note;
		` );
		expect( post( postId ).content ).toContain( `<mark class="wp-note" data-id="${ note }">Pune</mark>` );

		const state = JSON.parse( wpEval( `echo wp_json_encode( AryanX\\Axle\\Review\\Plugin::instance()->approvals()->post_state( get_post( ${ postId } ) ) );` ) );
		expect( state.decisions[ 0 ] ).toMatchObject( { decision: 'approved', edited: false, outdated: false } );

		// With the note resolved, the approval still counts and the post publishes.
		wp( 'axle-review', 'notes', 'resolve', note, '--user=admin' );
		wp( 'post', 'update', String( postId ), '--post_status=publish', '--user=admin' );
		expect( post( postId ).status ).toBe( 'publish' );
	} );

	test( 'publishing a change keeps custom fields edited on the live page meanwhile, and asks when both changed one', async () => {
		const { post: live } = seedLivePost();
		wp( 'post', 'meta', 'update', String( live ), 'seo_description', 'Plans from 12 dollars.' );
		wp( 'post', 'meta', 'update', String( live ), 'price_note', 'Monthly' );
		const copy = requestCopy( live );
		editPost( copy, '12 dollars', '15 dollars' );
		wp( 'post', 'meta', 'update', String( copy ), 'price_note', 'Monthly, billed yearly' );

		// While the change is in review, someone edits the SEO description live, and a plugin adds a field.
		wp( 'post', 'meta', 'update', String( live ), 'seo_description', 'Plans from 12 dollars, 14 day trial.' );
		wp( 'post', 'meta', 'update', String( live ), 'added_later', 'yes' );

		wp( 'axle-review', 'change', 'publish', String( copy ), '--user=admin' );
		expect( post( live ).content ).toContain( '15 dollars' );
		expect( metaOf( live, 'price_note' ) ).toBe( 'Monthly, billed yearly' );
		expect( metaOf( live, 'seo_description' ) ).toBe( 'Plans from 12 dollars, 14 day trial.' );
		expect( metaOf( live, 'added_later' ) ).toBe( 'yes' );

		// Both sides change the same field: publishing asks first, and --overwrite takes the copy's.
		const second = requestCopy( live );
		wp( 'post', 'meta', 'update', String( second ), 'seo_description', 'From the copy.' );
		wp( 'post', 'meta', 'update', String( live ), 'seo_description', 'From the live page.' );
		await expect( async () => wp( 'axle-review', 'change', 'publish', String( second ), '--user=admin' ) ).rejects.toThrow( /edited after this copy was made/ );
		wp( 'axle-review', 'change', 'publish', String( second ), '--overwrite', '--user=admin' );
		expect( metaOf( live, 'seo_description' ) ).toBe( 'From the copy.' );
	} );

	test( 'behind a trusted proxy, a guesser with a forwarded link cannot keep the reviewer out', async ( { browser } ) => {
		wp( 'option', 'update', 'axle_rv_fixture_trust_proxy', '1' );
		const postId = createDraft( 'Legal terms update' );
		const { url } = createLink( postId, [ '--email=legal@example.com', '--label=Legal' ] );

		// Someone with the forwarded link asks for codes until refused, then guesses until locked out.
		const guesser = await browser.newContext( { ...NO_COOKIES, extraHTTPHeaders: { 'X-Forwarded-For': '203.0.113.9' } } );
		const page = await guesser.newPage();
		await page.goto( url );
		await page.getByRole( 'button', { name: /Email me a code/ } ).click();
		for ( let i = 0; i < 4; i++ ) {
			await page.getByRole( 'button', { name: 'Send a new code' } ).click();
			await expect( page.getByLabel( 'Code' ) ).toBeVisible();
		}
		await page.getByRole( 'button', { name: 'Send a new code' } ).click();
		await expect( page.locator( '#login_error' ) ).toContainText( 'Several codes were sent already' );
		for ( let i = 0; i < 5; i++ ) {
			await page.getByLabel( 'Code' ).fill( '000000' );
			await page.getByRole( 'button', { name: 'Open the page' } ).click();
			await expect( page.locator( '#login_error' ) ).toBeVisible();
		}
		await page.getByLabel( 'Code' ).fill( '000000' );
		await page.getByRole( 'button', { name: 'Open the page' } ).click();
		await expect( page.locator( '#login_error' ) ).toContainText( 'Too many tries' );
		await guesser.close();
		expect( codesTo( 'legal@example.com' ) ).toHaveLength( 5 );

		// The reviewer, from another address behind the same proxy: the newest code works, and a new one can be sent.
		const reviewer = await browser.newContext( { ...NO_COOKIES, extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.4' } } );
		const mine = await reviewer.newPage();
		await mine.goto( url );
		await mine.getByRole( 'button', { name: /Email me a code/ } ).click();
		await expect( mine.locator( '#login-message' ) ).toContainText( 'We sent a code' );
		await mine.getByLabel( 'Code' ).fill( codesTo( 'legal@example.com' ).pop() );
		await mine.getByRole( 'button', { name: 'Open the page' } ).click();
		await expect( mine.getByRole( 'heading', { name: 'Legal terms update' } ) ).toBeVisible();
		await reviewer.close();
	} );

	test( 'publishing and undoing a change keep embeds for people who may not write unfiltered HTML', async () => {
		const { post: live } = seedLivePost();
		wpEval( `kses_remove_filters(); $p = get_post( ${ live } ); wp_update_post( wp_slash( array( 'ID' => ${ live }, 'post_content' => $p->post_content . "\\n\\n<!-- wp:html -->\\n<iframe src=\\"https://example.com/embed\\" title=\\"Plans\\"></iframe>\\n<!-- /wp:html -->" ) ) );` );
		const copy = requestCopy( live );
		wp( 'post', 'update', String( copy ), '--post_title=Pricing for 2027', '--user=admin' );
		expect( post( copy ).content ).toContain( '<iframe' );

		// From here nobody may write unfiltered HTML, as for site admins on multisite. A normal save loses the embed:
		wp( 'option', 'update', 'axle_rv_fixture_no_unfiltered', '1' );
		const other = Number( wp( 'post', 'create', '--post_title=Check', '--post_content=<iframe src="https://example.com/embed"></iframe>', '--post_status=draft', '--porcelain', '--user=admin' ) );
		expect( post( other ).content ).not.toContain( '<iframe' );

		wp( 'axle-review', 'change', 'publish', String( copy ), '--user=admin' );
		expect( post( live ).title ).toBe( 'Pricing for 2027' );
		expect( post( live ).content ).toContain( '<iframe' );

		wp( 'axle-review', 'change', 'undo', String( live ), '--user=admin' );
		expect( post( live ).title ).toBe( 'Pricing' );
		expect( post( live ).content ).toContain( '<iframe' );
	} );

	test( 'reactions on a note go live with the note', async () => {
		const { post: live } = seedLivePost();
		const copy = requestCopy( live );
		const note = wp( 'axle-review', 'notes', 'add', String( copy ), '--block=1', '--text=Check the price.', '--user=admin', '--porcelain' );
		const reaction = wpEval( `echo wp_insert_comment( array( 'comment_post_ID' => ${ copy }, 'comment_type' => 'reaction', 'comment_parent' => ${ note }, 'comment_content' => 'thumbs-up', 'comment_approved' => 1, 'user_id' => 1 ) );` );

		wp( 'axle-review', 'change', 'publish', String( copy ), '--user=admin' );
		const where = ( id ) => wpEval( `$c = get_comment( ${ id } ); echo $c ? $c->comment_post_ID : 0;` );
		expect( where( note ) ).toBe( String( live ) );
		expect( where( reaction ) ).toBe( String( live ) );
	} );

	test( 'WP-CLI: digest send takes --to, and no command clashes with WP-CLI\'s own --user', async () => {
		const run = ( ...args ) => spawnSync( 'docker', [ 'compose', 'exec', '-T', 'cli', 'wp', ...args ], { cwd: COMPOSE_DIR, encoding: 'utf8' } );

		const plain = run( 'option', 'get', 'blogname' );
		expect( plain.status ).toBe( 0 );
		expect( plain.stderr ).not.toContain( 'conflicts with a global argument' );

		const sent = run( 'axle-review', 'digest', 'send', '--to=maria' );
		expect( sent.status ).toBe( 0 );
		expect( sent.stdout ).toMatch( /Digest sent|Nothing new since the last digest/ );
		expect( sent.stderr ).not.toContain( 'conflicts with a global argument' );

		const nobody = run( 'axle-review', 'digest', 'send', '--to=nobody-here' );
		expect( nobody.status ).not.toBe( 0 );
		expect( nobody.stderr ).toContain( 'No user matches' );
	} );
} );
