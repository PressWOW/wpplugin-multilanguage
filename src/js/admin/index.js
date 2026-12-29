import { __ } from '@wordpress/i18n';

const $ = ( r, s ) => r.querySelector( s );
const $$ = ( r, s ) => [ ...r.querySelectorAll( s ) ];
const CTRLS = 'input, textarea, select, button';
const esc = ( v ) =>
	globalThis.CSS?.escape?.( v ) ?? v.replace( /[^a-zA-Z0-9_-]/g, '' );
const isLang = ( l ) => /^[a-z]{2}$/.test( l );
const mkEl = ( doc, tag, props ) =>
	Object.assign( doc.createElement( tag ), props );

const setHidden = ( el, hide ) => {
	el.hidden = hide;
	$$( el, CTRLS ).forEach(
		( i ) =>
			( i.disabled = hide || i.dataset.pwmlangOriginallyDisabled === '1' )
	);
};

const postLang = ( id, root ) =>
	$( root, `#inline_${ id } .pwmlang_post_language` )?.textContent?.trim() ||
	[ ...( $( root, `#post-${ id }` )?.classList || [] ) ]
		.find( ( n ) => n.startsWith( 'pwmlang-language-' ) )
		?.slice( 17 ) ||
	'';

const markTax = ( cfg, root ) => {
	const mark = ( el, tax ) => {
		if ( ! el ) {
			return;
		}
		el.dataset.pwmlangLinkedTaxonomy = tax;
		$$( el, CTRLS ).forEach(
			( i ) =>
				( i.dataset.pwmlangOriginallyDisabled ??= i.disabled
					? '1'
					: '0' )
		);
	};
	( cfg.linkedTaxonomies || [] ).forEach( ( tax ) => {
		const s = esc( tax );
		$$( root, `.inline-edit-categories ul.${ s }-checklist` ).forEach(
			( el ) => mark( el, tax )
		);
		$$( root, `textarea[data-wp-taxonomy="${ s }"]` ).forEach( ( i ) =>
			mark( i.closest( '.inline-edit-tags-wrap' ), tax )
		);
	} );
};

const applyScope = ( ed, cfg, lang, msg ) => {
	if ( ! ed ) {
		return;
	}
	markTax( cfg, ed );
	$$( ed, '[data-pwmlang-inline-edit-status]' ).forEach( ( n ) =>
		n.remove()
	);
	const ctrls = $$( ed, '[data-pwmlang-linked-taxonomy]' );
	ctrls.forEach( ( ctrl ) => {
		setHidden( ctrl, ! lang );
		if ( lang ) {
			$$( ctrl, '[data-pwmlang-language]' ).forEach( ( item ) =>
				setHidden( item, item.dataset.pwmlangLanguage !== lang )
			);
		}
	} );
	if ( ! lang && ctrls.length ) {
		const p = mkEl( ed.ownerDocument, 'p', {
			className: 'notice notice-warning pwmlang-inline-edit-status',
			textContent: msg,
		} );
		p.dataset.pwmlangInlineEditStatus = '1';
		p.setAttribute( 'role', 'status' );
		ctrls[ 0 ].before( p );
	}
};

const unknownMsg = ( cfg ) =>
	cfg.unknownLanguageMessage ||
	__(
		'Taxonomy changes are unavailable because the post language could not be determined.',
		'presswow-multilanguage'
	);

export function initListTables( root = document ) {
	$$( root, '.wp-list-table' ).forEach( ( table ) => {
		if (
			! $( table, '[class*="column-pwmlang_"]' ) ||
			table.parentElement?.classList.contains( 'pwmlang-list-table-wrap' )
		) {
			return;
		}
		const wrap = mkEl( table.ownerDocument, 'div', {
			className: 'pwmlang-list-table-wrap',
			tabIndex: 0,
		} );
		wrap.setAttribute(
			'aria-label',
			__(
				'Scrollable multilingual content list',
				'presswow-multilanguage'
			)
		);
		table.before( wrap );
		wrap.append( table );
	} );
}

export function scopeQuickEditTaxonomies( postId, cfg, root = document ) {
	const l = postLang( postId, root );
	applyScope(
		$( root, `#edit-${ postId }` ),
		cfg,
		isLang( l ) ? l : '',
		unknownMsg( cfg )
	);
}

