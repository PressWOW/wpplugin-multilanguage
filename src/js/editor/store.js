/**
 * Translation-sidebar state machine.
 */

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

let requestSequence = 0;

export const nextRequest = () => ++requestSequence;

export function editorReducer( state, action ) {
	switch ( action.type ) {
		case 'LOAD_START':
			return {
				...state,
				loading: true,
				requestId: action.requestId,
				error: null,
			};
		case 'LOAD_SUCCESS':
			if ( action.requestId !== state.requestId ) {
				return state;
			}
			return {
				...state,
				...action.payload,
				loading: false,
				saving: false,
				error: null,
			};
		case 'LOAD_ERROR':
			if ( action.requestId !== state.requestId ) {
				return state;
			}
			return {
				...state,
				loading: false,
				saving: false,
				error: action.error,
			};
		case 'MUTATION_START':
			return {
				...state,
				saving: true,
				operationId: action.operationId,
				error: null,
				success: null,
			};
		case 'MUTATION_ERROR':
			if ( action.operationId !== state.operationId ) {
				return state;
			}
			return { ...state, saving: false, error: action.error };
		case 'MUTATION_SUCCESS':
			if ( action.operationId !== state.operationId ) {
				return state;
			}
			return {
				...state,
				saving: false,
				error: null,
				success: action.message,
			};
		case 'MUTATION_CANCEL':
			if ( action.operationId !== state.operationId ) {
				return state;
			}
			return { ...state, saving: false, error: null, success: null };
		case 'CLEAR_ERROR':
			return { ...state, error: null };
		case 'CLEAR_SUCCESS':
			return { ...state, success: null };
		default:
			return state;
	}
}
