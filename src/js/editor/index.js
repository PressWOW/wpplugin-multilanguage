/**
 * Register the Gutenberg translation-sidebar plugin.
 */

import { registerPlugin } from '@wordpress/plugins';
import { TranslationSidebar } from './TranslationSidebar';

export function registerEditorPlugin( bootstrap = window.pwmlangEditor ) {
	if (
		! bootstrap?.enabled ||
		! Number.isInteger( bootstrap.postId ) ||
		1 > bootstrap.postId
	) {
		return false;
	}
	registerPlugin( 'pwmlang-translations', {
		render: () => <TranslationSidebar bootstrap={ bootstrap } />,
		icon: 'translation',
	} );
	return true;
}

registerEditorPlugin();
