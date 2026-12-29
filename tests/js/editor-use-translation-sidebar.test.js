/**
 * Consolidated tests for translation-sidebar reducer, model, and controller hook.
 */

import { act } from 'react';
import * as sb from '../../src/js/editor/useTranslationSidebar';
import * as h from './helpers/wp-mocks';

jest.mock( '@wordpress/i18n', () => require( './helpers/wp-mocks' ).i18n() );

const boot = h.createBootstrap( { editUrlTemplate: '/post/{id}' } );
const langs = h.createLanguages();
const tr = h.createTranslation();
const fn = jest.fn;
const res = ( v ) => fn().mockResolvedValue( v );
const r = ( s, type, x ) => sb.editorReducer( s, { type, ...x } );
const modelFor = ( state, selectedLanguage = 'de' ) =>
	sb.buildSidebarModel( { state, bootstrap: boot, selectedLanguage } );
const payload = ( lang ) => ( {
	language: lang,
	grouped: false,
	languages: [ { code: lang, native_name: lang.toUpperCase() } ],
	translations: [],
} );
let m;
let latest;
let api;
const Harness = ( p ) => {
	latest = sb.useTranslationSidebarController( p );
	return null;
};
const mount = async ( p = {} ) => {
	if ( m ) {
		await m.unmount();
	} else {
		m = h.mountReact();
	}
	const base = {
		bootstrap: boot,
		apiClient: api,
		navigate: fn(),
		saveEditor: res(),
		confirmAction: fn(),
	};
	await m.render( <Harness { ...base } { ...p } /> );
};
const call = ( name, ...a ) =>
	h.actAsync( () => latest.actions[ name ]( ...a ) );

beforeEach( () => ( api = h.createEditorApiMock( payload( 'de' ) ) ) );
afterEach( async () => {
	if ( m ) {
		await m.cleanup();
		m = null;
	}
} );

test( 'editorReducer enforces monotonic IDs, stale drops, saving lock, and retryable errors', () => {
	expect( sb.nextRequest() ).toBeLessThan( sb.nextRequest() );
	const load = ( s, requestId, p ) =>
		r(
			s,
			p ? 'LOAD_SUCCESS' : 'LOAD_START',
			p ? { requestId, payload: p } : { requestId }
		);
	const l2 = load( load( sb.INITIAL_STATE, 1 ), 2 );
	const empty = { language: 'de', languages: [], translations: [] };
	expect( load( l2, 1, empty ) ).toBe( l2 );
	const prev = { ...l2, saving: true, error: { message: 'old' } };
	const loaded = load( prev, 2, { ...empty, languages: [ { code: 'en' } ] } );
	const ok = { loading: false, saving: false, error: null, language: 'de' };
	expect( loaded ).toMatchObject( ok );
	const m1 = r( loaded, 'MUTATION_START', { operationId: 11 } );
	const err = { code: 'pwmlang_forbidden' };
	expect( m1.saving ).toBe( true );
	const failed = r( m1, 'MUTATION_ERROR', { operationId: 11, error: err } );
	expect( failed ).toMatchObject( { saving: false, error: err } );
	const m2 = r( m1, 'MUTATION_START', { operationId: 12 } );
	const stale = [ 'MUTATION_ERROR', 'MUTATION_SUCCESS' ].map( ( t ) =>
		r( m2, t, { operationId: 11 } )
	);
	expect( stale ).toEqual( [ m2, m2 ] );
} );

test( 'buildSidebarModel handles inactive language, ungrouped self-row, writable filter, and fallbacks', () => {
	const inact = {
		language: 'fr',
		grouped: true,
		languages: langs,
		translations: [],
	};
	const fr = { code: 'fr', name: 'FR', native_name: 'FR', active: false };
	expect( modelFor( inact, '' ).displayLanguages[ 0 ] ).toEqual( fr );
	const wl = [
		{ ...langs[ 0 ], writable: true },
		{ ...langs[ 1 ], writable: false },
	];
	const ug = modelFor( {
		language: 'de',
		grouped: false,
		languages: wl,
		translations: [],
	} );
	const self = { language: 'de', id: 41, editable: true };
	expect( ug.translationMap.get( 'de' ) ).toMatchObject( self );
	const sel = sb.getSelectedLanguage;
	const opts = [
		{ label: 'Deutsch', value: 'de' },
		{ label: 'English', value: 'en' },
	];
	expect( [
		ug.translationMap.has( 'en' ),
		ug.writableLanguages.map( ( l ) => l.code ),
		sel( 'fr', 'de', langs ),
		sel( 'fr', 'fr', langs ),
		sb.getLanguageOptions( langs ),
	] ).toEqual( [ false, [ 'de' ], 'de', 'de', opts ] );
} );

