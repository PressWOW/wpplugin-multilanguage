/**
 * Multilingual settings progressive-enhancement tests.
 */

import { axe, toHaveNoViolations } from 'jest-axe';
import apiFetch from '@wordpress/api-fetch';
import { initListTables } from '../../src/js/admin';
import { initLanguageOrdering, initSettings } from '../../src/js/settings';
import * as h from './helpers/wp-mocks';

jest.mock( '@wordpress/api-fetch', () => require( './helpers/wp-mocks' ).af() );
jest.mock( '@wordpress/i18n', () => require( './helpers/wp-mocks' ).i18n() );

expect.extend( toHaveNoViolations );

const { $, $$ } = h;
const d = ( k, r = document ) => $( `[data-pwmlang-${ k }]`, r );
const row = ( c ) => d( `language-row="${ c }"` );
const def = ( c ) => d( `default-language="${ c }"` );
const status = () => d( 'settings-status' );
const role = ( el ) => el.getAttribute( 'role' );
const focused = () => document.activeElement;
const evOpts = { bubbles: true, cancelable: true };
const key = ( k ) =>
	new window.KeyboardEvent( 'keydown', { key: k, ...evOpts } );
const ptr = ( t, clientY = 0 ) =>
	Object.assign( new Event( t, evOpts ), { button: 0, clientY } );
const change = ( el, prop, val ) => {
	el[ prop ] = val;
	el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
};
const lastData = ( i = 0 ) => apiFetch.mock.calls[ i ][ 0 ].data;
const orderTable =
	'<table data-pwmlang-language-order><tbody><tr data-pwmlang-language-row="de"><td><button type="button" data-pwmlang-drag-handle>Move</button></td></tr><tr data-pwmlang-language-editor="de"><td>DE</td></tr><tr data-pwmlang-language-row="en"><td><button type="button" data-pwmlang-drag-handle>Move</button></td></tr><tr data-pwmlang-language-editor="en"><td>EN</td></tr></tbody></table>';
const orderOf = () =>
	[ ...$( 'tbody' ).children ].map(
		( r ) =>
			r.dataset.pwmlangLanguageRow ||
			`${ r.dataset.pwmlangLanguageEditor }-editor`
	);

beforeEach( () => {
	apiFetch.mockReset();
	window.pwmlangSettings = {
		nonce: 'rest-nonce',
		settingsPath: '/pwmlang/v1/settings',
		deleteConfirmMessage: 'Delete %1$s -> %2$s?',
	};
} );
afterEach( () => {
	delete window.pwmlangSettings;
	h.restoreConfirm();
} );

test( 'tabs use roving tabindex and server errors focus on init and load', () => {
	document.body.innerHTML =
		'<div data-pwmlang-settings><div data-pwmlang-tabs><a role="tab" tabindex="0" href="#1">1</a><a role="tab" tabindex="-1" href="#2">2</a><a role="tab" tabindex="-1" href="#3">3</a></div><div class="notice notice-error" data-pwmlang-error tabindex="-1">Invalid</div><button type="button">Other</button></div>';
	initSettings( document );
	const err = d( 'error' );
	expect( [ role( err ), focused() ] ).toEqual( [ 'alert', err ] );
	$( 'button' ).focus();
	window.dispatchEvent( new Event( 'load' ) );
	expect( focused() ).toBe( err );
	const tabs = $$( '[role="tab"]' );
	const moves = [
		[ 0, 'ArrowRight', 1 ],
		[ 1, 'End', 2 ],
		[ 2, 'Home', 0 ],
		[ 0, 'ArrowLeft', 2 ],
	];
	moves.forEach( ( [ from, k, to ] ) => {
		tabs[ from ].dispatchEvent( key( k ) );
		expect( focused() ).toBe( tabs[ to ] );
		const idx = tabs.map( ( _, i ) => ( i === to ? 0 : -1 ) );
		expect( tabs.map( ( t ) => t.tabIndex ) ).toEqual( idx );
	} );
} );

