const { test, expect, gotoSite, siteUrl, visitOk } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );
const {
	expectHreflang,
	expectSingleCanonical,
	routeIs,
} = require( '../utils/assertions' );

const { LANGUAGES: L } = fx;

test.describe( 'integrated content mode', () => {
	test( 'hides linked admin surfaces, keeps REST fields raw across contexts, and renders localized frontend segments', async ( {
		admin,
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypeModes: {
				post: 'integrated',
				attachment: 'integrated',
				pwmlang_e2e_book: 'integrated',
			},
			taxonomyModes: {
				category: 'integrated',
				pwmlang_e2e_topic: 'integrated',
			},
		} );
		const rawTitle = '[de]Deutscher Titel[/de][en]English title[/en]';
		const rawContent =
			'[de]<!-- wp:paragraph --><p>Deutscher Block</p><!-- /wp:paragraph -->[caption width="1"]Deutsche Bildunterschrift[/caption][/de]' +
			'[en]<!-- wp:paragraph --><p>English block</p><!-- /wp:paragraph -->[caption width="1"]English caption[/caption][/en]';
		const rawPostMeta =
			'[de]Deutsche Metadaten[/de][en]English metadata[/en]';
		const rawTermMeta =
			'[de]Deutsche Begriffsmetadaten[/de][en]English term metadata[/en]';
		const rawAttMeta =
			'[de]Deutsche Medienmetadaten[/de][en]English media metadata[/en]';

		const postId = await fx.postBy( r, '', rawTitle, 'integrated-fields', {
			content: rawContent,
			excerpt: '[de]Deutscher Auszug[/de][en]English excerpt[/en]',
			linked_meta: rawPostMeta,
		} );
		const termId = await fx.termBy(
			r,
			'',
			'[de]Kategorie[/de][en]Category[/en]',
			'integrated-rest-category',
			{ linked_meta: rawTermMeta }
		);
		const attId = await fx.seedAtt( r, {
			title: '[de]Medium[/de][en]Media[/en]',
			slug: 'integrated-rest-media',
			linked_meta: rawAttMeta,
		} );

		for ( const [ screen, query ] of [
			[ 'edit.php', '' ],
			[ 'edit-tags.php', 'taxonomy=category' ],
		] ) {
			await admin.visitAdminPage( screen, query );
			await expect( page.locator( 'th.column-pwmlang' ) ).toHaveCount(
				0
			);
			await expect( page.locator( '.pwmlang-list-action' ) ).toHaveCount(
				0
			);
		}
		await admin.visitAdminPage(
			'options-general.php',
			'page=pwmlang-settings&tab=fields'
		);
		await expect( page.locator( '.pwmlang-empty-state' ) ).toBeVisible();
		await expect( page.locator( 'section.pwmlang-fields' ) ).toHaveCount(
			0
		);

		await admin.visitAdminPage(
			'post.php',
			`post=${ postId }&action=edit`
		);
		await fx.dismissWelcomeGuide( page );
		await expect(
			page.locator( '.interface-interface-skeleton' )
		).toBeVisible();
		await expect(
			page.locator( 'button[aria-label="Translations"]' )
		).toHaveCount( 0 );
		await expect( page.locator( '.pwmlang-editor' ) ).toHaveCount( 0 );

		const nonce = r.storageState?.nonce;
		expect( nonce ).toBeTruthy();
		for ( const [ p, key, raw ] of [
			[
				`/wp-json/wp/v2/posts/${ postId }`,
				'pwmlang_e2e_linked_value',
				rawPostMeta,
			],
			[
				`/wp-json/wp/v2/categories/${ termId }`,
				'pwmlang_e2e_term_value',
				rawTermMeta,
			],
			[
				`/wp-json/wp/v2/media/${ attId }`,
				'pwmlang_e2e_attachment_note',
				rawAttMeta,
			],
		] ) {
			for ( const ctx of [ 'view', 'embed', 'edit' ] ) {
				const res = await r.request.get( `${ p }?context=${ ctx }`, {
					failOnStatusCode: false,
					headers: { 'X-WP-Nonce': nonce },
				} );
				expect( res.status(), `${ p } ${ ctx }` ).toBe( 200 );
				const body = await res.json();
				if ( 'embed' === ctx ) {
					expect( body.meta ).toBeUndefined();
				} else {
					expect( body.meta?.[ key ] ).toBe( raw );
				}
			}
		}

		const postBody = await (
			await r.request.get(
				`/wp-json/wp/v2/posts/${ postId }?context=edit`,
				{
					headers: { 'X-WP-Nonce': nonce },
				}
			)
		).json();
		expect( [ postBody.language, postBody.translations ] ).toEqual( [
			undefined,
			undefined,
		] );
		expect( postBody.title.raw ).toContain( '[de]Deutscher Titel[/de]' );
		expect( postBody.content.raw ).toContain( '<!-- wp:paragraph -->' );
		expect( postBody.content.raw ).toContain( '[de]' );
		expect( postBody.content.raw ).toContain( '[en]' );
		expect( postBody.excerpt.raw ).toContain( '[de]Deutscher Auszug[/de]' );

		for ( const [ code, title, block, cap, meta ] of [
			[
				'de',
				'Deutscher Titel',
				'Deutscher Block',
				'Deutsche Bildunterschrift',
				'Deutsche Metadaten',
			],
			[
				'en',
				'English title',
				'English block',
				'English caption',
				'English metadata',
			],
		] ) {
			await visitOk( page, `/${ code }/integrated-fields/` );
			await expect(
				page.locator( '[data-pwmlang-test-title]' )
			).toHaveText( title );
			const content = page.locator( '[data-pwmlang-test-content]' );
			await expect( content ).toContainText( block );
			await expect( content ).toContainText( cap );
			await expect( content ).not.toContainText( '[de]' );
			await expect( content ).not.toContainText( '[en]' );
			await expect(
				page.locator( '[data-pwmlang-test-meta]' )
			).toHaveText( meta );
		}
	} );

	test( 'serves one shared object across active folders with canonical/hreflang, 404s inactive folders, and projects archive, search, and feeds', async ( {
		page,
		playwright: pw,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE, { ...L.FR, active: false } ], {
			postTypeModes: { post: 'integrated' },
			taxonomyModes: { category: 'integrated' },
		} );
		const termId = await fx.termBy(
			r,
			'',
			'[de]Nachrichten[/de][en]News[/en]',
			'shared-news'
		);
		const postId = await fx.postBy(
			r,
			'',
			'[de]Deutsche Suche[/de][en]English Search[/en]',
			'shared-integrated-route',
			{
				excerpt: '[de]Deutscher Auszug[/de][en]English excerpt[/en]',
				content: '[de]Deutscher Feed[/de][en]English feed[/en]',
				taxonomy: 'category',
				term_ids: [ termId ],
			}
		);

		for ( const [ code, title ] of [
			[ 'en', 'English Search' ],
			[ 'de', 'Deutsche Suche' ],
		] ) {
			const url = siteUrl( `/${ code }/shared-integrated-route/` );
			await visitOk( page, url );
			await routeIs( page, 'singular', code, postId );
			await expect(
				page.locator( '[data-pwmlang-test-title]' )
			).toHaveText( title );
			await expectSingleCanonical( page, url );
			await expectHreflang( page, {
				'de-DE': siteUrl( '/de/shared-integrated-route/' ),
				'en-US': siteUrl( '/en/shared-integrated-route/' ),
			} );
		}

		await fx.withAnonymousRequest( pw, async ( anon ) => {
			expect(
				(
					await anon.get( siteUrl( '/fr/shared-integrated-route/' ), {
						maxRedirects: 0,
					} )
				).status()
			).toBe( 404 );
		} );

		const col = page.locator( '[data-pwmlang-test-collection]' );
		await gotoSite( page, '/de/category/shared-news/' );
		await expect( col ).toContainText( 'Deutsche Suche' );
		await expect( col ).not.toContainText( 'English Search' );
		await gotoSite( page, '/de/?s=Suche' );
		await expect( col ).toContainText( 'Deutsche Suche' );

		const feed = await page.request.get( siteUrl( '/de/feed/' ) );
		expect( feed.status() ).toBe( 200 );
		const xml = await feed.text();
		expect( xml ).toContain( 'Deutsche Suche' );
		expect( xml ).toMatch( /Deutscher (?:Feed|Auszug)/ );
		expect( xml ).not.toContain( 'English Search' );
	} );
} );
