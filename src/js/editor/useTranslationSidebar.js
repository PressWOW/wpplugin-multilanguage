import {
	useCallback,
	useEffect,
	useMemo,
	useReducer,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export const INITIAL_STATE = {
	loading: true,
	saving: false,
	operationId: 0,
	requestId: 0,
	language: '',
	grouped: false,
	languages: [],
	translations: [],
	error: null,
	success: null,
};

let seq = 0;
export const nextRequest = () => ++seq;
export const isWritableLanguage = ( l ) =>
	l.active !== false && l.writable !== false;
export const getLanguageLabel = ( l ) =>
	l.native_name || l.name || l.code.toUpperCase();
export const getLanguageOptions = ( langs ) =>
	langs.map( ( l ) => ( { label: getLanguageLabel( l ), value: l.code } ) );

export function getSelectedLanguage( selected, current, languages ) {
	const codes = languages.map( ( l ) => l.code );
	return (
		[ selected, current, codes[ 0 ] ].find( ( c ) =>
			codes.includes( c )
		) || ''
	);
}

const DONE = { loading: false, saving: false };
const IDLE = { saving: false, error: null };
const PATCH = {
	LOAD_START: ( a ) => ( {
		loading: true,
		requestId: a.requestId,
		error: null,
	} ),
	LOAD_SUCCESS: ( a ) => ( { ...a.payload, ...DONE, error: null } ),
	LOAD_ERROR: ( a ) => ( { ...DONE, error: a.error } ),
	MUTATION_START: ( a ) => ( {
		saving: true,
		operationId: a.operationId,
		error: null,
		success: null,
	} ),
	MUTATION_ERROR: ( a ) => ( { saving: false, error: a.error } ),
	MUTATION_SUCCESS: ( a ) => ( { ...IDLE, success: a.message } ),
	MUTATION_CANCEL: () => ( { ...IDLE, success: null } ),
	CLEAR_ERROR: () => ( { error: null } ),
	CLEAR_SUCCESS: () => ( { success: null } ),
};

export function editorReducer( state, action ) {
	const fn = PATCH[ action.type ];
	if ( ! fn ) {
		return state;
	}
	const badReq =
		action.type !== 'LOAD_START' &&
		action.requestId !== undefined &&
		action.requestId !== state.requestId;
	const badOp =
		action.type !== 'MUTATION_START' &&
		action.operationId !== undefined &&
		action.operationId !== state.operationId;
	return badReq || badOp ? state : { ...state, ...fn( action ) };
}

const editUrl = ( tpl, id ) => tpl.replace( '{id}', String( id ) );

export function buildSidebarModel( { state, bootstrap, selectedLanguage } ) {
	const code = state.language;
	const up = code.toUpperCase();
	const displayLanguages =
		! code || state.languages.some( ( l ) => l.code === code )
			? state.languages
			: [
					{ code, name: up, native_name: up, active: false },
					...state.languages,
				];
	const selfRow = {
		language: code,
		id: bootstrap.postId,
		url: '',
		editable: true,
		edit_url: editUrl( bootstrap.editUrlTemplate, bootstrap.postId ),
	};
	const effective =
		state.grouped || ! code
			? state.translations
			: [ ...state.translations, selfRow ];
	const members = Array.isArray( state.members ) ? state.members : [];
	const byLang = new Map( effective.map( ( t ) => [ t.language, t ] ) );
	const rows = members.length
		? members.map( ( m ) => ( { ...byLang.get( m.language ), ...m } ) )
		: effective;
	const writableLanguages = state.languages.filter( isWritableLanguage );

	return {
		displayLanguages,
		grouped: state.grouped === true,
		writableLanguages,
		languageOptions: getLanguageOptions( writableLanguages ),
		selectedLanguage: getSelectedLanguage(
			selectedLanguage,
			code,
			writableLanguages
		),
		translationMap: new Map( rows.map( ( t ) => [ t.language, t ] ) ),
	};
}

function confirmText( effects ) {
	const key =
		( effects.includes( 'leave_other_group' ) ? 1 : 0 ) +
		( effects.includes( 'replace_occupied_language' ) ? 2 : 0 );
	return [
		'',
		__(
			'This post is in another translation group. Move it to this group? No post will be deleted.',
			'presswow-multilanguage'
		),
		__(
			'This language already has a translation. Replace it in this group? No post will be deleted.',
			'presswow-multilanguage'
		),
		__(
			'This post is in another translation group, and this language already has a translation here. Move it to this group and replace the current translation? No post will be deleted.',
			'presswow-multilanguage'
		),
	][ key ];
}

async function linkWithConfirm( api, boot, confirm, id, lang ) {
	let token = '';
	for ( let i = 0; i < 3; i++ ) {
		try {
			return await api.linkTranslation( boot, id, lang, token );
		} catch ( err ) {
			const msg =
				err?.code === 'pwmlang_confirmation_required' &&
				confirmText( err.effects || [] );
			if ( ! msg || ! err.confirmationToken ) {
				throw err;
			}
			if ( ! confirm( msg ) ) {
				return { cancelled: true };
			}
			token = err.confirmationToken;
		}
	}
	throw new Error(
		__(
			'Translation state kept changing during confirmation.',
			'presswow-multilanguage'
		)
	);
}

export function useTranslationSidebarController( {
	bootstrap: boot,
	apiClient: api,
	navigate: nav,
	saveEditor: save,
	confirmAction: confirm,
} ) {
	const [ state, dispatch ] = useReducer( editorReducer, INITIAL_STATE );
	const [ selected, setSelected ] = useState( '' );
	const mounted = useRef( true );
	const locked = useRef( false );
	const latest = useRef( 0 );

	useEffect( () => {
		mounted.current = true;
		return () => ( mounted.current = false );
	}, [] );

	const load = useCallback(
		async ( signal ) => {
			const requestId = nextRequest();
			latest.current = requestId;
			dispatch( { type: 'LOAD_START', requestId } );
			try {
				const payload = await api.getEditorState( boot, signal );
				if ( ! mounted.current || requestId !== latest.current ) {
					return { status: mounted.current ? 'stale' : 'unmounted' };
				}
				dispatch( { type: 'LOAD_SUCCESS', requestId, payload } );
				return { status: 'loaded' };
			} catch ( error ) {
				if ( error?.name === 'AbortError' ) {
					return { status: 'aborted' };
				}
				if ( ! mounted.current || requestId !== latest.current ) {
					return { status: mounted.current ? 'stale' : 'unmounted' };
				}
				dispatch( { type: 'LOAD_ERROR', requestId, error } );
				return { status: 'error', error };
			}
		},
		[ api, boot ]
	);

	useEffect( () => {
		const ac = new AbortController();
		void load( ac.signal );
		return () => ac.abort();
	}, [ load ] );

	useEffect( () => {
		setSelected( ( s ) =>
			getSelectedLanguage( s, state.language, state.languages )
		);
	}, [ state.language, state.languages ] );

	const mutate = useCallback(
		async ( fn, after, { skipReload = false } = {} ) => {
			if ( locked.current ) {
				return;
			}
			locked.current = true;
			const operationId = nextRequest();
			dispatch( { type: 'MUTATION_START', operationId } );
			try {
				const saved = await save();
				const res = await fn();
				if ( res?.cancelled ) {
					dispatch( { type: 'MUTATION_CANCEL', operationId } );
					return;
				}
				if ( ! mounted.current ) {
					return;
				}
				if ( ! skipReload ) {
					const r = await load();
					if ( r.status === 'error' ) {
						throw r.error;
					}
					if ( r.status !== 'loaded' ) {
						return;
					}
				}
				dispatch( {
					type: 'MUTATION_SUCCESS',
					operationId,
					message: __(
						'Translations updated.',
						'presswow-multilanguage'
					),
				} );
				if ( after ) {
					await after( res );
				} else if ( saved?.promoted ) {
					await nav( editUrl( boot.editUrlTemplate, boot.postId ) );
				}
			} catch ( error ) {
				if ( mounted.current ) {
					dispatch( { type: 'MUTATION_ERROR', operationId, error } );
				}
			} finally {
				locked.current = false;
			}
		},
		[ boot.editUrlTemplate, boot.postId, load, nav, save ]
	);

	const model = useMemo(
		() =>
			buildSidebarModel( {
				state,
				bootstrap: boot,
				selectedLanguage: selected,
			} ),
		[ state, boot, selected ]
	);

	const actions = useMemo(
		() => ( {
			reload: load,
			clearError: () => dispatch( { type: 'CLEAR_ERROR' } ),
			clearSuccess: () => dispatch( { type: 'CLEAR_SUCCESS' } ),
			selectLanguage: setSelected,
			changeLanguage: () =>
				mutate( () =>
					api.changeLanguage( boot, model.selectedLanguage )
				),
			createTranslation: ( code ) =>
				mutate(
					() => api.createTranslation( boot, code ),
					( r ) => nav( editUrl( boot.editUrlTemplate, r.id ) ),
					{ skipReload: true }
				),
			unlinkTranslation: () =>
				mutate( () => api.unlinkTranslation( boot ) ),
			linkTranslation: ( id, lang ) =>
				mutate( () => linkWithConfirm( api, boot, confirm, id, lang ) ),
			searchCandidates: ( s, sig ) =>
				api.searchLinkCandidates( boot, s, sig ),
		} ),
		[ api, boot, confirm, load, model.selectedLanguage, mutate, nav ]
	);

	return { state, model, actions };
}
