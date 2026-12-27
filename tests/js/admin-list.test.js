/**
 * Native post-list inline-edit language tests.
 */

import {
	filterQuickEditParentOptions,
	initQuickEditParentFilter,
	initNativeInlineEditTaxonomies,
	scopeBulkEditTaxonomies,
	scopeQuickEditTaxonomies,
} from '../../src/js/admin';

function pageRows() {
	document.body.innerHTML = `
		<table><tbody id="the-list">
			<tr id="post-7" class="pwmlang-language-de"><td><button class="editinline">Quick Edit</button></td></tr>
		</tbody></table>
		<div id="edit-7"><select name="post_parent">
			<option value="0">Main Page</option>
			<option value="11" data-pwmlang-language="de">German parent</option>
			<option value="12" data-pwmlang-language="en">English parent</option>
		</select></div>`;
}

describe( 'native Quick Edit page parent language', () => {
	beforeEach( pageRows );

	test( 'removes parent candidates from other languages', () => {
		filterQuickEditParentOptions( 7 );
		expect(
			[ ...document.querySelector( '#edit-7 select' ).options ].map(
				( option ) => option.value
			)
		).toEqual( [ '0', '11' ] );
	} );

	test( 'filters after the delegated Quick Edit click', async () => {
		initQuickEditParentFilter();
		document.querySelector( '.editinline' ).click();
		await Promise.resolve();

		expect(
			document.querySelector( '#edit-7 select[name="post_parent"]' )
				.options
		).toHaveLength( 2 );
	} );
} );

const config = {
	linkedTaxonomies: [ 'category', 'post_tag' ],
	mixedLanguageMessage:
		'Taxonomy changes are unavailable when selected posts use different languages.',
	unknownLanguageMessage:
		'Taxonomy changes are unavailable because the post language could not be determined.',
};

function term( taxonomy, language, name ) {
	return `<li data-pwmlang-language="${ language }"><label><input type="checkbox" name="tax_input[${ taxonomy }][]">${ name }</label></li>`;
}

function fixture( firstLanguage = 'de', secondLanguage = 'de' ) {
	document.body.innerHTML = `
		<table class="wp-list-table"><tbody id="the-list">
			<tr id="post-11"><th class="check-column"><input id="cb-select-11" type="checkbox" value="11"></th></tr>
			<tr id="post-12"><th class="check-column"><input id="cb-select-12" type="checkbox" value="12"></th></tr>
		</tbody></table>
		<div id="inline_11"><div class="pwmlang_post_language">${ firstLanguage }</div></div>
		<div id="inline_12"><div class="pwmlang_post_language">${ secondLanguage }</div></div>
		<div id="edit-11">
			<fieldset data-pwmlang-linked-taxonomy="category"><ul>
				${ term( 'category', 'en', 'English' ) }
				${ term( 'category', 'de', 'German' ) }
			</ul></fieldset>
			<div data-pwmlang-linked-taxonomy="post_tag"><textarea name="tax_input[post_tag]"></textarea></div>
		</div>
		<div id="bulk-edit">
			<button type="button" class="ntdelbutton">Remove</button>
			<fieldset data-pwmlang-linked-taxonomy="category"><ul>
				${ term( 'category', 'en', 'English' ) }
				${ term( 'category', 'de', 'German' ) }
			</ul></fieldset>
			<div data-pwmlang-linked-taxonomy="post_tag"><textarea name="tax_input[post_tag]"></textarea></div>
		</div>`;
}

