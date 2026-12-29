/**
 * Debounced, cancellation-safe post search control tests.
 */

import { PostSearchControl } from '../../src/js/editor/PostSearchControl';
import * as h from './helpers/wp-mocks';

jest.mock( '@wordpress/components', () =>
	require( './helpers/wp-mocks' ).ui()
);
jest.mock( '@wordpress/i18n', () => require( './helpers/wp-mocks' ).i18n() );

let m;
const cand = h.createCandidate;
const text = () => m.container.textContent;
const status = () => m.$( '[role="status"]' ).textContent;
const render = ( props ) =>
	m.render(
		<PostSearchControl value={ null } onChange={ jest.fn() } { ...props } />
	);
const type = async ( val, ms = 0 ) => {
	await h.actAsync( () => h.setInputValue( m.$( 'input' ), val ) );
	if ( ms ) {
		await h.advance( ms );
	}
};

beforeEach( () => {
	jest.useFakeTimers();
	m = h.mountReact();
} );
afterEach( async () => {
	await m.cleanup();
	jest.useRealTimers();
} );

test( 'debounces, bounds input to 100 chars, and renders flag and chain indicators', async () => {
	const item = cand( 52, 'Result', { in_other_group: true } );
	const onSearch = jest.fn().mockResolvedValue( [ item ] );
	await render( { onSearch } );
	expect( onSearch ).not.toHaveBeenCalled();
	await type( 'x'.repeat( 120 ) );
	jest.advanceTimersByTime( 249 );
	expect( onSearch ).not.toHaveBeenCalled();
	await h.advance( 1 );
	expect( onSearch.mock.calls[ 0 ][ 0 ] ).toHaveLength( 100 );
	expect( text() ).toContain( 'Result' );
	expect( [
		Boolean( m.$( 'img[src="/de.svg"]' ) ),
		Boolean( m.$( '.pwmlang-editor__chain' ) ),
	] ).toEqual( [ true, true ] );
} );

test( 'aborts on query change, drops stale results, and aborts on unmount', async () => {
	const oldReq = h.deferred();
	const onSearch = jest
		.fn()
		.mockReturnValueOnce( oldReq.promise )
		.mockResolvedValueOnce( [ cand( 53, 'New result' ) ] )
		.mockReturnValueOnce( new Promise( () => {} ) );
	await render( { onSearch } );
	await type( 'old', 250 );
	const firstSig = onSearch.mock.calls[ 0 ][ 1 ];
	await type( 'new' );
	expect( firstSig.aborted ).toBe( true );
	await h.actAsync( () => oldReq.resolve( [ cand( 52, 'Old result' ) ] ) );
	expect( text() ).not.toContain( 'Old result' );
	await h.advance( 250 );
	expect( text() ).toContain( 'New result' );
	await type( 'pending', 250 );
	const pendingSig = onSearch.mock.calls[ 2 ][ 1 ];
	await m.unmount();
	expect( pendingSig.aborted ).toBe( true );
} );

test( 'clears selected candidate on query change and announces empty/failed searches', async () => {
	const onChange = jest.fn();
	const onSearch = jest
		.fn()
		.mockResolvedValueOnce( [] )
		.mockRejectedValueOnce( new Error( 'network' ) );
	await render( { value: cand( 52, 'Selected' ), onChange, onSearch } );
	await type( 'empty' );
	expect( onChange ).toHaveBeenCalledWith( null );
	await h.advance( 250 );
	const emptyMsg = status();
	expect( emptyMsg ).toBeTruthy();
	await type( 'failure', 250 );
	const errMsg = status();
	expect( errMsg ).toBeTruthy();
	expect( errMsg ).not.toBe( emptyMsg );
} );
