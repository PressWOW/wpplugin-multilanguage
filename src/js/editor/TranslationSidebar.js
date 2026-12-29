import {
	Button,
	Notice,
	PanelBody,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { PluginSidebar } from '@wordpress/editor';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import * as defaultApi from './api';
import { PostSearchControl } from './PostSearchControl';
import { saveCurrentPost } from './save';
import {
	getLanguageLabel,
	getLanguageOptions,
	isWritableLanguage,
	useTranslationSidebarController,
} from './useTranslationSidebar';

const defaultNavigate = ( url ) => window.location.assign( url );
// eslint-disable-next-line no-alert -- Approved native confirmation for destructive group changes.
const defaultConfirm = ( msg ) => window.confirm( msg );
const ACTIVE = new Set( [ 'active_editable', 'active_viewable' ] );

export const LanguageFlag = ( { language, decorative = true } ) => (
	<span
		className="pwmlang-editor__flag"
		aria-hidden={ decorative || undefined }
	>
		{ language?.flag_url ? (
			<img
				src={ language.flag_url }
				alt={ decorative ? '' : getLanguageLabel( language ) }
			/>
		) : null }
	</span>
);

export const LanguageSelect = ( { languages, value, ...props } ) => (
	<div className="pwmlang-editor__language-select">
		<LanguageFlag
			language={ languages.find( ( l ) => l.code === value ) }
		/>
		<SelectControl
			{ ...props }
			value={ value }
			options={ getLanguageOptions( languages ) }
		/>
	</div>
);

function rowAction( lang, tr, currentId, disabled, onCreate, label ) {
	if ( tr?.state !== undefined && ! ACTIVE.has( tr.state ) ) {
		const aria = sprintf(
			/* translators: %s: Language name. */
			__( '%s translation is unavailable', 'presswow-multilanguage' ),
			label
		);
		return (
			<span className="pwmlang-editor__unavailable" aria-label={ aria }>
				{ __( 'Unavailable', 'presswow-multilanguage' ) }
			</span>
		);
	}
	if ( tr ) {
		if ( tr.id === currentId ) {
			return (
				<span className="pwmlang-editor__current">
					{ __( 'Current', 'presswow-multilanguage' ) }
				</span>
			);
		}
		const edit = tr.editable && tr.edit_url;
		const verb = edit
			? __( 'Edit', 'presswow-multilanguage' )
			: __( 'View', 'presswow-multilanguage' );
		const aria = sprintf(
			/* translators: 1: Action, 2: Language name. */
			__( '%1$s %2$s translation', 'presswow-multilanguage' ),
			verb,
			label
		);
		return (
			<a href={ edit ? tr.edit_url : tr.url } aria-label={ aria }>
				{ verb }
			</a>
		);
	}
	const aria = sprintf(
		/* translators: %s: Language name. */
		__( 'Create %s translation', 'presswow-multilanguage' ),
		label
	);
	return (
		<Button
			variant="secondary"
			size="small"
			disabled={ disabled }
			onClick={ () => onCreate( lang.code ) }
			aria-label={ aria }
		>
			{ __( 'Add', 'presswow-multilanguage' ) }
		</Button>
	);
}

const firstOpen = ( langs, trs ) => {
	const used = new Set( trs.map( ( t ) => t.language ) );
	return (
		langs.find( ( l ) => ! used.has( l.code ) )?.code ||
		langs[ 0 ]?.code ||
		''
	);
};

const linkImpact = ( cand, sel, code ) => {
	if ( ! cand || ! sel || cand.language === code ) {
		return '';
	}
	const target = sel.native_name || sel.name;
	if ( cand.language_name ) {
		return sprintf(
			/* translators: 1: Current language, 2: New language. */
			__(
				'Currently %1$s. Its language will change to %2$s when linked.',
				'presswow-multilanguage'
			),
			cand.language_name,
			target
		);
	}
	return sprintf(
		/* translators: %s: New language. */
		__(
			'No language assigned. It will use %s when linked.',
			'presswow-multilanguage'
		),
		target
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
	const writable = useMemo(
		() => languages.filter( isWritableLanguage ),
		[ languages ]
	);
	const [ cand, setCand ] = useState( null );
	const [ lang, setLang ] = useState( () =>
		firstOpen( writable, translations )
	);

	useEffect( () => {
		setLang( ( c ) =>
			writable.some( ( l ) => l.code === c )
				? c
				: firstOpen( writable, translations )
		);
	}, [ writable, translations ] );

	const impact = linkImpact(
		cand,
		writable.find( ( l ) => l.code === lang ),
		lang
	);
	const onSubmit = ( e ) => {
		e.preventDefault();
		if ( cand && lang ) {
			onLink( cand.id, lang );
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
			<form className="pwmlang-editor__link-form" onSubmit={ onSubmit }>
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
					value={ cand }
					onChange={ setCand }
					onSearch={ onSearch }
					disabled={ disabled }
				/>
				<LanguageSelect
					label={ __(
						'Translation language',
						'presswow-multilanguage'
					) }
					languages={ writable }
					value={ lang }
					onChange={ setLang }
					disabled={ disabled }
				/>
				{ impact && (
					<p className="pwmlang-editor__link-impact">{ impact }</p>
				) }
				<Button
					variant="secondary"
					type="submit"
					disabled={ disabled || ! cand || ! lang }
				>
					{ __( 'Add translation', 'presswow-multilanguage' ) }
				</Button>
			</form>
		</>
	);
}

function SidebarNotice( { error, success, onClearError, onClearSuccess } ) {
	const noticeRef = useRef();
	useEffect( () => {
		if ( error || success ) {
			noticeRef.current?.focus();
		}
	}, [ error, success ] );
	if ( ! error && ! success ) {
		return null;
	}
	return (
		<div
			ref={ noticeRef }
			tabIndex="-1"
			role={ error ? 'alert' : 'status' }
			aria-live={ error ? 'assertive' : 'polite' }
		>
			<Notice
				status={ error ? 'error' : 'success' }
				isDismissible
				onRemove={ error ? onClearError : onClearSuccess }
			>
				{ error?.message || success }
			</Notice>
		</div>
	);
}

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
	const busy = state.saving;
	const rows = model.displayLanguages.map( ( lang ) => {
		const label = getLanguageLabel( lang );
		const tr = model.translationMap.get( lang.code );
		return (
			<li key={ lang.code } className="pwmlang-editor__language-row">
				<span className="pwmlang-editor__language-name">
					<LanguageFlag language={ lang } />
					<strong>{ label }</strong>
				</span>
				{ rowAction(
					lang,
					tr,
					bootstrap.postId,
					busy,
					actions.createTranslation,
					label
				) }
			</li>
		);
	} );

	const body =
		state.loading && ! state.languages.length ? (
			<p className="pwmlang-editor__loading">
				<Spinner />
				{ __( 'Loading translations…', 'presswow-multilanguage' ) }
			</p>
		) : (
			<>
				<PanelBody
					title={ __( 'Languages', 'presswow-multilanguage' ) }
					initialOpen
				>
					<ul className="pwmlang-editor__languages">{ rows }</ul>
				</PanelBody>
				<PanelBody
					title={ __( 'Post language', 'presswow-multilanguage' ) }
					initialOpen={ false }
				>
					<div className="pwmlang-editor__language-control">
						<LanguageSelect
							label={ __( 'Language', 'presswow-multilanguage' ) }
							languages={ model.writableLanguages }
							value={ model.selectedLanguage }
							onChange={ actions.selectLanguage }
							disabled={ busy }
						/>
						<Button
							variant="primary"
							isBusy={ busy }
							disabled={
								busy ||
								! model.selectedLanguage ||
								model.selectedLanguage === state.language
							}
							onClick={ actions.changeLanguage }
						>
							{ __(
								'Change language',
								'presswow-multilanguage'
							) }
						</Button>
					</div>
				</PanelBody>
				<PanelBody
					title={ __( 'Advanced', 'presswow-multilanguage' ) }
					initialOpen={ false }
				>
					<GroupActions
						languages={ state.languages }
						translations={ state.translations }
						grouped={ model.grouped }
						disabled={ busy }
						onUnlink={ actions.unlinkTranslation }
						onLink={ actions.linkTranslation }
						onSearch={ actions.searchCandidates }
					/>
				</PanelBody>
			</>
		);

	return (
		<PluginSidebar
			name="pwmlang-translations"
			title={ __( 'Translations', 'presswow-multilanguage' ) }
		>
			<div className="pwmlang-editor">
				<SidebarNotice
					error={ state.error }
					success={ state.success }
					onClearError={ actions.clearError }
					onClearSuccess={ actions.clearSuccess }
				/>
				{ body }
			</div>
		</PluginSidebar>
	);
}
