/**
 * Admin list inline-edit scoping and vanilla XHR attachment search tests.
 */

import * as admin from '../../src/js/admin';
import { $ } from './helpers/wp-mocks';

jest.mock( '@wordpress/i18n', () => require( './helpers/wp-mocks' ).i18n() );

const cfg = {
	linkedTaxonomies: [ 'category', 'post_tag' ],
	mixedLanguageMessage: 'Mixed languages',
	unknownLanguageMessage: 'Unknown language',
};
const taxFields =
	'<fieldset data-pwmlang-linked-taxonomy="category"><ul><li data-pwmlang-language="en"><input type="checkbox" name="tax_input[category][]"></li><li data-pwmlang-language="de"><input type="checkbox" name="tax_input[category][]"></li></ul></fieldset><div data-pwmlang-linked-taxonomy="post_tag"><textarea name="tax_input[post_tag]"></textarea></div>';
const qs = 'ps=parent&action=find_posts';
const renderInline = ( l1 = 'de', l2 = 'de', cell = 'th', check = false ) => {
	document.body.innerHTML = `<table class="wp-list-table"><tbody id="the-list"><tr id="post-11"><${ cell } class="check-column"><input id="cb-select-11" type="checkbox" value="11"></${ cell }></tr><tr id="post-12"><${ cell } class="check-column"><input id="cb-select-12" type="checkbox" value="12"></${ cell }></tr></tbody></table><div id="inline_11"><div class="pwmlang_post_language">${ l1 }</div></div><div id="inline_12"><div class="pwmlang_post_language">${ l2 }</div></div><div id="edit-11">${ taxFields }</div><div id="bulk-edit"><button type="button" class="ntdelbutton">Remove</button>${ taxFields }</div>`;
	if ( check ) {
		$( '#cb-select-11' ).checked = $( '#cb-select-12' ).checked = true;
	}
};
const taxState = ( s ) => [
	$( `${ s } [data-pwmlang-language="de"]` ).hidden,
	$( `${ s } [data-pwmlang-language="en"]` ).hidden,
	$( `${ s } textarea` ).disabled,
	$( `${ s } [role="status"]` )?.textContent ?? null,
];
const fakeXhr = () => {
	const sent = [];
	function XHR() {}
	XHR.prototype.send = ( b ) => sent.push( b );
	const win = { XMLHttpRequest: XHR };
	return { win, sent, send: ( b ) => new XHR().send( b ) };
};

afterEach( () => delete window.inlineEditPost );

test( 'Quick Edit removes non-matching page parents directly and via delegated click', async () => {
	document.body.innerHTML =
		'<table><tbody id="the-list"><tr id="post-7" class="pwmlang-language-de"><td><button class="editinline">Edit</button></td></tr></tbody></table><div id="edit-7"><select name="post_parent"><option value="0">Main</option><option value="11" data-pwmlang-language="de">DE</option><option value="12" data-pwmlang-language="en">EN</option></select></div>';
	admin.filterQuickEditParentOptions( 7 );
	const sel = $( '#edit-7 select' );
	const vals = () => [ ...sel.options ].map( ( o ) => o.value );
	expect( vals() ).toEqual( [ '0', '11' ] );
	sel.insertAdjacentHTML(
		'beforeend',
		'<option value="13" data-pwmlang-language="fr">FR</option>'
	);
	admin.initQuickEditParentFilter();
	$( '.editinline' ).click();
	await Promise.resolve();
	expect( sel.options ).toHaveLength( 2 );
} );

test( 'Quick Edit scopes taxonomies to post language and fails closed on invalid metadata', () => {
	renderInline();
	admin.scopeQuickEditTaxonomies( 11, cfg, document );
	expect( taxState( '#edit-11' ) ).toEqual( [ false, true, false, null ] );
	renderInline( '' );
	admin.scopeQuickEditTaxonomies( 11, cfg, document );
	expect( taxState( '#edit-11' ).slice( 2 ) ).toEqual( [
		true,
		cfg.unknownLanguageMessage,
	] );
} );

test( 'Bulk Edit scopes shared td.check-column selections and recalculates mixed/invalid states', () => {
	const bulk = '#bulk-edit';
	const ok = [ false, true, false, null ];
	renderInline( 'de', 'de', 'td', true );
	admin.scopeBulkEditTaxonomies( cfg, document );
	expect( taxState( bulk ) ).toEqual( ok );
	renderInline( 'en', 'de', 'th', true );
	const fn = jest.fn;
	window.inlineEditPost = { edit: fn(), setBulk: fn(), getId: fn() };
	admin.initNativeInlineEditTaxonomies( cfg, document, window );
	window.inlineEditPost.setBulk();
	const mixed = [ true, cfg.mixedLanguageMessage ];
	expect( taxState( bulk ).slice( 2 ) ).toEqual( mixed );
	$( '#cb-select-11' ).checked = false;
	$( '#bulk-edit .ntdelbutton' ).click();
	expect( taxState( bulk ) ).toEqual( ok );
	renderInline( 'de', '', 'th', true );
	admin.scopeBulkEditTaxonomies( cfg, document );
	expect( taxState( bulk )[ 3 ] ).toBe( cfg.unknownLanguageMessage );
} );

test( 'XHR attachment search appends ID once across string, URLSearchParams, and FormData', () => {
	const key = 'pwmlang_attachment_id';
	document.body.innerHTML = '<input id="affected" name="media[]" value="42">';
	const { win, sent, send } = fakeXhr();
	admin.initAttachmentParentSearch( document, win );
	admin.initAttachmentParentSearch( document, win );
	const params = new URLSearchParams( qs );
	const fd = new FormData();
	fd.append( 'action', 'find_posts' );
	[ qs, `${ qs }&${ key }=99`, params, fd ].forEach( send );
	const pair = [ `${ qs }&${ key }=42`, `${ qs }&${ key }=99` ];
	expect( sent.slice( 0, 2 ) ).toEqual( pair );
	expect( [ params.get( key ), fd.get( key ) ] ).toEqual( [ '42', '42' ] );
} );

test( 'XHR attachment search leaves unrelated requests and non-media consumers untouched', () => {
	document.body.innerHTML = '<input id="affected" name="post[]" value="42">';
	const { win, sent, send } = fakeXhr();
	admin.initAttachmentParentSearch( document, win );
	send( qs );
	$( '#affected' ).name = 'media[]';
	send( 'action=heartbeat' );
	expect( sent ).toEqual( [ qs, 'action=heartbeat' ] );
} );
