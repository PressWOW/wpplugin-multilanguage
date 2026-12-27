import { PanelBody } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { GroupActions } from './GroupActions';

export function TranslationGroupPanel( props ) {
	return (
		<PanelBody
			title={ __( 'Advanced', 'presswow-multilanguage' ) }
			initialOpen={ false }
		>
			<GroupActions { ...props } />
		</PanelBody>
	);
}
