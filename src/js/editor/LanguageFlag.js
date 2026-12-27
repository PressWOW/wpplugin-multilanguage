/** Configured language flag with a stable alignment fallback. */

export function LanguageFlag( { language, decorative = true } ) {
	const label =
		language?.native_name || language?.name || language?.code || '';

	return (
		<span
			className="pwmlang-editor__flag"
			aria-hidden={ decorative || undefined }
		>
			{ language?.flag_url ? (
				<img
					src={ language.flag_url }
					alt={ decorative ? '' : label }
				/>
			) : null }
		</span>
	);
}
