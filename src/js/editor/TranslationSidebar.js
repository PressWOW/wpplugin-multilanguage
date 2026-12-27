/** Gutenberg translation sidebar. */
import { Spinner } from '@wordpress/components';
import { PluginSidebar } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import * as defaultApi from './api';
import { CurrentPostPanel } from './CurrentPostPanel';
import { LanguagesPanel } from './LanguagesPanel';
import { Notices } from './Notices';
import { saveCurrentPost } from './save';
import { TranslationGroupPanel } from './TranslationGroupPanel';
import { useTranslationSidebarController } from './useTranslationSidebarController';

const defaultNavigate = ( url ) => window.location.assign( url );
// eslint-disable-next-line no-alert
const defaultConfirm = ( message ) => window.confirm( message );

export function TranslationSidebar( {
	bootstrap,
	apiClient = defaultApi,
	navigate = defaultNavigate,
	saveEditor = saveCurrentPost,
	confirmAction = defaultConfirm,
} ) {
	const { state, model, actions } = useTranslationSidebarController( {
		bootstrap,
		apiClient,
		navigate,
		saveEditor,
		confirmAction,
	} );
	return (
		<PluginSidebar
			name="pwmlang-translations"
			title={ __( 'Translations', 'presswow-multilanguage' ) }
		>
			<div className="pwmlang-editor">
				<Notices
					error={ state.error }
					success={ state.success }
					onDismissError={ actions.clearError }
					onDismissSuccess={ actions.clearSuccess }
				/>
				{ state.loading && 0 === state.languages.length ? (
					<p className="pwmlang-editor__loading">
						<Spinner />
						{ __(
							'Loading translations…',
							'presswow-multilanguage'
						) }
					</p>
				) : (
					<>
						<LanguagesPanel
							model={ model }
							currentId={ bootstrap.postId }
							disabled={ state.saving }
							onCreate={ actions.createTranslation }
						/>
						<CurrentPostPanel
							model={ model }
							currentLanguage={ state.language }
							disabled={ state.saving }
							onSelect={ actions.selectLanguage }
							onChange={ actions.changeLanguage }
						/>
						<TranslationGroupPanel
							languages={ state.languages }
							translations={ state.translations }
							grouped={ model.grouped }
							disabled={ state.saving }
							onUnlink={ actions.unlinkTranslation }
							onLink={ actions.linkTranslation }
							onSearch={ actions.searchCandidates }
						/>
					</>
				) }
			</div>
		</PluginSidebar>
	);
}
