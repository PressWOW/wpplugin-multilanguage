const { test, expect, siteUrl, visitOk } = require( '../../utils/site' );
const fx = require( '../../utils/fixtures' );
const {
	expectHreflang,
	expectSingleCanonical,
} = require( '../../utils/assertions' );

const { LANGUAGES: L } = fx;

test.describe( 'real PressWOW SEO compatibility', () => {
	test.skip(
		process.env.PRESSWOW_E2E_REAL_SEO !== '1',
		'real PressWOW SEO compatibility suite only'
	);

	test( 'emits one canonical, complete hreflang, localized PressWOW SEO schema/OG metadata, and reachable sitemaps across singular, static front page, archive, and integrated views', async ( {
		page,
		requestUtils: r,
	} ) => {
		await r.activatePlugin( 'presswow-multi-language' );
		await r.activatePlugin( 'presswow-seo' );
		const activePlugins = await r.rest( {
			path: '/wp/v2/plugins?status=active',
		} );
		expect(
			activePlugins.some(
				( plugin ) =>
					plugin.plugin === 'presswow-seo/presswow-seo' &&
					plugin.status === 'active'
			)
		).toBe( true );
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypeModes: {
				page: 'linked',
				post: 'linked',
				pwmlang_e2e_book: 'integrated',
			},
			taxonomyModes: { category: 'linked' },
		} );

		const front = await fx.pair(
			r,
			'SEO Front EN',
			'SEO Front DE',
			'seo-front-en',
			'seo-front-de',
			{ postType: 'page' }
		);
		await fx.configureSite( r, {
			show_on_front: 'page',
			page_on_front: front.sourceId,
		} );

		const enCatId = await fx.termBy(
			r,
			'en',
			'SEO News EN',
			'seo-news-en'
		);
		const deCat = await fx.createTermTranslation(
			r,
			enCatId,
			'category',
			'de'
		);
		await fx.restPost( r, `/wp/v2/categories/${ deCat.id }`, {
			name: 'SEO News DE',
			slug: 'seo-news-de',
		} );

		await fx.pair(
			r,
			'SEO Post EN',
			'SEO Post DE',
			'seo-post-en',
			'seo-post-de',
			{
				extra: { taxonomy: 'category', term_ids: [ enCatId ] },
				targetData: { categories: [ deCat.id ] },
			}
		);
		await fx.postBy(
			r,
			'',
			'[en]SEO Book EN[/en][de]SEO Buch DE[/de]',
			'seo-integrated-book',
			{ post_type: 'pwmlang_e2e_book' }
		);

		const pair = ( en, de ) => ( {
			'en-US': siteUrl( en ),
			'de-DE': siteUrl( de ),
		} );
		const bookHref = pair(
			'/en/books/seo-integrated-book/',
			'/de/books/seo-integrated-book/'
		);
		for ( const [ path, locale, hreflang, hasOg ] of [
			[ '/en/', 'en-US', pair( '/en/', '/de/' ), true ],
			[ '/de/', 'de-DE', pair( '/en/', '/de/' ), true ],
			[
				'/en/seo-post-en/',
				'en-US',
				pair( '/en/seo-post-en/', '/de/seo-post-de/' ),
				true,
			],
			[
				'/de/category/seo-news-de/',
				'de-DE',
				pair(
					'/en/category/seo-news-en/',
					'/de/category/seo-news-de/'
				),
				false,
			],
			[ '/en/books/seo-integrated-book/', 'en-US', bookHref, true ],
			[ '/de/books/seo-integrated-book/', 'de-DE', bookHref, true ],
		] ) {
			const url = siteUrl( path );
			await visitOk( page, url );
			await expectSingleCanonical( page, url );
			await expectHreflang( page, hreflang );

			const ldJson = page.locator( 'script[type="application/ld+json"]' );
			await expect( ldJson ).toHaveCount( 1 );
			const schema = JSON.parse( await ldJson.textContent() );
			expect( schema[ '@context' ] ).toBe( 'https://schema.org' );
			expect( schema[ '@graph' ] ).toEqual(
				expect.arrayContaining( [
					expect.objectContaining( {
						'@id': `${ url }#webpage`,
						url,
						inLanguage: locale,
					} ),
				] )
			);
			if ( hasOg ) {
				await expect(
					page.locator( 'meta[property="og:url"]' )
				).toHaveAttribute( 'content', url );
				await expect(
					page.locator( 'meta[property="og:locale"]' )
				).toHaveAttribute( 'content', locale.replace( '-', '_' ) );
			}
		}

		for ( const [ path, expected ] of [
			[ '/wp-sitemap-posts-page-1.xml', [ '/en/', '/de/' ] ],
			[
				'/wp-sitemap-posts-post-1.xml',
				[ '/en/seo-post-en/', '/de/seo-post-de/' ],
			],
			[
				'/wp-sitemap-posts-pwmlang_e2e_book-1.xml',
				[
					'/en/books/seo-integrated-book/',
					'/de/books/seo-integrated-book/',
				],
			],
			[
				'/wp-sitemap-taxonomies-category-1.xml',
				[ '/en/category/seo-news-en/', '/de/category/seo-news-de/' ],
			],
		] ) {
			const res = await page.request.get( siteUrl( path ), {
				maxRedirects: 0,
			} );
			expect( res.status(), path ).toBe( 200 );
			const xml = await res.text();
			for ( const p of expected ) {
				expect( xml ).toContain( `<loc>${ siteUrl( p ) }</loc>` );
			}
		}
	} );
} );
