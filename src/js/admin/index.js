import { __ } from '@wordpress/i18n';

/**
 * Make wide multilingual list tables keyboard-scrollable and named.
 *
 * @param {Document|HTMLElement} root DOM root.
 */
export function initListTables( root = document ) {
	root.querySelectorAll( '.wp-list-table' ).forEach( ( table ) => {
		if (
			! table.querySelector( '[class*="column-pwmlang_"]' ) ||
			table.parentElement?.classList.contains( 'pwmlang-list-table-wrap' )
		) {
			return;
		}
		const wrapper = table.ownerDocument.createElement( 'div' );
		wrapper.className = 'pwmlang-list-table-wrap';
		wrapper.tabIndex = 0;
		wrapper.setAttribute(
			'aria-label',
			__(
				'Scrollable multilingual content list',
				'presswow-multilanguage'
			)
		);
		table.before( wrapper );
		wrapper.append( table );
	} );
}

function validLanguage( language ) {
	return /^[a-z]{2}$/.test( language );
}

function taxonomySelector( taxonomy ) {
	if (
		typeof globalThis.CSS !== 'undefined' &&
		typeof globalThis.CSS.escape === 'function'
	) {
		return globalThis.CSS.escape( taxonomy );
	}

	return taxonomy.replace( /[^a-zA-Z0-9_-]/g, '' );
}

function rememberDisabledState( control ) {
	control
		.querySelectorAll( 'input, textarea, select, button' )
		.forEach( ( input ) => {
			if ( input.dataset.pwmlangOriginallyDisabled === undefined ) {
				input.dataset.pwmlangOriginallyDisabled = input.disabled
					? '1'
					: '0';
			}
		} );
}

function markLinkedTaxonomyControls( config, root ) {
	( config.linkedTaxonomies || [] ).forEach( ( taxonomy ) => {
		const escaped = taxonomySelector( taxonomy );
		root.querySelectorAll(
			`.inline-edit-categories ul.${ escaped }-checklist`
		).forEach( ( control ) => {
			control.dataset.pwmlangLinkedTaxonomy = taxonomy;
			rememberDisabledState( control );
		} );
		root.querySelectorAll(
			`textarea[data-wp-taxonomy="${ escaped }"]`
		).forEach( ( input ) => {
			const control = input.closest( '.inline-edit-tags-wrap' );
			if ( control ) {
				control.dataset.pwmlangLinkedTaxonomy = taxonomy;
				rememberDisabledState( control );
			}
		} );
	} );
}

function restoreInputState( control ) {
	control
		.querySelectorAll( 'input, textarea, select, button' )
		.forEach( ( input ) => {
			input.disabled = input.dataset.pwmlangOriginallyDisabled === '1';
		} );
}

function removeStatus( editor ) {
	editor
		.querySelectorAll( '[data-pwmlang-inline-edit-status]' )
		.forEach( ( status ) => status.remove() );
}

function showUnavailable( editor, message ) {
	removeStatus( editor );
	const controls = editor.querySelectorAll(
		'[data-pwmlang-linked-taxonomy]'
	);
	controls.forEach( ( control ) => {
		control.hidden = true;
		control
			.querySelectorAll( 'input, textarea, select, button' )
			.forEach( ( input ) => {
				input.disabled = true;
			} );
	} );
	if ( ! controls.length ) {
		return;
	}
	const status = editor.ownerDocument.createElement( 'p' );
	status.className = 'notice notice-warning pwmlang-inline-edit-status';
	status.dataset.pwmlangInlineEditStatus = '1';
	status.setAttribute( 'role', 'status' );
	status.textContent = message;
	controls[ 0 ].before( status );
}

function showLanguage( editor, language ) {
	removeStatus( editor );
	editor
		.querySelectorAll( '[data-pwmlang-linked-taxonomy]' )
		.forEach( ( control ) => {
			control.hidden = false;
			restoreInputState( control );
			control
				.querySelectorAll( '[data-pwmlang-language]' )
				.forEach( ( item ) => {
					const visible = item.dataset.pwmlangLanguage === language;
					item.hidden = ! visible;
					item.querySelectorAll(
						'input, textarea, select, button'
					).forEach( ( input ) => {
						input.disabled =
							! visible ||
							input.dataset.pwmlangOriginallyDisabled === '1';
					} );
				} );
		} );
}

function postLanguage( postId, root ) {
	return (
		root.querySelector( `#inline_${ postId } .pwmlang_post_language` )
			?.textContent || ''
	).trim();
}

export function scopeQuickEditTaxonomies( postId, config, root = document ) {
	const editor = root.querySelector( `#edit-${ postId }` );
	if ( ! editor ) {
		return;
	}
	markLinkedTaxonomyControls( config, editor );
	const language = postLanguage( postId, root );
	if ( ! validLanguage( language ) ) {
		showUnavailable( editor, config.unknownLanguageMessage );
		return;
	}
	showLanguage( editor, language );
}

