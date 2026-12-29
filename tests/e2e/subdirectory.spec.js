const { test, expect, siteUrl, visitOk } = require( './utils/site' );
const fx = require( './utils/fixtures' );
const {
	expectHreflang,
	expectSingleCanonical,
	routeIs,
} = require( './utils/assertions' );

const { LANGUAGES: L } = fx;

test.describe( 'subdirectory installation', () => {
	test.skip(
		process.env.PRESSWOW_E2E_PROJECT !== 'subdirectory',
		'subdirectory project only'
	);

	test( 'detects language at /site/ root with cache-safe 302s and serves static and uploaded assets without redirects', async ( {
		page,
		playwright,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'post', 'page', 'attachment' ],
		} );
		const attId = await fx.seedAtt( r, {
			language: 'en',
			title: 'Subdirectory asset',
		} );
		const media = await fx.editGet( r, 'media', attId );

		await fx.withAnonymousRequest( playwright, async ( anon ) => {
			const de = await anon.get( siteUrl( '/' ), {
				headers: { 'Accept-Language': 'de-DE' },
				maxRedirects: 0,
			} );
			expect( [ de.status(), de.headers().location ] ).toEqual( [
				302,
				siteUrl( '/de/' ),
			] );
			expect( new URL( de.headers().location ).pathname ).toBe(
				'/site/de/'
			);
			expect( de.headers().vary ).toContain( 'Accept-Language' );
			expect( de.headers()[ 'cache-control' ] ).toContain( 'private' );

			const en = await anon.get( siteUrl( '/' ), {
				headers: { 'Accept-Language': 'es-ES' },
				maxRedirects: 0,
			} );
			expect( [ en.status(), en.headers().location ] ).toEqual( [
				302,
				siteUrl( '/en/' ),
			] );

			for ( const url of [
				siteUrl(
					'/wp-includes/css/dashicons.min.css',
					process.env.WP_BASE_URL
				),
				siteUrl(
					'/wp-content/themes/presswow-multilanguage-test/style.css',
					process.env.WP_BASE_URL
				),
				siteUrl(
					'/wp-content/plugins/presswow-multilanguage/assets/flags/de.svg',
					process.env.WP_BASE_URL
				),
				media.source_url,
			] ) {
				const res = await anon.get( url, { maxRedirects: 0 } );
				expect( [ res.status(), res.headers().location ], url ).toEqual(
					[ 200, undefined ]
				);
			}
		} );

		await visitOk( page, '/de/' );
		expect( new URL( page.url() ).pathname ).toBe( '/site/de/' );
		expect(
			( await page.context().cookies( siteUrl( '/de/' ) ) ).find(
				( i ) => i.name === 'pwmlang_language'
			)?.value
		).toBe( 'de' );
	} );

	test( 'routes /site/en/ and /site/de/ content with canonicals, hreflang, feeds, sitemaps, admin switching, and Gutenberg sidebar', async ( {
		admin,
		page,
		playwright,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'post' ] } );
		const pair = await fx.pair(
			r,
			'Subdirectory English',
			'Subdirectory German',
			'subdirectory-singular'
		);
		const enUrl = siteUrl( '/en/subdirectory-singular/' );
		const deUrl = siteUrl( '/de/subdirectory-singular/' );

		for ( const [ code, id, url ] of [
			[ 'en', pair.sourceId, enUrl ],
			[ 'de', pair.targetId, deUrl ],
		] ) {
			await visitOk( page, url );
			expect( new URL( page.url() ).pathname ).toBe(
				`/site/${ code }/subdirectory-singular/`
			);
			await routeIs( page, 'singular', code, id );
			await expectSingleCanonical( page, url );
			await expectHreflang( page, { 'en-US': enUrl, 'de-DE': deUrl } );
		}
		for ( const fam of [ 'home', 'posts', 'feed', 'search' ] ) {
			await expect(
				page.locator( `[data-pwmlang-link-family="${ fam }"]` )
			).toHaveAttribute( 'href', /\/site\/de(?:\/|\?)/ );
		}

		const feedUrl = await page
			.locator( '[data-pwmlang-link-family="feed"]' )
			.getAttribute( 'href' );
		await fx.withAnonymousRequest( playwright, async ( anon ) => {
			const feed = await anon.get( feedUrl, { maxRedirects: 0 } );
			expect( feed.status() ).toBe( 200 );
			expect( await feed.text() ).toContain( 'Subdirectory German' );
			const sm = await anon.get(
				siteUrl( '/wp-sitemap-posts-post-1.xml' ),
				{
					maxRedirects: 0,
				}
			);
			expect( sm.status() ).toBe( 200 );
			const xml = await sm.text();
			expect( xml ).toContain( `<loc>${ enUrl }</loc>` );
			expect( xml ).toContain( `<loc>${ deUrl }</loc>` );
		} );

		await admin.visitAdminPage( 'edit.php' );
		await fx.selectAdminLanguage( page, 'de' );
		await expect( page.locator( `#post-${ pair.targetId }` ) ).toHaveCount(
			1
		);
		await expect( page.locator( `#post-${ pair.sourceId }` ) ).toHaveCount(
			0
		);

		await admin.visitAdminPage(
			'post.php',
			`post=${ pair.targetId }&action=edit`
		);
		await fx.dismissWelcomeGuide( page );
		await expect(
			page.locator( '.interface-interface-skeleton' )
		).toBeVisible();
		const btn = page.locator( 'button[aria-label="Translations"]' );
		await expect( btn ).toBeVisible();
		await btn.click();
		await expect( page.locator( '.pwmlang-editor' ) ).toBeVisible();
		await expect(
			page.locator( '.pwmlang-editor__language-row' )
		).toHaveCount( 2 );
	} );

	test( 'returns 404 for inactive languages while preserving the /site/ subdirectory prefix', async ( {
		allowExpectedConsole,
		allowExpectedResponse,
		page,
		playwright,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'post' ] } );
		const postId = await fx.postBy(
			r,
			'de',
			'Inactive Subdir DE',
			'inactive-subdir-de'
		);
		await fx.updateSettings( r, {
			action: 'activate_language',
			code: 'de',
			active: false,
		} );

		const postUrl = siteUrl( '/de/inactive-subdir-de/' );
		const archUrl = siteUrl( '/de/' );
		await fx.withAnonymousRequest( playwright, async ( anon ) => {
			for ( const u of [ postUrl, archUrl ] ) {
				const res = await anon.get( u, { maxRedirects: 0 } );
				expect( [ res.status(), res.headers().location ], u ).toEqual( [
					404,
					undefined,
				] );
			}
		} );

		await visitOk( page, postUrl );
		expect( new URL( page.url() ).pathname ).toBe(
			'/site/de/inactive-subdir-de/'
		);
		await routeIs( page, 'singular', 'de', postId );

		allowExpectedResponse( { status: 404, url: '/de/' } );
		allowExpectedConsole( {
			text: /Failed to load resource.*404/i,
			url: '/de/',
		} );
		await visitOk( page, archUrl, 404 );
		expect( new URL( page.url() ).pathname ).toBe( '/site/de/' );
	} );
} );
