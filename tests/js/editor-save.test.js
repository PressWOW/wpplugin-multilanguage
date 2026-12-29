/**
 * Gutenberg save coordination tests.
 */

import apiFetch from '@wordpress/api-fetch';
import { saveCurrentPost as save } from '../../src/js/editor/save';
import { deferred } from './helpers/wp-mocks';

const SAVE_ERR = 'pwmlang_editor_save_failed';
let mock;
let mockSave;
let st;

jest.mock( '@wordpress/api-fetch', () => require( './helpers/wp-mocks' ).af() );
jest.mock( '@wordpress/i18n', () => require( './helpers/wp-mocks' ).i18n() );
jest.mock( '@wordpress/data', () => ( {
	select: ( s ) => ( 'core' === s ? mock.core : mock.editor ),
	dispatch: () => ( { savePost: mockSave } ),
	subscribe: ( fn ) => {
		mock.listeners.add( fn );
		return () => mock.listeners.delete( fn );
	},
} ) );

const set = ( o ) => Object.assign( st, o );
const expectErr = ( p, code ) => expect( p ).rejects.toMatchObject( { code } );
const settleInFlight = ( failed = false ) => {
	st.saving = true;
	const p = save();
	set( { failed, saving: false } );
	mock.listeners.forEach( ( fn ) => fn() );
	return p;
};

beforeEach( () => {
	mockSave = jest.fn();
	const post = { id: 12, type: 'post', status: 'draft' };
	st = { saving: false, dirty: false, failed: false, post };
	mock = {
		listeners: new Set(),
		core: { getEntityConfig: () => ( { baseURL: '/wp/v2/posts' } ) },
		editor: {
			isSavingPost: () => st.saving,
			isEditedPostDirty: () => st.dirty,
			didPostSaveRequestFail: () => st.failed,
			getCurrentPost: () => st.post,
		},
	};
	apiFetch.mockReset();
} );

test( 'awaits an in-flight save and rejects if it fails', async () => {
	await expect( settleInFlight() ).resolves.toBeUndefined();
	expect( mockSave ).not.toHaveBeenCalled();
	await expectErr( settleInFlight( true ), SAVE_ERR );
} );

test( 'rejects failed triggered save and re-saves when dirtied mid-save', async () => {
	st.dirty = true;
	mockSave.mockImplementationOnce( async () =>
		set( { failed: true, dirty: false } )
	);
	await expectErr( save(), SAVE_ERR );
	set( { failed: false, dirty: true } );
	const first = deferred();
	mockSave
		.mockImplementationOnce( () => {
			st.saving = true;
			return first.promise;
		} )
		.mockImplementationOnce( async () => set( { dirty: false } ) );
	const pending = save();
	set( { dirty: true, saving: false } );
	first.resolve();
	await expect( pending ).resolves.toBeUndefined();
	expect( mockSave ).toHaveBeenCalledTimes( 3 );
} );

test( 'promotes clean auto-draft via REST, ignores clean drafts, and handles failures', async () => {
	await expect( save() ).resolves.toBeUndefined();
	expect( apiFetch ).not.toHaveBeenCalled();
	st.post.status = 'auto-draft';
	const draft = { status: 'draft', title: '' };
	apiFetch.mockResolvedValueOnce( { ...st.post, ...draft } );
	await expect( save() ).resolves.toEqual( { promoted: true } );
	expect( apiFetch ).toHaveBeenCalledWith( {
		path: '/wp/v2/posts/12',
		method: 'POST',
		data: draft,
	} );
	apiFetch.mockRejectedValueOnce( new Error( 'fail' ) );
	await expectErr( save(), SAVE_ERR );
	mock.editor = null;
	await expectErr( save(), 'pwmlang_editor_unavailable' );
} );
