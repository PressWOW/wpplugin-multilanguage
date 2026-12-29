import { registerPlugin } from '@wordpress/plugins';
import { TranslationSidebar } from './TranslationSidebar';

const languageIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		width="24"
		height="24"
		aria-hidden="true"
		focusable="false"
	>
		<path d="M17.5 10h-1.7l-3.7 10.5h1.7l.9-2.6h3.9l.9 2.6h1.7L17.5 10zm-2.2 6.3 1.4-4 1.4 4h-2.8zm-4.8-3.8c1.6-1.8 2.9-3.6 3.7-5.7H16V5.2h-5.8V3H8.8v2.2H3v1.5h9.6c-.7 1.6-1.8 3.1-3.1 4.6C8.6 10.2 7.8 9 7.2 8H5.6c.7 1.4 1.7 2.9 2.9 4.4l-5 5.2 1.1 1.1 5-5.2 2.2 2.2.6-1.6-1.9-1.6z" />
	</svg>
);

export function registerEditorPlugin( bootstrap = window.pwmlangEditor ) {
	if (
		! bootstrap?.enabled ||
		! Number.isInteger( bootstrap.postId ) ||
		bootstrap.postId < 1
	) {
		return false;
	}
	registerPlugin( 'pwmlang-translations', {
		render: () => <TranslationSidebar bootstrap={ bootstrap } />,
		icon: languageIcon,
	} );
	return true;
}

registerEditorPlugin();
