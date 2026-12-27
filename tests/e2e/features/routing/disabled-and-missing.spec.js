/**
 * Disabled languages, missing routes, exclusions, and install shapes.
 *
 * @package
 */

const { test, expect, siteUrl, gotoSite } = require( '../../utils/site' );
const {
	configureMultilanguage,
	configureSite,
	createFixtures,
	inspectFixture,
	updateSettings,
} = require( '../../utils/fixtures' );
const {
	expectHreflang,
	expectRouteState,
	expectSingleCanonical,
} = require( '../../utils/assertions' );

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
];

async function configure( requestUtils ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes: [ 'post', 'page', 'attachment' ],
	} );
}

test.describe( 'disabled and missing routes', () => {
	test( '404s inactive content anonymously, permits an editor object view, and 404s inactive archives for everyone', async ( {
		allowExpectedResponse,
		page,
		playwright,
		requestUtils,
	} ) => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-console-errors',
			description:
				'The scenario intentionally renders inactive-language 404s.',
		} );
		await configure( requestUtils );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			exact_title: 'Inactive German object',
			exact_slug: 'inactive-german-object',
		} );
		const object = await inspectFixture(
			requestUtils,
			'post',
			fixture.ids[ 0 ]
		);
		await updateSettings( requestUtils, {
			action: 'activate_language',
			code: 'de',
			active: false,
		} );
		const anonymous = await playwright.request.newContext( {
			storageState: { cookies: [], origins: [] },
		} );

		try {
			expect( ( await anonymous.get( object.exact_url ) ).status() ).toBe(
				404
			);
			const editorResponse = await gotoSite( page, object.exact_url );
			expect( editorResponse.status() ).toBe( 200 );
			await expectRouteState( page, {
				view: 'singular',
				language: 'de',
				objectId: fixture.ids[ 0 ],
			} );
			expect(
				( await anonymous.get( siteUrl( '/de/' ) ) ).status()
			).toBe( 404 );
			allowExpectedResponse( { status: 404, url: '/de/' } );
			const editorArchive = await gotoSite( page, '/de/' );
			expect( editorArchive.status() ).toBe( 404 );
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'does not redirect infrastructure, REST, sitemap, or physical upload URLs', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const attachment = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Infrastructure file',
		} );
		const media = await requestUtils.rest( {
			path: `/wp/v2/media/${ attachment.ids[ 0 ] }?context=edit`,
			method: 'GET',
		} );
		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
			storageState: { cookies: [], origins: [] },
		} );

		try {
			for ( const path of [
				'/wp-admin/',
				'/wp-login.php',
				'/wp-json/',
				'/wp-cron.php',
				'/xmlrpc.php',
				'/wp-includes/css/dashicons.min.css',
				'/wp-content/themes/presswow-multilanguage-test/style.css',
				'/?rest_route=/',
				'/robots.txt',
				'/wp-sitemap.xml',
				'/?sitemap=index',
			] ) {
				const response = await anonymous.get( path, {
					maxRedirects: 0,
				} );
				expect( response.headers().location || '' ).not.toContain(
					'/en/'
				);
			}
			const file = await anonymous.get( media.source_url, {
				maxRedirects: 0,
			} );
			expect( file.status() ).toBe( 200 );
			expect( file.headers().location ).toBeUndefined();
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'rejects an active language whose folder conflicts with an existing first-level page', async ( {
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages: [ languages[ 0 ] ],
			defaultLanguage: 'en',
			postTypes: [ 'page' ],
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			status: 'publish',
			exact_title: 'Conflicting language folder',
			exact_slug: 'de',
		} );

		let rejected;
		try {
			await updateSettings( requestUtils, {
				action: 'add_language',
				language: languages[ 1 ],
			} );
		} catch ( error ) {
			rejected = error;
		}
		expect( rejected ).toMatchObject( {
			code: 'pwmlang_invalid_assignment',
		} );
		const state = await inspectFixture( requestUtils, 'state' );
		expect( state.languages ).toEqual( [ 'en' ] );
	} );

	test( 'leaves all links and routing unprefixed with plain permalinks', async ( {
		page,
		playwright,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			exact_title: 'Plain permalink',
			exact_slug: 'plain-permalink',
		} );
		try {
			await configureSite( requestUtils, { permalinks: 'plain' } );
			const anonymous = await playwright.request.newContext( {
				storageState: { cookies: [], origins: [] },
			} );
			try {
				const root = await anonymous.get( siteUrl( '/' ), {
					maxRedirects: 0,
				} );
				expect( root.status() ).toBe( 200 );
				expect( root.headers().location ).toBeUndefined();
			} finally {
				await anonymous.dispose();
			}

			await requestUtils.login();
			await page.goto(
				siteUrl(
					'/wp-admin/options-general.php?page=pwmlang-settings',
					process.env.WP_BASE_URL
				)
			);
			await expect(
				page.getByText( /requires pretty permalinks/i )
			).toBeVisible();
		} finally {
			const nonce = await requestUtils.login();
			const restored = await requestUtils.request.post(
				`${ siteUrl( '/' ) }?rest_route=/pwmlang-e2e/v1/site-config`,
				{
					headers: {
						'X-WP-Nonce': nonce,
					},
					data: { permalinks: 'pretty' },
				}
			);
			expect(
				restored.ok(),
				`${ restored.status() } ${ await restored.text() }`
			).toBe( true );
		}
	} );

	test( 'preserves the configured public subdirectory in every folder URL', async ( {
		page,
		playwright,
		requestUtils,
	} ) => {
		test.skip(
			process.env.PRESSWOW_E2E_PROJECT !== 'subdirectory',
			'subdirectory project only'
		);
		await configure( requestUtils );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			exact_title: 'Subdirectory singular',
			exact_slug: 'subdirectory-singular',
		} );
		const object = await inspectFixture(
			requestUtils,
			'post',
			fixture.ids[ 0 ]
		);
		const response = await gotoSite( page, object.exact_url );
		expect( response.status() ).toBe( 200 );
		expect( new URL( page.url() ).pathname ).toBe(
			'/site/de/subdirectory-singular/'
		);
		await expectSingleCanonical( page, object.exact_url );
		await expectHreflang( page, { 'de-DE': object.exact_url } );

		for ( const family of [ 'home', 'posts', 'feed', 'search' ] ) {
			await expect(
				page.locator( `[data-pwmlang-link-family="${ family }"]` )
			).toHaveAttribute( 'href', /\/site\/de(?:\/|\?)/ );
		}
		const feedURL = await page
			.locator( '[data-pwmlang-link-family="feed"]' )
			.getAttribute( 'href' );
		const anonymous = await playwright.request.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		try {
			expect( ( await anonymous.get( feedURL ) ).status() ).toBe( 200 );
			const root = await anonymous.get( siteUrl( '/' ), {
				headers: { 'Accept-Language': 'de-DE' },
				maxRedirects: 0,
			} );
			expect( root.status() ).toBe( 302 );
			expect( root.headers().location ).toBe( siteUrl( '/de/' ) );
		} finally {
			await anonymous.dispose();
		}
	} );
} );
