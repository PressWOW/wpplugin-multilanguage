import apiFetch from '@wordpress/api-fetch';
import { dispatch, select, subscribe } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

const saveErr = () => ( {
	code: 'pwmlang_editor_save_failed',
	message: __(
		'Save the current post before changing its translations.',
		'presswow-multilanguage'
	),
} );
const unavailErr = () => ( {
	code: 'pwmlang_editor_unavailable',
	message: __(
		'The editor could not save this post. Reload and try again.',
		'presswow-multilanguage'
	),
} );

const waitForSave = ( editor ) =>
	editor.isSavingPost?.()
		? new Promise( ( resolve ) => {
				let off = () => {};
				const check = () => {
					if ( ! editor.isSavingPost() ) {
						off();
						resolve();
					}
				};
				off = subscribe( check );
				check();
			} )
		: Promise.resolve();

async function promoteAutoDraft( editor ) {
	const post = editor.getCurrentPost?.();
	if ( post?.status !== 'auto-draft' ) {
		return undefined;
	}
	const baseURL = select( 'core' )?.getEntityConfig?.(
		'postType',
		post.type
	)?.baseURL;
	if ( ! post.id || typeof baseURL !== 'string' ) {
		throw unavailErr();
	}
	try {
		const saved = await apiFetch( {
			path: `${ baseURL }/${ post.id }`,
			method: 'POST',
			data: { status: 'draft', title: '' },
		} );
		const title =
			typeof saved?.title === 'string' ? saved.title : saved?.title?.raw;
		if ( saved?.status !== 'draft' || title !== '' ) {
			throw saveErr();
		}
	} catch ( err ) {
		throw err?.code === 'pwmlang_editor_save_failed' ? err : saveErr();
	}
	return { promoted: true };
}

export async function saveCurrentPost() {
	const editor = select( 'core/editor' );
	const actions = dispatch( 'core/editor' );
	if ( ! editor || typeof actions?.savePost !== 'function' ) {
		throw unavailErr();
	}
	if ( editor.isSavingPost?.() ) {
		await waitForSave( editor );
		if ( editor.didPostSaveRequestFail?.() ) {
			throw saveErr();
		}
	}
	for ( let i = 0; i < 3; i++ ) {
		if ( ! editor.isEditedPostDirty?.() ) {
			return promoteAutoDraft( editor );
		}
		try {
			if ( ! editor.isSavingPost?.() ) {
				await actions.savePost();
			}
			await waitForSave( editor );
		} catch {
			throw saveErr();
		}
		if ( editor.didPostSaveRequestFail?.() ) {
			throw saveErr();
		}
	}
	throw saveErr();
}
