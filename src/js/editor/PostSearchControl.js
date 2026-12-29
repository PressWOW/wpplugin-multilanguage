import { ComboboxControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const IDLE = { results: [], phase: 'idle' };
const CHAIN_PATH =
	'M15.6 7.2H14v1.5h1.6c2 0 3.7 1.7 3.7 3.7s-1.7 3.7-3.7 3.7H14v1.5h1.6c2.8 0 5.2-2.3 5.2-5.2 0-2.9-2.3-5.2-5.2-5.2zM4.7 12.4c0-2 1.7-3.7 3.7-3.7H10V7.2H8.4c-2.9 0-5.2 2.3-5.2 5.2 0 2.9 2.3 5.2 5.2 5.2H10v-1.5H8.4c-2 0-3.7-1.7-3.7-3.7zm4.6.9h5.3v-1.5H9.3v1.5z';

const renderCandidate = ( { item: { candidate: c } } ) => (
	<span className="pwmlang-editor__candidate">
		<span>{ c.title }</span>
		<span className="pwmlang-editor__flag" aria-hidden="true">
			{ c.flag_url ? <img src={ c.flag_url } alt="" /> : null }
		</span>
		{ c.in_other_group && (
			<svg
				className="pwmlang-editor__chain"
				viewBox="0 0 24 24"
				width="16"
				height="16"
				aria-label={ __(
					'In another translation group',
					'presswow-multilanguage'
				) }
				role="img"
			>
				<path fill="currentColor" d={ CHAIN_PATH } />
			</svg>
		) }
		<span className="screen-reader-text">
			{ c.language_name || __( 'No language', 'presswow-multilanguage' ) }
		</span>
	</span>
);

export function PostSearchControl( { value, onChange, onSearch, disabled } ) {
	const [ { results, phase }, setSearch ] = useState( IDLE );
	const [ filter, setFilter ] = useState( '' );
	const timer = useRef();
	const req = useRef();
	const seq = useRef( 0 );

	useEffect(
		() => () => {
			window.clearTimeout( timer.current );
			req.current?.abort();
		},
		[]
	);

	const changeFilter = ( next ) => {
		const query = next.slice( 0, 100 ).trim();
		const id = ++seq.current;
		window.clearTimeout( timer.current );
		req.current?.abort();
		req.current = undefined;
		setFilter( query );
		setSearch( IDLE );
		if ( value && query && query !== value.title ) {
			onChange( null );
		}
		if ( ! query ) {
			return;
		}
		timer.current = window.setTimeout( async () => {
			const ac = new AbortController();
			req.current = ac;
			setSearch( { results: [], phase: 'loading' } );
			try {
				const found = await onSearch( query, ac.signal );
				if ( id === seq.current ) {
					setSearch( {
						results: Array.isArray( found ) ? found : [],
						phase: 'done',
					} );
				}
			} catch ( err ) {
				if ( err?.name !== 'AbortError' && id === seq.current ) {
					setSearch( { results: [], phase: 'error' } );
				}
			}
		}, 250 );
	};

	const options = results.map( ( c ) => ( {
		label:
			value?.id === c.id ? c.title : `${ c.title } ${ c.id } ${ filter }`,
		value: String( c.id ),
		candidate: c,
	} ) );
	if ( value && ! options.some( ( o ) => o.value === String( value.id ) ) ) {
		options.push( {
			label: value.title,
			value: String( value.id ),
			candidate: value,
		} );
	}

	let statusText = '';
	if ( phase === 'error' ) {
		statusText = __(
			'Posts could not be loaded. Try again.',
			'presswow-multilanguage'
		);
	} else if ( phase === 'done' && ! results.length ) {
		statusText = __( 'No posts found.', 'presswow-multilanguage' );
	}

	return (
		<fieldset className="pwmlang-editor__post-search" disabled={ disabled }>
			<ComboboxControl
				label={ __( 'Post', 'presswow-multilanguage' ) }
				value={ value ? String( value.id ) : null }
				options={ options }
				onChange={ ( id ) =>
					onChange(
						options.find( ( o ) => o.value === id )?.candidate ||
							null
					)
				}
				onFilterValueChange={ changeFilter }
				expandOnFocus={ false }
				isLoading={ phase === 'loading' }
				disabled={ disabled }
				allowReset
				__experimentalRenderItem={ renderCandidate }
			/>
			{ statusText && (
				<p className="pwmlang-editor__search-status" role="status">
					{ statusText }
				</p>
			) }
		</fieldset>
	);
}
