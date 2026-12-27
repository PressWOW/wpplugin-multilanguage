import { PanelBody } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { LanguageRow } from './LanguageRow';

export function LanguagesPanel( { model, currentId, disabled, onCreate } ) {
	return (
		<PanelBody
			title={ __( 'Languages', 'presswow-multilanguage' ) }
			initialOpen
		>
			<ul className="pwmlang-editor__languages">
				{ model.displayLanguages.map( ( language ) => (
					<LanguageRow
						key={ language.code }
						language={ language }
						translation={ model.translationMap.get(
							language.code
						) }
						currentId={ currentId }
						disabled={ disabled }
						onCreate={ onCreate }
					/>
				) ) }
			</ul>
		</PanelBody>
	);
}
