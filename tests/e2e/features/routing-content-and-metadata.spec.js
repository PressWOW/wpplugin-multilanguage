const { test, expect, gotoSite, siteUrl, visitOk } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );
const {
	expectHreflang,
	expectSingleCanonical,
	routeIs,
} = require( '../utils/assertions' );

const { LANGUAGES: L } = fx;

test.describe( 'content routing and metadata', () => {
	test( 'resolves [translation-url] shortcodes/links, isolates folders, and routes translated static front pages', async ( {
		allowExpectedConsole,
		allowExpectedResponse,
		page,
		playwright: pw,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE, L.FR ], {
			postTypes: [ 'page', 'post' ],
		} );
		const hub = await fx.pair(
			r,
			'Shortcode hub EN',
			'Shortcode hub DE',
			'shortcode-hub',
			'shortcode-hub-de',
			{
				postType: 'page',
				extra: {
					content:
						'<p class="pwmlang-sc-de">[translation-url de]</p>' +
						'<p class="pwmlang-sc-fr">[translation-url lang="fr"]</p>' +
						'<p><a class="pwmlang-link-de" href="https://translation-url-de">Deutsch</a> ' +
						'<a class="pwmlang-link-fr" href="https://translation-url-fr">Français</a></p>',
				},
			}
		);
		await fx.createPostTranslation( r, hub.sourceId, 'fr' );

		const enUrl = siteUrl( '/en/shortcode-hub/' );
		const deUrl = siteUrl( '/de/shortcode-hub-de/' );
		const frHome = siteUrl( '/fr/' );
		await visitOk( page, enUrl );
		await expectSingleCanonical( page, enUrl );
		await expectHreflang( page, { 'en-US': enUrl, 'de-DE': deUrl } );
		await expect( page.locator( '.pwmlang-sc-de' ) ).toHaveText( deUrl );
		await expect( page.locator( '.pwmlang-sc-fr' ) ).toHaveText( frHome );

		await page.locator( 'a.pwmlang-link-de' ).click();
		await expect( page ).toHaveURL( deUrl );
		await routeIs( page, 'singular', 'de', hub.targetId );
		await page.locator( '[data-pwmlang-link-family="home"]' ).click();
		await expect( page ).toHaveURL( siteUrl( '/de/' ) );
		await routeIs( page, undefined, 'de' );

		await gotoSite( page, enUrl );
		await page.locator( 'a.pwmlang-link-fr' ).click();
		await expect( page ).toHaveURL( frHome );
		await routeIs( page, undefined, 'fr' );

		await fx.postBy(
			r,
			'en',
			'English only route',
			'folder-isolated-route'
		);
		await fx.withAnonymousRequest( pw, async ( anon ) => {
			const w = await anon.get( siteUrl( '/de/folder-isolated-route/' ), {
				maxRedirects: 0,
			} );
			expect( [ w.status(), w.headers().location ] ).toEqual( [
				404,
				undefined,
			] );
		} );

		const front = await fx.pair(
			r,
			'English front',
			'German front',
			'english-front',
			'german-front',
			{ postType: 'page' }
		);
		await fx.configureSite( r, {
			show_on_front: 'page',
			page_on_front: front.sourceId,
		} );

		for ( const [ code, locale, id, title ] of [
			[ 'en', 'en_US', front.sourceId, 'English front' ],
			[ 'de', 'de_DE', front.targetId, 'German front' ],
		] ) {
			await visitOk( page, `/${ code }/` );
			await routeIs( page, 'front-page', code, id );
			await expect(
				page.locator( '[data-pwmlang-test-title]' )
			).toHaveText( title );
			await expect( page.locator( 'main' ) ).toHaveAttribute(
				'data-pwmlang-init-language',
				code
			);
			await expect( page.locator( 'main' ) ).toHaveAttribute(
				'data-pwmlang-init-locale',
				locale
			);
			await expectSingleCanonical( page, siteUrl( `/${ code }/` ) );
			await expectHreflang( page, {
				'de-DE': siteUrl( '/de/' ),
				'en-US': siteUrl( '/en/' ),
			} );
		}

		const redir = await page.request.get( siteUrl( '/de/german-front/' ), {
			maxRedirects: 0,
		} );
		expect( [ redir.status(), redir.headers().location ] ).toEqual( [
			301,
			siteUrl( '/de/' ),
		] );
		allowExpectedResponse( { status: 404, url: '/fr/' } );
		allowExpectedConsole( {
			text: /Failed to load resource.*404/i,
			url: '/fr/',
		} );
		await visitOk( page, '/fr/', 404 );
		await routeIs( page, '404', 'fr' );
	} );

	test( 'serves identical-slug page, post, CPT, nested hierarchical pages, and shared-file attachment pages with collision isolation', async ( {
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'page', 'post', 'pwmlang_e2e_book', 'attachment' ],
			siteConfig: {
				show_on_front: 'posts',
				page_on_front: 0,
				attachment_pages: true,
			},
		} );

		for ( const [ postType, prefix ] of [
			[ 'page', '' ],
			[ 'post', '' ],
			[ 'pwmlang_e2e_book', 'books/' ],
		] ) {
			const slug = `shared-${ postType.replaceAll( '_', '-' ) }`;
			const pair = await fx.createTranslatedPair( r, {
				postType,
				title: `${ postType } English`,
				targetTitle: `${ postType } German`,
				slug,
			} );
			for ( const [ code, id ] of [
				[ 'en', pair.sourceId ],
				[ 'de', pair.targetId ],
			] ) {
				await visitOk( page, `/${ code }/${ prefix }${ slug }/` );
				await routeIs( page, 'singular', code, id );
			}
		}

		const parent = await fx.pair(
			r,
			'Company EN',
			'Company DE',
			'company',
			'company',
			{ postType: 'page' }
		);
		const child = await fx.pair( r, 'Team EN', 'Team DE', 'team', 'team', {
			postType: 'page',
			extra: { parent: parent.sourceId },
			targetData: { parent: parent.targetId },
		} );
		for ( const [ code, id, title ] of [
			[ 'en', child.sourceId, 'Team EN' ],
			[ 'de', child.targetId, 'Team DE' ],
		] ) {
			const url = siteUrl( `/${ code }/company/team/` );
			await visitOk( page, url );
			await routeIs( page, 'singular', code, id );
			await expect(
				page.locator( '[data-pwmlang-test-title]' )
			).toHaveText( title );
			await expectSingleCanonical( page, url );
			await expectHreflang( page, {
				'de-DE': siteUrl( '/de/company/team/' ),
				'en-US': siteUrl( '/en/company/team/' ),
			} );
		}

		const attParent = await fx.pair(
			r,
			'Attachment parent English',
			'',
			'attachment-parent'
		);
		const attId = await fx.seedAtt( r, {
			language: 'en',
			parent: attParent.sourceId,
			title: 'Shared image English',
			slug: '',
		} );
		const first = await fx.editGet( r, 'media', attId );
		const enTr = ( first.translations || [] ).find(
			( e ) => e.language === 'en'
		);
		const deTr = ( first.translations || [] ).find(
			( e ) => e.language === 'de'
		);
		expect( enTr?.id ).toBe( first.id );
		expect( deTr?.id ).toBeGreaterThan( 0 );
		expect( ( await fx.editGet( r, 'media', deTr.id ) ).source_url ).toBe(
			first.source_url
		);
		for ( const [ code, tr ] of [
			[ 'en', enTr ],
			[ 'de', deTr ],
		] ) {
			expect(
				(
					await page.request.get( tr.url, { maxRedirects: 0 } )
				).status()
			).toBe( 200 );
			await visitOk( page, tr.url );
			await routeIs( page, 'singular', code, tr.id );
		}

		const posts = await fx.createFixtures( r, 'posts', {
			count: 2,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Same-language collision',
			slug_prefix: 'same-language-collision',
		} );
		const postObjs = await Promise.all(
			posts.ids.map( ( id ) => fx.restGet( r, `/wp/v2/posts/${ id }` ) )
		);
		expect( new Set( postObjs.map( ( i ) => i.slug ) ).size ).toBe( 2 );
		const colId = await fx.seedAtt( r, {
			language: 'en',
			title: 'Same-language collision',
			slug: postObjs[ 0 ].slug,
		} );
		const attObj = await fx.restGet( r, `/wp/v2/media/${ colId }` );
		expect( attObj.slug ).not.toBe( postObjs[ 0 ].slug );
		for ( const item of [ ...postObjs, attObj ] ) {
			await visitOk( page, item.link );
			await routeIs( page, 'singular', 'en', item.id );
		}
	} );

	test( 'emits exact canonical, localized date, LTR and RTL html attributes, and complete hreflang', async ( {
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE, L.AR ], {
			postTypes: [ 'post' ],
			siteConfig: { date_format: 'F j, Y', locale: 'en_US' },
		} );
		const pair = await fx.pair(
			r,
			'Metadata English',
			'Metadata German',
			'metadata-english',
			'metadata-german',
			{
				extra: { date: '2024-01-02 12:00:00' },
				targetData: { date: '2024-01-02T12:00:00' },
			}
		);
		const ar = await fx.createPostTranslation( r, pair.sourceId, 'ar' );
		await fx.saveAndPublish( r, 'posts', ar.id, {
			title: 'Metadata Arabic',
			slug: 'metadata-arabic',
			date: '2024-01-02T12:00:00',
		} );

		const arBcp47 = L.AR.locale.replace( /_/g, '-' );
		const hreflang = {
			'en-US': siteUrl( '/en/metadata-english/' ),
			'de-DE': siteUrl( '/de/metadata-german/' ),
			[ arBcp47 ]: siteUrl( '/ar/metadata-arabic/' ),
		};
		for ( const [ path, code, locale, id, bcp47, dir, dateText ] of [
			[
				'/de/metadata-german/',
				'de',
				'de_DE',
				pair.targetId,
				'de-DE',
				'ltr',
				'Januar',
			],
			[
				'/ar/metadata-arabic/',
				'ar',
				L.AR.locale,
				ar.id,
				arBcp47,
				'rtl',
				null,
			],
		] ) {
			await visitOk( page, path );
			await routeIs( page, 'singular', code, id, locale );
			await expect( page.locator( 'html' ) ).toHaveAttribute(
				'lang',
				bcp47
			);
			await expect( page.locator( 'html' ) ).toHaveAttribute(
				'dir',
				dir
			);
			await expectSingleCanonical( page, siteUrl( path ) );
			await expectHreflang( page, hreflang );
			if ( dateText ) {
				await expect(
					page.locator( '[data-pwmlang-test-published]' )
				).toContainText( dateText );
			}
		}
	} );
} );
