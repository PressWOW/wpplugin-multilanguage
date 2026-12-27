/**
 * Collection, archive, pagination, and feed routes.
 *
 * @package
 */

const { test, expect, gotoSite } = require( '../../utils/site' );
const {
	configureMultilanguage,
	configureSite,
	createFixtures,
	inspectFixture,
} = require( '../../utils/fixtures' );
const { expectRouteState } = require( '../../utils/assertions' );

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
		postTypes: [ 'post', 'pwmlang_e2e_book' ],
		taxonomies: [ 'category', 'post_tag', 'pwmlang_e2e_topic' ],
	} );
	await configureSite( requestUtils, { posts_per_page: 1 } );
}

test.describe( 'archive route families', () => {
	test.afterEach( async ( { requestUtils } ) => {
		await configureSite( requestUtils, { posts_per_page: 10 } );
	} );

	test( 'isolates posts home, search, date, author, pagination, and feeds by folder', async ( {
		page,
		playwright,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const english = await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'English archive item',
			slug_prefix: 'english-archive-item',
			date: '2024-01-02 12:00:00',
		} );
		const german = await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German archive item',
			slug_prefix: 'german-archive-item',
			date: '2024-01-02 12:00:00',
		} );

		for ( const [ path, code, expected, absent, view ] of [
			[ '/en/', 'en', english.ids, german.ids, 'posts-home' ],
			[ '/de/?s=archive+item', 'de', german.ids, english.ids, 'search' ],
			[ '/en/2024/01/02/', 'en', english.ids, german.ids, 'date' ],
			[ '/de/author/admin/', 'de', german.ids, english.ids, 'author' ],
		] ) {
			const response = await gotoSite( page, path );
			expect( response.status() ).toBe( 200 );
			await expectRouteState( page, { language: code } );
			if ( view !== 'posts-home' ) {
				await expectRouteState( page, { view } );
			}
			const visible = await page
				.locator( '[data-pwmlang-test-item]' )
				.evaluateAll( ( items ) =>
					items.map( ( item ) =>
						Number( item.getAttribute( 'data-post-id' ) )
					)
				);
			expect( expected ).toContain( visible[ 0 ] );
			expect( absent ).not.toContain( visible[ 0 ] );
		}

		const pageTwo = await gotoSite( page, '/en/page/2/' );
		expect( pageTwo.status() ).toBe( 200 );
		await expectRouteState( page, { language: 'en' } );

		const anonymous = await playwright.request.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		try {
			const feed = await anonymous.get(
				new URL( '/de/feed/', page.url() ).href
			);
			expect( feed.status() ).toBe( 200 );
			expect( feed.headers()[ 'content-type' ] ).toContain( 'xml' );
			const xml = await feed.text();
			expect( xml ).toContain( 'German archive item' );
			expect( xml ).not.toContain( 'English archive item' );
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'serves CPT and translated category, tag, and custom taxonomy archives', async ( {
		page,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const taxonomies = [
			[ 'category', 'category-route' ],
			[ 'post_tag', 'tag-route' ],
			[ 'pwmlang_e2e_topic', 'topic-route' ],
		];

		for ( const [ taxonomy, slug ] of taxonomies ) {
			const term = await createFixtures( requestUtils, 'terms', {
				count: 1,
				language: 'de',
				taxonomy,
				exact_name: `${ taxonomy } German`,
				exact_slug: slug,
			} );
			const post = await createFixtures( requestUtils, 'posts', {
				count: 1,
				language: 'de',
				post_type:
					taxonomy === 'pwmlang_e2e_topic'
						? 'pwmlang_e2e_book'
						: 'post',
				status: 'publish',
				title_prefix: `${ taxonomy } item`,
				slug_prefix: `${ slug }-item`,
				taxonomy,
				term_ids: term.ids,
			} );
			const inspected = await inspectFixture(
				requestUtils,
				'term',
				term.ids[ 0 ]
			);
			const response = await gotoSite( page, inspected.exact_url );
			expect( response.status() ).toBe( 200 );
			await expectRouteState( page, {
				view: 'taxonomy',
				language: 'de',
			} );
			await expect(
				page.locator(
					`[data-pwmlang-test-item][data-post-id="${ post.ids[ 0 ] }"]`
				)
			).toHaveCount( 1 );
		}

		const archive = await gotoSite( page, '/de/books/' );
		expect( archive.status() ).toBe( 200 );
		await expectRouteState( page, {
			view: 'post-type-archive',
			language: 'de',
		} );
	} );
} );
