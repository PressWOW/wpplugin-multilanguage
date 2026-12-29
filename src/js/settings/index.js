import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

const $ = ( r, s ) => r.querySelector( s );
const $$ = ( r, s ) => [ ...r.querySelectorAll( s ) ];
const NOTICES = [ 'notice-success', 'notice-error', 'notice-info' ];
const STATUS_CLASS = { error: 'notice-error', saved: 'notice-success' };
const FIELDS = [ 'code', 'locale', 'name', 'native_name', 'direction', 'flag' ];

export function initLanguageOrdering( root = document, onUpdate = null ) {
	const table = $( root, '[data-pwmlang-language-order]' );
	const body = table?.tBodies?.[ 0 ];
	if ( ! table || ! body || table.dataset.pwmlangOrderingReady ) {
		return;
	}

	const doc = table.ownerDocument;
	const rows = () => $$( body, ':scope > tr[data-pwmlang-language-row]' );
	const codes = () => rows().map( ( r ) => r.dataset.pwmlangLanguageRow );

	const pairRows = ( list = rows() ) => {
		const eds = new Map(
			[ ...body.children ]
				.filter( ( r ) => r.dataset.pwmlangLanguageEditor )
				.map( ( r ) => [ r.dataset.pwmlangLanguageEditor, r ] )
		);
		body.append(
			...list.flatMap( ( r, i ) => {
				const ed = eds.get( r.dataset.pwmlangLanguageRow );
				const alt = i % 2 === 1;
				r.classList.toggle( 'alternate', alt );
				ed?.classList.toggle( 'alternate', alt );
				return ed ? [ r, ed ] : [ r ];
			} )
		);
	};

	const reorder = ( list, from, to ) => {
		list.splice( to, 0, list.splice( from, 1 )[ 0 ] );
		pairRows( list );
	};

	let confirmed = codes();
	const commit = () => {
		const next = codes();
		if ( next.join() === confirmed.join() ) {
			return;
		}
		if ( typeof onUpdate !== 'function' ) {
			confirmed = next;
			return;
		}
		Promise.resolve( onUpdate( next ) )
			.then( () => ( confirmed = next ) )
			.catch( () => {
				const map = new Map(
					rows().map( ( r ) => [ r.dataset.pwmlangLanguageRow, r ] )
				);
				pairRows(
					confirmed.map( ( c ) => map.get( c ) ).filter( Boolean )
				);
			} );
	};

	table.dataset.pwmlangOrderingReady = 'true';
	pairRows();

	body.addEventListener( 'pointerdown', ( e ) => {
		const h =
			e.button === 0 &&
			e.target.closest?.( '[data-pwmlang-drag-handle]' );
		const dragged = h && h.closest( 'tr[data-pwmlang-language-row]' );
		if ( ! dragged ) {
			return;
		}
		e.preventDefault();
		const toggleDrag = ( on ) => {
			dragged.classList.toggle( 'pwmlang-row--dragging', on );
			table.classList.toggle( 'pwmlang-languages--reordering', on );
		};
		toggleDrag( true );
		const ac = new AbortController();
		const opt = { signal: ac.signal };
		const onMove = ( { clientY: y } ) => {
			const list = rows();
			const from = list.indexOf( dragged );
			const to = list.findIndex( ( row, i ) => {
				const { top, height } = row.getBoundingClientRect();
				const mid = top + height / 2;
				return row !== dragged && ( from < i ? y >= mid : y <= mid );
			} );
			if ( to >= 0 ) {
				reorder( list, from, to );
			}
		};
		const onEnd = () => {
			ac.abort();
			toggleDrag( false );
			commit();
		};
		doc.addEventListener( 'pointermove', onMove, opt );
		doc.addEventListener( 'pointerup', onEnd, opt );
		doc.addEventListener( 'pointercancel', onEnd, opt );
	} );

	body.addEventListener( 'keydown', ( e ) => {
		const delta = { ArrowUp: -1, ArrowDown: 1 }[ e.key ];
		const h = delta && e.target.closest?.( '[data-pwmlang-drag-handle]' );
		const row = h?.closest( 'tr[data-pwmlang-language-row]' );
		const list = row ? rows() : [];
		const from = list.indexOf( row );
		const to = from + delta;
		if ( ! row || to < 0 || to >= list.length ) {
			return;
		}
		e.preventDefault();
		reorder( list, from, to );
		h.focus();
		commit();
	} );
}

function showStatus( status, state, msg ) {
	if ( ! status ) {
		return;
	}
	status.hidden = false;
	status.classList.remove( ...NOTICES );
	status.classList.add( STATUS_CLASS[ state ] || 'notice-info' );
	status.setAttribute( 'role', state === 'error' ? 'alert' : 'status' );
	( $( status, 'p' ) || status ).textContent = msg;
	if ( state === 'error' ) {
		status.focus();
	}
}

