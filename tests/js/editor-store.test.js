/**
 * Editor state-machine tests.
 */

import {
	INITIAL_STATE,
	editorReducer,
	nextRequest,
} from '../../src/js/editor/store';

describe( 'editor state machine', () => {
	test( 'ignores stale load responses', () => {
		const first = editorReducer( INITIAL_STATE, { type: 'LOAD_START', requestId: 1 } );
		const second = editorReducer( first, { type: 'LOAD_START', requestId: 2 } );
		const stale = editorReducer( second, {
			type: 'LOAD_SUCCESS',
			requestId: 1,
			payload: { language: 'de', languages: [], translations: [] },
		} );
		expect( stale ).toBe( second );
	} );

	test( 'normalizes successful state and clears saving/errors', () => {
		const loading = {
			...INITIAL_STATE,
			requestId: 2,
			loading: true,
			saving: true,
			error: { message: 'old' },
		};
		expect(
			editorReducer( loading, {
				type: 'LOAD_SUCCESS',
				requestId: 2,
				payload: {
					language: 'de',
					languages: [ { code: 'en' }, { code: 'de' } ],
					translations: [ { language: 'de', id: 4 } ],
				},
			} )
		).toMatchObject( {
			loading: false,
			saving: false,
			error: null,
			language: 'de',
			languages: [ { code: 'en' }, { code: 'de' } ],
		} );
	} );

	test( 'saving disables mutations and failures remain retryable', () => {
		const saving = editorReducer( INITIAL_STATE, { type: 'MUTATION_START', operationId: 1 } );
		expect( saving.saving ).toBe( true );
		const failed = editorReducer( saving, {
			type: 'MUTATION_ERROR',
			operationId: 1,
			error: { code: 'pwmlang_forbidden', message: 'You cannot edit every affected object.' },
		} );
		expect( failed ).toMatchObject( {
			saving: false,
			error: { code: 'pwmlang_forbidden' },
		} );
	} );

	test( 'ignores a stale mutation response after a newer operation starts', () => {
		const first = editorReducer( INITIAL_STATE, { type: 'MUTATION_START', operationId: 11 } );
		const second = editorReducer( first, { type: 'MUTATION_START', operationId: 12 } );
		const stale = editorReducer( second, {
			type: 'MUTATION_ERROR',
			operationId: 11,
			error: { message: 'stale' },
		} );
		expect( stale ).toBe( second );
	} );

	test( 'request sequence is monotonic', () => {
		expect( nextRequest() ).toBeLessThan( nextRequest() );
	} );
} );
