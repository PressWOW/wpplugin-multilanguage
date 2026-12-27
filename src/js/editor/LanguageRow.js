/**
 * One active-language translation status row.
 */

import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { LanguageFlag } from './LanguageFlag';

export function LanguageRow( {
	language,
	translation,
	currentId,
	disabled,
	onCreate,
} ) {
	const label =
		language.native_name || language.name || language.code.toUpperCase();
	const isCurrent = translation?.id === currentId;
	const canEdit = translation?.editable && translation?.edit_url;
	const unavailable =
		translation &&
		! [ 'active_editable', 'active_viewable' ].includes(
			translation.state
		) &&
		undefined !== translation.state;
	let actionLabel = __( 'View', 'presswow-multilanguage' );
	if ( canEdit ) {
		actionLabel = __( 'Edit', 'presswow-multilanguage' );
	}
	if ( isCurrent ) {
		actionLabel = __( 'Editing', 'presswow-multilanguage' );
	}
	let action;
	if ( unavailable ) {
		action = (
			<span
				className="pwmlang-editor__unavailable"
				aria-label={ sprintf(
					/* translators: %s: Language name. */
					__(
						'%s translation is unavailable',
						'presswow-multilanguage'
					),
					label
				) }
			>
				{ __( 'Unavailable', 'presswow-multilanguage' ) }
			</span>
		);
	} else if ( translation ) {
		action = isCurrent ? (
			<span className="pwmlang-editor__current">
				{ __( 'Current', 'presswow-multilanguage' ) }
			</span>
		) : (
			<a
				href={ canEdit ? translation.edit_url : translation.url }
				aria-label={ sprintf(
					/* translators: 1: Action, 2: Language name. */
					__( '%1$s %2$s translation', 'presswow-multilanguage' ),
					actionLabel,
					label
				) }
				aria-current={ isCurrent ? 'page' : undefined }
			>
				{ actionLabel }
			</a>
		);
	} else {
		action = (
			<Button
				variant="secondary"
				size="small"
				disabled={ disabled }
				onClick={ () => onCreate( language.code ) }
				aria-label={ sprintf(
					/* translators: %s: Language name. */
					__( 'Create %s translation', 'presswow-multilanguage' ),
					label
				) }
			>
				{ __( 'Add', 'presswow-multilanguage' ) }
			</Button>
		);
	}

	return (
		<li className="pwmlang-editor__language-row">
			<span className="pwmlang-editor__language-name">
				<LanguageFlag language={ language } />
				<strong>{ label }</strong>
			</span>
			{ action }
		</li>
	);
}
