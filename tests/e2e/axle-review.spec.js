// End-to-end tests. Start the test site first: npm run env:start
// Each test checks the outcome in the database through WP-CLI as well as on screen.
const { test, expect, wp, wpEval, openEditor, logInAs, appPasswordClient } = require( './utils' );
const { installFixture, clearReview, createDraft, createLink, guestNote, mail, createPeople, removePeople, removePosts, seedReview, blocks, decide, editPost, seedReturning } = require( './seed' );

const NO_COOKIES = { storageState: { cookies: [], origins: [] } };

/** Runs SQL and returns the rows as arrays of strings. */
const sql = ( query ) =>
	wp( 'db', 'query', query, '--skip-column-names' )
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => line.split( '\t' ) );
const one = ( query ) => ( sql( query )[ 0 ] || [] )[ 0 ];
const link = ( id ) => JSON.parse( wpEval( `echo wp_json_encode( ( new AryanX\\Axle\\Review\\Links() )->get( ${ id } ) );` ) );
const notesOn = ( postId ) => JSON.parse( wp( 'comment', 'list', '--type=note', `--post_id=${ postId }`, '--status=all', '--fields=comment_ID,user_id,comment_approved,comment_parent,comment_author,comment_content', '--format=json' ) );
const blockOf = ( postId, noteId ) => wpEval( `echo (string) AryanX\\Axle\\Review\\Anchor::find_note( parse_blocks( get_post( ${ postId } )->post_content ), ${ noteId } );` );
const meta = ( noteId, key ) => {
	try {
		return wp( 'comment', 'meta', 'get', String( noteId ), key );
	} catch ( error ) {
		return '';
	}
};
const hasMentions = () => '1' === wpEval( 'echo function_exists( "wp_get_note_mentioned_user_ids" ) ? 1 : 0;' );

/** A logged-out page in its own browser context. */
async function guest( browser ) {
	const context = await browser.newContext( NO_COOKIES );
	return { context, page: await context.newPage() };
}

/** Opens the "Share for review" panel in the editor sidebar. */
async function openSharePanel( page ) {
	const toggle = page.getByRole( 'button', { name: 'Share for review' } );
	if ( ! ( await toggle.isVisible().catch( () => false ) ) ) {
		await page.getByRole( 'button', { name: 'Settings', exact: true } ).first().click();
		await page.getByRole( 'tab', { name: /^Post$/ } ).click().catch( () => {} );
	}
	if ( 'true' !== ( await toggle.getAttribute( 'aria-expanded' ) ) ) {
		await toggle.click();
	}
}

