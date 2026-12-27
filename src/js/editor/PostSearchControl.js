/** Debounced, cancellation-safe Gutenberg post search. */

import { ComboboxControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { LanguageFlag } from './LanguageFlag';

const MAX_SEARCH_LENGTH = 100;
const SEARCH_DELAY = 250;

export function PostSearchControl( { value, onChange, onSearch, disabled } ) {
	const [ results, setResults ] = useState( [] );
	const [ loading, setLoading ] = useState( false );
	const [ searched, setSearched ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const [ filter, setFilter ] = useState( '' );
	const timer = useRef();
	const request = useRef();
	const sequence = useRef( 0 );

	useEffect(
		() => () => {
			window.clearTimeout( timer.current );
			request.current?.abort();
		},
		[]
	);

	const changeFilter = ( nextValue ) => {
		const query = nextValue.slice( 0, MAX_SEARCH_LENGTH ).trim();
		setFilter( query );
		const currentSequence = ++sequence.current;
		window.clearTimeout( timer.current );
		request.current?.abort();
		request.current = undefined;
		setResults( [] );
		setLoading( false );
		setSearched( false );
		setFailed( false );
		if ( value && query && query !== value.title ) {
			onChange( null );
		}
		if ( ! query ) {
			return;
		}
		timer.current = window.setTimeout( async () => {
			const controller = new AbortController();
			request.current = controller;
			setLoading( true );
			try {
				const candidates = await onSearch( query, controller.signal );
				if ( currentSequence !== sequence.current ) {
					return;
				}
				setResults( Array.isArray( candidates ) ? candidates : [] );
				setSearched( true );
			} catch ( error ) {
				if (
					'AbortError' !== error?.name &&
					currentSequence === sequence.current
				) {
					setFailed( true );
					setSearched( true );
				}
			} finally {
				if ( currentSequence === sequence.current ) {
					setLoading( false );
				}
			}
		}, SEARCH_DELAY );
	};

	const options = results.map( ( candidate ) => ( {
		label:
			value?.id === candidate.id
				? candidate.title
				: `${ candidate.title } ${ candidate.id } ${ filter }`,
		value: String( candidate.id ),
		candidate,
	} ) );
	if (
		value &&
		! options.some( ( option ) => option.value === String( value.id ) )
	) {
		options.push( {
			label: value.title,
			value: String( value.id ),
			candidate: value,
		} );
	}

	return (
		<fieldset className="pwmlang-editor__post-search" disabled={ disabled }>
			<ComboboxControl
				label={ __( 'Post', 'presswow-multilanguage' ) }
				value={ value ? String( value.id ) : null }
				options={ options }
				onChange={ ( id ) =>
					onChange(
						options.find( ( option ) => option.value === id )
							?.candidate || null
					)
				}
				onFilterValueChange={ changeFilter }
				expandOnFocus={ false }
				isLoading={ loading }
				disabled={ disabled }
				allowReset
				__experimentalRenderItem={ ( { item } ) => (
					<span className="pwmlang-editor__candidate">
						<span>{ item.candidate.title }</span>
						<LanguageFlag language={ item.candidate } />
						{ item.candidate.in_other_group && (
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
								<path
									fill="currentColor"
									d="M15.6 7.2H14v1.5h1.6c2 0 3.7 1.7 3.7 3.7s-1.7 3.7-3.7 3.7H14v1.5h1.6c2.8 0 5.2-2.3 5.2-5.2 0-2.9-2.3-5.2-5.2-5.2zM4.7 12.4c0-2 1.7-3.7 3.7-3.7H10V7.2H8.4c-2.9 0-5.2 2.3-5.2 5.2 0 2.9 2.3 5.2 5.2 5.2H10v-1.5H8.4c-2 0-3.7-1.7-3.7-3.7zm4.6.9h5.3v-1.5H9.3v1.5z"
								/>
							</svg>
						) }
						<span className="screen-reader-text">
							{ item.candidate.language_name ||
								__( 'No language', 'presswow-multilanguage' ) }
						</span>
					</span>
				) }
			/>
			{ searched && ! loading && ! failed && 0 === results.length && (
				<p className="pwmlang-editor__search-status" role="status">
					{ __( 'No posts found.', 'presswow-multilanguage' ) }
				</p>
			) }
			{ failed && (
				<p className="pwmlang-editor__search-status" role="status">
					{ __(
						'Posts could not be loaded. Try again.',
						'presswow-multilanguage'
					) }
				</p>
			) }
		</fieldset>
	);
}
