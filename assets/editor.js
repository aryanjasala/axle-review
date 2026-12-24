/**
 * Axle Review in the block editor:
 *  - the "Share for review" panel: create, copy, revoke links and see their activity;
 *  - the review state: who approved, who asked for changes, and what was edited after an approval;
 *  - the pre-publish panel listing open notes and missing approvals when the publish gate is on;
 *  - a watcher that puts reviewers' new notes on their blocks while the editor is open,
 *    so the next save keeps them;
 *  - ?axle_rv_note=<id> in the URL selects the block that note is on.
 *
 * Hooks (wp.hooks, namespace axleReview), read when used:
 *  - filter axleReview.expiryChoices ( choices ): [ { value: seconds, label } ].
 *  - filter axleReview.loadErrorMessage ( message, part ): the notice when part of the panel
 *    could not be loaded; part is links, changes, state or activity.
 *  - filter axleReview.copyErrorMessage ( message ): the notice when the browser refused to copy a new link.
 *  - action axleReview.linkCreated ( result ) after a link was created.
 *  - action axleReview.noteAttachedInEditor ( { id, clientId } ).
 *  - action axleReview.askedAgain ( result ) after a reviewer was asked to look again.
 *
 * @param {Object} wp     The WordPress script globals.
 * @param {Object} config window.axleReviewEditor, from EditorAssets.php.
 */