test( 'inline language editor toggles, manages focus, and saves via REST', async () => {
	document.body.innerHTML =
		'<div data-pwmlang-language-settings><div data-pwmlang-settings-status hidden><p></p></div><table><tbody><tr data-pwmlang-language-row="de"><td><strong data-pwmlang-language-native>Deutsch</strong><span data-pwmlang-language-meta>German · DE</span><code data-pwmlang-language-locale>de_DE</code></td></tr><tr id="pwmlang-language-editor-de" data-pwmlang-language-editor="de"><td><input name="languages[de][code]" value="de"><input name="languages[de][locale]" value="de_CH"><input name="languages[de][name]" value="Swiss German"><input name="languages[de][native_name]" value="Schweizerdeutsch"><select name="languages[de][direction]"><option value="ltr" selected>LTR</option></select><input type="radio" name="languages[de][flag]" value="ch" checked><button type="button" data-pwmlang-save-language="de">Done</button></td></tr></tbody></table><button type="button" data-pwmlang-edit-language="de" aria-expanded="false">Edit</button></div>';
	apiFetch.mockResolvedValue( { languages: [ { code: 'de' } ] } );
	initSettings( document );
	const edit = d( 'edit-language' );
	const ed = $( '#pwmlang-language-editor-de' );
	expect( ed.hidden ).toBe( true );
	edit.click();
	expect( [ ed.hidden, focused() ] ).toEqual( [ false, $( 'input', ed ) ] );
	edit.click();
	expect( [ ed.hidden, focused() ] ).toEqual( [ true, edit ] );
	edit.click();
	d( 'save-language' ).click();
	await h.settle();
	expect( lastData() ).toEqual( {
		action: 'update_language',
		code: 'de',
		language: {
			locale: 'de_CH',
			name: 'Swiss German',
			native_name: 'Schweizerdeutsch',
			direction: 'ltr',
			flag: 'ch',
		},
	} );
	const saved = [
		ed.hidden,
		d( 'language-native' ).textContent,
		role( status() ),
	];
	expect( saved ).toEqual( [ true, 'Schweizerdeutsch', 'status' ] );
} );

test( 'reverts failed active/default toggles and queues sequential mutations', async () => {
	document.body.innerHTML =
		'<div data-pwmlang-language-settings><div data-pwmlang-settings-status hidden tabindex="-1"><p></p></div><input type="checkbox" data-pwmlang-active-language="de" checked><input type="radio" name="default_language" data-pwmlang-default-language="de"><input type="radio" name="default_language" data-pwmlang-default-language="en" checked></div>';
	const first = h.deferred();
	apiFetch
		.mockReturnValueOnce( first.promise )
		.mockRejectedValueOnce( { message: 'Default failed.' } );
	initSettings( document );
	const active = d( 'active-language' );
	change( active, 'checked', false );
	change( def( 'de' ), 'checked', true );
	await h.settle();
	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	first.reject( { message: 'Cannot disable default.' } );
	await h.settle();
	expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	expect( lastData( 1 ) ).toEqual( { action: 'set_default', code: 'de' } );
	const reverted = [ active.checked, def( 'en' ).checked, focused() ];
	expect( reverted ).toEqual( [ true, true, status() ] );
} );