export function scopeBulkEditTaxonomies( config, root = document ) {
	const editor = root.querySelector( '#bulk-edit' );
	if ( ! editor ) {
		return;
	}
	markLinkedTaxonomyControls( config, editor );
	const ids = Array.from(
		root.querySelectorAll(
			'#the-list .check-column input[type="checkbox"]:checked'
		)
	).map( ( input ) => input.value );
	const languages = ids.map( ( id ) => postLanguage( id, root ) );
	if (
		! languages.length ||
		languages.some( ( language ) => ! validLanguage( language ) )
	) {
		showUnavailable( editor, config.unknownLanguageMessage );
		return;
	}
	const shared = new Set( languages );
	if ( shared.size !== 1 ) {
		showUnavailable( editor, config.mixedLanguageMessage );
		return;
	}
	showLanguage( editor, languages[ 0 ] );
}

export function initNativeInlineEditTaxonomies(
	config,
	root = document,
	browserWindow = window
) {
	const inlineEdit = browserWindow.inlineEditPost;
	if ( ! inlineEdit || inlineEdit.pwmlangTaxonomiesInitialized ) {
		return;
	}
	markLinkedTaxonomyControls( config, root );
	const originalEdit = inlineEdit.edit;
	const originalBulk = inlineEdit.setBulk;
	inlineEdit.edit = function ( item ) {
		const postId =
			typeof item === 'object'
				? inlineEdit.getId?.( item )
				: String( item );
		const result = originalEdit.apply( this, arguments );
		scopeQuickEditTaxonomies( postId, config, root );
		return result;
	};
	inlineEdit.setBulk = function () {
		const result = originalBulk.apply( this, arguments );
		scopeBulkEditTaxonomies( config, root );
		return result;
	};
	root.addEventListener( 'click', ( event ) => {
		if ( event.target.closest?.( '#bulk-edit .ntdelbutton' ) ) {
			scopeBulkEditTaxonomies( config, root );
		}
	} );
	inlineEdit.pwmlangTaxonomiesInitialized = true;
}

/**
 * Remove parent candidates outside the clicked page's stored language.
 *
 * @param {number}               postId Edited post ID.
 * @param {Document|HTMLElement} root   DOM root.
 */
export function filterQuickEditParentOptions( postId, root = document ) {
	const row = root.querySelector( `#post-${ postId }` );
	const editor = root.querySelector( `#edit-${ postId }` );
	const languageClass = [ ...( row?.classList || [] ) ].find( ( name ) =>
		name.startsWith( 'pwmlang-language-' )
	);
	const language = languageClass?.slice( 'pwmlang-language-'.length );
	const parent = editor?.querySelector( 'select[name="post_parent"]' );
	if ( ! language || ! parent ) {
		return;
	}
	[ ...parent.options ].forEach( ( option ) => {
		if ( [ '0', '-1' ].includes( option.value ) ) {
			return;
		}
		if ( option.dataset.pwmlangLanguage !== language ) {
			option.remove();
		}
	} );
}

/**
 * Add the attachment selected by core's native media-list action to find-posts.
 *
 * WordPress stores the ID in #affected but does not include it in the AJAX
 * request, so the server otherwise cannot derive the attachment language.
 *
 * @param {Document|HTMLElement}            root   DOM root.
 * @param {(...args: unknown[]) => unknown} jquery WordPress's jQuery instance.
 */
export function initAttachmentParentSearch(
	root = document,
	jquery = window.jQuery
) {
	if ( typeof jquery?.ajaxPrefilter !== 'function' ) {
		return;
	}
	jquery.ajaxPrefilter( ( options, originalOptions ) => {
		if ( originalOptions?.data?.action !== 'find_posts' ) {
			return;
		}
		const affected = root.querySelector( '#affected' );
		const attachmentId = Number.parseInt( affected?.value ?? '', 10 );
		if ( affected?.name !== 'media[]' || attachmentId < 1 ) {
			return;
		}

		const parameter = `pwmlang_attachment_id=${ encodeURIComponent(
			attachmentId
		) }`;
		if ( typeof options.data === 'string' ) {
			options.data += `${ options.data ? '&' : '' }${ parameter }`;
		} else if ( options.data && typeof options.data === 'object' ) {
			options.data.pwmlang_attachment_id = attachmentId;
		}
	} );
}

/**
 * Scope WordPress's cloned Quick Edit parent dropdown to the clicked row.
 *
 * @param {Document|HTMLElement} root DOM root.
 */
export function initQuickEditParentFilter( root = document ) {
	const list = root.querySelector( '#the-list' );
	if ( ! list || 'true' === list.dataset.pwmlangParentFilter ) {
		return;
	}
	list.dataset.pwmlangParentFilter = 'true';
	list.addEventListener( 'click', ( event ) => {
		const trigger = event.target.closest?.( '.editinline' );
		const row = trigger?.closest( 'tr[id^="post-"]' );
		const postId = Number.parseInt( row?.id.slice( 5 ) || '', 10 );
		if ( Number.isInteger( postId ) && 0 < postId ) {
			queueMicrotask( () =>
				filterQuickEditParentOptions( postId, root )
			);
		}
	} );
}

export function initAdminList( root = document, browserWindow = window ) {
	initListTables( root );
	initQuickEditParentFilter( root );
	initAttachmentParentSearch( root, browserWindow.jQuery );
	if ( browserWindow.pwmlangAdminList ) {
		initNativeInlineEditTaxonomies(
			browserWindow.pwmlangAdminList,
			root,
			browserWindow
		);
	}
}

function initialize() {
	initAdminList( document, window );
}

if ( typeof document !== 'undefined' && typeof window !== 'undefined' ) {
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initialize );
	} else {
		initialize();
	}
}