( function ( wp, config ) {
	'use strict';

	if ( ! wp || ! config ) {
		return;
	}

	const el = wp.element.createElement;
	const { Fragment, useState, useEffect, useCallback, useRef } = wp.element;
	const { __, _n, sprintf } = wp.i18n;
	const { registerPlugin } = wp.plugins;
	const { PanelRow, Button, TextControl, SelectControl, RadioControl, ToggleControl, TextareaControl, Notice, Spinner, Modal } = wp.components;
	const { useSelect, select, dispatch } = wp.data;
	const apiFetch = wp.apiFetch;
	const { addQueryArgs } = wp.url;
	const { applyFilters, doAction } = wp.hooks;
	const editorApi = wp.editor || {};
	const PluginDocumentSettingPanel = editorApi.PluginDocumentSettingPanel || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	const PluginPrePublishPanel = editorApi.PluginPrePublishPanel || ( wp.editPost && wp.editPost.PluginPrePublishPanel );

	const STATUS = {
		active: __( 'Active', 'axle-review' ),
		used: __( 'Used up', 'axle-review' ),
		expired: __( 'Expired', 'axle-review' ),
		revoked: __( 'Revoked', 'axle-review' ),
	};
	const EVENTS = {
		open: __( 'Opened', 'axle-review' ),
		code_sent: __( 'Code sent', 'axle-review' ),
		code_ok: __( 'Right code', 'axle-review' ),
		code_fail: __( 'Wrong code', 'axle-review' ),
		guess_alert: __( 'Locked after many wrong tries', 'axle-review' ),
		password_fail: __( 'Wrong password', 'axle-review' ),
		note: __( 'Left a note', 'axle-review' ),
		reply_seen: __( 'Saw replies', 'axle-review' ),
		denied: __( 'Refused', 'axle-review' ),
		decision: __( 'Answered', 'axle-review' ),
		reminder: __( 'Reminder sent', 'axle-review' ),
	};
	const DECISION = {
		approved: __( 'Approved', 'axle-review' ),
		changes_requested: __( 'Changes requested', 'axle-review' ),
	};
	const LOAD_ERRORS = {
		links: __( 'The review links could not be loaded. Reload the editor to try again.', 'axle-review' ),
		changes: __( 'Live page changes could not be loaded. Reload the editor to try again.', 'axle-review' ),
		state: __( 'The review state could not be loaded. Reload the editor to try again.', 'axle-review' ),
		activity: __( 'The activity could not be loaded. Reload the editor to try again.', 'axle-review' ),
		wentLive: __( 'The comparison could not be loaded. Try again.', 'axle-review' ),
	};

	const UNITS = [
		[ 'year', 31536000 ],
		[ 'month', 2592000 ],
		[ 'day', 86400 ],
		[ 'hour', 3600 ],
		[ 'minute', 60 ],
	];

	/**
	 * "5 minutes ago" in the page language; the exact time goes in the title.
	 *
	 * @param {string} iso ISO 8601 time.
	 * @return {string} Relative text.
	 */
	function relative( iso ) {
		const seconds = Math.round( ( new Date( iso ).getTime() - Date.now() ) / 1000 );
		if ( Math.abs( seconds ) < 60 ) {
			return __( 'just now', 'axle-review' );
		}
		const unit = UNITS.find( ( entry ) => Math.abs( seconds ) >= entry[ 1 ] ) || UNITS[ UNITS.length - 1 ];
		try {
			return new Intl.RelativeTimeFormat( document.documentElement.lang || undefined, { numeric: 'auto' } ).format( Math.round( seconds / unit[ 1 ] ), unit[ 0 ] );
		} catch {
			return new Date( iso ).toLocaleString();
		}
	}

	function Time( { iso, format } ) {
		if ( ! iso ) {
			return null;
		}
		const text = relative( iso );
		return el( 'time', { dateTime: iso, title: new Date( iso ).toLocaleString() }, format ? format( text ) : text );
	}

	/**
	 * The step before anything that revokes or overwrites: a core modal that says what will change and
	 * whether it can be undone, in place of a browser dialog.
	 *
	 * @param {Object} props Title, message and button label, and what Confirm and Cancel do.
	 */
	function Confirm( { title, message, label, onConfirm, onCancel } ) {
		return el(
			Modal,
			{ title, onRequestClose: onCancel, size: 'small', className: 'axle-rv-confirm-modal' },
			el( 'p', null, message ),
			el(
				'div',
				{ className: 'axle-rv-confirm-modal__actions' },
				el( Button, { variant: 'secondary', onClick: onCancel }, __( 'Cancel', 'axle-review' ) ),
				el( Button, { variant: 'primary', isDestructive: true, onClick: onConfirm }, label )
			)
		);
	}

	/**
	 * Asks which version to keep for each part the live page and the copy both changed.
	 *
	 * @param {Object} props conflicts ( id, label, live, copy ), kept ( live edits kept without asking ), and what Publish and Cancel do.
	 */
	function ConflictChoices( { conflicts, kept, onPublish, onCancel } ) {
		const [ choices, setChoices ] = useState( () => {
			const start = {};
			conflicts.forEach( ( item ) => {
				start[ item.id ] = 'live';
			} );
			return start;
		} );
		const quote = ( value, fallback ) => ( value ? '\u201c' + value + '\u201d' : fallback );

		return el(
			Modal,
			{ title: __( 'Edits to the live page', 'axle-review' ), onRequestClose: onCancel, className: 'axle-rv-confirm-modal axle-rv-conflicts' },
			kept > 0 && el( 'p', null, sprintf( /* translators: %d: number of edits. */ _n( '%d edit made to the live page is kept.', '%d edits made to the live page are kept.', kept, 'axle-review' ), kept ) ),
			el( 'p', null, __( 'The live page and this copy both changed the parts below. Choose the version to keep for each. The version that is live now stays in the undo.', 'axle-review' ) ),
			conflicts.map( ( item ) =>
				el( RadioControl, {
					key: item.id,
					label: item.label,
					selected: choices[ item.id ],
					options: [
						{ label: sprintf( /* translators: %s: the text on the live page. */ __( 'Keep the live page: %s', 'axle-review' ), quote( item.live, __( 'its version', 'axle-review' ) ) ), value: 'live' },
						{ label: sprintf( /* translators: %s: the text in the copy. */ __( 'Use the copy: %s', 'axle-review' ), quote( item.copy, __( 'its version', 'axle-review' ) ) ), value: 'copy' },
					],
					onChange: ( value ) => setChoices( Object.assign( {}, choices, { [ item.id ]: value } ) ),
				} )
			),
			el(
				'div',
				{ className: 'axle-rv-confirm-modal__actions' },
				el( Button, { variant: 'secondary', onClick: onCancel }, __( 'Cancel', 'axle-review' ) ),
				el( Button, { variant: 'primary', onClick: () => onPublish( choices ) }, __( 'Publish the change', 'axle-review' ) )
			)
		);
	}

	/**
	 * What the panel says about edits made to the live page since the copy was made.
	 *
	 * @param {Object} edits state.liveEdits: legacy, kept, conflicts.
	 * @return {string} Message.
	 */
	function liveNotice( edits ) {
		if ( ! edits || edits.legacy ) {
			return __( 'The live page was edited after this copy was made. Publishing the change replaces those edits. They stay in the undo.', 'axle-review' );
		}
		const asked = ( edits.conflicts || [] ).length;
		if ( asked ) {
			return sprintf( /* translators: %d: number of parts both sides changed. */ _n( 'The live page was edited after this copy was made. %d part was changed on both sides, and you will choose which version to keep. Other edits are kept.', 'The live page was edited after this copy was made. %d parts were changed on both sides, and you will choose which version to keep for each. Other edits are kept.', asked, 'axle-review' ), asked );
		}
		return __( 'The live page was edited after this copy was made. Those edits are kept when you publish the change.', 'axle-review' );
	}

	/**
	 * The notice for a part of the panel that could not be loaded. Only a first load says so:
	 * when a refresh fails, the panel keeps what it shows.
	 *
	 * @param {string} part links, changes, state or activity.
	 * @return {string} Message.
	 */
	function loadError( part ) {
		const message = applyFilters( 'axleReview.loadErrorMessage', LOAD_ERRORS[ part ], part );
		return 'string' === typeof message && message.trim() ? message : LOAD_ERRORS[ part ];
	}

	function notify( message, status ) {
		const notices = dispatch( 'core/notices' );
		if ( notices && notices.createNotice ) {
			notices.createNotice( status || 'success', message, { type: 'snackbar', isDismissible: true } );
		}
	}

	/* Blocks and notes */

	function noteIds( block ) {
		const raw = block.attributes.metadata ? block.attributes.metadata.noteId : null;
		return ( Array.isArray( raw ) ? raw : [ raw ] ).map( Number ).filter( ( id ) => id > 0 );
	}

	function walk( blocks, callback, prefix = '' ) {
		blocks.forEach( ( block, index ) => {
			const path = prefix ? prefix + '.' + index : String( index );
			callback( block, path );
			walk( block.innerBlocks || [], callback, path );
		} );
	}

	function findBlock( test ) {
		let found = null;
		walk( select( 'core/block-editor' ).getBlocks(), ( block, path ) => {
			if ( ! found && test( block, path ) ) {
				found = block;
			}
		} );
		return found;
	}

	function blockWithNote( id ) {
		return findBlock( ( block ) => noteIds( block ).includes( Number( id ) ) );
	}

	function showNote( id ) {
		const block = blockWithNote( id );
		if ( ! block ) {
			return false;
		}
		dispatch( 'core/block-editor' ).selectBlock( block.clientId );
		const area = dispatch( 'core/interface' );
		if ( area && area.enableComplementaryArea ) {
			area.enableComplementaryArea( 'core', 'edit-post/collab-sidebar' );
		}
		return true;
	}

	/**
	 * Puts reviewers' notes on their blocks in the open editor. The server has
	 * already written them to post_content; without this, saving the editor's
	 * older copy of the content would drop them.
	 *
	 * @param {boolean} force Check even when the watcher is turned off.
	 */
	function attachPending( force ) {
		if ( false === window.axleReviewEditor.watch && true !== force ) {
			return;
		}
		const postId = select( 'core/editor' ).getCurrentPostId();
		if ( ! postId || select( 'core/editor' ).isSavingPost() ) {
			return;
		}

		apiFetch( { path: addQueryArgs( '/axle-review/v1/notes/pending', { post: postId } ) } )
			.then( ( items ) => {
				let changed = false;
				( items || [] ).forEach( ( item ) => {
					if ( blockWithNote( item.id ) ) {
						return;
					}
					const block = findBlock( ( candidate, path ) => path === item.path ) || findBlock( () => true );
					if ( ! block ) {
						return;
					}
					const metadata = Object.assign( {}, block.attributes.metadata || {} );
					const current = metadata.noteId;
					if ( Array.isArray( current ) ) {
						metadata.noteId = current.concat( [ item.id ] );
					} else if ( current ) {
						if ( 'array' !== item.shape ) {
							return;
						}
						metadata.noteId = [ Number( current ), item.id ];
					} else {
						metadata.noteId = 'array' === item.shape ? [ item.id ] : item.id;
					}
					dispatch( 'core/block-editor' ).updateBlockAttributes( block.clientId, { metadata } );
					changed = true;
					doAction( 'axleReview.noteAttachedInEditor', { id: item.id, clientId: block.clientId } );
				} );
				if ( changed ) {
					const core = dispatch( 'core' );
					if ( core.invalidateResolutionForStoreSelector ) {
						core.invalidateResolutionForStoreSelector( 'getEntityRecords' );
					}
				}
			} )
			// A background check: the next one tries again.
			.catch( () => {} );
	}

	/* Share for review */

	function expiryChoices( fromServer ) {
		const choices = Object.keys( fromServer || {} ).map( ( seconds ) => ( { value: String( seconds ), label: fromServer[ seconds ] } ) );
		const filtered = applyFilters( 'axleReview.expiryChoices', choices );
		return Array.isArray( filtered ) && filtered.length ? filtered : choices;
	}

	function Activity( { link } ) {
		const [ events, setEvents ] = useState( null );
		const [ error, setError ] = useState( '' );
		useEffect( () => {
			apiFetch( { path: '/axle-review/v1/links/' + link.id + '/activity' } )
				.then( setEvents )
				.catch( () => setError( loadError( 'activity' ) ) );
		}, [ link.id ] );

		if ( error ) {
			return el( Notice, { status: 'error', isDismissible: false }, error );
		}
		if ( null === events ) {
			return el( Spinner );
		}
		if ( ! events.length ) {
			return el( 'p', { className: 'axle-rv-muted' }, __( 'Nobody has opened this link yet.', 'axle-review' ) );
		}
		return el(
			'ul',
			{ className: 'axle-rv-activity' },
			events.slice( 0, 20 ).map( ( event ) => el( 'li', { key: event.id }, ( EVENTS[ event.type ] || event.type ) + ', ', el( Time, { iso: event.created_at } ), event.browser ? ', ' + event.browser : '' ) )
		);
	}

	function LinkItem( { link, onRevoke } ) {
		const [ open, setOpen ] = useState( false );
		const views = link.max_views ? sprintf( /* translators: 1: views, 2: limit. */ __( '%1$d of %2$d views', 'axle-review' ), link.views, link.max_views ) : sprintf( /* translators: %d: views. */ _n( '%d view', '%d views', link.views, 'axle-review' ), link.views );
		const notes = sprintf( /* translators: %d: notes. */ _n( '%d note', '%d notes', link.notes, 'axle-review' ), link.notes );
		const ended = 'expired' === link.status || 'revoked' === link.status;
		// One translatable sentence, so languages can order the words as they need.
		const expiry = ( text ) => ( ended ? sprintf( /* translators: %s: a time such as "2 days ago". */ __( 'ended %s', 'axle-review' ), text ) : sprintf( /* translators: %s: a time such as "in 7 days". */ __( 'expires %s', 'axle-review' ), text ) );

		return el(
			'li',
			{ className: 'axle-rv-link axle-rv-link--' + link.status },
			el( 'p', { className: 'axle-rv-link__head' }, el( 'strong', null, link.label || sprintf( /* translators: %d: link ID. */ __( 'Link %d', 'axle-review' ), link.id ) ), ' ', el( 'span', { className: 'axle-rv-link__status' }, STATUS[ link.status ] || link.status ) ),
			el( 'p', { className: 'axle-rv-link__meta' }, [ views, notes, link.email ].filter( Boolean ).join( ', ' ) + ', ', el( Time, { iso: link.expires_at, format: expiry } ) ),
			link.review_by_date &&
				! link.decision &&
				'revoked' !== link.status &&
				el(
					'p',
					{ className: 'axle-rv-link__review-by' + ( link.overdue ? ' is-overdue' : '' ) },
					link.overdue
						? sprintf( /* translators: %s: a date. */ __( 'Overdue: review by %s', 'axle-review' ), link.review_by_date ) + ( link.last_opened_at ? '' : ', ' + __( 'never opened', 'axle-review' ) )
						: sprintf( /* translators: %s: a date. */ __( 'Review by %s', 'axle-review' ), link.review_by_date )
				),
			el(
				'p',
				{ className: 'axle-rv-link__actions' },
				el( Button, { variant: 'link', onClick: () => setOpen( ! open ), 'aria-expanded': open }, __( 'Activity', 'axle-review' ) ),
				'revoked' !== link.status && el( Button, { variant: 'link', isDestructive: true, onClick: () => onRevoke( link ) }, __( 'Revoke', 'axle-review' ) )
			),
			open && el( Activity, { link } )
		);
	}

	/**
	 * "Create a review link": a button that opens a modal with the two things everyone sets (Label, Expires)
	 * and the rest under "More options".
	 *
	 * @param {Object} props The post, the link defaults and expiry choices from the server, and what to do with a new link.
	 */
	function CreateForm( { postId, defaults, expiry, onCreated } ) {
		const choices = expiryChoices( expiry );
		const [ open, setOpen ] = useState( false );
		const [ more, setMore ] = useState( false );
		const [ label, setLabel ] = useState( '' );
		const [ expires, setExpires ] = useState( String( defaults.expires ) );
		const [ reviewBy, setReviewBy ] = useState( '' );
		const [ views, setViews ] = useState( String( defaults.max_views ) );
		const [ email, setEmail ] = useState( '' );
		const [ password, setPassword ] = useState( '' );
		const [ allowNotes, setAllowNotes ] = useState( true );
		const [ shareNotes, setShareNotes ] = useState( !! defaults.share );
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( '' );

		const close = () => {
			setOpen( false );
			setMore( false );
			setError( '' );
		};

		const create = ( event ) => {
			if ( event && event.preventDefault ) {
				event.preventDefault();
			}
			setBusy( true );
			setError( '' );
			apiFetch( {
				path: '/axle-review/v1/links',
				method: 'POST',
				// One address: the link is locked to it, and the link is emailed to it.
				data: { post: postId, label, expires: Number( expires ), review_by: reviewBy, max_views: Number( views ) || 0, email, password, allow_notes: allowNotes, share_notes: shareNotes, send_to: email },
			} )
				.then( ( result ) => {
					setBusy( false );
					setLabel( '' );
					setReviewBy( '' );
					setEmail( '' );
					setPassword( '' );
					close();
					doAction( 'axleReview.linkCreated', result );
					onCreated( result );
				} )
				.catch( ( problem ) => {
					setBusy( false );
					setError( problem.message || __( 'The link could not be created.', 'axle-review' ) );
				} );
		};

		const viewChoices = [
			{ value: '0', label: __( 'Unlimited', 'axle-review' ) },
			{ value: '1', label: __( 'Once', 'axle-review' ) },
			{ value: '3', label: __( '3 times', 'axle-review' ) },
			{ value: '10', label: __( '10 times', 'axle-review' ) },
		];
		if ( ! viewChoices.some( ( choice ) => choice.value === String( defaults.max_views ) ) ) {
			viewChoices.push( { value: String( defaults.max_views ), label: String( defaults.max_views ) } );
		}

		return el(
			Fragment,
			null,
			el( Button, { variant: 'secondary', className: 'axle-rv-create__open', onClick: () => setOpen( true ) }, __( 'Create a review link', 'axle-review' ) ),
			open &&
				el(
					Modal,
					{ title: __( 'Create a review link', 'axle-review' ), onRequestClose: close, className: 'axle-rv-create-modal', size: 'medium' },
					el(
						'form',
						{ className: 'axle-rv-create', onSubmit: create },
						error && el( Notice, { status: 'error', isDismissible: false }, error ),
						el( TextControl, { label: __( 'Label', 'axle-review' ), help: __( 'Who it is for, such as "Legal".', 'axle-review' ), value: label, onChange: setLabel, __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ),
						el( SelectControl, { label: __( 'Expires after', 'axle-review' ), value: expires, options: choices, onChange: setExpires, __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ),
						el( TextControl, { label: __( 'Review by (optional)', 'axle-review' ), help: __( 'The link shows as overdue if there is no answer by then. With an email address (More options), the reviewer gets one reminder the day before.', 'axle-review' ), type: 'date', min: config.today, value: reviewBy, onChange: setReviewBy, __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ),
						el( 'p', null, el( Button, { variant: 'link', onClick: () => setMore( ! more ), 'aria-expanded': more }, more ? __( 'Fewer options', 'axle-review' ) : __( 'More options', 'axle-review' ) ) ),
						more &&
							el(
								'div',
								{ className: 'axle-rv-create__more' },
								el( TextControl, { label: __( 'Only this person can open it', 'axle-review' ), help: __( 'Their email address. We email them the link, and they need a one-time code sent to this address to open it. Leave empty for anyone with the link.', 'axle-review' ), type: 'email', value: email, onChange: setEmail, __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ),
								el( SelectControl, { label: __( 'Opens', 'axle-review' ), value: views, options: viewChoices, onChange: setViews, __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ),
								el( TextControl, { label: __( 'Password (optional)', 'axle-review' ), type: 'password', autoComplete: 'new-password', value: password, onChange: setPassword, __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ),
								el( ToggleControl, { label: __( 'Reviewer can leave notes', 'axle-review' ), checked: allowNotes, onChange: setAllowNotes, __nextHasNoMarginBottom: true } ),
								el( ToggleControl, { label: __( 'Show them notes other reviewers left', 'axle-review' ), checked: shareNotes, onChange: setShareNotes, __nextHasNoMarginBottom: true } )
							),
						el(
							'div',
							{ className: 'axle-rv-confirm-modal__actions' },
							el( Button, { variant: 'tertiary', onClick: close }, __( 'Cancel', 'axle-review' ) ),
							el( Button, { variant: 'primary', type: 'submit', className: 'axle-rv-create__submit', isBusy: busy, disabled: busy }, __( 'Create link', 'axle-review' ) )
						)
					)
				)
		);
	}

	function NewUrl( { result, again } ) {
		const [ copied, setCopied ] = useState( false );
		const [ refused, setRefused ] = useState( '' );
		const field = useRef( null );
		const copy = () => {
			const done = () => {
				setRefused( '' );
				setCopied( true );
				notify( __( 'Link copied.', 'axle-review' ) );
			};
			// No permission, or no clipboard API at all: select the link so it can be copied by hand.
			const fail = () => {
				const fallback = __( 'The browser did not allow copying. The link is selected in the field above: copy it from there.', 'axle-review' );
				const message = applyFilters( 'axleReview.copyErrorMessage', fallback );
				setCopied( false );
				setRefused( 'string' === typeof message && message.trim() ? message : fallback );
				if ( field.current ) {
					field.current.focus();
					field.current.select();
				}
			};
			if ( window.navigator.clipboard && window.navigator.clipboard.writeText ) {
				window.navigator.clipboard.writeText( result.url ).then( done, fail );
			} else {
				fail();
			}
		};
		return el(
			'div',
			{ className: 'axle-rv-new-url' },
			el( Notice, { status: 'success', isDismissible: false }, again ? __( 'The reviewer has a new link. Copy it now: it is not shown again, and the old link no longer works.', 'axle-review' ) : __( 'Link created. Copy it now: it is not shown again.', 'axle-review' ) ),
			el( TextControl, { ref: field, label: __( 'Review link', 'axle-review' ), value: result.url, readOnly: true, onChange: () => {}, onFocus: ( event ) => event.target.select(), __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ),
			el( Button, { variant: 'secondary', onClick: copy }, copied ? __( 'Copied', 'axle-review' ) : __( 'Copy link', 'axle-review' ) ),
			refused && el( Notice, { status: 'error', isDismissible: false, className: 'axle-rv-new-url__refused' }, refused ),
			result.emailed && el( 'p', null, __( 'The link was emailed.', 'axle-review' ) )
		);
	}

	/* Review state */

	function ChangeList( { changes } ) {
		const parts = [];
		( changes.changed || [] ).forEach( ( item ) => parts.push( sprintf( /* translators: %s: block type. */ __( '%s changed', 'axle-review' ), item.label ) ) );
		( changes.added || [] ).forEach( ( item ) => parts.push( sprintf( /* translators: %s: block type. */ __( '%s added', 'axle-review' ), item.label ) ) );
		( changes.removed || [] ).forEach( ( item ) => parts.push( sprintf( /* translators: %s: block type. */ __( '%s removed', 'axle-review' ), item.label ) ) );
		( changes.meta || [] ).forEach( ( label ) => parts.push( sprintf( /* translators: %s: part of the post, such as the title. */ __( '%s changed', 'axle-review' ), label ) ) );
		if ( ! parts.length ) {
			return null;
		}
		return el(
			'ul',
			{ className: 'axle-rv-changes-list' },
			parts.slice( 0, 12 ).map( ( text, index ) => el( 'li', { key: index }, text ) ),
			parts.length > 12 && el( 'li', { key: 'more' }, sprintf( /* translators: %d: number of further changes. */ __( 'and %d more', 'axle-review' ), parts.length - 12 ) )
		);
	}

	function Decision( { item, onAsk } ) {
		const tone = 'approved' === item.decision && ! item.edited ? 'good' : 'warning';
		let edited = '';
		if ( item.edited ) {
			edited = 'approved' === item.decision ? __( 'Edited since approval', 'axle-review' ) : __( 'Edited since', 'axle-review' );
		}

		return el(
			'li',
			{ className: 'axle-rv-decision' },
			el(
				'p',
				{ className: 'axle-rv-decision__head' },
				el( 'strong', null, item.reviewer || item.label ),
				' ',
				item.decision ? el( 'span', { className: 'axle-rv-decision__state axle-rv-decision__state--' + tone }, DECISION[ item.decision ] || item.decision ) : el( 'span', { className: 'axle-rv-decision__state' }, __( 'No answer yet', 'axle-review' ) ),
				item.decided && el( Fragment, null, ' ', el( Time, { iso: item.decided } ) )
			),
			item.comment && el( 'p', { className: 'axle-rv-decision__comment' }, item.comment ),
			edited && el( 'p', { className: 'axle-rv-decision__edited' }, el( 'strong', null, edited ), item.changes ? ':' : '' ),
			item.changes && el( ChangeList, { changes: item.changes } ),
			item.asked && el( 'p', { className: 'axle-rv-muted' }, __( 'Asked to look again', 'axle-review' ), ' ', el( Time, { iso: item.asked } ) ),
			item.can_ask && el( 'p', { className: 'axle-rv-decision__actions' }, el( Button, { variant: 'secondary', onClick: () => onAsk( item ) }, __( 'Ask again', 'axle-review' ) ) )
		);
	}

	function ReviewState( { postId, refreshKey, onAsked } ) {
		const [ state, setState ] = useState( null );
		const [ error, setError ] = useState( '' );
		const [ asking, setAsking ] = useState( null );
		const [ busy, setBusy ] = useState( false );
		const loaded = useRef( false );

		const load = useCallback( () => {
			apiFetch( { path: addQueryArgs( '/axle-review/v1/review', { post: postId } ) } )
				.then( ( data ) => {
					loaded.current = true;
					setError( '' );
					setState( data );
				} )
				// Read again after each save: if that fails, the last state stays.
				.catch( () => {
					if ( ! loaded.current ) {
						setError( loadError( 'state' ) );
					}
				} );
		}, [ postId ] );
		useEffect( load, [ load, refreshKey ] );

		if ( error ) {
			return el( Notice, { status: 'error', isDismissible: false }, error );
		}
		if ( ! state ) {
			return el( 'p', { 'aria-busy': 'true' }, el( Spinner ) );
		}

		const ask = () => {
			setBusy( true );
			apiFetch( { path: '/axle-review/v1/links/' + asking.link + '/ask-again', method: 'POST' } )
				.then( ( result ) => {
					setBusy( false );
					setAsking( null );
					doAction( 'axleReview.askedAgain', result );
					notify( result.emailed ? __( 'Asked again, and emailed the new link.', 'axle-review' ) : __( 'Asked again. Copy the new link now.', 'axle-review' ) );
					onAsked( result );
					load();
				} )
				.catch( ( problem ) => {
					setBusy( false );
					setAsking( null );
					notify( problem.message || __( 'The reviewer could not be asked again.', 'axle-review' ), 'error' );
				} );
		};

		return el(
			Fragment,
			null,
			el( 'p', { className: 'axle-rv-state__text', role: 'status' }, el( 'strong', null, state.text || __( 'Nobody was asked to review this draft yet.', 'axle-review' ) ) ),
			! state.revisions && el( Notice, { status: 'info', isDismissible: false }, __( 'Revisions are off for this post. Reviewers who come back still see which blocks changed, but not what the blocks said before.', 'axle-review' ) ),
			state.decisions.length > 0 && el( 'ul', { className: 'axle-rv-decisions' }, state.decisions.map( ( item ) => el( Decision, { key: item.link, item, onAsk: setAsking } ) ) ),
			asking &&
				el( Confirm, {
					title: __( 'Ask this reviewer again', 'axle-review' ),
					message: __( 'The reviewer gets a new link and sees only what changed since they answered. The old link stops working. This cannot be undone.', 'axle-review' ),
					label: busy ? __( 'Asking', 'axle-review' ) : __( 'Ask again', 'axle-review' ),
					onConfirm: ask,
					onCancel: () => setAsking( null ),
				} )
		);
	}

	/* Changes to a live page */

	/**
	 * The "change to a live page" part of the panel. On a published post: ask for review of a change,
	 * or follow the open one, or undo the last published change. On a working copy: what it is, whether
	 * the gate holds it back, and Publish the change.
	 *
	 * @param {Object} props The post, and whether the editor is saving it.
	 */
	/**
	 * What went live next to what was approved: for a published post, each approval compared with the
	 * text that went live, block by block.
	 *
	 * @param {Object} props postId.
	 */
	function WentLivePanel( { postId } ) {
		const [ open, setOpen ] = useState( false );
		const [ report, setReport ] = useState( null );
		const [ error, setError ] = useState( '' );

		const show = () => {
			setOpen( true );
			setError( '' );
			apiFetch( { path: addQueryArgs( '/axle-review/v1/went-live', { post: postId } ) } )
				.then( setReport )
				.catch( () => setError( loadError( 'wentLive' ) ) );
		};

		const STATE = {
			changed: __( 'Changed after approval', 'axle-review' ),
			added: __( 'Went live without approval', 'axle-review' ),
			removed: __( 'Approved but not live', 'axle-review' ),
		};

		let body = el( 'p', { 'aria-busy': 'true' }, el( Spinner ) );
		if ( error ) {
			body = el( Notice, { status: 'error', isDismissible: false }, error );
		} else if ( report && ! report.approvals.length ) {
			body = el( 'p', null, __( 'No approval of this post kept its text. Approvals given from now on do.', 'axle-review' ) );
		} else if ( report ) {
			body = el(
				Fragment,
				null,
				el( 'p', { className: 'axle-rv-muted' }, 'recorded' === report.live.source ? __( 'Compared with the text kept when the post went live.', 'axle-review' ) : __( 'No live text was kept for this post, so this is compared with the post as it is now.', 'axle-review' ) ),
				report.approvals.map( ( approval ) =>
					el(
						'section',
						{ key: approval.note, className: 'axle-rv-wl__approval' },
						el( 'h3', null, sprintf( /* translators: %s: reviewer name. */ __( 'Approved by %s', 'axle-review' ), approval.reviewer ), ' ', el( Time, { iso: approval.at } ) ),
						approval.same
							? el( 'p', null, __( 'What went live is what was approved.', 'axle-review' ) )
							: el(
									'table',
									{ className: 'axle-rv-wl__table' },
									el( 'caption', { className: 'screen-reader-text' }, __( 'Blocks that differ', 'axle-review' ) ),
									el( 'thead', null, el( 'tr', null, el( 'th', { scope: 'col' }, __( 'Block', 'axle-review' ) ), el( 'th', { scope: 'col' }, __( 'Approved', 'axle-review' ) ), el( 'th', { scope: 'col' }, __( 'Went live', 'axle-review' ) ) ) ),
									el(
										'tbody',
										null,
										approval.rows.map( ( row, index ) =>
											el(
												'tr',
												{ key: index, className: 'axle-rv-wl__row axle-rv-wl__row--' + row.state },
												el( 'th', { scope: 'row' }, row.label, el( 'span', { className: 'axle-rv-wl__state' }, STATE[ row.state ] ) ),
												el( 'td', { 'data-label': __( 'Approved', 'axle-review' ) }, row.approved ),
												el( 'td', { 'data-label': __( 'Went live', 'axle-review' ) }, row.live )
											)
										)
									)
							  ),
						approval.same || ! approval.unchanged ? null : el( 'p', { className: 'axle-rv-muted' }, sprintf( /* translators: %d: number of blocks. */ _n( '%d block is the same.', '%d blocks are the same.', approval.unchanged, 'axle-review' ), approval.unchanged ) )
					)
				)
			);
		}

		return el(
			Fragment,
			null,
			el( 'p', null, el( Button, { variant: 'link', onClick: show }, __( 'Compare what went live with what was approved', 'axle-review' ) ) ),
			open && el( Modal, { title: __( 'What went live', 'axle-review' ), onRequestClose: () => setOpen( false ), className: 'axle-rv-wl' }, body )
		);
	}

	function ChangesPanel( { postId, saving } ) {
		const [ state, setState ] = useState( null );
		const [ gate, setGate ] = useState( null );
		const [ error, setError ] = useState( '' );
		const [ busy, setBusy ] = useState( '' );
		const [ confirm, setConfirm ] = useState( null );
		const [ conflicts, setConflicts ] = useState( null );
		const [ reason, setReason ] = useState( '' );
		const loaded = useRef( false );

		const load = useCallback( () => {
			// Read again after some actions: if that fails, the panel keeps what it shows.
			const first = ! loaded.current;
			const failed = () => {
				if ( first ) {
					setError( loadError( 'changes' ) );
				}
			};
			apiFetch( { path: addQueryArgs( '/axle-review/v1/changes', { post: postId } ) } )
				.then( ( data ) => {
					loaded.current = true;
					setState( data );
					if ( 'copy' === data.role ) {
						apiFetch( { path: addQueryArgs( '/axle-review/v1/gate', { post: postId } ) } ).then( setGate ).catch( failed );
					}
				} )
				.catch( failed );
		}, [ postId ] );
		useEffect( load, [ load ] );

		// The gate's answer can change after every save. If reading it again fails, the last answer stays.
		useEffect( () => {
			if ( ! saving && state && 'copy' === state.role ) {
				apiFetch( { path: addQueryArgs( '/axle-review/v1/gate', { post: postId } ) } ).then( setGate ).catch( () => {} );
			}
		}, [ saving ] ); // eslint-disable-line react-hooks/exhaustive-deps

		if ( ! state ) {
			return error ? el( 'div', { className: 'axle-rv-change' }, el( Notice, { status: 'error', isDismissible: false }, error ) ) : null;
		}
		if ( 'none' === state.role ) {
			return null;
		}

		const fail = ( problem, fallback ) => {
			setBusy( '' );
			setError( ( problem && problem.message ) || fallback );
			return problem;
		};

		const request = () => {
			setBusy( 'request' );
			setError( '' );
			apiFetch( { path: '/axle-review/v1/changes', method: 'POST', data: { post: postId } } )
				.then( ( result ) => {
					doAction( 'axleReview.changeRequested', result );
					window.location.assign( result.editUrl );
				} )
				.catch( ( problem ) => {
					if ( problem && 'axle_review_change_exists' === problem.code && problem.data && problem.data.copy ) {
						load();
					}
					fail( problem, __( 'The working copy could not be made.', 'axle-review' ) );
				} );
		};

		const publish = ( overwrite, resolve ) => {
			setBusy( 'publish' );
			setError( '' );
			setConfirm( null );
			const save = select( 'core/editor' ).isEditedPostDirty() ? dispatch( 'core/editor' ).savePost() : Promise.resolve();
			Promise.resolve( save )
				.then( () => apiFetch( { path: '/axle-review/v1/changes/publish', method: 'POST', data: { post: postId, overwrite: !! overwrite, resolve: resolve || {} } } ) )
				.then( ( result ) => {
					doAction( 'axleReview.changePublished', result );
					window.location.assign( result.editUrl );
				} )
				.catch( ( problem ) => {
					if ( problem && 'axle_review_live_changed' === problem.code ) {
						setBusy( '' );
						if ( problem.data && ! problem.data.legacy && Array.isArray( problem.data.conflicts ) && problem.data.conflicts.length ) {
							setConflicts( problem.data );
							setConfirm( 'conflicts' );
						} else {
							setConfirm( 'overwrite' );
						}
						return;
					}
					fail( problem, __( 'The change could not be published.', 'axle-review' ) );
				} );
		};

		const override = () => {
			setBusy( 'override' );
			apiFetch( { path: '/axle-review/v1/gate/override', method: 'POST', data: { post: postId, reason } } )
				.then( () => {
					setBusy( '' );
					publish( false );
				} )
				.catch( ( problem ) => fail( problem, __( 'The reason could not be saved.', 'axle-review' ) ) );
		};

		const discard = () => {
			setBusy( 'discard' );
			setConfirm( null );
			apiFetch( { path: '/axle-review/v1/changes/discard', method: 'POST', data: { post: postId } } )
				.then( ( result ) => window.location.assign( result.editUrl || config.linksUrl ) )
				.catch( ( problem ) => fail( problem, __( 'The working copy could not be discarded.', 'axle-review' ) ) );
		};

		const undo = ( overwrite ) => {
			setBusy( 'undo' );
			setError( '' );
			setConfirm( null );
			apiFetch( { path: '/axle-review/v1/changes/undo', method: 'POST', data: { post: postId, overwrite: !! overwrite } } )
				.then( () => window.location.reload() )
				.catch( ( problem ) => {
					if ( problem && 'axle_review_undo_edited' === problem.code ) {
						setBusy( '' );
						setConfirm( 'undo-edited' );
						return;
					}
					fail( problem, __( 'The change could not be undone.', 'axle-review' ) );
				} );
		};

		const notice = error && el( Notice, { status: 'error', isDismissible: false }, error );
		const blocked = gate && gate.enabled && gate.blocks;

		if ( 'copy' === state.role ) {
			const live = state.original;
			return el(
				Fragment,
				null,
				el(
					'div',
					{ className: 'axle-rv-change' },
					el( 'p', { className: 'axle-rv-change__text' }, el( 'strong', null, live && live.title ? sprintf( /* translators: %s: title of the live page. */ __( 'A change to "%s"', 'axle-review' ), live.title ) : __( 'A change to a live page', 'axle-review' ) ) ),
					el( 'p', { className: 'axle-rv-muted' }, __( 'The live page does not change until you publish the change. Share this copy with a review link first.', 'axle-review' ) ),
					live && live.url && el( 'p', null, el( 'a', { href: live.url, target: '_blank', rel: 'noopener noreferrer' }, __( 'View the live page', 'axle-review' ) ) ),
					state.liveChanged && el( Notice, { status: 'warning', isDismissible: false }, liveNotice( state.liveEdits ) ),
					notice,
					blocked && gate.message && el( Notice, { status: 'warning', isDismissible: false }, gate.message ),
					blocked &&
						gate.canOverride &&
						! gate.override &&
						el(
							'div',
							{ className: 'axle-rv-override' },
							el( TextareaControl, { label: __( 'Reason to publish anyway', 'axle-review' ), value: reason, onChange: setReason, __nextHasNoMarginBottom: true } ),
							el( Button, { variant: 'secondary', onClick: override, disabled: !! busy || ! reason.trim(), isBusy: 'override' === busy }, __( 'Publish the change anyway', 'axle-review' ) )
						),
					el(
						'p',
						{ className: 'axle-rv-change__actions' },
						state.canPublish && ( ! blocked || gate.override ) && el( Button, { variant: 'primary', className: 'axle-rv-change__publish', onClick: () => setConfirm( 'publish' ), disabled: !! busy, isBusy: 'publish' === busy }, __( 'Publish the change', 'axle-review' ) ),
						el( Button, { variant: 'link', isDestructive: true, onClick: () => setConfirm( 'discard' ), disabled: !! busy }, __( 'Discard this copy', 'axle-review' ) )
					)
				),
				'publish' === confirm &&
					el( Confirm, {
						title: __( 'Publish the change', 'axle-review' ),
						message: live && live.title ? sprintf( /* translators: %s: title of the live page. */ __( 'The live page "%s" is replaced by this copy right away, with its address, comments and categories kept. The version that is live now is kept, and you can undo this. This copy is deleted.', 'axle-review' ), live.title ) : __( 'The live page is replaced by this copy right away, with its address, comments and categories kept. The version that is live now is kept, and you can undo this. This copy is deleted.', 'axle-review' ),
						label: __( 'Publish the change', 'axle-review' ),
						onConfirm: () => publish( false ),
						onCancel: () => setConfirm( null ),
					} ),
				'conflicts' === confirm &&
					conflicts &&
					el( ConflictChoices, {
						conflicts: conflicts.conflicts,
						kept: conflicts.kept || 0,
						onPublish: ( choices ) => publish( false, choices ),
						onCancel: () => setConfirm( null ),
					} ),
				'overwrite' === confirm &&
					el( Confirm, {
						title: __( 'Replace edits to the live page', 'axle-review' ),
						message: __( 'The live page was edited after this copy was made. Publishing the change replaces those edits with this copy. They stay in the undo.', 'axle-review' ),
						label: __( 'Publish and replace them', 'axle-review' ),
						onConfirm: () => publish( true ),
						onCancel: () => setConfirm( null ),
					} ),
				'discard' === confirm &&
					el( Confirm, {
						title: __( 'Discard this copy', 'axle-review' ),
						message: __( 'The copy, its review links and its notes are deleted. The live page is not touched. This cannot be undone.', 'axle-review' ),
						label: __( 'Discard copy', 'axle-review' ),
						onConfirm: discard,
						onCancel: () => setConfirm( null ),
					} )
			);
		}

		// A live post.
		return el(
			Fragment,
			null,
			el(
				'div',
				{ className: 'axle-rv-change' },
				notice,
				state.copy
					? el(
							Fragment,
							null,
							el( 'p', { className: 'axle-rv-change__text' }, el( 'strong', null, __( 'A change to this page is in review.', 'axle-review' ) ) ),
							state.copy.editUrl ? el( 'p', null, el( 'a', { href: state.copy.editUrl }, __( 'Open the working copy', 'axle-review' ) ) ) : el( 'p', { className: 'axle-rv-muted' }, __( 'Someone else is working on it.', 'axle-review' ) )
					  )
					: state.canRequest &&
					  el(
							Fragment,
							null,
							el( 'p', { className: 'axle-rv-muted' }, __( 'This page is live, so it has no review links. To have a change reviewed first, work on a copy: reviewers see what changed, and one click puts it live.', 'axle-review' ) ),
							el( Button, { variant: 'secondary', className: 'axle-rv-change__request', onClick: request, disabled: !! busy, isBusy: 'request' === busy }, __( 'Ask for review of a change', 'axle-review' ) )
					  ),
				state.undo && state.undo.available && el( 'p', { className: 'axle-rv-change__undo' }, __( 'A reviewed change went live', 'axle-review' ), ' ', el( Time, { iso: state.undo.time } ), '. ', el( Button, { variant: 'link', onClick: () => ( state.undo.edited ? setConfirm( 'undo-edited' ) : setConfirm( 'undo' ) ), disabled: !! busy }, __( 'Undo that change', 'axle-review' ) ) )
			),
			'undo' === confirm &&
				el( Confirm, {
					title: __( 'Undo the last change', 'axle-review' ),
					message: __( 'This page goes back to how it was before the last reviewed change: its text, excerpt, custom fields and featured image. Notes stay.', 'axle-review' ),
					label: __( 'Undo the change', 'axle-review' ),
					onConfirm: () => undo( false ),
					onCancel: () => setConfirm( null ),
				} ),
			'undo-edited' === confirm &&
				el( Confirm, {
					title: __( 'Undo the last change', 'axle-review' ),
					message: __( 'This page was edited after the change went live. Undoing the change also removes those edits. Notes stay.', 'axle-review' ),
					label: __( 'Undo and remove those edits', 'axle-review' ),
					onConfirm: () => undo( true ),
					onCancel: () => setConfirm( null ),
				} )
		);
	}

	/* Share for review */

	function SharePanel() {
		const { postId, status, isNew, saving } = useSelect( ( store ) => {
			const editor = store( 'core/editor' );
			return { postId: editor.getCurrentPostId(), status: editor.getEditedPostAttribute( 'status' ), isNew: editor.isEditedPostNew(), saving: editor.isSavingPost() };
		}, [] );
		const [ data, setData ] = useState( null );
		const [ created, setCreated ] = useState( null );
		const [ again, setAgain ] = useState( false );
		const [ error, setError ] = useState( '' );
		const [ revoking, setRevoking ] = useState( null );
		const [ stateKey, setStateKey ] = useState( 0 );
		const loaded = useRef( false );

		const load = useCallback( () => {
			if ( ! postId || isNew ) {
				return;
			}
			apiFetch( { path: addQueryArgs( '/axle-review/v1/links', { post: postId } ) } )
				.then( ( result ) => {
					loaded.current = true;
					// Only a post with a live link can get reviewer notes, so only then does the editor ask for them.
					window.axleReviewEditor.live = ( result.links || [] ).some( ( link ) => 'active' === link.status || 'used' === link.status );
					setError( '' );
					setData( result );
				} )
				// Read again after each create, revoke and ask again: if that fails, the last list stays.
				.catch( () => {
					if ( ! loaded.current ) {
						setError( loadError( 'links' ) );
					}
				} );
		}, [ postId, isNew ] );

		useEffect( load, [ load ] );

		// Saving can change what a reviewer approved, so the state is read again after each save.
		useEffect( () => {
			if ( ! saving ) {
				setStateKey( ( key ) => key + 1 );
			}
		}, [ saving ] );

		if ( ! config.canShare ) {
			return null;
		}

		let body;
		if ( isNew ) {
			body = el( 'p', null, __( 'Save the draft first, then share it.', 'axle-review' ) );
		} else if ( [ 'publish', 'private', 'trash' ].includes( status ) ) {
			body = el(
				Fragment,
				null,
				'trash' !== status && el( ChangesPanel, { postId, saving } ),
				'publish' === status && el( WentLivePanel, { postId } ),
				el( 'p', { className: 'axle-rv-muted' }, __( 'Review links stop working once a post is published, private or in the trash.', 'axle-review' ) )
			);
		} else if ( error ) {
			body = el( Notice, { status: 'error', isDismissible: false }, error );
		} else if ( ! data ) {
			body = el( 'p', { 'aria-busy': 'true' }, el( Spinner ) );
		} else {
			const revoke = () => {
				const target = revoking;
				setRevoking( null );
				apiFetch( { path: '/axle-review/v1/links/' + ( 'all' === target ? 'revoke-all' : target.id ), method: 'all' === target ? 'POST' : 'DELETE', data: 'all' === target ? { post: postId } : undefined } )
					.then( () => {
						notify( 'all' === target ? __( 'Every link of this post was revoked.', 'axle-review' ) : __( 'The link was revoked. It cannot be turned back on.', 'axle-review' ) );
						load();
						setStateKey( ( key ) => key + 1 );
					} )
					.catch( ( problem ) => notify( problem.message || __( 'The link could not be revoked. Try again.', 'axle-review' ), 'error' ) );
			};
			const live = data.links.filter( ( link ) => 'revoked' !== link.status && 'expired' !== link.status );
			const name = revoking && 'all' !== revoking ? revoking.label || sprintf( /* translators: %d: link ID. */ __( 'Link %d', 'axle-review' ), revoking.id ) : '';

			body = el(
				Fragment,
				null,
				data.paused && el( Notice, { status: 'warning', isDismissible: false }, __( 'Review links are paused on this site. Nobody can open them right now.', 'axle-review' ) ),
				el( ChangesPanel, { postId, saving } ),
				el( ReviewState, {
					postId,
					refreshKey: stateKey,
					onAsked: ( result ) => {
						setCreated( result );
						setAgain( true );
						load();
					},
				} ),
				created && el( NewUrl, { result: created, again } ),
				data.links.length
					? el( 'ul', { className: 'axle-rv-links' }, data.links.map( ( link ) => el( LinkItem, { key: link.id, link, onRevoke: setRevoking } ) ) )
					: el( 'p', { className: 'axle-rv-muted' }, __( 'No review links yet. Create one to let someone without an account read this draft, leave notes on it and approve it.', 'axle-review' ) ),
				live.length > 1 && el( PanelRow, null, el( Button, { variant: 'secondary', isDestructive: true, onClick: () => setRevoking( 'all' ) }, __( 'Revoke all links', 'axle-review' ) ) ),
				revoking &&
					el( Confirm, {
						title: 'all' === revoking ? __( 'Revoke every link', 'axle-review' ) : __( 'Revoke this link', 'axle-review' ),
						message: 'all' === revoking ? __( 'Nobody can open the draft through any of its links any more. This cannot be undone.', 'axle-review' ) : sprintf( /* translators: %s: link label. */ __( 'Anyone who has "%s" can no longer open the draft. This cannot be undone.', 'axle-review' ), name ),
						label: 'all' === revoking ? __( 'Revoke all links', 'axle-review' ) : __( 'Revoke link', 'axle-review' ),
						onConfirm: revoke,
						onCancel: () => setRevoking( null ),
					} ),
				el( CreateForm, {
					postId,
					defaults: data.default,
					expiry: data.expiry,
					onCreated: ( result ) => {
						setAgain( false );
						setCreated( result );
						load();
					},
				} ),
				el( 'p', { className: 'axle-rv-share__all' }, el( 'a', { href: config.linksUrl }, __( 'All review links', 'axle-review' ) ) )
			);
		}

		return el( PluginDocumentSettingPanel, { name: 'axle-review-share', title: __( 'Share for review', 'axle-review' ), className: 'axle-rv-share' }, body );
	}

	/* Pre-publish: reviews that were asked for by a date and have no answer */

	function ReviewByPanel() {
		const postId = useSelect( ( store ) => store( 'core/editor' ).getCurrentPostId(), [] );
		const [ links, setLinks ] = useState( [] );
		const [ error, setError ] = useState( '' );

		useEffect( () => {
			if ( ! config.canShare ) {
				return;
			}
			apiFetch( { path: addQueryArgs( '/axle-review/v1/links', { post: postId } ) } )
				.then( ( result ) => setLinks( ( result && result.links ) || [] ) )
				.catch( () => setError( loadError( 'links' ) ) );
		}, [ postId ] );

		if ( error ) {
			return el( PluginPrePublishPanel, { title: __( 'Review links', 'axle-review' ), initialOpen: true, className: 'axle-rv-review-by-panel' }, el( Notice, { status: 'error', isDismissible: false }, error ) );
		}

		const waiting = links.filter( ( link ) => link.review_by_date && ! link.decision && 'revoked' !== link.status );
		if ( ! waiting.length ) {
			return null;
		}

		return el(
			PluginPrePublishPanel,
			{ title: __( 'Reviews not answered', 'axle-review' ), initialOpen: waiting.some( ( link ) => link.overdue ), className: 'axle-rv-review-by-panel' },
			el(
				'ul',
				{ className: 'axle-rv-review-by-list' },
				waiting.map( ( link ) =>
					el(
						'li',
						{ key: link.id },
						el( 'strong', null, link.label || sprintf( /* translators: %d: link ID. */ __( 'Link %d', 'axle-review' ), link.id ) ),
						': ',
						[
							link.overdue ? sprintf( /* translators: %s: a date. */ __( 'overdue, review by %s', 'axle-review' ), link.review_by_date ) : sprintf( /* translators: %s: a date. */ __( 'review by %s', 'axle-review' ), link.review_by_date ),
							link.last_opened_at ? __( 'opened, no answer yet', 'axle-review' ) : __( 'never opened', 'axle-review' ),
						].join( ', ' )
					)
				)
			)
		);
	}

	/* Pre-publish: open notes */

	function gateWords( notes, approvals ) {
		if ( notes && approvals ) {
			return {
				title: __( 'Open notes and approvals', 'axle-review' ),
				chosen: __( 'You chose to publish with open notes and without enough approvals.', 'axle-review' ),
				reason: __( 'Reason to publish with open notes and without enough approvals', 'axle-review' ),
				publish: __( 'Publish anyway', 'axle-review' ),
			};
		}
		if ( notes ) {
			return {
				title: __( 'Open notes', 'axle-review' ),
				chosen: __( 'You chose to publish with open notes.', 'axle-review' ),
				reason: __( 'Reason to publish with open notes', 'axle-review' ),
				publish: __( 'Publish with open notes', 'axle-review' ),
			};
		}
		if ( approvals ) {
			return {
				title: __( 'Approvals', 'axle-review' ),
				chosen: __( 'You chose to publish without enough approvals.', 'axle-review' ),
				reason: __( 'Reason to publish without enough approvals', 'axle-review' ),
				publish: __( 'Publish without enough approvals', 'axle-review' ),
			};
		}
		return {
			title: __( 'Launch', 'axle-review' ),
			chosen: __( 'You chose to publish before the whole launch is approved.', 'axle-review' ),
			reason: __( 'Reason to publish before the whole launch is approved', 'axle-review' ),
			publish: __( 'Publish before the launch', 'axle-review' ),
		};
	}

	function GatePanel() {
		const postId = useSelect( ( store ) => store( 'core/editor' ).getCurrentPostId(), [] );
		const [ data, setData ] = useState( null );
		const [ reason, setReason ] = useState( '' );
		const [ message, setMessage ] = useState( '' );
		const [ busy, setBusy ] = useState( false );

		// The server holds a blocked publish back and the editor shows its reason, so a failed read
		// stays quiet here. Read again after an override: if that fails, the panel keeps what it shows.
		const load = useCallback( () => {
			apiFetch( { path: addQueryArgs( '/axle-review/v1/gate', { post: postId } ) } )
				.then( setData )
				.catch( () => {} );
		}, [ postId ] );
		useEffect( load, [ load ] );

		if ( ! data || ! data.blocks ) {
			return null;
		}

		// Notes and approvals can both be missing, or neither when only a launch holds the post back.
		const words = gateWords( data.notes.length > 0, !! data.approvals );

		const override = () => {
			setBusy( true );
			apiFetch( { path: '/axle-review/v1/gate/override', method: 'POST', data: { post: postId, reason } } )
				.then( () => {
					setBusy( false );
					setMessage( data.notes.length ? __( 'You can publish now. Your reason was added to each open note.', 'axle-review' ) : __( 'You can publish now. Your reason was added to the post as a note.', 'axle-review' ) );
					load();
				} )
				.catch( ( problem ) => {
					setBusy( false );
					setMessage( problem.message );
				} );
		};

		let summary = data.message;
		if ( data.override ) {
			summary = words.chosen;
		}

		return el(
			PluginPrePublishPanel,
			{ title: words.title, initialOpen: true, className: 'axle-rv-gate-panel' },
			el( Notice, { status: data.override ? 'info' : 'warning', isDismissible: false }, summary ),
			el(
				'ul',
				{ className: 'axle-rv-gate-notes' },
				data.notes.map( ( note ) =>
					el(
						'li',
						{ key: note.id },
						el( 'strong', null, note.guest ? sprintf( /* translators: %s: reviewer name. */ __( 'Guest: %s', 'axle-review' ), note.author ) : note.author ),
						': ',
						note.text.slice( 0, 140 ),
						' ',
						note.path ? el( Button, { variant: 'link', onClick: () => showNote( note.id ) }, __( 'Show', 'axle-review' ) ) : el( 'a', { href: addQueryArgs( config.inboxUrl, { post_id: postId } ) }, __( 'Open in Notes', 'axle-review' ) )
					)
				)
			),
			config.canOverride &&
				! data.override &&
				el(
					'div',
					{ className: 'axle-rv-override' },
					el( TextareaControl, { label: words.reason, value: reason, onChange: setReason, __nextHasNoMarginBottom: true } ),
					el( Button, { variant: 'secondary', isDestructive: true, onClick: override, disabled: busy || ! reason.trim(), isBusy: busy }, words.publish )
				),
			message && el( 'p', { role: 'status' }, message )
		);
	}

	/* Pre-publish: publish when approved */

	function PublishWhenPanel() {
		const { postId, status } = useSelect( ( store ) => ( { postId: store( 'core/editor' ).getCurrentPostId(), status: store( 'core/editor' ).getEditedPostAttribute( 'status' ) } ), [] );
		const [ armed, setArmed ] = useState( null );
		const [ at, setAt ] = useState( '' );
		const [ message, setMessage ] = useState( '' );
		const [ busy, setBusy ] = useState( false );
		const path = addQueryArgs( '/axle-review/v1/publish-when-approved', { post: postId } );

		useEffect( () => {
			apiFetch( { path } )
				.then( setArmed )
				.catch( () => setArmed( null ) );
		}, [ path ] );

		if ( ! armed || ( 'draft' !== status && 'pending' !== status ) ) {
			return null;
		}

		const send = ( method, data ) => {
			setBusy( true );
			setMessage( '' );
			apiFetch( { path, method, data } )
				.then( ( result ) => {
					setBusy( false );
					setArmed( result );
					setMessage( result.armed ? __( 'Set. It goes live at that time if it is approved and has no open notes. If not, it stays a draft and you get an email.', 'axle-review' ) : __( 'Cancelled.', 'axle-review' ) );
				} )
				.catch( ( problem ) => {
					setBusy( false );
					setMessage( problem.message );
				} );
		};

		return el(
			PluginPrePublishPanel,
			{ title: __( 'Publish when approved', 'axle-review' ), initialOpen: armed.armed, className: 'axle-rv-publish-when' },
			armed.armed
				? el( 'p', null, sprintf( /* translators: %s: a date and time. */ __( 'Set to go live at %s, if it is approved by then.', 'axle-review' ), new Date( armed.at ).toLocaleString() ) )
				: el( 'p', null, __( 'Pick a time. The post goes live then, but only if the same checks as a manual publish pass.', 'axle-review' ) ),
			! armed.armed && el( 'label', { htmlFor: 'axle-rv-publish-at' }, __( 'Go live at', 'axle-review' ) ),
			! armed.armed && el( 'input', { type: 'datetime-local', id: 'axle-rv-publish-at', value: at, onChange: ( event ) => setAt( event.target.value ) } ),
			armed.armed
				? el( Button, { variant: 'secondary', onClick: () => send( 'DELETE' ), disabled: busy, isBusy: busy }, __( 'Cancel', 'axle-review' ) )
				: el( Button, { variant: 'secondary', onClick: () => send( 'POST', { post: postId, at } ), disabled: busy || ! at, isBusy: busy }, __( 'Publish when approved', 'axle-review' ) ),
			message && el( 'p', { role: 'status' }, message )
		);
	}

	function Root() {
		return el( Fragment, null, PluginDocumentSettingPanel && el( SharePanel ), PluginPrePublishPanel && el( GatePanel ), PluginPrePublishPanel && el( ReviewByPanel ), PluginPrePublishPanel && el( PublishWhenPanel ) );
	}

	registerPlugin( 'axle-review', { render: Root, icon: null } );

	/* Start the watcher, and open ?axle_rv_note= once the blocks are in. */
	const wanted = new URLSearchParams( window.location.search ).get( 'axle_rv_note' );
	let tries = 0;
	const opener = window.setInterval( () => {
		tries++;
		if ( ! wanted || showNote( wanted ) || tries > 40 ) {
			window.clearInterval( opener );
		}
	}, 500 );

	// One check after load, then again only while the post has a live link and the tab is visible.
	window.setTimeout( attachPending, 1500 );
	window.setInterval( () => {
		if ( window.axleReviewEditor.live && 'hidden' !== document.visibilityState ) {
			attachPending();
		}
	}, Math.max( 5, Number( config.poll ) || 20 ) * 1000 );
	document.addEventListener( 'visibilitychange', () => {
		if ( window.axleReviewEditor.live && 'visible' === document.visibilityState ) {
			attachPending();
		}
	} );
	window.axleReviewEditor.attachPending = attachPending;
} )( window.wp, window.axleReviewEditor );
