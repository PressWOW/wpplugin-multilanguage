/**
 * Integrated-mode administrator boundaries.
 *
 * @package
 */

const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	updateSettings,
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

test.describe( 'integrated administrator boundaries', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
		} );
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'post',
			mode: 'integrated',
		} );
		await updateSettings( requestUtils, {
			action: 'set_taxonomy_mode',
			object_type: 'category',
			mode: 'integrated',
		} );
	} );

	test( 'shows no linked list actions or copy and link field settings', async ( {
		page,
		requestUtils,
	} ) => {
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: '',
			post_type: 'post',
			exact_title: '[de]Integriert[/de][en]Integrated[/en]',
		} );
		await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: '',
			taxonomy: 'category',
			exact_name: '[de]Thema[/de][en]Topic[/en]',
		} );

		await page.goto( '/wp-admin/edit.php' );
		await expect(
			page.getByRole( 'columnheader', { name: /translation/i } )
		).toHaveCount( 0 );
		await expect( page.locator( '.pwmlang-list-action' ) ).toHaveCount( 0 );

		await page.goto( '/wp-admin/edit-tags.php?taxonomy=category' );
		await expect(
			page.getByRole( 'columnheader', { name: /translation/i } )
		).toHaveCount( 0 );
		await expect( page.locator( '.pwmlang-list-action' ) ).toHaveCount( 0 );

		await page.goto(
			'/wp-admin/options-general.php?page=pwmlang-settings&tab=fields'
		);
		await expect(
			page.getByRole( 'heading', { name: 'Copy Rules' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'heading', { name: 'Posts', exact: true } )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'heading', { name: 'Categories', exact: true } )
		).toHaveCount( 0 );
	} );

	test( 'loads Gutenberg without the linked translation sidebar', async ( {
		page,
		requestUtils,
	} ) => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-request-failures',
			description:
				'The editor may abort in-flight requests when Playwright closes the page.',
		} );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: '',
			post_type: 'post',
			status: 'draft',
			exact_title: '[de]Integriert[/de][en]Integrated[/en]',
			content:
				'<!-- wp:paragraph --><p>[de]Roh[/de][en]Raw[/en]</p><!-- /wp:paragraph -->',
		} );

		await page.goto(
			`/wp-admin/post.php?post=${ fixture.ids[ 0 ] }&action=edit`
		);
		const closeGuide = page.getByRole( 'button', { name: 'Close' } );
		if ( await closeGuide.isVisible() ) {
			await closeGuide.click();
		}
		await expect(
			page.locator( '.interface-interface-skeleton' )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Translations' } )
		).toHaveCount( 0 );
		await expect( page.locator( '.pwmlang-editor' ) ).toHaveCount( 0 );
	} );
} );
