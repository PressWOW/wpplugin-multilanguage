const { test, expect, siteUrl, visitOk } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );
const { routeIs } = require( '../utils/assertions' );

const { LANGUAGES: L } = fx;
const PLUGIN = 'presswow-multi-language';

test.describe( 'plugin lifecycle', () => {
	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( PLUGIN );
	} );

	test( 'is inert on empty activation and preserves data and routes across deactivation/reactivation', async ( {
		admin,
		page,
		playwright,
		requestUtils: r,
	} ) => {
		await fx.resetSite( r, { baseline: true } );
		await r.deactivatePlugin( PLUGIN );
		await r.activatePlugin( PLUGIN );

		await admin.visitAdminPage(
			'options-general.php?page=pwmlang-settings'
		);
		await expect( page ).toHaveURL(
			/options-general\.php\?page=pwmlang-settings(?:&|$)/
		);
		await expect( page.getByRole( 'tab' ) ).toHaveCount( 4 );
		await expect(
			page.locator( '.pwmlang-languages tbody tr' )
		).toHaveCount( 0 );
		expect( await fx.restGet( r, '/pwmlang/v1/settings' ) ).toEqual( {
			languages: [],
			default_language: '',
			post_type_modes: [],
			taxonomy_modes: [],
		} );
		await visitOk( page, '/' );
		expect( new URL( page.url() ).pathname ).toBe(
			new URL( siteUrl( '/' ) ).pathname
		);
		await expect( page.locator( '[data-pwmlang-test-item]' ) ).toHaveCount(
			1
		);

		await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'post' ] } );
		const pair = await fx.createTranslatedPair( r, {
			language: 'de',
			target: 'en',
			title: 'Lifecycle persistence DE',
			targetTitle: 'Lifecycle persistence EN',
			slug: 'lifecycle-persistence',
		} );
		await visitOk( page, '/de/lifecycle-persistence/' );
		await routeIs( page, 'singular', 'de', pair.sourceId );

		await r.deactivatePlugin( PLUGIN );
		await fx.withAnonymousRequest(
			playwright,
			async ( anon ) => {
				expect(
					(
						await anon.get( '/wp-json/pwmlang/v1/languages' )
					).status()
				).toBe( 404 );
				expect(
					(
						await anon.get(
							siteUrl( '/de/lifecycle-persistence/' ),
							{
								maxRedirects: 0,
							}
						)
					).status()
				).toBe( 404 );
			},
			{ baseURL: process.env.WP_BASE_URL }
		);

		await r.activatePlugin( PLUGIN );
		expect(
			(
				await fx.restGet(
					r,
					`/pwmlang/v1/translations/post/${ pair.sourceId }?context=edit`
				)
			).language
		).toBe( 'de' );
		expect( await fx.postTranslationMap( r, pair.sourceId ) ).toEqual( {
			de: pair.sourceId,
			en: pair.targetId,
		} );
		await visitOk( page, '/de/lifecycle-persistence/' );
		await routeIs( page, 'singular', 'de', pair.sourceId );
	} );
} );
