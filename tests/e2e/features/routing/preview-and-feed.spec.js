/**
 * Preview identity, canonical pagination, and feed behavior.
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
const { expectSingleCanonical } = require( '../../utils/assertions' );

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

async function configure( requestUtils, postTypes = [ 'post', 'page' ] ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes,
	} );
}

test.describe( 'preview, pagination, and feed details', () => {
	test( 'keeps authenticated previews on the referenced post without leaking autosaves', async ( {
		page,
		playwright,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'page',
			status: 'publish',
			exact_title: 'German preview identity',
			exact_slug: 'german-preview-identity',
		} );
		await page.goto(
			`/wp-admin/post.php?post=${ fixture.ids[ 0 ] }&action=edit`
		);
		const closeGuide = page.getByRole( 'button', { name: 'Close' } );
		if ( await closeGuide.isVisible() ) {
			await closeGuide.click();
		}
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core/editor' )
				.editPost( { title: 'Unsaved German preview' } )
		);

		const previewUrl = await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).__unstableSaveForPreview()
		);
		const preview = await page.context().newPage();
		await preview.goto( previewUrl );
		expect( preview.url() ).toContain( '/de/' );
		expect( preview.url() ).toContain( `preview_id=${ fixture.ids[ 0 ] }` );
		expect( preview.url() ).toContain( 'preview_nonce=' );
		await expect(
			preview.locator( '[data-pwmlang-test-item]' )
		).toHaveAttribute( 'data-post-id', String( fixture.ids[ 0 ] ) );
		await expect(
			preview.locator( '[data-pwmlang-test-title]' )
		).toHaveText( 'Unsaved German preview' );

		const anonymous = await playwright.request.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		try {
			const denied = await anonymous.get( preview.url() );
			expect( await denied.text() ).not.toContain(
				'Unsaved German preview'
			);
			const hostile = new URL( preview.url() );
			hostile.searchParams.set( 'preview_id', '99999999' );
			expect(
				await ( await anonymous.get( hostile.href ) ).text()
			).not.toContain( 'Unsaved German preview' );
		} finally {
			await anonymous.dispose();
			await preview.close();
		}
	} );

	test( 'preserves singular multipage canonical suffixes', async ( {
		page,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			exact_title: 'Paged singular',
			exact_slug: 'paged-singular',
			content: 'First page<!--nextpage-->Second page',
		} );
		const object = await inspectFixture(
			requestUtils,
			'post',
			fixture.ids[ 0 ]
		);
		const secondPage = `${ object.exact_url }2/`;
		const response = await gotoSite( page, secondPage );
		expect( response.status() ).toBe( 200 );
		await expectSingleCanonical( page, secondPage );
	} );

	test( 'returns language-isolated valid feed XML including paged feeds', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		await configureSite( requestUtils, { posts_per_page: 1 } );
		await createFixtures( requestUtils, 'posts', {
			count: 11,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German feed fixture',
			slug_prefix: 'german-feed-fixture',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'English feed fixture',
			slug_prefix: 'english-feed-fixture',
		} );
		const anonymous = await playwright.request.newContext( {
			baseURL:
				process.env.WP_FRONTEND_BASE_URL || process.env.WP_BASE_URL,
			storageState: { cookies: [], origins: [] },
		} );
		try {
			for ( const path of [ '/de/feed/', '/de/feed/?paged=2' ] ) {
				const response = await anonymous.get( path );
				expect( response.status() ).toBe( 200 );
				expect( response.headers()[ 'content-type' ] ).toContain(
					'xml'
				);
				const xml = await response.text();
				expect( xml.trimStart() ).toMatch( /^<\?xml/ );
				expect( xml ).toContain( '<rss' );
				expect( xml ).toContain( 'German feed fixture' );
				expect( xml ).not.toContain( 'English feed fixture' );
			}
		} finally {
			await anonymous.dispose();
		}
	} );
} );
