/**
 * Multilingual XML sitemaps and per-language classic navigation menus.
 *
 * @package
 */

const { test, expect, gotoSite, siteUrl } = require( '../../utils/site' );
const {
	configureMultilanguage,
	configureSite,
	createFixtures,
	createPostTranslation,
	updateSettings,
} = require( '../../utils/fixtures' );

const languages = [
	{
		code: 'en',
		locale: 'en_US',
		name: 'English',
		native_name: 'English',
		direction: 'ltr',
		position: 0,
		active: true,
		flag: 'en',
	},
	{
		code: 'de',
		locale: 'de_DE',
		name: 'German',
		native_name: 'Deutsch',
		direction: 'ltr',
		position: 1,
		active: true,
		flag: 'de',
	},
	{
		code: 'fr',
		locale: 'fr_FR',
		name: 'French',
		native_name: 'Français',
		direction: 'ltr',
		position: 2,
		active: false,
		flag: 'fr',
	},
];

test.describe( 'sitemaps and classic nav menus', () => {
	test( 'lists all active languages in core XML sitemaps and excludes inactive languages', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages: languages.map( ( language ) => ( {
				...language,
				active: true,
			} ) ),
			defaultLanguage: 'en',
			postTypeModes: {
				page: 'linked',
				post: 'linked',
				pwmlang_e2e_book: 'integrated',
			},
			taxonomyModes: {
				category: 'linked',
			},
		} );

		const enFront = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			status: 'publish',
			exact_title: 'Home EN',
			exact_slug: 'home-en',
		} );
		const deFront = await createPostTranslation(
			requestUtils,
			enFront.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/pages/${ deFront.id }`,
			method: 'POST',
			data: { status: 'publish', slug: 'startseite-de' },
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'page',
			status: 'publish',
			exact_title: 'About DE',
			exact_slug: 'ueber-uns',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'fr',
			post_type: 'page',
			status: 'publish',
			exact_title: 'Inactive FR',
			exact_slug: 'inactif-fr',
		} );
		await updateSettings( requestUtils, {
			action: 'activate_language',
			code: 'fr',
			active: false,
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			post_type: 'pwmlang_e2e_book',
			status: 'publish',
			exact_title: '[en]Book[/en][de]Buch[/de]',
			exact_slug: 'shared-book',
		} );
		await configureSite( requestUtils, {
			show_on_front: 'page',
			page_on_front: enFront.ids[ 0 ],
		} );

		const indexResponse = await page.request.get(
			siteUrl( '/wp-sitemap.xml' ),
			{ maxRedirects: 0 }
		);
		expect( indexResponse.status() ).toBe( 200 );
		const indexXml = await indexResponse.text();
		expect( indexXml ).toContain( 'wp-sitemap-posts-page-1.xml' );
		expect( indexXml ).toContain(
			'wp-sitemap-posts-pwmlang_e2e_book-1.xml'
		);

		const pagesResponse = await page.request.get(
			siteUrl( '/wp-sitemap-posts-page-1.xml' ),
			{ maxRedirects: 0 }
		);
		expect( pagesResponse.status() ).toBe( 200 );
		const pagesXml = await pagesResponse.text();
		expect( pagesXml ).toContain( `<loc>${ siteUrl( '/en/' ) }</loc>` );
		expect( pagesXml ).toContain( `<loc>${ siteUrl( '/de/' ) }</loc>` );
		expect( pagesXml ).toContain(
			`<loc>${ siteUrl( '/de/ueber-uns/' ) }</loc>`
		);
		expect( pagesXml ).not.toContain( '/fr/' );

		const booksResponse = await page.request.get(
			siteUrl( '/wp-sitemap-posts-pwmlang_e2e_book-1.xml' ),
			{ maxRedirects: 0 }
		);
		expect( booksResponse.status() ).toBe( 200 );
		const booksXml = await booksResponse.text();
		expect( booksXml ).toContain(
			`<loc>${ siteUrl( '/en/books/shared-book/' ) }</loc>`
		);
		expect( booksXml ).toContain(
			`<loc>${ siteUrl( '/de/books/shared-book/' ) }</loc>`
		);
		expect( booksXml ).not.toContain( '/fr/' );
	} );

	test( 'assigns per-language classic navigation menus on Appearance -> Menus and renders them per language', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'page' ],
		} );

		// Create English and German menus via WordPress REST menus API or Appearance -> Menus.
		await admin.visitAdminPage( 'nav-menus.php', 'action=edit&menu=0' );
		await page.locator( '#menu-name' ).fill( 'Main EN' );
		await page.locator( '#locations-primary' ).check();
		await page.locator( '#save_menu_footer' ).click();
		await page.waitForLoadState( 'networkidle' );

		// Add one custom link to Main EN so wp_nav_menu renders visible text.
		await page
			.locator( '#add-custom-links button.accordion-trigger' )
			.click();
		await page
			.locator( '#custom-menu-item-url' )
			.fill( 'https://example.com/en-link' );
		await page
			.locator( '#custom-menu-item-name' )
			.fill( 'English Menu Link' );
		await page.locator( '#submit-customlinkdiv' ).click();
		await expect( page.locator( '#menu-to-edit' ) ).toContainText(
			'English Menu Link'
		);
		await page.locator( '#save_menu_footer' ).click();
		await page.waitForLoadState( 'networkidle' );

		// Create Main DE and assign it to Primary (Deutsch) via Edit Menus checkbox without unchecking default.
		await admin.visitAdminPage( 'nav-menus.php', 'action=edit&menu=0' );
		await page.locator( '#menu-name' ).fill( 'Main DE' );
		await page.locator( '#pwmlang-edit-locations-primary-de' ).check();
		await page.locator( '#save_menu_footer' ).click();
		await page.waitForLoadState( 'networkidle' );

		await page
			.locator( '#add-custom-links button.accordion-trigger' )
			.click();
		await page
			.locator( '#custom-menu-item-url' )
			.fill( 'https://example.com/de-link' );
		await page
			.locator( '#custom-menu-item-name' )
			.fill( 'German Menu Link' );
		await page.locator( '#submit-customlinkdiv' ).click();
		await expect( page.locator( '#menu-to-edit' ) ).toContainText(
			'German Menu Link'
		);
		await page.locator( '#save_menu_footer' ).click();
		await page.waitForLoadState( 'networkidle' );

		// Verify Manage Locations reflects both default (Main EN) and German (Main DE).
		await admin.visitAdminPage( 'nav-menus.php', 'action=locations' );
		await expect(
			page.locator( '#pwmlang-menu-locations-table' )
		).toBeVisible();
		await expect(
			page.locator( '#pwmlang-locations-primary-de option:checked' )
		).toHaveText( /Main DE/ );
		await expect(
			page.locator( '#locations-primary option:checked' )
		).toHaveText( /Main EN/ );

		// Verify frontend renders Main EN on /en/ and Main DE on /de/.
		await gotoSite( page, '/en/' );
		await expect( page.locator( '[data-pwmlang-test-nav]' ) ).toContainText(
			'English Menu Link'
		);
		await expect(
			page.locator( '[data-pwmlang-test-nav]' )
		).not.toContainText( 'German Menu Link' );

		await gotoSite( page, '/de/' );
		await expect( page.locator( '[data-pwmlang-test-nav]' ) ).toContainText(
			'German Menu Link'
		);
		await expect(
			page.locator( '[data-pwmlang-test-nav]' )
		).not.toContainText( 'English Menu Link' );

		// Clearing DE on Manage Locations falls back to Main EN.
		await admin.visitAdminPage( 'nav-menus.php', 'action=locations' );
		await page
			.locator( '#pwmlang-locations-primary-de' )
			.selectOption( '0' );
		await page
			.locator( '#pwmlang-menu-locations-wrap input[type="submit"]' )
			.click();
		await page.waitForLoadState( 'networkidle' );
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Language menu locations updated.'
		);

		await gotoSite( page, '/de/' );
		await expect( page.locator( '[data-pwmlang-test-nav]' ) ).toContainText(
			'English Menu Link'
		);
	} );
} );
