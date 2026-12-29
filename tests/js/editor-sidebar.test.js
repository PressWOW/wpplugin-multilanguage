/**
 * Gutenberg translation-sidebar integration tests.
 */

import { registerPlugin } from '@wordpress/plugins';
import { registerEditorPlugin as reg } from '../../src/js/editor';
import {
	GroupActions,
	TranslationSidebar,
} from '../../src/js/editor/TranslationSidebar';
import * as h from './helpers/wp-mocks';

jest.mock( '@wordpress/components', () =>
	require( './helpers/wp-mocks' ).ui()
);
jest.mock( '@wordpress/editor', () => require( './helpers/wp-mocks' ).ed() );
jest.mock( '@wordpress/plugins', () => require( './helpers/wp-mocks' ).pl() );
jest.mock( '@wordpress/api-fetch', () => require( './helpers/wp-mocks' ).af() );
jest.mock( '@wordpress/i18n', () => require( './helpers/wp-mocks' ).i18n() );
jest.mock( '@wordpress/data', () => require( './helpers/wp-mocks' ).data() );

const boot = h.createBootstrap();
const st = h.createEditorState();
const t0 = st.translations[ 0 ];
const click = ( el ) => h.actAsync( () => el.click() );
const setVal = ( el, v ) => h.actAsync( () => h.setInputValue( el, v ) );
let m;
let api;
let save;
const mount = async ( p = {}, next ) => {
	if ( next ) {
		api.getEditorState.mockResolvedValueOnce( next );
		await m.unmount();
	}
	const base = { bootstrap: boot, apiClient: api, saveEditor: save };
	await m.render( <TranslationSidebar { ...base } { ...p } /> );
	await h.flush();
};
const changeBtn = () => m.$( '.pwmlang-editor__language-control button' );
const unlinkBtn = () => m.$( 'section > button' );
const row = ( i ) => m.$$( '.pwmlang-editor__language-row' )[ i ];

beforeEach( () => {
	m = h.mountReact();
	api = h.createEditorApiMock( st );
	save = jest.fn().mockResolvedValue();
	registerPlugin.mockClear();
} );
afterEach( async () => {
	await m.cleanup();
	h.restoreConfirm();
} );

test( 'renders current, view-only, and inactive-language rows with active fallback selection', async () => {
	const en = {
		language: 'en',
		id: 52,
		url: '/en/x/',
		editable: false,
		edit_url: null,
	};
	api.getEditorState.mockResolvedValueOnce( {
		...st,
		translations: [ t0, en ],
	} );
	await mount();
	const current = Boolean( m.$( '.pwmlang-editor__current' ) );
	const view = Boolean( m.$( 'a[href="/en/x/"]' ) );
	expect( [ current, view, m.$( 'a[href*="post=52"]' ) ] ).toEqual( [
		true,
		true,
		null,
	] );
	const inactive = {
		...st,
		language: 'en',
		languages: [ st.languages[ 0 ] ],
		translations: [ { ...t0, language: 'en' } ],
	};
	await mount( {}, inactive );
	expect( [ m.$( 'select' ).value, changeBtn().disabled ] ).toEqual( [
		'de',
		false,
	] );
} );

test.each( h.HIDDEN )(
	'renders %s member as unavailable without Edit or Create actions',
	async ( state ) => {
		const members = [
			{ ...t0, state: 'active_editable' },
			{ language: 'en', state },
		];
		api.getEditorState.mockResolvedValue( { ...st, members } );
		await mount();
		const q = ( s ) => row( 1 ).querySelector( s );
		const unavail = Boolean( q( '.pwmlang-editor__unavailable' ) );
		expect( [ unavail, q( 'a' ), q( 'button' ) ] ).toEqual( [
			true,
			null,
			null,
		] );
	}
);

test( 'saves editor, creates missing translation, and navigates to its edit screen', async () => {
	const nav = jest.fn();
	const editUrl = '/wp-admin/post.php?post=52&action=edit';
	await mount( { navigate: nav } );
	await click( row( 1 ).querySelector( 'button' ) );
	expect( save ).toHaveBeenCalledTimes( 1 );
	expect( api.createTranslation ).toHaveBeenCalledWith( boot, 'en' );
	expect( nav ).toHaveBeenCalledWith( editUrl );
} );

test( 'disables controls while changing language and focuses status notice on completion', async () => {
	await mount();
	const pending = h.deferred();
	api.changeLanguage.mockReturnValueOnce( pending.promise );
	await setVal( m.$( 'select' ), 'en' );
	await click( changeBtn() );
	expect( m.$$( 'button' ).every( ( b ) => b.disabled ) ).toBe( true );
	await h.actAsync( () => pending.resolve( { language: 'en' } ) );
	const status = m.$( '[role="status"][tabindex="-1"]' );
	expect( document.activeElement ).toBe( status );
} );

test( 'handles unlink alert focus, ungrouped hide, and link impact + confirmation retry', async () => {
	const err = { code: 'pwmlang_forbidden', message: 'Permission denied.' };
	api.unlinkTranslation.mockRejectedValueOnce( err );
	await mount();
	await click( unlinkBtn() );
	expect( document.activeElement ).toBe( m.$( '[role="alert"]' ) );
	const fx = [ 'leave_other_group', 'replace_occupied_language' ];
	api.linkTranslation
		.mockRejectedValueOnce( h.confirmError( fx, 'tok' ) )
		.mockResolvedValueOnce( {} );
	const cand = h.createCandidate( 77, 'German post', {
		in_other_group: true,
	} );
	api.searchLinkCandidates.mockResolvedValueOnce( [ cand ] );
	jest.spyOn( window, 'confirm' ).mockReturnValue( true );
	await h.pickCandidate( m, m.$( '[role="combobox"]' ), 'German post' );
	await setVal( m.$$( 'select' )[ 1 ], 'en' );
	expect( m.$( '.pwmlang-editor__link-impact' ) ).not.toBeNull();
	await click( m.$( '.pwmlang-editor__link-form button[type="submit"]' ) );
	expect( api.linkTranslation.mock.calls[ 1 ] ).toEqual( [
		boot,
		77,
		'en',
		'tok',
	] );
	await mount( {}, { ...st, grouped: false } );
	expect( unlinkBtn() ).toBeNull();
} );

test( 'GroupActions selects first active language asynchronously and gates plugin registration', async () => {
	const fn = jest.fn;
	const onLink = fn();
	const blank = { language: '', language_name: '', flag_url: '' };
	const cand = h.createCandidate( 88, 'Candidate', blank );
	const props = {
		translations: [],
		grouped: false,
		disabled: false,
		onUnlink: fn(),
		onLink,
		onSearch: fn().mockResolvedValue( [ cand ] ),
	};
	await m.render( <GroupActions { ...props } languages={ [] } /> );
	await m.render( <GroupActions { ...props } languages={ st.languages } /> );
	await h.pickCandidate( m, m.$( 'input' ), 'Candidate' );
	await click( m.$( 'button[type="submit"]' ) );
	expect( onLink ).toHaveBeenCalledWith( 88, 'de' );
	const bad = [
		undefined,
		{ ...boot, enabled: false },
		{ ...boot, enabled: true, postId: 0 },
	];
	expect( bad.map( reg ) ).toEqual( [ false, false, false ] );
	expect( registerPlugin ).not.toHaveBeenCalled();
	expect( reg( { ...boot, enabled: true } ) ).toBe( true );
	const plugin = expect.objectContaining( {
		render: expect.any( Function ),
	} );
	expect( registerPlugin ).toHaveBeenCalledWith(
		'pwmlang-translations',
		plugin
	);
} );
