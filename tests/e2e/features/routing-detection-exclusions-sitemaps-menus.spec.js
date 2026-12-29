const { test, expect, gotoSite, siteUrl, visitOk } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );
const { routeIs } = require( '../utils/assertions' );
const { axe } = require( '../utils/accessibility' );

const { LANGUAGES: L } = fx;
const locs = ( xml ) =>
	Array.from( xml.matchAll( /<loc>([^<]+)<\/loc>/g ), ( m ) => m[ 1 ] );
const hasCookie = ( res ) =>
	res
		.headersArray()
		.some(
			( h ) =>
				h.name.toLowerCase() === 'set-cookie' &&
				h.value.includes( 'pwmlang_language=' )
		);

async function submitAdminForm( page, button ) {
	await Promise.all( [
		page.waitForEvent( 'framenavigated', ( f ) => f === page.mainFrame() ),
		button.click(),
	] );
	await page.waitForLoadState( 'load' );
}

async function createMenu( admin, page, name, locSel, url, label ) {
	await admin.visitAdminPage( 'nav-menus.php', 'action=edit&menu=0' );
	await page.locator( '#menu-name' ).fill( name );
	await page.locator( locSel ).check();
	await submitAdminForm( page, page.locator( '#save_menu_footer' ) );
	await expect( page.locator( '#menu-name' ) ).toHaveValue( name );
	await page.locator( '#add-custom-links button.accordion-trigger' ).click();
	await page.locator( '#custom-menu-item-url' ).fill( url );
	await page.locator( '#custom-menu-item-name' ).fill( label );
	await page.locator( '#submit-customlinkdiv' ).click();
	await expect( page.locator( '#menu-to-edit' ) ).toContainText( label );
	await submitAdminForm( page, page.locator( '#save_menu_footer' ) );
	await expect( page.locator( '#menu-to-edit' ) ).toContainText( label );
}

async function checkDetect( pw, host, [ ck, accept, path, exp ] ) {
	const cookies = ck
		? [
				{
					name: 'pwmlang_language',
					value: ck,
					domain: host,
					path: '/',
					expires: -1,
					httpOnly: true,
					secure: false,
					sameSite: 'Lax',
				},
			]
		: [];
	await fx.withAnonymousRequest(
		pw,
		async ( anon ) => {
			const res = await anon.get( siteUrl( path ), {
				headers: { 'Accept-Language': accept },
				maxRedirects: 0,
			} );
			const h = res.headers();
			expect( [ res.status(), h.location, hasCookie( res ) ] ).toEqual( [
				302,
				siteUrl( exp ),
				false,
			] );
			expect( h.vary ).toContain( 'Cookie' );
			expect( h.vary ).toContain( 'Accept-Language' );
			expect( h[ 'cache-control' ] ).toContain( 'private' );
			expect( h[ 'cache-control' ] ).toContain( 'no-store' );
			if ( path.startsWith( '/services/' ) ) {
				const m = await anon.get( h.location, { maxRedirects: 0 } );
				expect( [
					m.status(),
					m.headers().location,
					hasCookie( m ),
				] ).toEqual( [ 404, undefined, false ] );
			}
		},
		{ storageState: { cookies, origins: [] } }
	);
}

