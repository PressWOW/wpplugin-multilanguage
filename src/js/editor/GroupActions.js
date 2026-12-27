/** Translation group mutation controls. */

import { Button } from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { LanguageSelect } from './LanguageSelect';
import { PostSearchControl } from './PostSearchControl';

const firstAvailableLanguage = ( languages, translations ) => {
	const occupied = new Set( translations.map( ( item ) => item.language ) );
	return (
		languages.find( ( language ) => ! occupied.has( language.code ) )
			?.code ||
		languages[ 0 ]?.code ||
		''
	);
};

export function GroupActions( {
	languages,
	translations,
	grouped,
	disabled,
	onUnlink,
	onLink,
	onSearch,
} ) {
	const writableLanguages = useMemo(
		() =>
			languages.filter(
				( language ) =>
					false !== language.active && false !== language.writable
			),
		[ languages ]
	);
	const [ candidate, setCandidate ] = useState( null );
	const [ language, setLanguage ] = useState( () =>
		firstAvailableLanguage( writableLanguages, translations )
	);

	useEffect( () => {
		const codes = writableLanguages.map( ( item ) => item.code );
		setLanguage( ( current ) =>
			codes.includes( current )
				? current
				: firstAvailableLanguage( writableLanguages, translations )
		);
	}, [ writableLanguages, translations ] );

	const selectedLanguage = writableLanguages.find(
		( item ) => item.code === language
	);
	let impact = '';
	if ( candidate && selectedLanguage && candidate.language !== language ) {
		impact = candidate.language_name
			? sprintf(
					/* translators: 1: Current language, 2: New language. */
					__(
						'Currently %1$s. Its language will change to %2$s when linked.',
						'presswow-multilanguage'
					),
					candidate.language_name,
					selectedLanguage.native_name || selectedLanguage.name
				)
			: sprintf(
					/* translators: %s: New language. */
					__(
						'No language assigned. It will use %s when linked.',
						'presswow-multilanguage'
					),
					selectedLanguage.native_name || selectedLanguage.name
				);
	}

	const submit = ( event ) => {
		event.preventDefault();
		if ( candidate && language ) {
			onLink( candidate.id, language );
		}
	};

	return (
		<>
			{ grouped && (
				<Button
					variant="secondary"
					isDestructive
					disabled={ disabled }
					onClick={ onUnlink }
				>
					{ __(
						'Remove from translations',
						'presswow-multilanguage'
					) }
				</Button>
			) }
			<form className="pwmlang-editor__link-form" onSubmit={ submit }>
				<strong>
					{ __(
						'Add an existing translation',
						'presswow-multilanguage'
					) }
				</strong>
				<p className="pwmlang-editor__link-help">
					{ __(
						'Choose a post that already exists and assign its language in this translation group.',
						'presswow-multilanguage'
					) }
				</p>
				<PostSearchControl
					value={ candidate }
					onChange={ setCandidate }
					onSearch={ onSearch }
					disabled={ disabled }
				/>
				<LanguageSelect
					label={ __(
						'Translation language',
						'presswow-multilanguage'
					) }
					languages={ writableLanguages }
					value={ language }
					onChange={ setLanguage }
					disabled={ disabled }
				/>
				{ impact && (
					<p className="pwmlang-editor__link-impact">{ impact }</p>
				) }
				<Button
					variant="secondary"
					type="submit"
					disabled={ disabled || ! candidate || ! language }
				>
					{ __( 'Add translation', 'presswow-multilanguage' ) }
				</Button>
			</form>
		</>
	);
}
