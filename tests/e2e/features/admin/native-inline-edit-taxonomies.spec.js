const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
} = require( '../../utils/fixtures' );

const languages = [
	{
		code: 'en',
		locale: 'en_US',
		name: 'English',
		native_name: 'English',
		direction: 'ltr',
		flag: 'en',
		active: true,
		position: 0,
	},
	{
		code: 'de',
		locale: 'de_DE',
		name: 'German',
		native_name: 'Deutsch',
		direction: 'ltr',
		flag: 'de',
		active: true,
		position: 1,
	},
];

async function createCategory( requestUtils, language, name ) {
	return createFixtures( requestUtils, 'terms', {
		count: 1,
		language,
		taxonomy: 'category',
		exact_name: name,
		exact_slug: `${ language }-${ name
			.toLowerCase()
			.replace( /[^a-z0-9]+/g, '-' ) }`,
	} );
}

async function createPost( requestUtils, language, title ) {
	return createFixtures( requestUtils, 'posts', {
		count: 1,
		language,
		post_type: 'post',
		exact_title: title,
	} );
}

test.describe( 'native inline-edit taxonomy language choices', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'post' ],
			taxonomies: [ 'category', 'post_tag' ],
		} );
	} );

	test( 'Quick Edit shows only categories in the edited post language', async ( {
		page,
		requestUtils,
	} ) => {
		const suffix = Date.now();
		const englishCategory = `English quick category ${ suffix }`;
		const germanCategory = `German quick category ${ suffix }`;
		await createCategory( requestUtils, 'en', englishCategory );
		await createCategory( requestUtils, 'de', germanCategory );
		const post = await createPost(
			requestUtils,
			'de',
			'German quick-edit post'
		);

		await page.goto( '/wp-admin/edit.php?language=all' );
		await page
			.locator( `#post-${ post.ids[ 0 ] } .editinline` )
			.evaluate( ( element ) => element.click() );
		const editor = page.locator( `#edit-${ post.ids[ 0 ] }` );
		await expect( editor ).toContainText( germanCategory );
		await expect( editor.getByText( germanCategory ) ).toBeVisible();
		await expect( editor.getByText( englishCategory ) ).toBeHidden();
	} );

	test( 'Bulk Edit shows only categories shared by same-language posts', async ( {
		page,
		requestUtils,
	} ) => {
		const suffix = Date.now();
		const englishCategory = `English bulk category ${ suffix }`;
		const germanCategory = `German bulk category ${ suffix }`;
		await createCategory( requestUtils, 'en', englishCategory );
		await createCategory( requestUtils, 'de', germanCategory );
		const posts = await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: 'de',
			post_type: 'post',
			title_prefix: 'German bulk post',
		} );

		await page.goto( '/wp-admin/edit.php?language=all' );
		for ( const id of posts.ids ) {
			await page.locator( `#cb-select-${ id }` ).check();
		}
		await page
			.locator( '#bulk-action-selector-top' )
			.selectOption( 'edit' );
		await page.locator( '#doaction' ).click();
		const editor = page.locator( '#bulk-edit' );
		await expect( editor ).toContainText( germanCategory );
		await expect( editor.getByText( germanCategory ) ).toBeVisible();
		await expect( editor.getByText( englishCategory ) ).toBeHidden();
	} );

	test( 'Bulk Edit disables linked taxonomies for mixed-language posts', async ( {
		page,
		requestUtils,
	} ) => {
		const suffix = Date.now();
		await createCategory(
			requestUtils,
			'en',
			`English mixed category ${ suffix }`
		);
		await createCategory(
			requestUtils,
			'de',
			`German mixed category ${ suffix }`
		);
		const english = await createPost(
			requestUtils,
			'en',
			'English mixed bulk post'
		);
		const german = await createPost(
			requestUtils,
			'de',
			'German mixed bulk post'
		);

		await page.goto( '/wp-admin/edit.php?language=all' );
		await page.locator( `#cb-select-${ english.ids[ 0 ] }` ).check();
		await page.locator( `#cb-select-${ german.ids[ 0 ] }` ).check();
		await page
			.locator( '#bulk-action-selector-top' )
			.selectOption( 'edit' );
		await page.locator( '#doaction' ).click();
		const editor = page.locator( '#bulk-edit' );
		await expect( editor.getByRole( 'status' ) ).toContainText(
			'Taxonomy changes are unavailable when selected posts use different languages.'
		);
		const controls = editor.locator( '[data-pwmlang-linked-taxonomy]' );
		const controlCount = await controls.count();
		expect( controlCount ).toBeGreaterThan( 0 );
		for ( let index = 0; index < controlCount; index++ ) {
			await expect( controls.nth( index ) ).toBeHidden();
		}
		const inputs = editor.locator(
			'[data-pwmlang-linked-taxonomy] input, [data-pwmlang-linked-taxonomy] textarea, [data-pwmlang-linked-taxonomy] select, [data-pwmlang-linked-taxonomy] button'
		);
		const inputCount = await inputs.count();
		expect( inputCount ).toBeGreaterThan( 0 );
		for ( let index = 0; index < inputCount; index++ ) {
			await expect( inputs.nth( index ) ).toBeDisabled();
		}
	} );
} );
