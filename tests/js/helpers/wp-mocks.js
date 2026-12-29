/**
 * Shared WordPress mocks, DOM helpers, and fixture factories for JS unit tests.
 */
/* global jest */

import { act } from 'react';
import { createRoot } from 'react-dom/client';

export const $ = ( s, r = document ) => r.querySelector( s );
export const $$ = ( s, r = document ) => [ ...r.querySelectorAll( s ) ];
export const HIDDEN = [ 'occupied_hidden', 'trashed', 'stale_missing_object' ];
export const i18n = () => ( {
	__: ( t ) => t,
	sprintf: ( p, ...v ) =>
		v.reduce( ( s, x ) => s.replace( /%(?:\d+\$)?[ds]/, x ), p ),
} );
export const af = () => ( { __esModule: true, default: jest.fn() } );
export const ed = () => ( {
	PluginSidebar: ( { children, title } ) => (
		<aside aria-label={ title }>{ children }</aside>
	),
} );
export const pl = () => ( { registerPlugin: jest.fn() } );
export const data = () => ( {
	select: () => ( {
		isEditedPostDirty: () => false,
		didPostSaveRequestFail: () => false,
	} ),
	dispatch: () => ( { savePost: jest.fn().mockResolvedValue() } ),
} );
const opt = ( { value, label } ) => (
	<option key={ value } value={ value }>
		{ label }
	</option>
);
export const ui = () => ( {
	Button: ( { type = 'button', isBusy, ...p } ) => {
		delete p.isDestructive;
		return (
			<button type={ type } aria-busy={ isBusy || undefined } { ...p } />
		);
	},
	SelectControl: ( { label, options, onChange, ...p } ) => (
		<select
			aria-label={ label }
			onChange={ ( e ) => onChange( e.target.value ) }
			{ ...p }
		>
			{ options.map( opt ) }
		</select>
	),
	Notice: ( { children } ) => <div>{ children }</div>,
	ComboboxControl: ( p ) => (
		<div>
			<input
				aria-label={ p.label }
				role="combobox"
				aria-expanded="false"
				aria-controls="cand-opts"
				disabled={ p.disabled }
				aria-busy={ p.isLoading || undefined }
				onChange={ ( e ) => p.onFilterValueChange( e.target.value ) }
			/>
			<span id="cand-opts">
				{ p.options.map( ( item ) => (
					<button
						key={ item.value }
						type="button"
						className="candidate-option"
						onClick={ () => p.onChange( item.value ) }
					>
						{ p.__experimentalRenderItem( { item } ) }
					</button>
				) ) }
			</span>
		</div>
	),
	Spinner: () => <span role="status">Loading</span>,
	PanelBody: ( { children, title } ) => (
		<section aria-label={ title }>{ children }</section>
	),
} );
export const deferred = () => {
	const d = {};
	d.promise = new Promise( ( resolve, reject ) =>
		Object.assign( d, { resolve, reject } )
	);
	return d;
};
export const actAsync = ( fn ) => act( async () => fn() );
export const flush = () => actAsync( () => Promise.resolve() );
export const settle = () => new Promise( ( r ) => setTimeout( r, 0 ) );
export const advance = ( ms ) =>
	actAsync( async () => {
		jest.advanceTimersByTime( ms );
		await Promise.resolve();
	} );
export const restoreConfirm = () =>
	jest.isMockFunction( window.confirm ) && window.confirm.mockRestore();
export const setInputValue = ( node, value ) => {
	const Ctor =
		node.tagName === 'SELECT'
			? window.HTMLSelectElement
			: window.HTMLInputElement;
	Object.getOwnPropertyDescriptor( Ctor.prototype, 'value' ).set.call(
		node,
		value
	);
	[ 'input', 'change' ].forEach( ( t ) =>
		node.dispatchEvent( new Event( t, { bubbles: true } ) )
	);
};
export async function pickCandidate( m, input, text ) {
	jest.useFakeTimers();
	await actAsync( () => setInputValue( input, text ) );
	await advance( 250 );
	jest.useRealTimers();
	await actAsync( () => m.$( '.candidate-option' ).click() );
}
export function mountReact() {
	global.IS_REACT_ACT_ENVIRONMENT = true;
	const el = document.body.appendChild( document.createElement( 'div' ) );
	let root = null;
	const unmount = () => {
		const r = root;
		root = null;
		return r ? actAsync( () => r.unmount() ) : undefined;
	};
	return {
		container: el,
		$: ( s ) => $( s, el ),
		$$: ( s ) => $$( s, el ),
		render: ( n ) =>
			actAsync( () => ( root ||= createRoot( el ) ).render( n ) ),
		unmount,
		cleanup: async () => {
			await unmount();
			el.remove();
		},
	};
}
const EDIT = '/wp-admin/post.php?post={id}&action=edit';
const res = ( v ) => jest.fn().mockResolvedValue( v );
const lang = ( code, name, nativeName, def = false ) => ( {
	code,
	name,
	native_name: nativeName,
	default: def,
	active: true,
	writable: true,
	flag_url: `/${ code }.svg`,
} );
export const createBootstrap = ( o ) => ( {
	postId: 41,
	postType: 'post',
	nonce: 'rest-nonce',
	editUrlTemplate: EDIT,
	...o,
} );
export const createLanguages = () => [
	lang( 'de', 'German', 'Deutsch', true ),
	lang( 'en', 'English', 'English' ),
];
export const createTranslation = ( o ) => ( {
	language: 'de',
	id: 41,
	url: '/de/example/',
	editable: true,
	edit_url: EDIT.replace( '{id}', 41 ),
	...o,
} );
export const createEditorState = ( o ) => ( {
	id: 41,
	kind: 'post',
	language: 'de',
	grouped: true,
	languages: createLanguages(),
	translations: [ createTranslation() ],
	...o,
} );
export const createCandidate = ( id, title, o ) => ( {
	id,
	title,
	language: 'de',
	language_name: 'Deutsch',
	flag_url: '/de.svg',
	in_other_group: false,
	...o,
} );
export const confirmError = ( effects, confirmationToken ) => ( {
	code: 'pwmlang_confirmation_required',
	effects,
	confirmationToken,
} );
export const createEditorApiMock = ( initial = createEditorState() ) => ( {
	getEditorState: res( initial ),
	createTranslation: res( { id: 52 } ),
	changeLanguage: res( { language: 'en' } ),
	unlinkTranslation: res( { translations: {} } ),
	linkTranslation: res( { translations: { de: 41, en: 52 } } ),
	searchLinkCandidates: res( [] ),
} );
