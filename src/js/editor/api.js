import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const BASE = '/pwmlang/v1';
const SAFE_CODES = new Set(
	'forbidden translation_exists confirmation_required group_conflict invalid_language invalid_assignment language_remapping_pending'
		.split( ' ' )
		.map( ( s ) => `pwmlang_${ s }` )
);

export function normalizeError( error ) {
	const code =
		typeof error?.code === 'string' ? error.code : 'pwmlang_request_failed';
	let message = __(
		'The translation request failed. Reload and try again.',
		'presswow-multilanguage'
	);
	if ( code === 'pwmlang_rest_nonce_required' ) {
		message = __(
			'Your session expired. Reload the editor and try again.',
			'presswow-multilanguage'
		);
	} else if (
		SAFE_CODES.has( code ) &&
		typeof error?.message === 'string' &&
		error.message.trim()
	) {
		message = error.message;
	}
	return {
		code,
		status: Number.isInteger( error?.data?.status ) ? error.data.status : 0,
		effects: Array.isArray( error?.data?.effects )
			? error.data.effects
			: [],
		confirmationToken:
			typeof error?.data?.confirmation_token === 'string'
				? error.data.confirmation_token
				: '',
		message,
	};
}

async function req( cfg, path, opts = {} ) {
	try {
		return await apiFetch( {
			path: BASE + path,
			...opts,
			headers: { 'X-WP-Nonce': cfg.nonce },
		} );
	} catch ( err ) {
		throw err?.name === 'AbortError' ? err : normalizeError( err );
	}
}

export async function getEditorState( cfg, signal ) {
	const opts = signal ? { signal } : {};
	const [ languages, translations ] = await Promise.all( [
		req( cfg, '/languages?active=true', opts ),
		req( cfg, `/translations/post/${ cfg.postId }?context=edit`, opts ),
	] );
	return {
		...translations,
		languages: Array.isArray( languages ) ? languages : [],
		translations: Array.isArray( translations?.translations )
			? translations.translations
			: [],
	};
}

export const createTranslation = ( cfg, language ) =>
	req( cfg, `/translations/posts/${ cfg.postId }/create`, {
		method: 'POST',
		data: { language },
	} );

export const changeLanguage = ( cfg, language ) =>
	req( cfg, `/objects/post/${ cfg.postId }/language`, {
		method: 'POST',
		data: { language },
	} );

export const unlinkTranslation = ( cfg ) =>
	req( cfg, `/translations/post/${ cfg.postId }/link`, { method: 'DELETE' } );

export const linkTranslation = (
	cfg,
	targetId,
	language,
	confirmationToken = ''
) =>
	req( cfg, `/translations/post/${ cfg.postId }/link`, {
		method: 'POST',
		data: {
			target_id: targetId,
			language,
			confirmation_token: confirmationToken,
		},
	} );

export const searchLinkCandidates = ( cfg, search, signal ) =>
	req(
		cfg,
		`/translations/post/${ cfg.postId }/candidates?search=${ encodeURIComponent( search.slice( 0, 100 ) ) }`,
		{
			signal,
		}
	);
