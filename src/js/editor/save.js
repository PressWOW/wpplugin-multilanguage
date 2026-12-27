/**
 * Persist Gutenberg edits before server-side copy/group mutations.
 */

import apiFetch from '@wordpress/api-fetch';
import { dispatch, select, subscribe } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

const failure = () => ( {
	code: 'pwmlang_editor_save_failed',
	message: __(
		'Save the current post before changing its translations.',
		'presswow-multilanguage'
	),
} );

const unavailable = () => ( {
	code: 'pwmlang_editor_unavailable',
	message: __(
		'The editor could not save this post. Reload and try again.',
		'presswow-multilanguage'
	),
} );

function saveFailed( editor ) {
	return (
		'function' === typeof editor.didPostSaveRequestFail &&
		editor.didPostSaveRequestFail()
	);
}

function waitForCurrentSave( editor ) {
	if (
		'function' !== typeof editor.isSavingPost ||
		! editor.isSavingPost()
	) {
		return Promise.resolve();
	}

	return new Promise( ( resolve ) => {
		let unsubscribe = () => {};
		const check = () => {
			if ( ! editor.isSavingPost() ) {
				unsubscribe();
				resolve();
			}
		};
		unsubscribe = subscribe( check );
		check();
	} );
}

async function saveCleanAutoDraft( editor ) {
	const post =
		'function' === typeof editor.getCurrentPost
			? editor.getCurrentPost()
			: null;
	if ( 'auto-draft' !== post?.status ) {
		return undefined;
	}

	const core = select( 'core' );
	const entity = core?.getEntityConfig?.( 'postType', post.type );
	if (
		! post.id ||
		'string' !== typeof post.type ||
		'string' !== typeof entity?.baseURL
	) {
		throw unavailable();
	}

	try {
		const saved = await apiFetch( {
			path: `${ entity.baseURL }/${ post.id }`,
			method: 'POST',
			data: { status: 'draft', title: '' },
		} );
		const savedTitle =
			'string' === typeof saved?.title ? saved.title : saved?.title?.raw;
		if ( 'draft' !== saved?.status || '' !== savedTitle ) {
			throw failure();
		}
	} catch ( error ) {
		if ( 'pwmlang_editor_save_failed' === error?.code ) {
			throw error;
		}
		throw failure();
	}

	return { promoted: true };
}

export async function saveCurrentPost() {
	const editor = select( 'core/editor' );
	const actions = dispatch( 'core/editor' );
	if ( ! editor || ! actions || 'function' !== typeof actions.savePost ) {
		throw unavailable();
	}

	const alreadySaving =
		'function' === typeof editor.isSavingPost && editor.isSavingPost();
	if ( alreadySaving ) {
		await waitForCurrentSave( editor );
		if ( saveFailed( editor ) ) {
			throw failure();
		}
	}

	for ( let attempt = 0; attempt < 3; attempt++ ) {
		if (
			'function' !== typeof editor.isEditedPostDirty ||
			! editor.isEditedPostDirty()
		) {
			return saveCleanAutoDraft( editor );
		}
		if (
			'function' === typeof editor.isSavingPost &&
			editor.isSavingPost()
		) {
			await waitForCurrentSave( editor );
			if ( saveFailed( editor ) ) {
				throw failure();
			}
			continue;
		}
		try {
			await actions.savePost();
			await waitForCurrentSave( editor );
		} catch {
			throw failure();
		}
		if ( saveFailed( editor ) ) {
			throw failure();
		}
	}

	throw failure();
}
