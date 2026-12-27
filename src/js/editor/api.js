/**
 * REST client for editor translation operations.
 */

import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const SAFE_ERRORS = {
	pwmlang_forbidden: __(
		'You cannot edit every affected object.',
		'presswow-multilanguage'
	),
	pwmlang_translation_exists: __(
		'The target language already has a translation.',
		'presswow-multilanguage'
	),
	pwmlang_confirmation_required: __(
		'Confirm the affected translation-group changes.',
		'presswow-multilanguage'
	),
	pwmlang_group_conflict: __(
		'The translation group changed. Reload and try again.',
		'presswow-multilanguage'
	),
	pwmlang_invalid_language: __(
		'The requested language is unavailable.',
		'presswow-multilanguage'
	),
	pwmlang_invalid_assignment: __(
		'The translation could not be assigned.',
		'presswow-multilanguage'
	),
	pwmlang_language_remapping_pending: __(
		'A language update is still finishing. Try again shortly.',
		'presswow-multilanguage'
	),
	pwmlang_rest_nonce_required: __(
		'Your session expired. Reload the editor and try again.',
		'presswow-multilanguage'
	),
};

function normalizeError( error ) {
	const code =
		'string' === typeof error?.code ? error.code : 'pwmlang_request_failed';
	const status = Number.isInteger( error?.data?.status )
		? error.data.status
		: 0;

	return {
		code,
		status,
		effects: Array.isArray( error?.data?.effects )
			? error.data.effects
			: [],
		confirmationToken:
			'string' === typeof error?.data?.confirmation_token
				? error.data.confirmation_token
				: '',
		message:
			SAFE_ERRORS[ code ] ||
			__(
				'The translation request failed. Reload and try again.',
				'presswow-multilanguage'
			),
	};
}

async function request( config, options ) {
	try {
		return await apiFetch( {
			...options,
			headers: { 'X-WP-Nonce': config.nonce },
		} );
	} catch ( error ) {
		if ( 'AbortError' === error?.name ) {
			throw error;
		}
		throw normalizeError( error );
	}
}

export async function getEditorState( config, signal ) {
	const common = signal ? { signal } : {};
	const [ languages, translations ] = await Promise.all( [
		request( config, {
			path: '/pwmlang/v1/languages?active=true',
			...common,
		} ),
		request( config, {
			path: `/pwmlang/v1/translations/post/${ config.postId }?context=edit`,
			...common,
		} ),
	] );

	return {
		...translations,
		languages: Array.isArray( languages ) ? languages : [],
		translations: Array.isArray( translations?.translations )
			? translations.translations
			: [],
	};
}

export function createTranslation( config, language ) {
	return request( config, {
		path: `/pwmlang/v1/translations/posts/${ config.postId }/create`,
		method: 'POST',
		data: { language },
	} );
}

export function changeLanguage( config, language ) {
	return request( config, {
		path: `/pwmlang/v1/objects/post/${ config.postId }/language`,
		method: 'POST',
		data: { language },
	} );
}

export function unlinkTranslation( config ) {
	return request( config, {
		path: `/pwmlang/v1/translations/post/${ config.postId }/link`,
		method: 'DELETE',
	} );
}

export function linkTranslation(
	config,
	targetId,
	language,
	confirmationToken = ''
) {
	return request( config, {
		path: `/pwmlang/v1/translations/post/${ config.postId }/link`,
		method: 'POST',
		data: {
			target_id: targetId,
			language,
			confirmation_token: confirmationToken,
		},
	} );
}

export function searchLinkCandidates( config, search, signal ) {
	const query = encodeURIComponent( search.slice( 0, 100 ) );
	return request( config, {
		path: `/pwmlang/v1/translations/post/${ config.postId }/candidates?search=${ query }`,
		signal,
	} );
}

export { normalizeError };
