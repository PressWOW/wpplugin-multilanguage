/** Native language selector with the configured selected flag beside it. */

import { SelectControl } from '@wordpress/components';
import { LanguageFlag } from './LanguageFlag';
import { getLanguageLabel } from './sidebarModel';

export function LanguageSelect( { languages, value, ...props } ) {
	const selected = languages.find( ( language ) => language.code === value );
	const options = languages.map( ( language ) => ( {
		label: getLanguageLabel( language ),
		value: language.code,
	} ) );

	return (
		<div className="pwmlang-editor__language-select">
			<LanguageFlag language={ selected } />
			<SelectControl { ...props } value={ value } options={ options } />
		</div>
	);
}
