const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
const {
	configureMultilanguage,
	configureSite,
	createFixtures,
	createPostTranslation,
	createTermTranslation,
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

test.describe( 'multilingual list actions', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'post', 'attachment', 'pwmlang_e2e_book' ],
			taxonomies: [ 'category' ],
		} );
		await configureSite( requestUtils, { posts_per_page: 100 } );
	} );

	test( 'creates a copied draft from the post list and redirects to its editor', async ( {
		page,
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			exact_title: 'List source',
			content:
				'<!-- wp:paragraph --><p>Copied body</p><!-- /wp:paragraph -->',
			excerpt: 'Copied excerpt',
		} );
		await page.goto( '/wp-admin/edit.php' );
		await page
			.locator(
				'a.pwmlang-list-action--create[aria-label="Create German translation"]'
			)
			.first()
			.click();
		await expect( page ).toHaveURL( /post\.php\?post=\d+&action=edit/ );
		const id = Number( new URL( page.url() ).searchParams.get( 'post' ) );
		const translated = await inspectFixture( requestUtils, 'post', id );
		const corePost = await requestUtils.rest( {
			path: `/wp/v2/posts/${ id }?context=edit`,
			method: 'GET',
		} );
		expect( translated.language ).toBe( 'de' );
		expect( translated.status ).toBe( 'draft' );
		expect( corePost.title.raw ).toBe( 'List source' );
		expect( corePost.content.raw ).toContain( 'Copied body' );
		expect( id ).not.toBe( source.ids[ 0 ] );
	} );

	test( 'changes from Create to Edit after a post translation exists', async ( {
		page,
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
		} );
		const translated = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		const sourceState = await inspectFixture(
			requestUtils,
			'post',
			source.ids[ 0 ]
		);
		const targetState = await inspectFixture(
			requestUtils,
			'post',
			translated.id
		);
		expect( sourceState ).toMatchObject( {
			language: 'en',
			status: 'publish',
		} );
		expect( targetState ).toMatchObject( {
			language: 'de',
			status: 'draft',
		} );
		expect( sourceState.translations.de ).toBe( translated.id );
		expect( targetState.translations.en ).toBe( source.ids[ 0 ] );
		await page.goto( '/wp-admin/edit.php' );
		const edit = page
			.getByRole( 'link', {
				name: 'Edit German translation',
			} )
			.first();
		await expect( edit ).toBeVisible();
		await expect( edit ).toHaveAttribute(
			'href',
			new RegExp( `post=${ translated.id }` )
		);
	} );

	test( 'keeps a trashed translation reserved and renders it as unavailable', async ( {
		page,
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			exact_title: 'Source with trashed translation',
		} );
		const target = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ target.id }`,
			method: 'DELETE',
		} );

		await page.goto( '/wp-admin/edit.php?language=all' );
		const row = page.locator( `#post-${ source.ids[ 0 ] }` );
		await expect(
			row.getByRole( 'link', { name: 'Edit German translation' } )
		).toHaveCount( 0 );
		await expect(
			row.getByRole( 'link', { name: 'Create German translation' } )
		).toHaveCount( 0 );
		await expect(
			row.getByLabel( 'German translation is unavailable' )
		).toBeVisible();
	} );

	test( 'renders one action per custom post type language cell', async ( {
		page,
		requestUtils,
	} ) => {
		const sources = await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: 'en',
			post_type: 'pwmlang_e2e_book',
			title_prefix: 'Book list source',
		} );
		const translated = await createPostTranslation(
			requestUtils,
			sources.ids[ 1 ],
			'de'
		);

		await page.goto(
			'/wp-admin/edit.php?post_type=pwmlang_e2e_book&language=all'
		);

		const createCell = page.locator(
			`#post-${ sources.ids[ 0 ] } .column-pwmlang_de`
		);
		await expect(
			createCell.locator( 'a.pwmlang-list-action--create' )
		).toHaveCount( 1 );
		await expect(
			createCell.locator( '.pwmlang-list-action' )
		).toHaveCount( 1 );

		const editCell = page.locator(
			`#post-${ sources.ids[ 1 ] } .column-pwmlang_de`
		);
		const editAction = editCell.locator( 'a.pwmlang-list-action--edit' );
		await expect( editAction ).toHaveCount( 1 );
		await expect( editCell.locator( '.pwmlang-list-action' ) ).toHaveCount(
			1
		);
		await expect( editAction ).toHaveAttribute(
			'href',
			new RegExp( `post=${ translated.id }` )
		);
	} );

	test( 'creates a term translation from the taxonomy list', async ( {
		page,
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: 'category',
			exact_name: 'Source category',
		} );
		await page.goto( '/wp-admin/edit-tags.php?taxonomy=category' );
		await page
			.locator(
				'a.pwmlang-list-action--create[aria-label="Create German translation"]'
			)
			.first()
			.click();
		await expect( page ).toHaveURL( /term\.php\?/ );
		const translatedId = Number(
			new URL( page.url() ).searchParams.get( 'tag_ID' )
		);
		const state = await inspectFixture(
			requestUtils,
			'term',
			translatedId
		);
		expect( state.language ).toBe( 'de' );
		expect( state.name ).toBe( 'Source category' );
		expect( translatedId ).not.toBe( source.ids[ 0 ] );
	} );

	test( 'shows media actions in list mode and language on comments', async ( {
		page,
		requestUtils,
	} ) => {
		const attachment = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Shared image',
		} );
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
		} );
		await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: post.ids[ 0 ],
		} );
		await page.goto( '/wp-admin/upload.php?mode=list' );
		await expect(
			page
				.locator(
					'a.pwmlang-list-action--edit[aria-label="Edit German translation"]'
				)
				.first()
		).toBeVisible();
		expect( attachment.ids[ 0 ] ).toBeGreaterThan( 0 );

		await page.goto( '/wp-admin/edit-comments.php' );
		await expect(
			page.getByRole( 'columnheader', { name: 'Language' } ).first()
		).toBeVisible();
		await expect(
			page.locator( 'tbody .column-pwmlang_language' )
		).toContainText( 'Deutsch' );
	} );

	test( 'wraps wide multilingual tables in a named keyboard-scroll region', async ( {
		page,
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: 'category',
		} );
		await createTermTranslation(
			requestUtils,
			source.ids[ 0 ],
			'category',
			'de'
		);
		await page.goto( '/wp-admin/edit-tags.php?taxonomy=category' );
		const region = page.locator( '.pwmlang-list-table-wrap' );
		await expect( region ).toHaveAttribute( 'tabindex', '0' );
		await expect( region ).toHaveAttribute(
			'aria-label',
			'Scrollable multilingual content list'
		);
		await region.focus();
		await expect( region ).toBeFocused();
	} );
} );