function syncDefaultUi( box, radios, code ) {
	radios.forEach(
		( c ) =>
			( c.defaultChecked = c.dataset.pwmlangDefaultLanguage === code )
	);
	const toggle = ( sel, key, match ) =>
		$$( box, sel ).forEach(
			( n ) => ( n.hidden = ( n.dataset[ key ] === code ) === match )
		);
	toggle( '[data-pwmlang-delete-language]', 'pwmlangDeleteLanguage', true );
	toggle(
		'[data-pwmlang-default-delete-note]',
		'pwmlangDefaultDeleteNote',
		false
	);
}

function updateRowDisplay( root, code, lang, targetCode ) {
	const row = $( root, `[data-pwmlang-language-row="${ code }"]` );
	if ( ! row ) {
		return;
	}
	const vals = {
		native: lang.native_name,
		meta: `${ lang.name } · ${ targetCode.toUpperCase() }`,
		locale: lang.locale,
	};
	Object.entries( vals ).forEach( ( [ k, v ] ) => {
		const el = $( row, `[data-pwmlang-language-${ k }]` );
		if ( el ) {
			el.textContent = v;
		}
	} );
}

function initLanguageMutations( root, closeEditor ) {
	const box = $( root, '[data-pwmlang-language-settings]' );
	const cfg =
		typeof window === 'undefined' ? {} : window.pwmlangSettings || {};
	if ( ! box || ! cfg.settingsPath || ! cfg.nonce ) {
		return;
	}

	const status = $( box, '[data-pwmlang-settings-status]' );
	const post = ( data ) =>
		apiFetch( {
			path: cfg.settingsPath,
			method: 'POST',
			headers: { 'X-WP-Nonce': cfg.nonce },
			data,
		} );

	let queue = Promise.resolve();
	const mutate = ( op, { controls = [], onSuccess, onError } = {} ) => {
		const setDis = ( d ) => controls.forEach( ( c ) => ( c.disabled = d ) );
		setDis( true );
		showStatus(
			status,
			'saving',
			cfg.savingMessage || __( 'Saving…', 'presswow-multilanguage' )
		);
		const cur = queue.then(
			typeof op === 'function' ? op : () => post( op )
		);
		queue = cur.catch( () => undefined );
		const fail =
			cfg.failedMessage ||
			__(
				'The language change could not be saved.',
				'presswow-multilanguage'
			);
		cur.then( ( res ) => {
			onSuccess?.( res );
			setDis( false );
			showStatus(
				status,
				'saved',
				cfg.savedMessage || __( 'Saved.', 'presswow-multilanguage' )
			);
		} ).catch( ( err ) => {
			onError?.( err );
			setDis( false );
			showStatus( status, 'error', err?.message || fail );
		} );
		return cur;
	};

	box.addEventListener( 'click', ( e ) => {
		const btn = e.target.closest?.( '[data-pwmlang-save-language]' );
		const code = btn?.dataset.pwmlangSaveLanguage;
		const ed =
			code && $( root, `[data-pwmlang-language-editor="${ code }"]` );
		if ( ! ed ) {
			return;
		}
		const val = ( k, s = '' ) =>
			$( ed, `[name="languages[${ code }][${ k }]"]${ s }` )?.value || '';
		const nextCode = val( 'code' );
		const lang = Object.fromEntries(
			FIELDS.slice( 1 ).map( ( k ) => [
				k,
				val( k, k === 'flag' ? ':checked' : '' ),
			] )
		);
		mutate(
			async () => {
				const res = await post( {
					action: 'update_language',
					code,
					language: lang,
				} );
				return nextCode !== code
					? post( {
							action: 'change_code',
							code,
							target_code: nextCode,
						} )
					: res;
			},
			{
				controls: [ btn ],
				onSuccess: () => {
					updateRowDisplay( root, code, lang, nextCode );
					closeEditor( code );
				},
			}
		);
	} );

	box.addEventListener(
		'change',
		( e ) => {
			const el = e.target;
			if ( el.matches?.( '[data-pwmlang-active-language]' ) ) {
				const active = el.checked;
				mutate(
					{
						action: 'activate_language',
						code: el.dataset.pwmlangActiveLanguage,
						active,
					},
					{
						controls: [ el ],
						onSuccess: () => ( el.defaultChecked = active ),
						onError: () => ( el.checked = el.defaultChecked ),
					}
				);
			} else if (
				el.matches?.( '[data-pwmlang-default-language]' ) &&
				el.checked
			) {
				const code = el.dataset.pwmlangDefaultLanguage;
				const radios = $$( box, '[data-pwmlang-default-language]' );
				mutate(
					{ action: 'set_default', code },
					{
						controls: radios,
						onSuccess: () => syncDefaultUi( box, radios, code ),
						onError: () =>
							radios.forEach(
								( c ) => ( c.checked = c.defaultChecked )
							),
					}
				);
			}
		},
		true
	);

	initLanguageOrdering( root, ( list ) =>
		mutate( { action: 'reorder_languages', codes: list } )
	);
}

