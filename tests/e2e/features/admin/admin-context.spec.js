const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
const {
	configureMultilanguage,
	configureSite,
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
		flag: 'en',
		active: true,
		position: 0,
	},
	{
		code: 'de',
		locale: 'de_DE',
		name: 'German',
		native_name: 'Deutsch',
		direction: 'ltr',
		flag: 'de',
		active: true,
		position: 1,
	},
];

async function selectAdminLanguage( page, name ) {
	const switcher = page.locator( '#wp-admin-bar-pwmlang-language' );
	await switcher.hover();
	const code = 'Deutsch' === name ? 'de' : 'all';
	const link = page
		.locator( `#wp-admin-bar-pwmlang-language-${ code }` )
		.locator( '> .ab-item' );
	await Promise.all( [
		page.waitForEvent( 'framenavigated', ( frame ) => {
			return frame === page.mainFrame();
		} ),
		link.evaluate( ( element ) => element.click() ),
	] );
	await page.waitForLoadState( 'domcontentloaded' );
}

test.describe( 'administrator language context', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'post', 'pwmlang_e2e_book' ],
			taxonomies: [ 'category', 'pwmlang_e2e_topic' ],
		} );
		await configureSite( requestUtils, { posts_per_page: 100 } );
	} );

	test( 'defaults to All languages and persists a per-user selection', async ( {
		page,
	} ) => {
		await page.goto( '/wp-admin/edit.php' );
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language > .ab-item' )
		).toContainText( 'All languages' );
		await expect(
			page.locator(
				'#wp-admin-bar-pwmlang-language > .ab-item .pwmlang-admin-bar__globe svg'
			)
		).toBeVisible();
		await selectAdminLanguage( page, 'Deutsch' );
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language > .ab-item' )
		).toContainText( 'Deutsch' );
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language > .ab-item img' )
		).toHaveAttribute( 'src', /\/assets\/flags\/de\.svg$/ );
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language-en > .ab-item img' )
		).toHaveAttribute( 'src', /\/assets\/flags\/en\.svg$/ );
		await page.goto( '/wp-admin/edit.php' );
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language > .ab-item' )
		).toContainText( 'Deutsch' );
		await selectAdminLanguage( page, 'All languages' );
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language > .ab-item' )
		).toContainText( 'All languages' );
	} );

	test( 'new content follows the selected language while existing content remains unchanged', async ( {
		editor,
		page,
		requestUtils,
	} ) => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-request-failures',
			description:
				'The editor aborts in-flight sidebar reads when Playwright closes the page.',
		} );
		const existing = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
		} );
		await page.goto( '/wp-admin/edit.php' );
		await selectAdminLanguage( page, 'Deutsch' );
		await page.goto( '/wp-admin/post-new.php' );
		const closeGuide = page.getByRole( 'button', { name: 'Close' } );
		if ( await closeGuide.isVisible() ) {
			await closeGuide.click();
		}
		await editor.setContent(
			'<!-- wp:paragraph --><p>Context-created post</p><!-- /wp:paragraph -->'
		);
		await editor.publishPost();
		const createdId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		expect(
			( await inspectFixture( requestUtils, 'post', createdId ) ).language
		).toBe( 'de' );
		expect(
			( await inspectFixture( requestUtils, 'post', existing.ids[ 0 ] ) )
				.language
		).toBe( 'en' );
	} );

	test( 'post and term lists respect All and one-language selections', async ( {
		page,
		requestUtils,
	} ) => {
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			exact_title: 'English only',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			exact_title: 'German only',
		} );
		await page.goto( '/wp-admin/edit.php' );
		await expect(
			page.getByRole( 'link', { name: 'English only', exact: true } )
		).toBeVisible();
		await expect(
			page.getByRole( 'link', { name: 'German only', exact: true } )
		).toBeVisible();
		await selectAdminLanguage( page, 'Deutsch' );
		await expect(
			page.getByRole( 'link', { name: 'German only', exact: true } )
		).toBeVisible();
		await expect(
			page.getByRole( 'link', { name: 'English only', exact: true } )
		).toHaveCount( 0 );
	} );

	test( 'preserves a custom taxonomy parent post type when switching languages', async ( {
		page,
	} ) => {
		await page.goto(
			'/wp-admin/edit-tags.php?taxonomy=pwmlang_e2e_topic&post_type=pwmlang_e2e_book'
		);
		await selectAdminLanguage( page, 'Deutsch' );

		const redirected = new URL( page.url() );
		expect( redirected.pathname ).toBe( '/wp-admin/edit-tags.php' );
		expect( redirected.searchParams.get( 'taxonomy' ) ).toBe(
			'pwmlang_e2e_topic'
		);
		expect( redirected.searchParams.get( 'post_type' ) ).toBe(
			'pwmlang_e2e_book'
		);
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language > .ab-item' )
		).toContainText( 'Deutsch' );
	} );

	test( 'preserves the editor action when switching languages', async ( {
		page,
		requestUtils,
	} ) => {
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			post_type: 'pwmlang_e2e_classic',
			exact_title: 'Editor redirect state',
		} );
		await page.goto(
			`/wp-admin/post.php?post=${ fixture.ids[ 0 ] }&action=edit`
		);
		await selectAdminLanguage( page, 'Deutsch' );

		const redirected = new URL( page.url() );
		expect( redirected.pathname ).toBe( '/wp-admin/post.php' );
		expect( redirected.searchParams.get( 'post' ) ).toBe(
			String( fixture.ids[ 0 ] )
		);
		expect( redirected.searchParams.get( 'action' ) ).toBe( 'edit' );
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language > .ab-item' )
		).toContainText( 'Deutsch' );
	} );

	test( 'post status counts follow the selected language and remain global in All languages', async ( {
		page,
		requestUtils,
	} ) => {
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'English published',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German published',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'draft',
			title_prefix: 'English draft',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'draft',
			title_prefix: 'German draft',
		} );

		await page.goto( '/wp-admin/edit.php' );
		await expect( page.locator( '.subsubsub .all .count' ) ).toHaveText(
			'(5)'
		);
		await expect( page.locator( '.subsubsub .publish .count' ) ).toHaveText(
			'(3)'
		);
		await expect( page.locator( '.subsubsub .draft .count' ) ).toHaveText(
			'(2)'
		);

		await selectAdminLanguage( page, 'Deutsch' );
		await expect( page.locator( '.subsubsub .all .count' ) ).toHaveText(
			'(3)'
		);
		await expect( page.locator( '.subsubsub .publish .count' ) ).toHaveText(
			'(2)'
		);
		await expect( page.locator( '.subsubsub .draft .count' ) ).toHaveText(
			'(1)'
		);
	} );

	test( 'Mine count follows the selected language', async ( {
		page,
		requestUtils,
	} ) => {
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			exact_title: 'English mine post',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German mine post',
		} );

		await page.goto( '/wp-admin/edit.php' );
		await selectAdminLanguage( page, 'Deutsch' );
		await expect( page.locator( '#the-list tr' ) ).toHaveCount( 2 );
		await expect(
			page.getByRole( 'link', { name: 'English mine post', exact: true } )
		).toHaveCount( 0 );
		await expect( page.locator( '.subsubsub .mine .count' ) ).toHaveText(
			'(2)'
		);
	} );

	test( 'the Sticky view follows the selected administration language', async ( {
		page,
		requestUtils,
	} ) => {
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			exact_title: 'English sticky only',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			exact_title: 'German ordinary post',
		} );
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ english.ids[ 0 ] }`,
			method: 'POST',
			data: { sticky: true },
		} );

		await page.goto( '/wp-admin/edit.php' );
		await expect( page.locator( '.subsubsub .sticky .count' ) ).toHaveText(
			'(1)'
		);
		await selectAdminLanguage( page, 'Deutsch' );
		await expect( page.locator( '.subsubsub .sticky' ) ).toHaveCount( 0 );

		await page.goto( '/wp-admin/edit.php?show_sticky=1' );
		await expect(
			page.getByRole( 'link', {
				name: 'English sticky only',
				exact: true,
			} )
		).toHaveCount( 0 );
	} );

	test( 'does not change the WordPress administration interface locale', async ( {
		page,
	} ) => {
		await page.goto( '/wp-admin/edit.php' );
		await selectAdminLanguage( page, 'Deutsch' );
		await expect(
			page.getByRole( 'heading', { name: 'Posts', exact: true } )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Screen Options' } )
		).toBeVisible();
	} );
} );
