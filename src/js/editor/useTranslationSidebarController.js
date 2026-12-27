import {
	useCallback,
	useEffect,
	useReducer,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { buildSidebarModel, getSelectedLanguage } from './sidebarModel';
import { INITIAL_STATE, editorReducer, nextRequest } from './store';

export function useTranslationSidebarController( {
	bootstrap,
	apiClient,
	navigate,
	saveEditor,
	confirmAction,
} ) {
	const [ state, dispatch ] = useReducer( editorReducer, INITIAL_STATE );
	const [ selectedLanguage, setSelectedLanguage ] = useState( '' );
	const mounted = useRef( true );
	const mutationLocked = useRef( false );
	const latestLoad = useRef( 0 );

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	const load = useCallback(
		async ( signal ) => {
			const requestId = nextRequest();
			latestLoad.current = requestId;
			dispatch( { type: 'LOAD_START', requestId } );
			try {
				const payload = await apiClient.getEditorState(
					bootstrap,
					signal
				);
				if ( ! mounted.current ) {
					return { status: 'unmounted' };
				}
				if ( requestId !== latestLoad.current ) {
					return { status: 'stale' };
				}
				dispatch( { type: 'LOAD_SUCCESS', requestId, payload } );
				return { status: 'loaded' };
			} catch ( error ) {
				if ( 'AbortError' === error?.name ) {
					return { status: 'aborted' };
				}
				if ( ! mounted.current ) {
					return { status: 'unmounted' };
				}
				if ( requestId !== latestLoad.current ) {
					return { status: 'stale' };
				}
				dispatch( { type: 'LOAD_ERROR', requestId, error } );
				return { status: 'error', error };
			}
		},
		[ apiClient, bootstrap ]
	);

	useEffect( () => {
		const controller = new AbortController();
		void load( controller.signal );
		return () => controller.abort();
	}, [ load ] );

	useEffect( () => {
		setSelectedLanguage( ( selected ) =>
			getSelectedLanguage( selected, state.language, state.languages )
		);
	}, [ state.language, state.languages ] );

	const mutate = useCallback(
		async ( callback, after ) => {
			if ( state.saving || mutationLocked.current ) {
				return;
			}
			mutationLocked.current = true;
			const operationId = nextRequest();
			dispatch( { type: 'MUTATION_START', operationId } );
			try {
				const saveResult = await saveEditor();
				const result = await callback();
				if ( result?.cancelled ) {
					dispatch( { type: 'MUTATION_CANCEL', operationId } );
					return;
				}
				if ( ! mounted.current ) {
					return;
				}
				const reload = await load();
				if ( 'error' === reload.status ) {
					throw reload.error;
				}
				if ( 'loaded' !== reload.status ) {
					return;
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
					await after( result );
				} else if ( saveResult?.promoted ) {
					await navigate(
						bootstrap.editUrlTemplate.replace(
							'{id}',
							String( bootstrap.postId )
						)
					);
				}
			} catch ( error ) {
				if ( mounted.current ) {
					dispatch( { type: 'MUTATION_ERROR', operationId, error } );
				}
			} finally {
				mutationLocked.current = false;
			}
		},
		[
			bootstrap.editUrlTemplate,
			bootstrap.postId,
			load,
			navigate,
			saveEditor,
			state.saving,
		]
	);

	const linkTranslation = useCallback(
		( id, language ) =>
			mutate( async () => {
				let token = '';
				for ( let attempt = 0; attempt < 3; attempt++ ) {
					try {
						return await apiClient.linkTranslation(
							bootstrap,
							id,
							language,
							token
						);
					} catch ( error ) {
						if ( 'pwmlang_confirmation_required' !== error?.code ) {
							throw error;
						}
						const effects = [ ...error.effects ].sort();
						let message = '';
						if (
							effects.includes( 'leave_other_group' ) &&
							effects.includes( 'replace_occupied_language' )
						) {
							message = __(
								'This post is in another translation group, and this language already has a translation here. Move it to this group and replace the current translation? No post will be deleted.',
								'presswow-multilanguage'
							);
						} else if ( effects.includes( 'leave_other_group' ) ) {
							message = __(
								'This post is in another translation group. Move it to this group? No post will be deleted.',
								'presswow-multilanguage'
							);
						} else if (
							effects.includes( 'replace_occupied_language' )
						) {
							message = __(
								'This language already has a translation. Replace it in this group? No post will be deleted.',
								'presswow-multilanguage'
							);
						}
						if ( ! message || ! error.confirmationToken ) {
							throw error;
						}
						if ( ! confirmAction( message ) ) {
							return { cancelled: true };
						}
						token = error.confirmationToken;
					}
				}
				throw new Error(
					'Translation state kept changing during confirmation.'
				);
			} ),
		[ apiClient, bootstrap, confirmAction, mutate ]
	);

	const model = buildSidebarModel( { state, bootstrap, selectedLanguage } );

	return {
		state,
		model,
		actions: {
			reload: load,
			clearError: () => dispatch( { type: 'CLEAR_ERROR' } ),
			clearSuccess: () => dispatch( { type: 'CLEAR_SUCCESS' } ),
			selectLanguage: setSelectedLanguage,
			changeLanguage: () =>
				mutate( () =>
					apiClient.changeLanguage(
						bootstrap,
						model.selectedLanguage
					)
				),
			createTranslation: ( code ) =>
				mutate(
					() => apiClient.createTranslation( bootstrap, code ),
					( result ) =>
						navigate(
							bootstrap.editUrlTemplate.replace(
								'{id}',
								String( result.id )
							)
						)
				),
			unlinkTranslation: () =>
				mutate( () => apiClient.unlinkTranslation( bootstrap ) ),
			linkTranslation,
			searchCandidates: ( search, signal ) =>
				apiClient.searchLinkCandidates( bootstrap, search, signal ),
		},
	};
}