function handleDeleteConfirm( e ) {
	const form = e.currentTarget;
	const rep = form.elements.namedItem( 'replacement' );
	const opt = rep?.options?.[ rep.selectedIndex ];
	if ( ! rep?.value || ! opt ) {
		return;
	}
	const tpl =
		window.pwmlangSettings?.deleteConfirmMessage ||
		/* translators: 1: Language being deleted. 2: Replacement language. */
		__(
			'Delete %1$s and move its content to %2$s? This cannot be undone after reassignment starts.',
			'presswow-multilanguage'
		);
	const msg = sprintf(
		tpl,
		form.dataset.pwmlangLanguageName || '',
		opt.textContent.trim()
	);
	// eslint-disable-next-line no-alert -- Approved native confirmation for destructive deletion.
	if ( ! window.confirm( msg ) ) {
		e.preventDefault();
	}
}

function handlePresetChange( e ) {
	const sel = e.currentTarget;
	const form = sel.closest( 'form' );
	if ( ! form ) {
		return;
	}
	if ( sel.value === 'custom' ) {
		const d = $( form, '[data-pwmlang-language-details]' );
		if ( d ) {
			d.open = true;
		}
		form.elements.namedItem( 'language[code]' )?.focus();
		return;
	}
	const raw = sel.options[ sel.selectedIndex ]?.dataset.language;
	if ( ! raw ) {
		return;
	}
	const lang = JSON.parse( raw );
	FIELDS.forEach( ( f ) => {
		const c = form.elements.namedItem( `language[${ f }]` );
		if ( c ) {
			c.value = lang[ f ] || '';
		}
	} );
}

export function initSettings( root = document ) {
	$$( root, '[data-pwmlang-tabs]' ).forEach( ( bar ) => {
		const tabs = $$( bar, '[role="tab"]' );
		bar.addEventListener( 'keydown', ( e ) => {
			const i = tabs.indexOf( e.target );
			const n = tabs.length;
			const next =
				i < 0
					? undefined
					: {
							ArrowRight: ( i + 1 ) % n,
							ArrowLeft: ( i - 1 + n ) % n,
							Home: 0,
							End: n - 1,
						}[ e.key ];
			if ( next === undefined ) {
				return;
			}
			e.preventDefault();
			tabs.forEach(
				( t, idx ) => ( t.tabIndex = idx === next ? 0 : -1 )
			);
			tabs[ next ].focus();
		} );
	} );

	const closers = new Map();
	$$( root, '[data-pwmlang-edit-language]' ).forEach( ( btn ) => {
		const code = btn.dataset.pwmlangEditLanguage;
		const ed = $( root, `#pwmlang-language-editor-${ code }` );
		if ( ! ed ) {
			return;
		}
		ed.hidden = true;
		const setOpen = ( open ) => {
			ed.hidden = ! open;
			btn.setAttribute( 'aria-expanded', String( open ) );
			( open ? $( ed, 'input, select, button' ) : btn )?.focus();
		};
		closers.set( code, () => setOpen( false ) );
		btn.addEventListener( 'click', () =>
			setOpen( btn.getAttribute( 'aria-expanded' ) !== 'true' )
		);
	} );

	initLanguageMutations( root, ( c ) => closers.get( c )?.() );
	if ( ! $( root, '[data-pwmlang-language-settings]' ) ) {
		initLanguageOrdering( root );
	}
	$$( root, '[data-pwmlang-confirm-language-deletion]' ).forEach( ( f ) =>
		f.addEventListener( 'submit', handleDeleteConfirm )
	);
	$$( root, '[data-pwmlang-language-preset]' ).forEach( ( s ) =>
		s.addEventListener( 'change', handlePresetChange )
	);

	const err = $( root, '[data-pwmlang-error]' );
	if ( err ) {
		err.setAttribute( 'role', 'alert' );
		err.focus();
		if ( typeof window !== 'undefined' ) {
			window.addEventListener( 'load', () => err.focus(), {
				once: true,
			} );
		}
	}
}

if ( typeof document !== 'undefined' ) {
	const start = () => initSettings( document );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}