test( 'cancels deletion submit on confirm rejection and populates presets', () => {
	document.body.innerHTML =
		'<form id="del" data-pwmlang-confirm-language-deletion data-pwmlang-language-name="Deutsch"><select name="replacement"><option value="en" selected>English</option></select></form><form id="add"><select data-pwmlang-language-preset><option value="">Choose</option><option value="de_ch" data-language=\'{"code":"de","locale":"de_CH","name":"German","native_name":"Deutsch","direction":"ltr","flag":"de"}\'>CH</option><option value="custom">Custom</option></select><details data-pwmlang-language-details></details><input name="language[code]"><input name="language[locale]"><input name="language[name]"><input name="language[native_name]"><select name="language[direction]"><option value="ltr">LTR</option></select><input type="radio" name="language[flag]" value="" checked><input type="radio" name="language[flag]" value="de"></form>';
	jest.spyOn( window, 'confirm' ).mockReturnValue( false );
	initSettings( document );
	const sub = new Event( 'submit', evOpts );
	$( '#del' ).dispatchEvent( sub );
	expect( sub.defaultPrevented ).toBe( true );
	const msg = 'Delete Deutsch -> English?';
	expect( window.confirm ).toHaveBeenCalledWith( msg );
	const f = ( n, s = '' ) => $( `[name="language[${ n }]"]${ s }` );
	const preset = d( 'language-preset' );
	change( preset, 'value', 'de_ch' );
	const vals = [
		f( 'code' ).value,
		f( 'locale' ).value,
		f( 'flag', '[value="de"]' ).checked,
	];
	expect( vals ).toEqual( [ 'de', 'de_CH', true ] );
	change( preset, 'value', 'custom' );
	expect( [ $( 'details' ).open, focused() ] ).toEqual( [
		true,
		f( 'code' ),
	] );
} );

test( 'reorders paired rows via vanilla Pointer Events and keyboard, reverting on failure', async () => {
	const swapped = [ 'en', 'en-editor', 'de', 'de-editor' ];
	const initial = [ 'de', 'de-editor', 'en', 'en-editor' ];
	document.body.innerHTML = orderTable;
	const onUpdate = jest.fn();
	initLanguageOrdering( document, onUpdate );
	const [ deRow, enRow ] = [ row( 'de' ), row( 'en' ) ];
	deRow.getBoundingClientRect = () => ( { top: 0, height: 40 } );
	enRow.getBoundingClientRect = () => ( { top: 40, height: 40 } );
	d( 'drag-handle', enRow ).dispatchEvent( ptr( 'pointerdown', 60 ) );
	expect( enRow.classList.contains( 'pwmlang-row--dragging' ) ).toBe( true );
	document.dispatchEvent( ptr( 'pointermove', 10 ) );
	document.dispatchEvent( ptr( 'pointerup', 10 ) );
	expect( orderOf() ).toEqual( swapped );
	expect( onUpdate ).toHaveBeenCalledWith( [ 'en', 'de' ] );
	document.body.innerHTML = `<div data-pwmlang-language-settings><div data-pwmlang-settings-status hidden><p></p></div>${ orderTable }</div>`;
	apiFetch.mockRejectedValue( { message: 'Order failed.' } );
	initSettings( document );
	const enHandle = d( 'drag-handle', row( 'en' ) );
	enHandle.dispatchEvent( key( 'ArrowUp' ) );
	expect( [ focused(), orderOf() ] ).toEqual( [ enHandle, swapped ] );
	await h.settle();
	const reorder = { action: 'reorder_languages', codes: [ 'en', 'de' ] };
	expect( lastData() ).toEqual( reorder );
	expect( orderOf() ).toEqual( initial );
} );

test( 'wraps wide multilingual list tables once in an accessible scroll container', async () => {
	document.body.innerHTML =
		'<main><table class="wp-list-table"><thead><tr><th>Title</th><th class="column-pwmlang_en">EN</th></tr></thead><tbody><tr><td>Item</td><td><a href="/edit">Edit</a></td></tr></tbody></table></main>';
	initListTables( document );
	initListTables( document );
	const wraps = $$( '.pwmlang-list-table-wrap' );
	expect( wraps ).toHaveLength( 1 );
	const w = wraps[ 0 ];
	expect( [ w.tabIndex, Boolean( w.getAttribute( 'aria-label' ) ) ] ).toEqual(
		[ 0, true ]
	);
	expect( await axe( document.body ) ).toHaveNoViolations();
} );