test.describe( 'detection, exclusions, sitemaps, and menus', () => {
	test( 'detects language with cache-safe 302s, persists a 1-year preference cookie once, and 301-redirects exact IDs and slashes', async ( {
		page,
		playwright: pw,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE, L.FR ], {
			postTypes: [ 'post', 'page' ],
		} );
		const pageId = await fx.postBy(
			r,
			'en',
			'Exact object',
			'exact-object',
			{
				post_type: 'page',
			}
		);
		const host = new URL( siteUrl( '/' ) ).hostname;
		for ( const row of [
			[ 'fr', 'de-DE', '/', '/fr/' ],
			[
				'zz',
				'fr-CA;q=0.8, de-DE;q=0.9',
				'/services/?ref=e2e',
				'/de/services/?ref=e2e',
			],
			[ '', 'fr-CA, de;q=0.5', '/', '/fr/' ],
			[ '', 'es-ES, *;q=0.9', '/', '/en/' ],
		] ) {
			await checkDetect( pw, host, row );
		}

		await gotoSite( page, '/de/' );
		await gotoSite( page, '/fr/' );
		const ck = ( await page.context().cookies( siteUrl( '/fr/' ) ) ).find(
			( i ) => i.name === 'pwmlang_language'
		);
		expect( ck ).toMatchObject( {
			value: 'fr',
			httpOnly: true,
			sameSite: 'Lax',
			path: '/',
		} );
		expect( ck.expires - Date.now() / 1000 ).toBeGreaterThan(
			31536000 - 120
		);

		const exactUrl = siteUrl( '/en/exact-object/' );
		await fx.withAnonymousRequest( pw, async ( anon ) => {
			for ( const [ p, st, sets ] of [
				[ '/fr/', 200, true ],
				[ '/fr/', 200, false ],
				[ '/de/missing-preference-route/', 404, false ],
			] ) {
				const res = await anon.get( siteUrl( p ), { maxRedirects: 0 } );
				expect( [ res.status(), hasCookie( res ) ], p ).toEqual( [
					st,
					sets,
				] );
			}
			for ( const u of [
				siteUrl( `/de/?page_id=${ pageId }` ),
				exactUrl.replace( /\/$/, '' ),
			] ) {
				const res = await anon.get( u, { maxRedirects: 0 } );
				expect( [ res.status(), res.headers().location ], u ).toEqual( [
					301,
					exactUrl,
				] );
			}
			expect( ( await anon.get( exactUrl ) ).status() ).toBe( 200 );
		} );
	} );

	test( 'excludes infrastructure/upload URLs, 404s inactive language routes, and disables routing on plain permalinks', async ( {
		allowExpectedConsole,
		allowExpectedResponse,
		page,
		playwright: pw,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'post', 'attachment' ],
		} );
		const attId = await fx.seedAtt( r, {
			language: 'en',
			title: 'Infrastructure file',
		} );
		const inactiveId = await fx.postBy(
			r,
			'de',
			'Inactive German object',
			'inactive-german-object'
		);
		const media = await fx.editGet( r, 'media', attId );
		const infraPaths = [
			[ '/wp-admin/', 302 ],
			[ '/wp-login.php', 200 ],
			[ '/wp-json/', 200 ],
			[ '/wp-cron.php', 200 ],
			[ '/xmlrpc.php', 405 ],
			[ '/wp-includes/css/dashicons.min.css', 200 ],
			[ '/wp-content/themes/presswow-multilanguage-test/style.css', 200 ],
			[ '/?rest_route=/', 200 ],
			[ '/robots.txt', 200 ],
			[ '/wp-sitemap.xml', 200 ],
			[ '/?sitemap=index', [ 200, 301 ] ],
			[ '/.well-known/security.txt', 404 ],
			[ '/llms.txt', 404 ],
		];

		await fx.withAnonymousRequest(
			pw,
			async ( anon ) => {
				for ( const [ p, exp ] of infraPaths ) {
					const res = await anon.get( p, { maxRedirects: 0 } );
					expect( [ exp ].flat(), p ).toContain( res.status() );
					expect( res.headers().location || '', p ).not.toContain(
						'/en/'
					);
					expect( hasCookie( res ), p ).toBe( false );
				}
				const file = await anon.get( media.source_url, {
					maxRedirects: 0,
				} );
				expect( [ file.status(), file.headers().location ] ).toEqual( [
					200,
					undefined,
				] );

				await fx.updateSettings( r, {
					action: 'activate_language',
					code: 'de',
					active: false,
				} );
				const objUrl = siteUrl( '/de/inactive-german-object/' );
				expect( ( await anon.get( objUrl ) ).status() ).toBe( 404 );
				await visitOk( page, objUrl );
				await routeIs( page, 'singular', 'de', inactiveId );
				expect( ( await anon.get( siteUrl( '/de/' ) ) ).status() ).toBe(
					404
				);
				allowExpectedResponse( { status: 404, url: '/de/' } );
				allowExpectedConsole( {
					text: /Failed to load resource.*404/i,
					url: '/de/',
				} );
				await visitOk( page, '/de/', 404 );

				await fx.configureSite( r, { permalinks: 'plain' } );
				try {
					const root = await anon.get( siteUrl( '/' ), {
						maxRedirects: 0,
					} );
					expect( [
						root.status(),
						root.headers().location,
					] ).toEqual( [ 200, undefined ] );
					await r.login();
					await page.goto(
						siteUrl(
							'/wp-admin/options-general.php?page=pwmlang-settings',
							process.env.WP_BASE_URL
						)
					);
					await expect(
						page.locator( '.notice.notice-error' ).first()
					).toBeVisible();
				} finally {
					const nonce = await r.login();
					const ok = await r.request.post(
						`${ siteUrl( '/' ) }?rest_route=/pwmlang-e2e/v1/site-config`,
						{
							headers: { 'X-WP-Nonce': nonce },
							data: { permalinks: 'pretty' },
						}
					);
					expect(
						ok.ok(),
						`${ ok.status() } ${ await ok.text() }`
					).toBe( true );
				}
			},
			{ baseURL: process.env.WP_BASE_URL }
		);
	} );

	test( 'lists active languages in XML sitemaps with HTTP 200 URLs and assigns per-language classic nav menus with WCAG A/AA', async ( {
		admin,
		page,
		playwright: pw,
		requestUtils: r,
	}, testInfo ) => {
		await fx.setup( r, [ L.EN, L.DE, L.FR ], {
			postTypeModes: {
				page: 'linked',
				post: 'linked',
				pwmlang_e2e_book: 'integrated',
			},
			taxonomyModes: { category: 'linked' },
		} );
		const front = await fx.createTranslatedPair( r, {
			postType: 'page',
			title: 'Home EN',
			slug: 'home-en',
			targetSlug: 'startseite-de',
		} );
		await fx.postBy( r, 'de', 'About DE', 'ueber-uns', {
			post_type: 'page',
		} );
		await fx.postBy( r, 'fr', 'Inactive FR', 'inactif-fr', {
			post_type: 'page',
		} );
		await fx.postBy( r, '', '[en]Book[/en][de]Buch[/de]', 'shared-book', {
			post_type: 'pwmlang_e2e_book',
		} );
		for ( const [ lang, slug ] of [
			[ 'en', 'news-en' ],
			[ 'de', 'nachrichten-de' ],
			[ 'fr', 'actualites-fr' ],
		] ) {
			const catId = await fx.termBy(
				r,
				lang,
				`Category ${ lang }`,
				slug
			);
			await fx.postBy(
				r,
				lang,
				`Post ${ lang }`,
				`sitemap-post-${ lang }`,
				{
					taxonomy: 'category',
					term_ids: [ catId ],
				}
			);
		}
		await fx.updateSettings( r, {
			action: 'activate_language',
			code: 'fr',
			active: false,
		} );
		await fx.configureSite( r, {
			show_on_front: 'page',
			page_on_front: front.sourceId,
		} );

		await fx.withAnonymousRequest( pw, async ( anon ) => {
			const getXml = async ( p ) => {
				const res = await anon.get( siteUrl( p ), { maxRedirects: 0 } );
				expect( res.status(), p ).toBe( 200 );
				return res.text();
			};
			const idx = await getXml( '/wp-sitemap.xml' );
			const allUrls = [];
			for ( const [ name, urls ] of [
				[
					'wp-sitemap-posts-page-1.xml',
					[ '/en/', '/de/', '/de/ueber-uns/' ],
				],
				[
					'wp-sitemap-posts-pwmlang_e2e_book-1.xml',
					[ '/en/books/shared-book/', '/de/books/shared-book/' ],
				],
				[
					'wp-sitemap-taxonomies-category-1.xml',
					[ '/en/category/news-en/', '/de/category/nachrichten-de/' ],
				],
			] ) {
				expect( idx ).toContain( name );
				const xml = await getXml( `/${ name }` );
				for ( const u of urls ) {
					expect( xml ).toContain( `<loc>${ siteUrl( u ) }</loc>` );
				}
				expect( xml ).not.toContain( '/fr/' );
				allUrls.push( ...locs( xml ) );
			}
			expect( allUrls.length ).toBeGreaterThanOrEqual( 7 );
			for ( const u of allUrls ) {
				expect(
					( await anon.get( u, { maxRedirects: 0 } ) ).status(),
					u
				).toBe( 200 );
			}
		} );

		for ( const cfg of [
			[
				'Main EN',
				'#locations-primary',
				'https://example.com/en-link',
				'English Menu Link',
			],
			[
				'Main DE',
				'#pwmlang-edit-locations-primary-de',
				'https://example.com/de-link',
				'German Menu Link',
			],
		] ) {
			await createMenu( admin, page, ...cfg );
		}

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
		await axe( page, testInfo, '#pwmlang-menu-locations-table' );

		const nav = page.locator( '[data-pwmlang-test-nav]' );
		for ( const [ path, has, lacks ] of [
			[ '/en/', 'English Menu Link', 'German Menu Link' ],
			[ '/de/', 'German Menu Link', 'English Menu Link' ],
		] ) {
			await gotoSite( page, path );
			await expect( nav ).toContainText( has );
			await expect( nav ).not.toContainText( lacks );
		}

		await admin.visitAdminPage( 'nav-menus.php', 'action=locations' );
		await page
			.locator( '#pwmlang-locations-primary-de' )
			.selectOption( '0' );
		await submitAdminForm(
			page,
			page.locator( '#pwmlang-menu-locations-wrap input[type="submit"]' )
		);
		await expect( page.locator( '.notice-success' ).first() ).toBeVisible();
		await gotoSite( page, '/de/' );
		await expect( nav ).toContainText( 'English Menu Link' );
	} );
} );
