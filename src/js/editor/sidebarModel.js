/**
 * Pure derived data for the translation sidebar.
 */

export const getLanguageLabel = ( language ) =>
	language.native_name || language.name || language.code.toUpperCase();

export const getLanguageOptions = ( languages ) =>
	languages.map( ( language ) => ( {
		label: getLanguageLabel( language ),
		value: language.code,
	} ) );

export function getSelectedLanguage( selected, current, languages ) {
	const codes = languages.map( ( language ) => language.code );
	if ( codes.includes( selected ) ) {
		return selected;
	}
	return codes.includes( current ) ? current : codes[ 0 ] || '';
}

export function buildSidebarModel( { state, bootstrap, selectedLanguage } ) {
	const current = state.languages.find(
		( language ) => language.code === state.language
	);
	const displayLanguages =
		current || ! state.language
			? state.languages
			: [
					{
						code: state.language,
						name: state.language.toUpperCase(),
						native_name: state.language.toUpperCase(),
						active: false,
					},
					...state.languages,
				];
	const effectiveTranslations =
		state.grouped || ! state.language
			? state.translations
			: [
					...state.translations,
					{
						language: state.language,
						id: bootstrap.postId,
						url: '',
						editable: true,
						edit_url: bootstrap.editUrlTemplate.replace(
							'{id}',
							String( bootstrap.postId )
						),
					},
				];
	const members = Array.isArray( state.members ) ? state.members : [];
	const disclosedByLanguage = new Map(
		effectiveTranslations.map( ( item ) => [ item.language, item ] )
	);
	const translationRows = members.length
		? members.map( ( member ) => ( {
				...disclosedByLanguage.get( member.language ),
				...member,
			} ) )
		: effectiveTranslations;
	const writableLanguages = state.languages.filter(
		( language ) => false !== language.active && false !== language.writable
	);

	return {
		displayLanguages,
		grouped: true === state.grouped,
		writableLanguages,
		languageOptions: getLanguageOptions( writableLanguages ),
		selectedLanguage: getSelectedLanguage(
			selectedLanguage,
			state.language,
			writableLanguages
		),
		translationMap: new Map(
			translationRows.map( ( item ) => [ item.language, item ] )
		),
	};
}