test.each( h.HIDDEN )(
	'buildSidebarModel reserves %s member without disclosing a resource',
	( state ) => {
		const active = { ...tr, state: 'active_editable' };
		const members = [ active, { language: 'en', state } ];
		const { translationMap: map } = modelFor( {
			language: 'de',
			grouped: true,
			languages: langs,
			translations: [ tr ],
			members,
		} );
		expect( [ map.get( 'de' ), map.get( 'en' ) ] ).toEqual( members );
	}
);

test.each( [
	[ 'resolve', payload( 'en' ) ],
	[ 'reject', { message: 'late' } ],
] )(
	'controller aborts load on unmount and drops late %s',
	async ( mode, val ) => {
		let sig;
		const req = h.deferred();
		api.getEditorState.mockImplementationOnce( ( _c, s ) => {
			sig = s;
			return req.promise;
		} );
		await mount();
		const snap = latest;
		await m.unmount();
		expect( sig.aborted ).toBe( true );
		await h.actAsync( () => req[ mode ]( val ) );
		expect( latest ).toBe( snap );
	}
);

test( 'controller drops stale reload settlements', async () => {
	const [ r1, r2 ] = [ h.deferred(), h.deferred() ];
	api.getEditorState
		.mockReturnValueOnce( r1.promise )
		.mockReturnValueOnce( r2.promise );
	await mount();
	act( () => void latest.actions.reload() );
	await h.actAsync( () => r2.resolve( payload( 'en' ) ) );
	await h.actAsync( () => r1.resolve( payload( 'de' ) ) );
	expect( latest.state.language ).toBe( 'en' );
} );

test( 'controller serializes mutations, navigates on create/promotion, and clears notices', async () => {
	const pending = h.deferred();
	const save = res();
	const nav = fn();
	api.createTranslation.mockReturnValue( pending.promise );
	await mount( { saveEditor: save, navigate: nav } );
	act( () => {
		void latest.actions.createTranslation( 'en' );
		void latest.actions.unlinkTranslation();
	} );
	expect( save ).toHaveBeenCalledTimes( 1 );
	expect( api.unlinkTranslation ).not.toHaveBeenCalled();
	await h.actAsync( () => pending.resolve( { id: 52 } ) );
	expect( api.getEditorState ).toHaveBeenCalledTimes( 1 );
	expect( nav ).toHaveBeenCalledWith( '/post/52' );
	expect( latest.state.success ).toBeTruthy();
	act( () => latest.actions.clearSuccess() );
	expect( latest.state.success ).toBeNull();
	await mount( { navigate: nav, saveEditor: res( { promoted: true } ) } );
	await call( 'changeLanguage' );
	expect( nav ).toHaveBeenCalledWith( '/post/41' );
} );

test( 'controller handles confirmation retries, effect changes, cancel, save and reload errors', async () => {
	const saveErr = { message: 'save failed' };
	await mount( { saveEditor: fn().mockRejectedValue( saveErr ) } );
	await call( 'unlinkTranslation' );
	expect( latest.state.error ).toBe( saveErr );
	act( () => latest.actions.clearError() );
	expect( latest.state.error ).toBeNull();
	const fx1 = [ 'leave_other_group' ];
	const fx2 = [ ...fx1, 'replace_occupied_language' ];
	api.linkTranslation
		.mockRejectedValueOnce( h.confirmError( fx1, 't1' ) )
		.mockRejectedValueOnce( h.confirmError( fx2, 't2' ) )
		.mockResolvedValueOnce( {} );
	const confirmAction = fn().mockReturnValue( true );
	await mount( { confirmAction } );
	await call( 'linkTranslation', 52, 'en' );
	const tokens = api.linkTranslation.mock.calls.map( ( c ) => c[ 3 ] );
	expect( confirmAction ).toHaveBeenCalledTimes( 2 );
	expect( tokens ).toEqual( [ '', 't1', 't2' ] );
	api.getEditorState.mockClear();
	api.linkTranslation.mockRejectedValueOnce( h.confirmError( fx1, 't3' ) );
	await mount( { confirmAction: fn().mockReturnValue( false ) } );
	await call( 'linkTranslation', 52, 'en' );
	const idle = { saving: false, success: null, error: null };
	expect( api.getEditorState ).toHaveBeenCalledTimes( 1 );
	expect( latest.state ).toMatchObject( idle );
	const reloadErr = { message: 'reload failed' };
	api.getEditorState
		.mockResolvedValueOnce( payload( 'de' ) )
		.mockRejectedValueOnce( reloadErr );
	await mount();
	await call( 'unlinkTranslation' );
	expect( latest.state ).toMatchObject( { error: reloadErr, success: null } );
} );