describe( 'native inline-edit taxonomies', () => {
	test( 'Quick Edit keeps only hierarchical terms in the post language', () => {
		fixture();
		scopeQuickEditTaxonomies( 11, config, document );
		const editor = document.querySelector( '#edit-11' );
		expect( editor.querySelector( '[data-pwmlang-language="de"]' ).hidden ).toBe( false );
		expect( editor.querySelector( '[data-pwmlang-language="en"]' ).hidden ).toBe( true );
		expect( editor.querySelector( 'textarea' ).disabled ).toBe( false );
	} );

	test( 'Quick Edit fails closed when post language metadata is invalid', () => {
		fixture( '' );
		scopeQuickEditTaxonomies( 11, config, document );
		const editor = document.querySelector( '#edit-11' );
		expect( editor.querySelector( '[role="status"]' ).textContent ).toBe(
			config.unknownLanguageMessage
		);
		expect( editor.querySelector( 'textarea' ).disabled ).toBe( true );
	} );

	test( 'Bulk Edit keeps terms for one shared language', () => {
		fixture();
		document.querySelector( '#cb-select-11' ).checked = true;
		document.querySelector( '#cb-select-12' ).checked = true;
		scopeBulkEditTaxonomies( config, document );
		const editor = document.querySelector( '#bulk-edit' );
		expect( editor.querySelector( '[data-pwmlang-language="de"]' ).hidden ).toBe( false );
		expect( editor.querySelector( '[data-pwmlang-language="en"]' ).hidden ).toBe( true );
		expect( editor.querySelector( 'textarea' ).disabled ).toBe( false );
	} );

	test( 'Bulk Edit disables all linked taxonomies for mixed languages', () => {
		fixture( 'en', 'de' );
		document.querySelector( '#cb-select-11' ).checked = true;
		document.querySelector( '#cb-select-12' ).checked = true;
		scopeBulkEditTaxonomies( config, document );
		const editor = document.querySelector( '#bulk-edit' );
		expect( editor.querySelector( '[role="status"]' ).textContent ).toBe(
			config.mixedLanguageMessage
		);
		expect( editor.querySelector( 'textarea' ).disabled ).toBe( true );
	} );

	test( 'Bulk Edit fails closed when selected post metadata is invalid', () => {
		fixture( 'de', '' );
		document.querySelector( '#cb-select-11' ).checked = true;
		document.querySelector( '#cb-select-12' ).checked = true;
		scopeBulkEditTaxonomies( config, document );
		expect(
			document.querySelector( '#bulk-edit [role="status"]' ).textContent
		).toBe( config.unknownLanguageMessage );
	} );

	test( 'recalculates Bulk Edit after WordPress removes one post', () => {
		fixture( 'en', 'de' );
		document.querySelector( '#cb-select-11' ).checked = true;
		document.querySelector( '#cb-select-12' ).checked = true;
		window.inlineEditPost = {
			edit: jest.fn(),
			setBulk: jest.fn(),
			getId: jest.fn(),
		};
		initNativeInlineEditTaxonomies( config, document, window );
		window.inlineEditPost.setBulk();
		expect( document.querySelector( '#bulk-edit [role="status"]' ) ).not.toBeNull();
		document.querySelector( '#cb-select-11' ).checked = false;
		document
			.querySelector( '#bulk-edit .ntdelbutton' )
			.dispatchEvent( new Event( 'click', { bubbles: true } ) );
		expect( document.querySelector( '#bulk-edit [role="status"]' ) ).toBeNull();
		expect(
			document.querySelector(
				'#bulk-edit [data-pwmlang-language="de"]'
			).hidden
		).toBe( false );
	} );

	test( 'Bulk Edit reads checked post IDs from WordPress 7.2 td.check-column cells', () => {
		fixture();
		document.querySelector( '#the-list' ).innerHTML = `
			<tr id="post-11"><td class="check-column"><input id="cb-select-11" type="checkbox" value="11"></td></tr>
			<tr id="post-12"><td class="check-column"><input id="cb-select-12" type="checkbox" value="12"></td></tr>
		`;
		document.querySelector( '#cb-select-11' ).checked = true;
		document.querySelector( '#cb-select-12' ).checked = true;
		scopeBulkEditTaxonomies( config, document );
		const editor = document.querySelector( '#bulk-edit' );
		expect( editor.querySelector( '[data-pwmlang-language="de"]' ).hidden ).toBe( false );
		expect( editor.querySelector( '[data-pwmlang-language="en"]' ).hidden ).toBe( true );
		expect( editor.querySelector( '[role="status"]' ) ).toBeNull();
	} );
} );