export function scopeBulkEditTaxonomies( cfg, root = document ) {
	const langs = $$(
		root,
		'#the-list .check-column input[type="checkbox"]:checked'
	).map( ( i ) => postLang( i.value, root ) );
	const ok = langs.length > 0 && langs.every( isLang );
	const mixed =
		cfg.mixedLanguageMessage ||
		__(
			'Taxonomy changes are unavailable when selected posts use different languages.',
			'presswow-multilanguage'
		);
	applyScope(
		$( root, '#bulk-edit' ),
		cfg,
		ok && new Set( langs ).size === 1 ? langs[ 0 ] : '',
		ok ? mixed : unknownMsg( cfg )
	);
}

export function filterQuickEditParentOptions( postId, root = document ) {
	const l = postLang( postId, root );
	const sel = l && $( root, `#edit-${ postId } select[name="post_parent"]` );
	if ( ! sel ) {
		return;
	}
	[ ...sel.options ].forEach( ( o ) => {
		if (
			! [ '0', '-1' ].includes( o.value ) &&
			o.dataset.pwmlangLanguage !== l
		) {
			o.remove();
		}
	} );
}

export function initNativeInlineEditTaxonomies(
	cfg,
	root = document,
	win = window
) {
	const ie = win.inlineEditPost;
	if ( ! ie || ie.pwmlangTaxonomiesInitialized ) {
		return;
	}
	markTax( cfg, root );
	const hook = ( key, after ) => {
		const orig = ie[ key ];
		ie[ key ] = function ( item ) {
			const res = orig.apply( this, arguments );
			after( item );
			return res;
		};
	};
	hook( 'edit', ( item ) => {
		const id =
			typeof item === 'object' ? ie.getId?.( item ) : String( item );
		scopeQuickEditTaxonomies( id, cfg, root );
		filterQuickEditParentOptions( id, root );
	} );
	hook( 'setBulk', () => scopeBulkEditTaxonomies( cfg, root ) );
	root.addEventListener( 'click', ( e ) => {
		if ( e.target.closest?.( '#bulk-edit .ntdelbutton' ) ) {
			scopeBulkEditTaxonomies( cfg, root );
		}
	} );
	ie.pwmlangTaxonomiesInitialized = true;
}

const appendId = ( body, id ) => {
	if ( typeof body === 'string' ) {
		return /(?:^|&)action=find_posts(?:&|$)/.test( body ) &&
			! /(?:^|&)pwmlang_attachment_id=/.test( body )
			? `${ body }&pwmlang_attachment_id=${ encodeURIComponent( id ) }`
			: body;
	}
	if (
		( body instanceof URLSearchParams || body instanceof FormData ) &&
		body.get( 'action' ) === 'find_posts' &&
		! body.has( 'pwmlang_attachment_id' )
	) {
		body.append( 'pwmlang_attachment_id', String( id ) );
	}
	return body;
};

export function initAttachmentParentSearch( root = document, win = window ) {
	const Xhr = win?.XMLHttpRequest;
	if ( typeof Xhr?.prototype?.send !== 'function' ) {
		return;
	}
	if ( ! Xhr.prototype.pwmlangSendPatched ) {
		const send = Xhr.prototype.send;
		Xhr.prototype.send = function ( body ) {
			const el = $( Xhr.prototype.pwmlangRoot || root, '#affected' );
			const id = Number.parseInt( el?.value ?? '', 10 );
			return send.call(
				this,
				el?.name === 'media[]' && id > 0 ? appendId( body, id ) : body
			);
		};
		Xhr.prototype.pwmlangSendPatched = true;
	}
	Xhr.prototype.pwmlangRoot = root;
}

export function initQuickEditParentFilter( root = document ) {
	const list = $( root, '#the-list' );
	if ( ! list || list.dataset.pwmlangParentFilter ) {
		return;
	}
	list.dataset.pwmlangParentFilter = 'true';
	list.addEventListener( 'click', ( e ) => {
		const row = e.target
			.closest?.( '.editinline' )
			?.closest( 'tr[id^="post-"]' );
		const id = Number.parseInt( row?.id.slice( 5 ) || '', 10 );
		if ( id > 0 ) {
			queueMicrotask( () => filterQuickEditParentOptions( id, root ) );
		}
	} );
}

export function initAdminList( root = document, win = window ) {
	initListTables( root );
	if ( win.pwmlangAdminList ) {
		initNativeInlineEditTaxonomies( win.pwmlangAdminList, root, win );
	}
	if ( ! win.inlineEditPost?.pwmlangTaxonomiesInitialized ) {
		initQuickEditParentFilter( root );
	}
	if ( $( root, '#affected' ) ) {
		initAttachmentParentSearch( root, win );
	}
}

if ( typeof document !== 'undefined' && typeof window !== 'undefined' ) {
	const start = () => initAdminList( document, window );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}
