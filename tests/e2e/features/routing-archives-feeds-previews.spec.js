const { test, expect, siteUrl, visitOk } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );
const { expectSingleCanonical, routeIs } = require( '../utils/assertions' );

const { LANGUAGES: L } = fx;
const visibleIds = ( page ) =>
	page
		.locator( '[data-pwmlang-test-item]' )
		.evaluateAll( ( items ) =>
			items.map( ( i ) => Number( i.getAttribute( 'data-post-id' ) ) )
		);

test.describe( 'archives, feeds, and previews', () => {
	test( 'isolates home/search/date/author/pagination archives, serves taxonomy & CPT archives, and isolates paged XML feeds', async ( {
		page,
		playwright,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'post', 'pwmlang_e2e_book' ],
			taxonomies: [ 'category', 'post_tag', 'pwmlang_e2e_topic' ],
			siteConfig: { posts_per_page: 1 },
		} );
		const en = await fx.createFixtures( r, 'posts', {
			count: 2,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'English archive item',
			slug_prefix: 'english-archive-item',
			date: '2024-01-02 12:00:00',
		} );
		const de = await fx.createFixtures( r, 'posts', {
			count: 2,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German archive item',
			slug_prefix: 'german-archive-item',
			date: '2024-01-02 12:00:00',
		} );

		let pageOneEnId = null;
		for ( const [ path, code, exp, abs, view ] of [
			[ '/en/', 'en', en.ids, de.ids, 'posts-home' ],
			[ '/de/?s=archive+item', 'de', de.ids, en.ids, 'search' ],
			[ '/en/2024/01/02/', 'en', en.ids, de.ids, 'date' ],
			[ '/de/author/admin/', 'de', de.ids, en.ids, 'author' ],
		] ) {
			await visitOk( page, path );
			await routeIs(
				page,
				view === 'posts-home' ? undefined : view,
				code
			);
			const vis = await visibleIds( page );
			expect( vis ).toHaveLength( 1 );
			expect( exp ).toContain( vis[ 0 ] );
			expect( abs ).not.toContain( vis[ 0 ] );
			if ( path === '/en/' ) {
				pageOneEnId = vis[ 0 ];
			}
		}

		await visitOk( page, '/en/page/2/' );
		await routeIs( page, undefined, 'en' );
		const p2 = await visibleIds( page );
		expect( p2 ).toHaveLength( 1 );
		expect( en.ids ).toContain( p2[ 0 ] );
		expect( p2[ 0 ] ).not.toBe( pageOneEnId );
		expect( de.ids ).not.toContain( p2[ 0 ] );

		for ( const [ taxonomy, base, slug ] of [
			[ 'category', 'category', 'category-route' ],
			[ 'post_tag', 'tag', 'tag-route' ],
			[ 'pwmlang_e2e_topic', 'topics', 'topic-route' ],
		] ) {
			const tid = await fx.termBy(
				r,
				'de',
				`${ taxonomy } German`,
				slug,
				{
					taxonomy,
				}
			);
			const pid = await fx.seedPost( r, {
				language: 'de',
				post_type:
					taxonomy === 'pwmlang_e2e_topic'
						? 'pwmlang_e2e_book'
						: 'post',
				title_prefix: `${ taxonomy } item`,
				slug_prefix: `${ slug }-item`,
				taxonomy,
				term_ids: [ tid ],
			} );
			await visitOk( page, `/de/${ base }/${ slug }/` );
			await routeIs( page, 'taxonomy', 'de' );
			await expect(
				page.locator(
					`[data-pwmlang-test-item][data-post-id="${ pid }"]`
				)
			).toHaveCount( 1 );
		}
		await visitOk( page, '/de/books/' );
		await routeIs( page, 'post-type-archive', 'de' );

		await fx.createFixtures( r, 'posts', {
			count: 11,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German feed fixture',
			slug_prefix: 'german-feed-fixture',
		} );
		await fx.seedPost( r, {
			language: 'en',
			title_prefix: 'English feed fixture',
			slug_prefix: 'english-feed-fixture',
		} );
		await fx.withAnonymousRequest( playwright, async ( anon ) => {
			for ( const path of [ '/de/feed/', '/de/feed/?paged=2' ] ) {
				const res = await anon.get( siteUrl( path ) );
				expect( res.status() ).toBe( 200 );
				expect( res.headers()[ 'content-type' ] ).toContain( 'xml' );
				const xml = await res.text();
				expect( xml.trimStart() ).toMatch( /^<\?xml/ );
				expect( xml ).toContain( '<rss' );
				expect( xml ).toContain( 'German feed fixture' );
				expect( xml ).not.toContain( 'English feed fixture' );
			}
		} );
	} );

	test( 'keeps authenticated previews on the referenced post without leaking autosaves and preserves multipage canonicals', async ( {
		admin,
		page,
		playwright,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'post', 'page' ] } );
		const pageId = await fx.postBy(
			r,
			'de',
			'German preview identity',
			'german-preview-identity',
			{ post_type: 'page' }
		);
		await fx.postBy( r, 'de', 'Paged singular', 'paged-singular', {
			content: 'First page<!--nextpage-->Second page',
		} );

		const secondPage = siteUrl( '/de/paged-singular/2/' );
		await visitOk( page, secondPage );
		await expectSingleCanonical( page, secondPage );

		await admin.visitAdminPage(
			'post.php',
			`post=${ pageId }&action=edit`
		);
		await fx.dismissWelcomeGuide( page );
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core/editor' )
				.editPost( { title: 'Unsaved German preview' } )
		);
		const previewUrl = await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).__unstableSaveForPreview()
		);
		const preview = await page.context().newPage();
		try {
			await preview.goto( previewUrl );
			expect( preview.url() ).toContain( '/de/' );
			expect( preview.url() ).toContain( `preview_id=${ pageId }` );
			expect( preview.url() ).toContain( 'preview_nonce=' );
			await expect(
				preview.locator( '[data-pwmlang-test-item]' )
			).toHaveAttribute( 'data-post-id', String( pageId ) );
			await expect(
				preview.locator( '[data-pwmlang-test-title]' )
			).toHaveText( 'Unsaved German preview' );

			await fx.withAnonymousRequest( playwright, async ( anon ) => {
				expect(
					await ( await anon.get( preview.url() ) ).text()
				).not.toContain( 'Unsaved German preview' );
				const hostile = new URL( preview.url() );
				hostile.searchParams.set( 'preview_id', '99999999' );
				expect(
					await ( await anon.get( hostile.href ) ).text()
				).not.toContain( 'Unsaved German preview' );
			} );
		} finally {
			await preview.close();
		}
	} );
} );
