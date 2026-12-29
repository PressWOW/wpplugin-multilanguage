/**
 * Editor REST client contract tests.
 */

import apiFetch from '@wordpress/api-fetch';
import * as api from '../../src/js/editor/api';
import { createBootstrap } from './helpers/wp-mocks';

jest.mock( '@wordpress/api-fetch', () => require( './helpers/wp-mocks' ).af() );
jest.mock( '@wordpress/i18n', () => require( './helpers/wp-mocks' ).i18n() );

const cfg = createBootstrap();
const headers = { 'X-WP-Nonce': 'rest-nonce' };
const base = '/pwmlang/v1';
const create = 'translations/posts/41/create';
const link = 'translations/post/41/link';
const tok = 'a'.repeat( 64 );
const en = { language: 'en' };
const linkData = { target_id: 99, ...en, confirmation_token: tok };
const req = ( p, extra ) => ( { path: `${ base }/${ p }`, headers, ...extra } );

beforeEach( () => apiFetch.mockReset() );

test( 'loads active languages and edit-context translation map', async () => {
	const langs = [ { code: 'de' }, { code: 'en' } ];
	const tr = [ { language: 'de', id: 41, url: '/de/x/' } ];
	const state = { id: 41, kind: 'post', language: 'de', translations: tr };
	apiFetch.mockResolvedValueOnce( langs ).mockResolvedValueOnce( state );
	const res = await api.getEditorState( cfg );
	expect( res ).toMatchObject( { language: 'de', languages: langs } );
	expect( apiFetch.mock.calls.map( ( c ) => c[ 0 ] ) ).toEqual( [
		req( 'languages?active=true' ),
		req( 'translations/post/41?context=edit' ),
	] );
} );

test.each( [
	[ 'createTranslation', [ 'en' ], create, 'POST', en ],
	[ 'changeLanguage', [ 'en' ], 'objects/post/41/language', 'POST', en ],
	[ 'unlinkTranslation', [], link, 'DELETE', null ],
	[ 'linkTranslation', [ 99, 'en', tok ], link, 'POST', linkData ],
] )( 'mutation %s sends nonce and payload', async ( fn, args, p, m, data ) => {
	apiFetch.mockResolvedValue( {} );
	await api[ fn ]( cfg, ...args );
	const extra = data ? { method: m, data } : { method: m };
	expect( apiFetch ).toHaveBeenCalledWith( req( p, extra ) );
} );

test( 'normalizes errors safely and preserves confirmation metadata', async () => {
	const tokB = 'b'.repeat( 64 );
	const fx = [ 'leave_other_group' ];
	const catchErr = ( p ) => p.catch( ( e ) => e );
	const msg = '<b>raw SQL</b> SQLSTATE[HY000]: internal error';
	const cData = {
		status: 409,
		effects: fx,
		confirmation_token: tokB,
		trace: '/private',
	};
	[
		{
			code: 'internal_db_error',
			message: msg,
			data: { status: 500, trace: '/private' },
		},
		{ code: 'pwmlang_rest_nonce_required', data: { status: 403 } },
		{
			code: 'pwmlang_confirmation_required',
			message: 'Confirm move.',
			data: cData,
		},
	].forEach( ( e ) => apiFetch.mockRejectedValueOnce( e ) );
	const dbErr = await catchErr( api.changeLanguage( cfg, 'en' ) );
	expect( dbErr ).toEqual( {
		code: 'internal_db_error',
		status: 500,
		effects: [],
		confirmationToken: '',
		message: expect.any( String ),
	} );
	expect( dbErr.message.trim().length ).toBeGreaterThan( 0 );
	expect( dbErr.message ).not.toMatch( /SQLSTATE|raw SQL|internal|<[^>]+>/i );
	const nonceErr = await catchErr( api.changeLanguage( cfg, 'en' ) );
	expect( nonceErr ).toMatchObject( {
		code: 'pwmlang_rest_nonce_required',
		status: 403,
		message: expect.any( String ),
	} );
	expect( nonceErr.message.trim().length ).toBeGreaterThan( 0 );
	expect( nonceErr.message ).not.toBe( dbErr.message );
	await expect( api.linkTranslation( cfg, 99, 'en' ) ).rejects.toEqual( {
		code: 'pwmlang_confirmation_required',
		status: 409,
		effects: fx,
		confirmationToken: tokB,
		message: 'Confirm move.',
	} );
} );

test( 'rethrows AbortError unmodified and bounds candidate search queries', async () => {
	const abortErr = Object.assign( new Error( 'Aborted' ), {
		name: 'AbortError',
	} );
	apiFetch.mockRejectedValueOnce( abortErr );
	await expect( api.getEditorState( cfg ) ).rejects.toBe( abortErr );
	apiFetch.mockResolvedValueOnce( [] );
	const { signal } = new AbortController();
	const q = `A post / ${ 'x'.repeat( 120 ) }`;
	const enc = encodeURIComponent( q.slice( 0, 100 ) );
	await api.searchLinkCandidates( cfg, q, signal );
	const p = `translations/post/41/candidates?search=${ enc }`;
	expect( apiFetch ).toHaveBeenLastCalledWith( req( p, { signal } ) );
} );
