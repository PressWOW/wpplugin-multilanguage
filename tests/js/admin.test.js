/**
 * Administration list behavior.
 *
 * @package
 */

import { initAttachmentParentSearch } from '../../src/js/admin';

describe( 'attachment parent search', () => {
	test( 'passes the native media action attachment ID to find-posts', () => {
		document.body.innerHTML =
			'<input id="affected" name="media[]" value="42">';
		let prefilter;
		const jquery = {
			ajaxPrefilter: jest.fn( ( callback ) => {
				prefilter = callback;
			} ),
		};
		initAttachmentParentSearch( document, jquery );
		const options = { data: 'ps=parent&action=find_posts' };

		prefilter( options, { data: { action: 'find_posts' } } );

		expect( options.data ).toContain( 'pwmlang_attachment_id=42' );
	} );

	test( 'does not alter unrelated find-posts consumers', () => {
		document.body.innerHTML =
			'<input id="affected" name="post[]" value="42">';
		let prefilter;
		const jquery = {
			ajaxPrefilter: ( callback ) => {
				prefilter = callback;
			},
		};
		initAttachmentParentSearch( document, jquery );
		const options = { data: 'ps=parent&action=find_posts' };

		prefilter( options, { data: { action: 'find_posts' } } );

		expect( options.data ).toBe( 'ps=parent&action=find_posts' );
	} );
} );
