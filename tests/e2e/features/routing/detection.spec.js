/**
 * Folder detection, preference selection, and redirect safety.
 *
 * @package
 */

const { test, expect, siteUrl, gotoSite } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	inspectFixture,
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
		active: true,
		flag: 'fr',
	},
];

async function configure( requestUtils ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes: [ 'post', 'page' ],
	} );
}

test.describe( 'language detection and redirects', () => {
	test( 'uses cookie, browser priority, base locale, then default with cache-safe 302 responses', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const baseURL =
			process.env.WP_FRONTEND_BASE_URL || process.env.WP_BASE_URL;
		const host = new URL( baseURL ).hostname;
		const cases = [
			{
				cookie: 'fr',
				headers: { 'Accept-Language': 'de-DE' },
				path: '/',
				expected: '/fr/',
			},
			{
				cookie: 'zz',
				headers: {
					'Accept-Language': 'fr-CA;q=0.8, de-DE;q=0.9',
				},
				path: '/services/?ref=e2e',
				expected: '/de/services/?ref=e2e',
			},
			{
				headers: { 'Accept-Language': 'fr-CA, de;q=0.5' },
				path: '/',
				expected: '/fr/',
			},
			{
				headers: { 'Accept-Language': 'es-ES, *;q=0.9' },
				path: '/',
				expected: '/en/',
			},
		];

		for ( const scenario of cases ) {
			const anonymous = await playwright.request.newContext( {
				baseURL,
				storageState: {
					cookies: scenario.cookie
						? [
								{
									name: 'pwmlang_language',
									value: scenario.cookie,
									domain: host,
									path: '/',
									expires: -1,
									httpOnly: true,
									secure: false,
									sameSite: 'Lax',
								},
							]
						: [],
					origins: [],
				},
			} );
			try {
				const response = await anonymous.get( scenario.path, {
					headers: scenario.headers,
					maxRedirects: 0,
				} );
				expect( response.status() ).toBe( 302 );
				expect( response.headers().location ).toBe(
					siteUrl( scenario.expected )
				);
				expect( response.headers().vary ).toContain( 'Cookie' );
				expect( response.headers().vary ).toContain(
					'Accept-Language'
				);
				expect( response.headers()[ 'cache-control' ] ).toContain(
					'private'
				);
				expect( response.headers()[ 'cache-control' ] ).toContain(
					'no-store'
				);
				if ( scenario.path.startsWith( '/services/' ) ) {
					const missingTarget = await anonymous.get(
						response.headers().location,
						{ maxRedirects: 0 }
					);
					expect( missingTarget.status() ).toBe( 404 );
					expect( missingTarget.headers().location ).toBeUndefined();
				}
			} finally {
				await anonymous.dispose();
			}
		}
	} );

	test( 'stores the last accessed active folder for one year', async ( {
		page,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		await gotoSite( page, '/de/' );
		await gotoSite( page, '/fr/' );

		const cookie = (
			await page.context().cookies( siteUrl( '/fr/' ) )
		).find( ( item ) => item.name === 'pwmlang_language' );
		expect( cookie ).toMatchObject( {
			value: 'fr',
			httpOnly: true,
			sameSite: 'Lax',
			path: '/',
		} );
		expect( cookie.expires - Date.now() / 1000 ).toBeGreaterThan(
			31536000 - 120
		);
	} );

	test( 'moves exact ID requests to the object language with a permanent redirect', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			status: 'publish',
			exact_title: 'Exact object',
			exact_slug: 'exact-object',
		} );
		const object = await inspectFixture(
			requestUtils,
			'post',
			fixture.ids[ 0 ]
		);
		const anonymous = await playwright.request.newContext( {
			baseURL:
				process.env.WP_FRONTEND_BASE_URL || process.env.WP_BASE_URL,
			storageState: { cookies: [], origins: [] },
		} );

		try {
			const response = await anonymous.get(
				`/de/?page_id=${ fixture.ids[ 0 ] }`,
				{ maxRedirects: 0 }
			);
			expect( response.status() ).toBe( 301 );
			expect( response.headers().location ).toBe( object.exact_url );
			const target = await anonymous.get( response.headers().location );
			expect( target.status() ).toBe( 200 );

			const withoutSlash = await anonymous.get(
				new URL( object.exact_url ).pathname.replace( /\/$/, '' ),
				{ maxRedirects: 0 }
			);
			expect( withoutSlash.status() ).toBe( 301 );
			expect( withoutSlash.headers().location ).toBe( object.exact_url );
		} finally {
			await anonymous.dispose();
		}
	} );
} );