test.describe( 'Axle Review', () => {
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

	test( 'a view-once link made in the editor opens the draft once, with no-index headers', async ( { page, browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		await openEditor( page, postId );
		await openSharePanel( page );

		// The JS hooks: an extra expiry choice, and the created action.
		await page.evaluate( () => {
			window.wp.hooks.addFilter( 'axleReview.expiryChoices', 'axr-test', ( choices ) => choices.concat( [ { value: '7200', label: 'Two hours (test)' } ] ) );
			window.wp.hooks.addAction( 'axleReview.linkCreated', 'axr-test', ( result ) => {
				window.axrCreated = result.url;
			} );
		} );
		// Closing and opening the panel mounts the form again, which reads the filter.
		await page.getByRole( 'button', { name: 'Share for review' } ).click();
		await page.getByRole( 'button', { name: 'Share for review' } ).click();

		await page.getByRole( 'button', { name: 'Create a review link' } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Create a review link' } );
		await dialog.getByLabel( 'Label' ).fill( 'Founder' );
		await dialog.getByLabel( 'Expires after' ).selectOption( '7200' );
		await dialog.getByRole( 'button', { name: 'More options' } ).click();
		await dialog.getByLabel( 'Opens' ).selectOption( '1' );
		await dialog.getByRole( 'button', { name: 'Create link' } ).click();
		const urlField = page.getByLabel( 'Review link', { exact: true } );
		await expect( urlField ).toHaveValue( /axle_review=/ );
		const url = await urlField.inputValue();
		expect( await page.evaluate( () => window.axrCreated ) ).toBe( url );
		await expect( page.locator( '.axr-link' ).first() ).toContainText( 'Founder' );

		const id = Number( one( 'SELECT MAX(id) FROM wp_axle_review_links' ) );
		const row = link( id );
		expect( row.max_views ).toBe( 1 );
		expect( row.views ).toBe( 0 );
		expect( row.label ).toBe( 'Founder' );
		// Two hours, from the filtered choice.
		const lifetime = ( Date.parse( row.expires_at + 'Z' ) - Date.parse( row.created_at + 'Z' ) ) / 1000;
		expect( lifetime ).toBe( 7200 );
		// Only the hash is stored.
		expect( one( `SELECT COUNT(*) FROM wp_axle_review_links WHERE token_hash LIKE '%${ url.split( '=' )[ 1 ].slice( 0, 12 ) }%'` ) ).toBe( '0' );

		const first = await guest( browser );
		const response = await first.page.goto( url );
		expect( response.status() ).toBe( 200 );
		expect( response.headers()[ 'x-robots-tag' ] ).toContain( 'noindex' );
		expect( response.headers()[ 'cache-control' ] ).toContain( 'no-store' );
		await expect( first.page.getByRole( 'heading', { name: 'Spring menu announcement' } ) ).toBeVisible();
		await expect( first.page.locator( '#axr-toolbar' ) ).toBeVisible();
		await expect( first.page.locator( 'meta[name="robots"]' ) ).toHaveAttribute( 'content', /noindex/ );

		// The session keeps working on reload.
		await first.page.reload();
		await expect( first.page.getByRole( 'heading', { name: 'Spring menu announcement' } ) ).toBeVisible();
		await first.context.close();

		// Anyone else gets the used-up page.
		const second = await guest( browser );
		const refused = await second.page.goto( url );
		expect( refused.status() ).toBe( 404 );
		await expect( second.page.locator( '#login' ) ).toContainText( 'already used' );
		await expect( second.page.getByText( 'Spring menu announcement' ) ).toHaveCount( 0 );
		await second.context.close();

		expect( link( id ).views ).toBe( 1 );
		expect( link( id ).status ).toBe( 'used' );
		expect( one( `SELECT COUNT(*) FROM wp_axle_review_events WHERE link_id = ${ id } AND type = 'open'` ) ).toBe( '1' );

		// An unknown token gets the same refusal page.
		const stranger = await guest( browser );
		const unknown = await stranger.page.goto( '/?axle_review=' + 'x'.repeat( 43 ) );
		expect( unknown.status() ).toBe( 404 );
		await expect( stranger.page.locator( '#login' ) ).toContainText( 'does not work' );
		await stranger.context.close();
	} );

	test( 'a gate form without its nonce sends nothing', async ( { browser } ) => {
		const postId = createDraft( 'Nonce check' );
		const { url } = createLink( postId, [ '--email=nonce@example.com' ] );
		const { context, page } = await guest( browser );

		await page.goto( url );
		// Drop the WordPress nonce and keep the signed token: the gate refuses and no email goes out.
		await page.locator( '#axr-send-form input[name="axr_nonce"]' ).evaluate( ( input ) => input.remove() );
		await page.getByRole( 'button', { name: /Email me a code/ } ).click();
		await expect( page.locator( '#login_error' ) ).toContainText( 'The form expired' );
		expect( mail().filter( ( item ) => item.to === 'nonce@example.com' ) ).toHaveLength( 0 );

		// The same form with its nonce works.
		await page.goto( url );
		await page.getByRole( 'button', { name: /Email me a code/ } ).click();
		await expect( page ).toHaveTitle( /Enter your code/ );
		expect( mail().filter( ( item ) => item.to === 'nonce@example.com' ) ).toHaveLength( 1 );
		await context.close();
	} );

	test( 'an email-locked link asks for a code and locks out after five wrong ones', async ( { browser } ) => {
		const postId = createDraft( 'Legal terms update' );
		const { id, url } = createLink( postId, [ '--email=legal@example.com' ] );
		const { context, page } = await guest( browser );

		await page.goto( url );
		await expect( page ).toHaveTitle( /Check your email/ );
		await expect( page.getByText( 'Legal terms update' ) ).toHaveCount( 0 );
		// Step 1 shows the masked address and one button, not the code field.
		await expect( page.locator( '#login' ) ).toContainText( 'l\u2022\u2022\u2022@example.com' );
		await expect( page.locator( '#login' ) ).not.toContainText( 'legal@example.com' );
		await expect( page.getByLabel( 'Code' ) ).toHaveCount( 0 );
		await page.getByRole( 'button', { name: /Email me a code/ } ).click();
		await expect( page ).toHaveTitle( /Enter your code/ );
		await expect( page.locator( '#login-message' ) ).toContainText( 'We sent a code' );
		await expect( page.getByLabel( 'Code' ) ).toHaveAttribute( 'maxlength', '6' );
		await expect( page.getByLabel( 'Code' ) ).toHaveAttribute( 'pattern', '[0-9]{6}' );

		// A reload of step 2 does not send another email.
		await page.reload();
		const sent = mail().filter( ( item ) => item.to === 'legal@example.com' );
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].subject ).toContain( 'Your review code' );
		const code = sent[ 0 ].message.match( /\b(\d{6})\b/ )[ 1 ];
		const wrong = String( ( Number( code ) + 1 ) % 1000000 ).padStart( 6, '0' );

		// "Send a new code" twice: the first email's code still works (the last two codes are valid).
		await page.getByRole( 'button', { name: 'Send a new code' } ).click();
		await expect( page.getByLabel( 'Code' ) ).toBeVisible();
		expect( mail().filter( ( item ) => item.to === 'legal@example.com' ) ).toHaveLength( 2 );

		for ( let i = 0; i < 5; i++ ) {
			await page.getByLabel( 'Code' ).fill( wrong );
			await page.getByRole( 'button', { name: 'Open the page' } ).click();
			await expect( page.locator( '#login_error' ) ).toBeVisible();
		}
		// Locked: even the right code is refused now.
		await page.getByLabel( 'Code' ).fill( code );
		await page.getByRole( 'button', { name: 'Open the page' } ).click();
		await expect( page.locator( '#login_error' ) ).toContainText( 'Too many tries' );
		expect( one( `SELECT COUNT(*) FROM wp_axle_review_events WHERE link_id = ${ id } AND type = 'code_fail'` ) ).toBe( '5' );
		expect( link( id ).views ).toBe( 0 );
		// The link's creator was told once.
		expect( mail().filter( ( item ) => item.subject.includes( 'keeps failing' ) ) ).toHaveLength( 1 );

		// After the lockout (cleared here), a new code opens the page.
		wp( 'transient', 'delete', '--all' );
		await page.getByRole( 'button', { name: 'Send a new code' } ).click();
		const fresh = mail().filter( ( item ) => item.to === 'legal@example.com' ).pop().message.match( /\b(\d{6})\b/ )[ 1 ];
		await page.getByLabel( 'Code' ).fill( fresh );
		await page.getByRole( 'button', { name: 'Open the page' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Legal terms update' } ) ).toBeVisible();
		expect( link( id ).views ).toBe( 1 );
		expect( one( `SELECT COUNT(*) FROM wp_axle_review_events WHERE link_id = ${ id } AND type = 'code_ok'` ) ).toBe( '1' );

		// A forwarded link still asks for the code.
		const other = await guest( browser );
		await other.page.goto( url );
		await expect( other.page ).toHaveTitle( /Check your email/ );
		await other.context.close();
		await context.close();
	} );

	test( 'a password link asks for the password', async ( { browser } ) => {
		const postId = createDraft( 'Board update' );
		const { url, id } = createLink( postId, [ '--password=open-sesame' ] );
		const { context, page } = await guest( browser );
		await page.goto( url );
		await page.getByLabel( 'Password' ).fill( 'wrong' );
		await page.getByRole( 'button', { name: 'Open the page' } ).click();
		await expect( page.locator( '#login_error' ) ).toContainText( 'wrong' );
		await page.getByLabel( 'Password' ).fill( 'open-sesame' );
		await page.getByRole( 'button', { name: 'Open the page' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Board update' } ) ).toBeVisible();
		expect( one( `SELECT COUNT(*) FROM wp_axle_review_events WHERE link_id = ${ id } AND type = 'password_fail'` ) ).toBe( '1' );
		await context.close();
	} );

	test( 'a reviewer leaves a note on the third paragraph, and the editor shows it on that block', async ( { page, browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		const { url, id } = createLink( postId, [ '--label=Founder' ] );
		const reviewer = await guest( browser );
		await reviewer.page.goto( url );

		// The hooks: the popover gets an email field, and the action fires.
		await reviewer.page.evaluate( () => {
			window.wp.hooks.addFilter( 'axleReview.popoverFields', 'axr-test', ( fields ) => fields.concat( [ 'email' ] ) );
			window.wp.hooks.addAction( 'axleReview.noteSubmitted', 'axr-test', ( data ) => {
				window.axrSubmitted = data.id;
			} );
		} );

		await reviewer.page.getByRole( 'button', { name: 'Leave a note' } ).click();
		await expect( reviewer.page.getByRole( 'button', { name: 'Stop leaving notes' } ) ).toHaveAttribute( 'aria-pressed', 'true' );
		// The third paragraph: the heading is block 0.
		await reviewer.page.locator( '[data-axr-block="3"]' ).click();
		const dialog = reviewer.page.getByRole( 'dialog', { name: 'Leave a note' } );
		await expect( dialog ).toBeVisible();
		await dialog.getByLabel( 'Your name' ).fill( 'Priya Nair' );
		await dialog.getByLabel( 'Your email (optional)' ).fill( 'priya@example.com' );
		await dialog.getByLabel( 'Your note' ).fill( 'Should this say 1,500 rupees including tax?' );
		await dialog.getByRole( 'button', { name: 'Send note' } ).click();
		await expect( reviewer.page.locator( '.axr-toolbar__status' ) ).toHaveText( 'Note sent. Thank you.' );
		await expect( dialog ).toHaveCount( 0 );
		await expect( reviewer.page.locator( '.axr-toolbar__who' ) ).toHaveText( 'Reviewing as Priya Nair' );

		const notes = notesOn( postId );
		expect( notes ).toHaveLength( 1 );
		const note = notes[ 0 ];
		expect( Number( await reviewer.page.evaluate( () => window.axrSubmitted ) ) ).toBe( Number( note.comment_ID ) );
		expect( note.user_id ).toBe( '0' );
		expect( note.comment_approved ).toBe( '0' );
		expect( note.comment_author ).toBe( 'Priya Nair' );
		expect( wp( 'comment', 'get', note.comment_ID, '--field=comment_author_email' ) ).toBe( 'priya@example.com' );
		expect( blockOf( postId, note.comment_ID ) ).toBe( '3' );
		expect( meta( note.comment_ID, '_axr_link_id' ) ).toBe( String( id ) );
		expect( one( `SELECT COUNT(*) FROM wp_axle_review_events WHERE link_id = ${ id } AND type = 'note'` ) ).toBe( '1' );

		// The post author got the reviewer note email.
		expect( mail().some( ( item ) => item.to === 'admin@example.com' && item.subject.includes( 'A reviewer left a note' ) ) ).toBe( true );

		// The editor has it on the third paragraph, as a core note.
		await openEditor( page, postId );
		const onBlock = await page.evaluate( () => {
			const block = window.wp.data.select( 'core/block-editor' ).getBlocks()[ 3 ];
			const raw = block.attributes.metadata && block.attributes.metadata.noteId;
			return ( Array.isArray( raw ) ? raw : [ raw ] ).map( Number );
		} );
		expect( onBlock ).toContain( Number( note.comment_ID ) );
		const records = await page.evaluate( async ( post ) => window.wp.apiFetch( { path: `/wp/v2/comments?post=${ post }&type=note&status=all&context=edit` } ), postId );
		expect( records.map( ( record ) => record.id ) ).toContain( Number( note.comment_ID ) );

		// An editor replies; the reviewer sees the reply, and not other people's notes.
		wp( 'axle-review', 'notes', 'add', String( postId ), `--reply-to=${ note.comment_ID }`, '--text=Yes, including tax. Thanks!', '--user=admin' );
		wp( 'axle-review', 'notes', 'add', String( postId ), '--block=1', '--text=Internal: check with finance.', '--user=maria' );
		await reviewer.page.getByRole( 'button', { name: 'View notes I left' } ).click();
		const panel = reviewer.page.getByRole( 'dialog', { name: 'Your notes' } );
		await expect( panel ).toContainText( 'Yes, including tax. Thanks!' );
		await expect( panel ).not.toContainText( 'Internal: check with finance.' );
		expect( one( `SELECT COUNT(*) FROM wp_axle_review_events WHERE link_id = ${ id } AND type = 'reply_seen'` ) ).toBe( '1' );

		// The reviewer answers in their thread.
		await panel.getByLabel( 'Reply' ).fill( 'Great, thank you.' );
		await panel.getByRole( 'button', { name: 'Reply' } ).click();
		await expect( panel ).toContainText( 'Great, thank you.' );
		expect( notesOn( postId ).filter( ( item ) => item.comment_parent === note.comment_ID && item.user_id === '0' ) ).toHaveLength( 1 );
		await reviewer.context.close();
	} );

	test( 'the block selector filter decides what counts as a block in note mode', async ( { browser } ) => {
		const postId = createDraft();
		const { url } = createLink( postId );
		const { context, page } = await guest( browser );
		await page.goto( url );
		await page.evaluate( () => window.wp.hooks.addFilter( 'axleReview.blockSelector', 'axr-test', () => '[data-axr-name="core/heading"]' ) );
		await page.getByRole( 'button', { name: 'Leave a note' } ).click();
		await page.locator( '[data-axr-block="2"]' ).click();
		await expect( page.getByRole( 'dialog', { name: 'Leave a note' } ) ).toHaveCount( 0 );

		// Keyboard: Tab to the heading, Enter opens the popover, Escape closes it.
		await page.locator( '[data-axr-block="0"]' ).focus();
		await page.keyboard.press( 'Enter' );
		await expect( page.getByRole( 'dialog', { name: 'Leave a note' } ) ).toBeVisible();
		await page.keyboard.press( 'Escape' );
		await expect( page.getByRole( 'dialog', { name: 'Leave a note' } ) ).toHaveCount( 0 );
		await expect( page.locator( '[data-axr-block="2"]' ) ).not.toHaveAttribute( 'tabindex', '0' );
		await context.close();
	} );

	test( 'an editor with the post open keeps a reviewer note when saving older content', async ( { page, browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		const { url } = createLink( postId );
		await openEditor( page, postId );

		// Unsaved edit in the open editor. The watcher waits, so the save below sends older content.
		await page.evaluate( () => {
			window.axleReviewEditor.watch = false;
			const blocksNow = window.wp.data.select( 'core/block-editor' ).getBlocks();
			window.wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( blocksNow[ 1 ].clientId, { content: 'Our spring menu starts on 2 April.' } );
		} );

		const created = await guestNote( browser, url, { text: 'Is the date final?', path: '2' } );
		expect( created.status ).toBe( 200 );
		const noteId = created.body.id;
		expect( blockOf( postId, noteId ) ).toBe( '2' );
		expect( meta( noteId, '_axr_pending_attach' ) ).not.toBe( '' );

		// Saving the editor's copy, which does not have the note yet.
		await page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).savePost() );
		await expect.poll( () => wp( 'post', 'get', String( postId ), '--field=post_content' ) ).toContain( '2 April' );
		expect( blockOf( postId, noteId ) ).toBe( '2' );
		expect( meta( noteId, '_axr_pending_attach' ) ).not.toBe( '' );

		// The watcher puts it on the block in the editor; the next save clears the flag.
		await page.evaluate( () => window.axleReviewEditor.attachPending( true ) );
		await expect
			.poll( () =>
				page.evaluate( ( id ) => {
					const block = window.wp.data.select( 'core/block-editor' ).getBlocks()[ 2 ];
					const raw = block.attributes.metadata && block.attributes.metadata.noteId;
					return ( Array.isArray( raw ) ? raw : [ raw ] ).map( Number ).includes( id );
				}, noteId )
			)
			.toBe( true );
		await page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).savePost() );
		await expect.poll( () => meta( noteId, '_axr_pending_attach' ) ).toBe( '' );
		expect( blockOf( postId, noteId ) ).toBe( '2' );
		expect( wp( 'post', 'get', String( postId ), '--field=post_content' ) ).toContain( '2 April' );
	} );

	test( 'the Notes inbox lists reviewer notes, resolves, reopens and replies', async ( { page } ) => {
		const seeded = await seedReview();

		await page.goto( '/wp-admin/index.php?page=axle-review-notes' );
		await expect( page.locator( '.axr-inbox .subsubsub .current' ) ).toContainText( 'Unresolved' );
		const row = page.locator( 'tr', { hasText: 'Guest: Leela (Legal)' } );
		await expect( row ).toContainText( 'Spring menu announcement' );
		await expect( row ).toContainText( 'Paragraph' );
		await expect( page.locator( 'tr', { hasText: 'Shorter intro?' } ) ).toHaveCount( 0 );

		// The column filter hides columns.
		await page.evaluate( () => {
			window.wp.hooks.addFilter( 'axleReview.inboxColumns', 'axr-test', ( columns ) => columns.filter( ( column ) => 'block' !== column ) );
			window.axleReviewInbox.apply();
		} );
		await expect( page.locator( 'th.column-block' ).first() ).toBeHidden();

		await row.hover();
		await row.getByRole( 'link', { name: 'Resolve' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( '1 note resolved.' );
		expect( wp( 'comment', 'get', String( seeded.notes.price ), '--field=comment_approved' ) ).toBe( '1' );
		const activity = () => JSON.parse( wpEval( `echo wp_json_encode( array_map( function ( $c ) { return get_comment_meta( $c->comment_ID, '_wp_note_status', true ); }, get_comments( array( 'type' => 'note', 'parent' => ${ seeded.notes.price }, 'status' => 'all' ) ) ) );` ) );
		expect( activity() ).toEqual( [ 'resolved' ] );

		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=resolved' );
		const resolved = page.locator( 'tr', { hasText: 'Guest: Leela (Legal)' } );
		await resolved.hover();
		await resolved.getByRole( 'link', { name: 'Reopen' } ).click();
		expect( wp( 'comment', 'get', String( seeded.notes.price ), '--field=comment_approved' ) ).toBe( '0' );
		expect( activity().sort() ).toEqual( [ 'reopen', 'resolved' ] );

		// Inline reply.
		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=guests' );
		const thread = page.locator( 'tr', { hasText: 'Guest: Studio Kite' } );
		await thread.locator( 'summary' ).click();
		await thread.getByLabel( 'Your reply' ).fill( 'Without GST. I will say so.' );
		await thread.getByRole( 'button', { name: 'Send reply' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Reply added.' );
		expect( notesOn( seeded.shipping ).some( ( item ) => item.comment_parent === String( seeded.notes.rates ) && item.comment_content.includes( 'Without GST' ) ) ).toBe( true );

		// Bulk resolve.
		await page.goto( '/wp-admin/index.php?page=axle-review-notes' );
		await page.locator( '#cb-select-all-1' ).check();
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'resolve' );
		await page.locator( '#doaction' ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'notes resolved.' );
		expect( one( "SELECT COUNT(*) FROM wp_comments WHERE comment_type = 'note' AND comment_parent = 0 AND comment_approved = '0'" ) ).toBe( '0' );
		await expect( page.locator( '.axr-inbox' ) ).toContainText( 'No open notes' );

		// The Notes column on the posts list links to the inbox for that post.
		wp( 'axle-review', 'notes', 'reopen', String( seeded.notes.tasting ), '--user=admin' );
		await page.goto( '/wp-admin/edit.php?post_status=draft&post_type=post' );
		const count = page.locator( `#post-${ seeded.menu } .column-axr_notes a` );
		await expect( count ).toHaveText( '1 open' );
		await count.click();
		await expect( page.locator( '.axr-filter-post' ) ).toContainText( 'Spring menu announcement' );
		await expect( page.locator( 'tbody tr' ) ).toHaveCount( 1 );
	} );

	test( 'the "Mentions me" view lists notes that mention the user (7.1 and later)', async ( { browser } ) => {
		const postId = createDraft();
		if ( ! hasMentions() ) {
			const { context, page } = await logInAs( browser, 'maria', 'demo-password-123' );
			await page.goto( '/wp-admin/index.php?page=axle-review-notes' );
			await expect( page.locator( '.axr-inbox .subsubsub' ) ).not.toContainText( 'Mentions me' );
			await context.close();
			return;
		}

		const admin = await appPasswordClient( 'admin', 'axr-mentions' );
		const maria = wp( 'user', 'get', 'maria', '--field=ID' );
		const added = await admin.call( 'POST', '/wp-abilities/v1/abilities/axle-review/add-note/run', { input: { post: postId, text: 'Can you check the prices?', block: '2', mentions: [ Number( maria ) ] } } );
		expect( added.status ).toBe( 200 );
		expect( added.body.note.mentions ).toEqual( [ Number( maria ) ] );
		expect( wp( 'comment', 'get', String( added.body.note.id ), '--field=comment_content' ) ).toContain( `wp-note-mention user-${ maria }` );
		await admin.dispose();

		const { context, page } = await logInAs( browser, 'maria', 'demo-password-123' );
		await page.goto( '/wp-admin/index.php?page=axle-review-notes' );
		await page.locator( '.axr-inbox .subsubsub' ).getByRole( 'link', { name: 'Mentions me' } ).click();
		await expect( page.locator( 'tbody' ) ).toContainText( 'Can you check the prices?' );
		await context.close();
	} );

	test( 'the publish gate holds back posts with open notes, in the editor and over REST', async ( { page, browser } ) => {
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true}', '--format=json' );
		const postId = createDraft( 'Spring menu announcement' );
		const { url, id } = createLink( postId );
		const created = await guestNote( browser, url, { text: 'The tasting is on Sundays now.', path: '4', name: 'Anil' } );
		const noteId = created.body.id;

		// The editor: the pre-publish panel lists the note, and publishing fails.
		await openEditor( page, postId );
		await page.getByRole( 'button', { name: 'Publish', exact: true } ).first().click();
		const panel = page.locator( '.axr-gate-panel' );
		await expect( panel ).toContainText( 'This post has 1 open note' );
		await expect( panel ).toContainText( 'Guest: Anil' );
		await page.locator( '.editor-post-publish-panel' ).getByRole( 'button', { name: 'Publish', exact: true } ).click();
		await expect( page.locator( '.components-snackbar, .components-notice' ).filter( { hasText: 'open note' } ).first() ).toBeVisible();
		expect( wp( 'post', 'get', String( postId ), '--field=post_status' ) ).toBe( 'draft' );

		// REST with an application password gets the error code.
		const client = await appPasswordClient( 'admin', 'axr-gate' );
		const refused = await client.call( 'POST', `/wp/v2/posts/${ postId }`, { status: 'publish' } );
		expect( refused.status ).toBe( 409 );
		expect( refused.body.code ).toBe( 'axle_review_unresolved_notes' );

		const readiness = await client.call( 'GET', `/wp-abilities/v1/abilities/axle-review/get-publish-readiness/run?input[post]=${ postId }` );
		expect( readiness.body.would_block ).toBe( true );
		expect( readiness.body.blocking.map( ( note ) => note.id ) ).toEqual( [ noteId ] );

		// Resolved: publishing works, and the post's links die.
		wp( 'axle-review', 'notes', 'resolve', String( noteId ), '--user=admin' );
		const published = await client.call( 'POST', `/wp/v2/posts/${ postId }`, { status: 'publish' } );
		expect( published.status ).toBe( 200 );
		expect( wp( 'post', 'get', String( postId ), '--field=post_status' ) ).toBe( 'publish' );
		expect( link( id ).status ).toBe( 'revoked' );
		await client.dispose();

		// Override with a reason.
		const second = createDraft( 'Holiday hours' );
		const secondLink = createLink( second );
		const open = ( await guestNote( browser, secondLink.url, { text: 'Typo in the last line.', path: '1' } ) ).body.id;
		await openEditor( page, second );
		await page.getByRole( 'button', { name: 'Publish', exact: true } ).first().click();
		await page.locator( '.axr-gate-panel' ).getByLabel( 'Reason to publish with open notes' ).fill( 'The typo is fixed in the copy, the note is stale.' );
		await page.locator( '.axr-gate-panel' ).getByRole( 'button', { name: 'Publish with open notes' } ).click();
		await expect( page.locator( '.axr-gate-panel' ) ).toContainText( 'You can publish now' );
		await page.locator( '.editor-post-publish-panel' ).getByRole( 'button', { name: 'Publish', exact: true } ).click();
		await expect.poll( () => wp( 'post', 'get', String( second ), '--field=post_status' ) ).toBe( 'publish' );
		expect( notesOn( second ).some( ( item ) => item.comment_parent === String( open ) && item.comment_content.includes( 'The typo is fixed' ) ) ).toBe( true );
	} );

	test( 'revoking, pausing and publishing turn links off', async ( { page, browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		const first = createLink( postId, [ '--label=Agency' ] );
		const second = createLink( postId, [ '--label=Board' ] );

		await openEditor( page, postId );
		await openSharePanel( page );
		const item = page.locator( '.axr-link', { hasText: 'Agency' } );

		// Revoking asks first, in a core modal; cancelling keeps the link.
		await item.getByRole( 'button', { name: 'Revoke' } ).click();
		const modal = page.getByRole( 'dialog', { name: 'Revoke this link' } );
		await expect( modal ).toContainText( 'Anyone who has "Agency" can no longer open the draft' );
		await expect( modal ).toContainText( 'cannot be undone' );
		await modal.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( modal ).toHaveCount( 0 );
		await expect( item.getByRole( 'button', { name: 'Revoke' } ) ).toBeVisible();
		expect( link( first.id ).status ).toBe( 'active' );

		await item.getByRole( 'button', { name: 'Revoke' } ).click();
		await modal.getByRole( 'button', { name: 'Revoke link' } ).click();
		await expect( item ).toContainText( 'Revoked' );
		expect( link( first.id ).status ).toBe( 'revoked' );
		expect( Number( link( first.id ).revoked_by ) ).toBe( 1 );

		const visitor = await guest( browser );
		await visitor.page.goto( first.url );
		await expect( visitor.page.locator( '#login' ) ).toContainText( 'turned off' );

		// Pause every link from the Review links view.
		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		await page.getByRole( 'button', { name: 'Pause all links' } ).click();
		const pause = page.getByRole( 'group' ).filter( { hasText: 'You can undo this' } );
		await expect( pause ).toBeVisible();
		await pause.getByRole( 'button', { name: 'Pause all links' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Every review link is paused.' );
		expect( wp( 'option', 'get', 'axle_review_paused', '--format=json' ) ).toContain( '"by":1' );
		await visitor.page.goto( second.url );
		await expect( visitor.page.locator( '#login' ) ).toContainText( 'paused' );

		await expect( page.locator( '.notice-success' ).getByRole( 'button', { name: /Undo: resume all links/ } ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Resume all links', exact: true } ).click();
		await visitor.page.goto( second.url );
		await expect( visitor.page.getByRole( 'heading', { name: 'Spring menu announcement' } ) ).toBeVisible();

		// Bulk revoke on the Review links view.
		const third = createLink( postId, [ '--label=Press' ] );
		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links&status=active' );

		// The row action asks first too, in place.
		const pressRow = page.locator( '#the-list tr', { hasText: 'Press' } );
		await pressRow.hover();
		await pressRow.getByRole( 'link', { name: 'Revoke' } ).click();
		const rowConfirm = pressRow.getByRole( 'group' );
		await expect( rowConfirm ).toContainText( 'Revoke "Press"?' );
		await expect( rowConfirm ).toContainText( 'cannot be undone' );
		await rowConfirm.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( rowConfirm ).toHaveCount( 0 );
		expect( link( third.id ).status ).toBe( 'active' );

		await page.locator( '#cb-select-all-1' ).check();
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'revoke' );
		await page.locator( '#doaction' ).click();
		const bulk = page.getByRole( 'group' ).filter( { hasText: 'selected links' } );
		await expect( bulk ).toContainText( 'This cannot be undone' );
		await bulk.getByRole( 'button', { name: 'Revoke links' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'revoked' );
		expect( link( third.id ).status ).toBe( 'revoked' );
		expect( link( second.id ).status ).toBe( 'revoked' );

		// Publishing revokes what is left.
		const fourth = createLink( postId );
		wp( 'post', 'update', String( postId ), '--post_status=publish' );
		expect( link( fourth.id ).status ).toBe( 'revoked' );
		await visitor.page.goto( fourth.url );
		await expect( visitor.page.locator( '#login' ) ).toBeVisible();
		await visitor.context.close();
	} );

	test( 'The Review links view creates a link for a post and shows it once', async ( { page } ) => {
		const postId = createDraft( 'Spring menu announcement', blocks(), 'page' );
		await page.goto( '/wp-admin/edit.php?post_type=page' );
		const row = page.locator( `#post-${ postId }` );
		await row.hover();
		await row.getByRole( 'link', { name: 'Share for review' } ).click();
		await page.getByLabel( 'Label' ).fill( 'Agency' );
		await page.getByLabel( 'Only this person can open it' ).fill( 'studio@example.com' );
		await page.getByRole( 'button', { name: 'Create link' } ).click();
		const field = page.getByLabel( 'Review link' );
		await expect( field ).toHaveValue( /axle_review=/ );
		await expect( page.locator( '.axr-new-link' ) ).toContainText( 'Emailed to studio@example.com.' );
		const url = await field.inputValue();
		expect( mail().some( ( item ) => item.to === 'studio@example.com' && item.message.includes( url ) ) ).toBe( true );
		expect( one( `SELECT label FROM wp_axle_review_links WHERE post_id = ${ postId }` ) ).toBe( 'Agency' );

		await page.reload();
		await expect( page.getByLabel( 'Review link' ) ).toHaveCount( 0 );
	} );

	test( 'abilities add notes on blocks, list them, and follow edit permissions', async () => {
		const postId = createDraft( 'Spring menu announcement' );
		const admin = await appPasswordClient( 'admin', 'axr-abilities' );

		const added = await admin.call( 'POST', '/wp-abilities/v1/abilities/axle-review/add-note/run', { input: { post: postId, text: 'Tighten this sentence.', match: 'roasted in Pune' } } );
		expect( added.status ).toBe( 200 );
		expect( added.body.block ).toBe( '2' );
		expect( blockOf( postId, added.body.note.id ) ).toBe( '2' );
		expect( wp( 'comment', 'get', String( added.body.note.id ), '--field=user_id' ) ).toBe( '1' );

		const listed = await admin.call( 'GET', `/wp-abilities/v1/abilities/axle-review/list-notes/run?input[post]=${ postId }` );
		expect( listed.status ).toBe( 200 );
		expect( listed.body.notes.map( ( note ) => note.id ) ).toContain( added.body.note.id );

		const thread = await admin.call( 'GET', `/wp-abilities/v1/abilities/axle-review/get-note-thread/run?input[id]=${ added.body.note.id }` );
		expect( thread.body.block.name ).toBe( 'core/paragraph' );

		const resolved = await admin.call( 'POST', '/wp-abilities/v1/abilities/axle-review/resolve-note/run', { input: { id: added.body.note.id } } );
		expect( resolved.body.status ).toBe( 'resolved' );
		expect( wp( 'comment', 'get', String( added.body.note.id ), '--field=comment_approved' ) ).toBe( '1' );

		const made = await admin.call( 'POST', '/wp-abilities/v1/abilities/axle-review/create-review-link/run', { input: { post: postId, label: 'Agent', max_views: 1 } } );
		expect( made.status ).toBe( 200 );
		expect( made.body.url ).toContain( 'axle_review=' );
		const revoked = await admin.call( 'DELETE', `/wp-abilities/v1/abilities/axle-review/revoke-review-link/run?input[id]=${ made.body.link.id }` );
		expect( revoked.body.status ).toBe( 'revoked' );
		await admin.dispose();

		// An author cannot touch the admin's draft.
		const author = await appPasswordClient( 'arjun', 'axr-abilities' );
		const denied = await author.call( 'GET', `/wp-abilities/v1/abilities/axle-review/get-publish-readiness/run?input[post]=${ postId }` );
		expect( denied.status ).toBe( 403 );
		const noAdd = await author.call( 'POST', '/wp-abilities/v1/abilities/axle-review/add-note/run', { input: { post: postId, text: 'Hi', block: '1' } } );
		expect( noAdd.status ).toBe( 403 );
		await author.dispose();
		expect( notesOn( postId ) ).toHaveLength( 2 );
	} );

	test( 'notes on posts a user cannot edit are not listed, not counted and not named', async ( { browser } ) => {
		const postId = createDraft( 'Unannounced price change' );
		wp( 'axle-review', 'notes', 'add', String( postId ), '--block=1', '--text=Keep this quiet.', '--user=admin' );

		// An author asks about the admin's draft: no notes, and no number of them.
		const author = await appPasswordClient( 'arjun', 'axr-scope' );
		const listed = await author.call( 'GET', `/wp-abilities/v1/abilities/axle-review/list-notes/run?input[post]=${ postId }&input[status]=all` );
		expect( listed.status ).toBe( 200 );
		expect( listed.body ).toEqual( { total: 0, notes: [] } );
		const everything = await author.call( 'GET', '/wp-abilities/v1/abilities/axle-review/list-notes/run?input[status]=all' );
		expect( everything.body.total ).toBe( 0 );
		await author.dispose();

		// A post type with its own capabilities, which an editor does not have:
		// its notes are not in the editor's list or in the total.
		const counted = wpEval( `
			register_post_type( 'axr_secret', array( 'public' => true, 'show_ui' => true, 'supports' => array( 'title', 'editor' => array( 'notes' => true ) ), 'capability_type' => 'axr_secret', 'map_meta_cap' => true ) );
			$post = wp_insert_post( array( 'post_type' => 'axr_secret', 'post_title' => 'Secret plan', 'post_status' => 'draft', 'post_author' => 1 ) );
			$note = wp_insert_comment( array( 'comment_post_ID' => $post, 'comment_type' => 'note', 'comment_content' => 'Secret note', 'comment_approved' => 0, 'user_id' => 1 ) );
			AryanX\\Axle\\Review\\Notes::flush();
			wp_set_current_user( get_user_by( 'login', 'maria' )->ID );
			$found = wp_get_ability( 'axle-review/list-notes' )->execute( array( 'post_type' => 'axr_secret', 'status' => 'all' ) );
			$all   = wp_get_ability( 'axle-review/list-notes' )->execute( array( 'status' => 'all' ) );
			echo $found['total'] . '/' . count( $found['notes'] ) . ' ' . count( array_filter( $all['notes'], static fn( $item ) => (int) $item['post'] === (int) $post ) );
			wp_delete_comment( $note, true );
			wp_delete_post( $post, true );
		` );
		expect( counted ).toBe( '0/0 0' );

		// Dashboard > Notes does not name a post the user cannot edit.
		const { context, page } = await logInAs( browser, 'arjun', 'demo-password-123' );
		await page.goto( `/wp-admin/index.php?page=axle-review-notes&post_id=${ postId }` );
		await expect( page.locator( '.wrap h1' ).first() ).toBeVisible();
		await expect( page.locator( '.wrap' ) ).not.toContainText( 'Unannounced price change' );
		await context.close();
	} );

	test( 'WP-CLI, Site Health and the privacy tools', async ( { browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		const url = wp( 'axle-review', 'link', 'create', String( postId ), '--label=CLI', '--expires=2d', '--views=3', '--email=legal@example.com', '--porcelain' );
		expect( url ).toContain( 'axle_review=' );
		const listed = JSON.parse( wp( 'axle-review', 'link', 'list', `--post=${ postId }`, '--format=json' ) );
		expect( listed[ 0 ] ).toMatchObject( { label: 'CLI', max_views: 3, email: 'legal@example.com', status: 'active' } );

		// gate check exits 1 while notes are open and the gate is on.
		const other = createLink( postId );
		const note = ( await guestNote( browser, other.url, { text: 'Check the date.', path: '1', name: 'Leela' } ) ).body.id;
		wpEval( `update_comment_meta( ${ note }, '_axr_email_verified', 1 ); wp_update_comment( array( 'comment_ID' => ${ note }, 'comment_author_email' => 'legal@example.com' ) );` );
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true}', '--format=json' );
		expect( () => wp( 'axle-review', 'gate', 'check', String( postId ) ) ).toThrow();
		expect( JSON.parse( wp( 'axle-review', 'notes', 'list', `--post=${ postId }`, '--guests', '--format=json' ) )[ 0 ].id ).toBe( note );

		// Privacy: export and erase by email.
		const exported = JSON.parse( wpEval( 'echo wp_json_encode( apply_filters( "wp_privacy_personal_data_exporters", array() )["axle-review"]["callback"]( "legal@example.com", 1 ) );' ) );
		expect( exported.data.map( ( item ) => item.group_id ).sort() ).toEqual( [ 'axle-review-links', 'axle-review-notes' ] );
		wpEval( 'apply_filters( "wp_privacy_personal_data_erasers", array() )["axle-review"]["callback"]( "legal@example.com", 1 );' );
		expect( wp( 'comment', 'get', String( note ), '--field=comment_author' ) ).toBe( 'Reviewer' );
		expect( wp( 'comment', 'get', String( note ), '--field=comment_author_email' ) ).toBe( '' );
		expect( one( "SELECT COUNT(*) FROM wp_axle_review_links WHERE email = 'legal@example.com'" ) ).toBe( '0' );

		// Site Health flags a page cache that served a review page twice.
		wp( 'option', 'update', 'axle_review_cache_warning', String( Math.floor( Date.now() / 1000 ) ) );
		const health = JSON.parse( wpEval( 'echo wp_json_encode( AryanX\\Axle\\Review\\Plugin::instance() ? ( new AryanX\\Axle\\Review\\Health\\SiteHealth( new AryanX\\Axle\\Review\\Settings(), new AryanX\\Axle\\Review\\Links(), AryanX\\Axle\\Review\\Plugin::instance()->gate() ) )->run() : null );' ) );
		expect( health.status ).toBe( 'recommended' );
		expect( health.description ).toContain( 'page cache' );
	} );

	/** Approves from a review page, as a reviewer would. */
	async function approve( page, name = 'Leela Rao', comment = 'Terms are fine.' ) {
		await page.locator( '#axr-approve' ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Approve this draft' } );
		if ( await dialog.getByLabel( 'Your name' ).isVisible().catch( () => false ) ) {
			await dialog.getByLabel( 'Your name' ).fill( name );
		}
		await dialog.getByLabel( 'Comment (optional)' ).fill( comment );
		await dialog.getByRole( 'button', { name: 'Send approval' } ).click();
		await expect( dialog ).toHaveCount( 0 );
	}

	test( 'a reviewer approves, a later edit says so, and asking again shows only what changed', async ( { page, browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		const { url, id } = createLink( postId, [ '--label=Legal review' ] );
		const reviewer = await guest( browser );
		await reviewer.page.goto( url );
		await approve( reviewer.page );
		await expect( reviewer.page.locator( '.axr-toolbar__decision' ) ).toContainText( 'you approved this draft' );

		let row = link( id );
		expect( row.decision ).toBe( 'approved' );
		expect( row.reviewer_name ).toBe( 'Leela Rao' );
		expect( row.decision_comment ).toBe( 'Terms are fine.' );
		expect( row.outdated_at ).toBe( '' );
		// Mirrored as a resolved Note on the post, so it shows in Dashboard > Notes.
		const mirror = notesOn( postId ).find( ( item ) => item.comment_content.startsWith( 'Approved this draft.' ) );
		expect( mirror ).toMatchObject( { comment_approved: '1', comment_author: 'Leela Rao' } );
		expect( meta( mirror.comment_ID, '_axr_decision' ) ).toBe( 'approved' );
		// A note on a block does not count as an edit.
		await guestNote( browser, url, { text: 'Nice intro.', path: '1' } );
		expect( link( id ).outdated_at ).toBe( '' );

		// Someone edits the post afterwards.
		editPost( postId, 'Saturday mornings', 'Saturday mornings from 9 to 11 am' );
		expect( link( id ).outdated_at ).not.toBe( '' );

		await openEditor( page, postId );
		await openSharePanel( page );
		const panel = page.locator( '.axr-share' );
		await expect( panel ).toContainText( 'Edited since approval' );
		await expect( panel ).toContainText( 'Paragraph changed' );
		await expect( panel ).toContainText( 'Leela Rao' );
		await expect( panel.locator( '.axr-state__text' ) ).toContainText( '0 of 1 approved, 1 edited since approval' );

		// Ask again: a core modal first, then a new link shown once.
		await panel.getByRole( 'button', { name: 'Ask again' } ).click();
		const modal = page.getByRole( 'dialog', { name: 'Ask this reviewer again' } );
		await expect( modal ).toContainText( 'The old link stops working' );
		await modal.getByRole( 'button', { name: 'Ask again' } ).click();
		await expect( panel.locator( '.axr-new-url' ) ).toContainText( 'The reviewer has a new link' );
		const fresh = await panel.getByLabel( 'Review link' ).inputValue();
		expect( fresh ).toContain( 'axle_review=' );
		expect( fresh ).not.toBe( url );
		expect( link( id ).reask_at ).not.toBe( '' );
		expect( link( id ).token_hash ).toBe( wpEval( `echo AryanX\\Axle\\Review\\Links::hash( ${ JSON.stringify( new URL( fresh ).searchParams.get( 'axle_review' ) ) } );` ) );

		// The old link no longer opens; the new one shows only what changed since the approval.
		const stranger = await guest( browser );
		await stranger.page.goto( url );
		await expect( stranger.page.locator( '#login' ) ).toContainText( 'does not work' );
		await stranger.context.close();

		await reviewer.page.goto( fresh );
		const bar = reviewer.page.locator( '#axr-changes' );
		await expect( bar ).toContainText( '1 change since your visit' );
		await expect( reviewer.page.locator( '.axr-changed' ) ).toHaveCount( 1 );
		await expect( reviewer.page.locator( '[data-axr-block="4"]' ) ).toHaveClass( /axr-changed/ );
		await reviewer.page.getByRole( 'button', { name: 'Show previous text' } ).click();
		await expect( reviewer.page.locator( '.axr-before__text' ) ).toContainText( 'Visit the shop on Saturday mornings for a free tasting of the new range.' );
		await expect( reviewer.page.locator( '.axr-toolbar__decision' ) ).toContainText( 'The draft was edited after you answered' );

		// Answering again makes the approval fresh.
		await approve( reviewer.page, 'Leela Rao', 'Fine with the new time.' );
		row = link( id );
		expect( row.outdated_at ).toBe( '' );
		expect( row.reask_at ).toBe( '' );
		expect( row.decision_comment ).toBe( 'Fine with the new time.' );
		expect( notesOn( postId ).filter( ( item ) => item.comment_content.startsWith( 'Approved this draft.' ) ) ).toHaveLength( 1 );
		await reviewer.context.close();
	} );

	test( 'a reviewer who asks for changes needs a comment, and the answer reaches the editor and the list', async ( { page, browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		const { url, id } = createLink( postId, [ '--label=Marketing' ] );
		const reviewer = await guest( browser );
		await reviewer.page.goto( url );

		await reviewer.page.locator( '#axr-request-changes' ).click();
		const dialog = reviewer.page.getByRole( 'dialog', { name: 'Request changes' } );
		await dialog.getByLabel( 'Your name' ).fill( 'Sam Wu' );
		await dialog.getByRole( 'button', { name: 'Send request' } ).click();
		await expect( dialog.locator( '.axr-popover__error' ) ).toContainText( 'What should change?' );
		expect( link( id ).decision ).toBe( '' );
		await dialog.getByLabel( 'What should change?' ).fill( 'The tasting time is missing.' );
		await dialog.getByRole( 'button', { name: 'Send request' } ).click();
		await expect( reviewer.page.locator( '.axr-toolbar__decision' ) ).toContainText( 'you asked for changes' );

		expect( link( id ).decision ).toBe( 'changes_requested' );
		// An open note, so it counts for the publish gate and shows in the inbox.
		const open = notesOn( postId ).find( ( item ) => item.comment_content.includes( 'Requested changes.' ) );
		expect( open.comment_approved ).toBe( '0' );
		// Editors hear about it like any reviewer note: an instant email to the post author.
		expect( mail().some( ( item ) => item.message.includes( 'Sam Wu' ) ) ).toBe( true );

		await page.goto( '/wp-admin/edit.php?post_status=draft&post_type=post' );
		await expect( page.locator( `#post-${ postId } .column-axr_review` ) ).toContainText( 'Changes requested by Sam Wu' );
		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=guests' );
		await expect( page.locator( '#the-list' ) ).toContainText( 'Changes requested' );
		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		await expect( page.locator( '#the-list tr', { hasText: 'Marketing' } ) ).toContainText( 'Changes requested' );

		// The reviewer's own list of notes never shows the mirrored decision.
		await reviewer.page.locator( '#axr-my-notes' ).click();
		await expect( reviewer.page.locator( '.axr-panel' ) ).toContainText( 'You have not left any notes yet.' );
		await reviewer.context.close();
	} );

	test( 'a reviewer who comes back sees the blocks that changed, with the old text from revisions', async ( { browser } ) => {
		const { link: seeded } = seedReturning();
		const reviewer = await guest( browser );
		await reviewer.page.goto( seeded.url );

		const bar = reviewer.page.locator( '#axr-changes' );
		await expect( bar ).toContainText( '2 changes since your visit' );
		await expect( reviewer.page.locator( '.axr-changed' ) ).toHaveCount( 2 );
		await expect( reviewer.page.locator( '[data-axr-block="1"]' ) ).toHaveAttribute( 'data-axr-mark', 'Changed' );

		await bar.getByRole( 'button', { name: 'Next change' } ).click();
		await expect( reviewer.page.locator( '[data-axr-block="1"]' ) ).toBeFocused();
		await bar.getByRole( 'button', { name: 'Next change' } ).click();
		await expect( reviewer.page.locator( '[data-axr-block="4"]' ) ).toBeFocused();
		await bar.getByRole( 'button', { name: 'Previous change' } ).click();
		await expect( reviewer.page.locator( '[data-axr-block="1"]' ) ).toBeFocused();

		const toggle = reviewer.page.locator( '.axr-before__toggle' ).first();
		await toggle.click();
		await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
		await expect( reviewer.page.locator( '.axr-before__text:visible' ) ).toContainText( 'three new single origin coffees' );

		// Reloading in the same session keeps the highlights; closing the bar clears them.
		await reviewer.page.reload();
		await expect( reviewer.page.locator( '.axr-changed' ) ).toHaveCount( 2 );
		await reviewer.page.locator( '#axr-changes' ).getByRole( 'button', { name: 'Close' } ).click();
		await expect( reviewer.page.locator( '.axr-changed' ) ).toHaveCount( 0 );

		// The next visit starts fresh: nothing changed since the last page load.
		const next = await guest( browser );
		await next.page.goto( seeded.url );
		await expect( next.page.locator( '#axr-toolbar' ) ).toBeVisible();
		await expect( next.page.locator( '#axr-changes' ) ).toHaveCount( 0 );
		await next.context.close();
		await reviewer.context.close();
	} );

	test( 'with revisions off, reviewers still see what changed and the editor panel says why the old text is missing', async ( { page, browser } ) => {
		const { post, link: seeded } = seedReturning( true );
		const reviewer = await guest( browser );
		await reviewer.page.goto( seeded.url );

		await expect( reviewer.page.locator( '#axr-changes' ) ).toContainText( '2 changes since your visit' );
		await expect( reviewer.page.locator( '#axr-changes' ) ).toContainText( 'The earlier text is not available.' );
		await expect( reviewer.page.getByRole( 'button', { name: 'Show previous text' } ) ).toHaveCount( 0 );
		await reviewer.context.close();

		await openEditor( page, post );
		await openSharePanel( page );
		await expect( page.locator( '.axr-share' ) ).toContainText( 'Revisions are off for this post' );
	} );

	test( 'an answer to a draft that changed while the reviewer read it is refused', async ( { browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		const { url, id } = createLink( postId );
		const reviewer = await guest( browser );
		await reviewer.page.goto( url );
		editPost( postId, 'Pune', 'Mumbai' );

		await reviewer.page.locator( '#axr-approve' ).click();
		const dialog = reviewer.page.getByRole( 'dialog', { name: 'Approve this draft' } );
		await dialog.getByLabel( 'Your name' ).fill( 'Leela Rao' );
		await dialog.getByRole( 'button', { name: 'Send approval' } ).click();
		await expect( dialog.locator( '.axr-popover__error' ) ).toContainText( 'The draft changed while you were reading it' );
		expect( link( id ).decision ).toBe( '' );
		await reviewer.context.close();
	} );

	test( 'the publish gate can ask for approvals, and an approval of an older version does not count', async ( { page } ) => {
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true,"gate_min_approvals":1}', '--format=json' );
		const postId = createDraft( 'Spring menu announcement' );
		const { id } = createLink( postId, [ '--label=Legal' ] );
		const client = await appPasswordClient( 'admin', 'axr-approvals' );

		const refused = await client.call( 'POST', `/wp/v2/posts/${ postId }`, { status: 'publish' } );
		expect( refused.status ).toBe( 409 );
		expect( refused.body.code ).toBe( 'axle_review_approvals_missing' );
		expect( refused.body.message ).toContain( '0 of 1 approvals' );
		expect( wp( 'post', 'get', String( postId ), '--field=post_status' ) ).toBe( 'draft' );

		const readiness = await client.call( 'GET', `/wp-abilities/v1/abilities/axle-review/get-publish-readiness/run?input[post]=${ postId }` );
		expect( readiness.body.would_block ).toBe( true );
		expect( readiness.body.approvals ).toMatchObject( { required: 1, counted: 0 } );

		// The pre-publish panel says so, and offers the override.
		await openEditor( page, postId );
		await page.getByRole( 'button', { name: 'Publish', exact: true } ).first().click();
		await expect( page.locator( '.axr-gate-panel' ) ).toContainText( '0 of 1 approvals' );
		await expect( page.locator( '.axr-gate-panel' ).getByLabel( 'Reason to publish without enough approvals' ) ).toBeVisible();

		expect( decide( id, 'approved', 'Leela Rao' ) ).toBe( 'ok' );

		// The same save that publishes also edits the text: the approval does not cover that.
		const edited = await client.call( 'POST', `/wp/v2/posts/${ postId }`, { status: 'publish', content: blocks( [ 'A different intro.' ] ) } );
		expect( edited.status ).toBe( 409 );
		expect( edited.body.code ).toBe( 'axle_review_approvals_missing' );

		// An edit after the approval makes it not count, and the setting can let it count.
		editPost( postId, 'Pune', 'Mumbai' );
		const stale = await client.call( 'POST', `/wp/v2/posts/${ postId }`, { status: 'publish' } );
		expect( stale.status ).toBe( 409 );
		expect( stale.body.message ).toContain( 'older version' );
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true,"gate_min_approvals":1,"gate_fresh_only":false}', '--format=json' );
		const allowed = await client.call( 'POST', `/wp/v2/posts/${ postId }`, { status: 'publish' } );
		expect( allowed.status ).toBe( 200 );

		// Override with a reason, logged as a note on the post.
		wp( 'option', 'update', 'axle_review_settings', '{"gate_enabled":true,"gate_min_approvals":1}', '--format=json' );
		const second = createDraft( 'Holiday hours' );
		const override = await client.call( 'POST', '/axle-review/v1/gate/override', { post: second, reason: 'Legal approved by phone.' } );
		expect( override.status ).toBe( 200 );
		const published = await client.call( 'POST', `/wp/v2/posts/${ second }`, { status: 'publish' } );
		expect( published.status ).toBe( 200 );
		expect( notesOn( second ).some( ( item ) => item.comment_content.includes( 'Published with 0 of 1 approvals. Reason: Legal approved by phone.' ) && '1' === item.comment_approved ) ).toBe( true );
		await client.dispose();
	} );

	test( 'the review state is read-only for agents, and there is no way to approve for a reviewer', async () => {
		const postId = createDraft( 'Spring menu announcement' );
		const { id } = createLink( postId, [ '--label=Legal' ] );
		decide( id, 'changes_requested', 'Sam Wu', 'The price is wrong.' );
		const admin = await appPasswordClient( 'admin', 'axr-state' );

		const state = await admin.call( 'GET', `/wp-abilities/v1/abilities/axle-review/get-review-state/run?input[post]=${ postId }` );
		expect( state.status ).toBe( 200 );
		expect( state.body.text ).toBe( 'Changes requested by Sam Wu' );
		expect( state.body.decisions[ 0 ] ).toMatchObject( { reviewer: 'Sam Wu', decision: 'changes_requested', comment: 'The price is wrong.', edited: false } );

		const listing = await admin.call( 'GET', '/wp-abilities/v1/abilities?per_page=100' );
		const names = listing.body.filter( ( item ) => item.name.startsWith( 'axle-review/' ) ).map( ( item ) => item.name );
		expect( names ).toContain( 'axle-review/get-review-state' );
		expect( names.filter( ( name ) => /approve|decide|sign/.test( name ) ) ).toEqual( [] );
		const info = listing.body.find( ( item ) => 'axle-review/get-review-state' === item.name );
		expect( info.meta.annotations ).toMatchObject( { readonly: true } );

		// POST is refused for a read-only ability, and the editor routes have no way to decide.
		const posted = await admin.call( 'POST', '/wp-abilities/v1/abilities/axle-review/get-review-state/run', { input: { post: postId } } );
		expect( posted.status ).toBeGreaterThanOrEqual( 400 );
		const route = await admin.call( 'POST', '/axle-review/v1/guest/decision', { link: id, decision: 'approved', name: 'Admin' } );
		expect( route.status ).toBe( 403 );
		expect( link( id ).decision ).toBe( 'changes_requested' );

		const author = await appPasswordClient( 'arjun', 'axr-state' );
		const denied = await author.call( 'GET', `/wp-abilities/v1/abilities/axle-review/get-review-state/run?input[post]=${ postId }` );
		expect( denied.status ).toBe( 403 );
		const noRoute = await author.call( 'GET', `/axle-review/v1/review?post=${ postId }` );
		expect( noRoute.status ).toBe( 403 );
		await author.dispose();
		await admin.dispose();
	} );

	test( 'WP-CLI shows the review state and asks a reviewer again', async () => {
		const postId = createDraft( 'Spring menu announcement' );
		const { id } = createLink( postId, [ '--label=Legal', '--email=legal@example.com' ] );
		decide( id, 'approved', 'Leela Rao', 'Fine.' );
		editPost( postId, 'Pune', 'Mumbai' );

		const state = JSON.parse( wp( 'axle-review', 'review', 'status', String( postId ), '--format=json' ) );
		expect( state.text ).toBe( '0 of 1 approved, 1 edited since approval' );
		expect( state.decisions[ 0 ] ).toMatchObject( { reviewer: 'Leela Rao', outdated: true, can_ask: true } );
		const listed = JSON.parse( wp( 'axle-review', 'link', 'list', `--post=${ postId }`, '--fields=id,decision,reviewer', '--format=json' ) );
		expect( listed[ 0 ] ).toMatchObject( { decision: 'approved', reviewer: 'Leela Rao' } );

		const fresh = wp( 'axle-review', 'link', 'ask-again', String( id ), '--porcelain', '--user=admin' );
		expect( fresh ).toContain( 'axle_review=' );
		expect( mail().some( ( item ) => 'legal@example.com' === item.to && item.message.includes( fresh ) && item.subject.includes( 'Please look again' ) ) ).toBe( true );
		expect( () => wp( 'axle-review', 'link', 'ask-again', '9999' ) ).toThrow();

		const noDecision = createLink( postId );
		expect( () => wp( 'axle-review', 'link', 'ask-again', String( noDecision.id ) ) ).toThrow();
		expect( wp( 'axle-review', 'review', 'status', String( postId ) ) ).toContain( 'Leela Rao' );
	} );

	test( 'a review page shows the draft and nothing else: no admin bar, no other drafts, no draft address in the head', async ( { page, browser } ) => {
		createDraft( 'Secret draft two' );
		const postId = createDraft( 'Spring menu announcement', blocks() + '\n\n<!-- wp:shortcode -->\n[axr_drafts]\n<!-- /wp:shortcode -->' );
		const { url } = createLink( postId );

		const reviewer = await guest( browser );
		const response = await reviewer.page.goto( url );
		const html = await reviewer.page.content();
		await expect( reviewer.page.locator( '.axr-leak-test' ) ).toBeAttached();
		expect( html ).not.toContain( 'Secret draft two' );
		expect( html ).not.toContain( 'wpadminbar' );
		expect( html ).not.toMatch( /rel=["']shortlink/ );
		expect( html ).not.toMatch( /rel=["']canonical/ );
		expect( html ).not.toMatch( /api\.w\.org|oembed|rest_route/ );
		expect( response.headers()[ 'cache-control' ] ).toContain( 'no-store' );
		expect( response.headers()[ 'link' ] || '' ).not.toContain( 'api.w.org' );

		// A signed-in editor who opens the link gets the same page, without the admin bar.
		await page.goto( url );
		await expect( page.locator( '#wpadminbar' ) ).toHaveCount( 0 );
		await expect( page.locator( '.axr-leak-test' ) ).not.toContainText( 'Secret draft two' );

		// The editor routes are closed to a reviewer.
		for ( const route of [ `/wp-json/axle-review/v1/review?post=${ postId }`, `/wp-json/axle-review/v1/links?post=${ postId }`, `/wp-json/axle-review/v1/gate?post=${ postId }` ] ) {
			const answer = await reviewer.page.request.get( route );
			expect( [ 401, 403 ] ).toContain( answer.status() );
		}
		await reviewer.context.close();
	} );

	test( 'a read-only link cannot approve and shows no answer buttons', async ( { browser } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		const { url, id } = createLink( postId, [ '--no-notes' ] );
		const reviewer = await guest( browser );
		await reviewer.page.goto( url );
		await expect( reviewer.page.locator( '#axr-toolbar' ) ).toBeVisible();
		await expect( reviewer.page.locator( '#axr-approve' ) ).toHaveCount( 0 );

		const refused = await reviewer.page.evaluate( async () => {
			const config = window.axleReviewGuest;
			const response = await window.fetch( config.root + 'decision', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Axle-Review-Nonce': config.nonce }, body: JSON.stringify( { link: config.link, decision: 'approved', name: 'X' } ) } );
			return response.status;
		} );
		expect( refused ).toBe( 403 );
		expect( link( id ).decision ).toBe( '' );
		await reviewer.context.close();
	} );

	test( 'screens: help tabs, the Plugins link, the Get started card and in-place notices', async ( { page } ) => {
		const postId = createDraft( 'Spring menu announcement' );
		await page.goto( '/wp-admin/plugins.php' );
		await expect( page.locator( 'tr[data-slug="axle-review"] .row-actions, tr[data-plugin^="axle-review/"] .row-actions' ).getByRole( 'link', { name: 'Review Links' } ) ).toBeVisible();

		// Tools > Review Links: Get started with the first step open, then hidden for this user.
		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		const steps = page.locator( '.axr-steps' );
		await expect( steps ).toContainText( 'Get started' );
		await expect( steps.locator( '.axle-step' ) ).toHaveCount( 3 );
		await page.getByRole( 'button', { name: 'Help' } ).click();
		await expect( page.locator( '#tab-link-axle-review-overview' ) ).toBeVisible();
		await expect( page.locator( '#tab-link-axle-review-answers' ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Help' } ).click();

		createLink( postId, [ '--label=First' ] );
		await page.reload();
		await expect( steps.locator( '.axle-step' ).first() ).toContainText( 'Done' );
		await steps.getByRole( 'link', { name: 'Dismiss this card' } ).click();
		await expect( page.locator( '.axr-steps' ) ).toHaveCount( 0 );
		expect( wp( 'user', 'meta', 'get', '1', 'axle_review_steps_dismissed' ) ).toBe( '1' );
		wp( 'user', 'meta', 'delete', '1', 'axle_review_steps_dismissed' );

		// The inbox has Help tabs and an empty state with a next step.
		await page.goto( '/wp-admin/index.php?page=axle-review-notes' );
		await expect( page.locator( '.axle-empty' ) ).toContainText( 'Notes from your team and from reviewers show up here' );
		await expect( page.locator( '.axle-empty' ).getByRole( 'link', { name: 'Share a draft for review' } ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Help' } ).click();
		await expect( page.locator( '#tab-link-axle-review-views' ) ).toBeVisible();

		// Resolving one note offers Undo.
		const note = wp( 'axle-review', 'notes', 'add', String( postId ), '--block=1', '--text=Shorter intro?', '--user=admin', '--porcelain' );
		await page.goto( '/wp-admin/index.php?page=axle-review-notes' );
		const row = page.locator( '#the-list tr', { hasText: 'Shorter intro?' } );
		await row.hover();
		await row.getByRole( 'link', { name: 'Resolve' } ).click();
		const notice = page.locator( '.notice-success' );
		await expect( notice ).toContainText( '1 note resolved.' );
		expect( wp( 'comment', 'get', note, '--field=comment_approved' ) ).toBe( '1' );
		await notice.getByRole( 'link', { name: 'Undo: reopen it' } ).click();
		expect( wp( 'comment', 'get', note, '--field=comment_approved' ) ).toBe( '0' );
	} );

	test( 'Tools > Review Links shows answers, and Ask again gives the reviewer a new link', async ( { page } ) => {
		const { post, legal } = require( './seed' ).seedDecisions();
		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		const row = page.locator( '#the-list tr', { hasText: 'Legal review' } );
		await expect( row ).toContainText( 'Approved' );
		await expect( row ).toContainText( 'Edited since approval' );
		await expect( row ).toContainText( 'Leela Rao' );
		await expect( page.locator( '#the-list tr', { hasText: 'Press' } ) ).toContainText( 'No answer yet' );
		// Times are relative, with the exact time in the title.
		await expect( row.locator( 'time.axle-time' ).first() ).toHaveAttribute( 'title', /\d/ );

		await page.goto( '/wp-admin/edit.php?post_status=draft&post_type=post' );
		await expect( page.locator( `#post-${ post } .column-axr_review` ) ).toContainText( 'Changes requested by Sam Wu' );

		await page.goto( '/wp-admin/index.php?page=axle-review-notes&view=links' );
		await row.hover();
		await row.getByRole( 'link', { name: 'Ask again' } ).click();
		await expect( page.locator( '.axr-new-link' ) ).toContainText( 'The reviewer has a new link' );
		await expect( page.getByLabel( 'Review link' ) ).toHaveValue( /axle_review=/ );
		expect( link( legal.id ).reask_at ).not.toBe( '' );
	} );
} );
