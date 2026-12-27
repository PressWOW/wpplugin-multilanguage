import { Button, PanelBody } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { LanguageSelect } from './LanguageSelect';

export function CurrentPostPanel( {
	model,
	currentLanguage,
	disabled,
	onSelect,
	onChange,
} ) {
	return (
		<PanelBody
			title={ __( 'Post language', 'presswow-multilanguage' ) }
			initialOpen={ false }
		>
			<div className="pwmlang-editor__language-control">
				<LanguageSelect
					label={ __( 'Language', 'presswow-multilanguage' ) }
					languages={ model.writableLanguages }
					value={ model.selectedLanguage }
					onChange={ onSelect }
					disabled={ disabled }
				/>
				<Button
					variant="primary"
					isBusy={ disabled }
					disabled={
						disabled ||
						! model.selectedLanguage ||
						model.selectedLanguage === currentLanguage
					}
					onClick={ onChange }
				>
					{ __( 'Change language', 'presswow-multilanguage' ) }
				</Button>
			</div>
		</PanelBody>
	);
}
