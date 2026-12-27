/**
 * Gutenberg save coordination tests.
 */

let mockEditor;
let mockActions;
let mockCoreSelectors;
let mockListeners;

jest.mock(
	'@wordpress/api-fetch',
	() => ( { __esModule: true, default: jest.fn() } ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/data',
	() => ( {
		select: ( store ) =>
			'core' === store ? mockCoreSelectors : mockEditor,
		dispatch: () => mockActions,
		subscribe: ( listener ) => {
			mockListeners.add( listener );
			return () => mockListeners.delete( listener );
		},
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/i18n',
	() => ( { __: ( text ) => text } ),
	{ virtual: true }
);

import apiFetch from '@wordpress/api-fetch';
import { saveCurrentPost } from '../../src/js/editor/save';

describe( 'saveCurrentPost', () => {
	let saving;
	let dirty;
	let failed;
	let currentPost;

	beforeEach( () => {
		saving = false;
		dirty = false;
		failed = false;
		currentPost = { id: 12, type: 'post', status: 'draft' };
		mockListeners = new Set();
		mockEditor = {
			isSavingPost: () => saving,
			isEditedPostDirty: () => dirty,
			didPostSaveRequestFail: () => failed,
			getCurrentPost: () => currentPost,
		};
		mockActions = { savePost: jest.fn() };
		mockCoreSelectors = {
			getEntityConfig: jest.fn().mockReturnValue( {
				baseURL: '/wp/v2/posts',
			} ),
		};
		apiFetch.mockReset();
	} );

	const publish = () =>
		[ ...mockListeners ].forEach( ( listener ) => listener() );

	test( 'awaits an already-running save without starting an overlapping save', async () => {
		saving = true;
		const result = saveCurrentPost();
		saving = false;
		publish();
		await expect( result ).resolves.toBeUndefined();
		expect( mockActions.savePost ).not.toHaveBeenCalled();
	} );

	test( 'rejects when an already-running save finishes with failure', async () => {
		saving = true;
		const result = saveCurrentPost();
		failed = true;
		saving = false;
		publish();
		await expect( result ).rejects.toMatchObject( {
			code: 'pwmlang_editor_save_failed',
		} );
		expect( mockActions.savePost ).not.toHaveBeenCalled();
	} );

	test( 'rejects when a save started by the translation workflow fails', async () => {
		dirty = true;
		mockActions.savePost.mockImplementation( async () => {
			failed = true;
			dirty = false;
		} );

		await expect( saveCurrentPost() ).rejects.toMatchObject( {
			code: 'pwmlang_editor_save_failed',
		} );
		expect( mockActions.savePost ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'promotes a clean auto-draft through its canonical REST boundary', async () => {
		currentPost.status = 'auto-draft';
		apiFetch.mockResolvedValue( {
			...currentPost,
			status: 'draft',
			title: '',
		} );

		await expect( saveCurrentPost() ).resolves.toEqual( {
			promoted: true,
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/posts/12',
			method: 'POST',
			data: { status: 'draft', title: '' },
		} );
		expect( mockActions.savePost ).not.toHaveBeenCalled();
	} );

	test( 'rejects honestly when clean auto-draft promotion fails', async () => {
		currentPost.status = 'auto-draft';
		apiFetch.mockRejectedValue( new Error( 'Promotion failed.' ) );

		await expect( saveCurrentPost() ).rejects.toMatchObject( {
			code: 'pwmlang_editor_save_failed',
		} );
		expect( mockActions.savePost ).not.toHaveBeenCalled();
	} );

	test( 'leaves an ordinary clean draft unchanged', async () => {
		await expect( saveCurrentPost() ).resolves.toBeUndefined();
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( mockActions.savePost ).not.toHaveBeenCalled();
	} );

	test( 'saves again when edits become dirty during the first save', async () => {
		dirty = true;
		let finishFirst;
		mockActions.savePost
			.mockImplementationOnce(
				() =>
					new Promise( ( resolve ) => {
						finishFirst = () => {
							saving = false;
							resolve();
						};
						saving = true;
					} )
			)
			.mockImplementationOnce( async () => {
				saving = true;
				dirty = false;
				saving = false;
			} );

		const result = saveCurrentPost();
		dirty = true;
		finishFirst();
		await expect( result ).resolves.toBeUndefined();
		expect( mockActions.savePost ).toHaveBeenCalledTimes( 2 );
	} );
} );
