const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	createPostTranslation,
	linkPostTranslations,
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

async function setup( requestUtils ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes: [ 'post' ],
	} );
	const en = await createFixtures( requestUtils, 'posts', {
		count: 1,
		language: 'en',
		post_type: 'post',
		status: 'draft',
		exact_title: 'Group English',
	} );
	const de = await createFixtures( requestUtils, 'posts', {
		count: 1,
		language: 'de',
		post_type: 'post',
		status: 'draft',
		exact_title: 'Group German',
		content: 'German body must stay unchanged.',
	} );
	return { en: en.ids[ 0 ], de: de.ids[ 0 ] };
}

async function openGroup( page, id ) {
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	const closeGuide = page.getByRole( 'button', { name: 'Close' } );
	if ( await closeGuide.isVisible() ) {
		await closeGuide.click();
	}
	await page.getByRole( 'button', { name: /Translations/ } ).click();
	const sidebar = page.locator( '.interface-complementary-area' ).filter( {
		hasText: 'Translations',
	} );
	await expect(
		sidebar.getByText( 'English', { exact: true } ).first()
	).toBeVisible();
	await sidebar.getByRole( 'button', { name: 'Advanced' } ).click();
	return sidebar;
}

async function choosePost( sidebar, search, title, keyboard = false ) {
	const field = sidebar.getByRole( 'combobox', { name: 'Post' } );
	await field.fill( search );
	const option = sidebar.getByRole( 'option', { name: new RegExp( title ) } );
	await expect( option ).toBeVisible();
	if ( keyboard ) {
		await field.press( 'ArrowDown' );
		await field.press( 'Enter' );
	} else {
		await option.click();
	}
	await expect( field ).toHaveValue( title );
}

test.describe( 'Gutenberg translation groups', () => {
	test.beforeEach( () => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-request-failures',
			description:
				'The editor aborts in-flight reads when Playwright closes the page.',
		} );
	} );

	test( 'searches across languages, links without changing content, and unlinks only the current member', async ( {
		page,
		requestUtils,
	} ) => {
		const { en, de } = await setup( requestUtils );
		const before = await requestUtils.rest( {
			path: `/wp/v2/posts/${ de }?context=edit`,
		} );
		const candidateRequests = [];
		page.on( 'request', ( request ) => {
			if ( request.url().includes( '/candidates?' ) ) {
				candidateRequests.push( request.url() );
			}
		} );
		const sidebar = await openGroup( page, en );

		await expect( sidebar.getByText( 'Current language:' ) ).toHaveCount(
			0
		);
		await expect( sidebar.getByText( /\d translations?/ ) ).toHaveCount(
			0
		);
		await expect( sidebar.locator( '.pwmlang-editor__code' ) ).toHaveCount(
			0
		);
		expect(
			await sidebar.locator( '.pwmlang-editor__flag img' ).count()
		).toBeGreaterThanOrEqual( 3 );
		await sidebar.getByRole( 'combobox', { name: 'Post' } ).focus();
		await page.waitForTimeout( 300 );
		expect( candidateRequests ).toHaveLength( 0 );

		await choosePost( sidebar, 'Group German', 'Group German', true );
		expect( candidateRequests ).toHaveLength( 1 );
		await sidebar.getByLabel( 'Translation language' ).selectOption( 'en' );
		await expect(
			sidebar.getByText(
				'Currently Deutsch. Its language will change to English when linked.'
			)
		).toBeVisible();
		await sidebar.getByLabel( 'Translation language' ).selectOption( 'de' );
		await expect(
			sidebar.getByText( /Its language will change/ )
		).toHaveCount( 0 );
		await sidebar
			.getByRole( 'button', { name: 'Add translation' } )
			.click();
		await expect(
			sidebar.getByText( 'Translations updated.' )
		).toBeVisible();
		await expect(
			sidebar.getByRole( 'link', { name: 'Edit Deutsch translation' } )
		).toBeVisible();
		expect(
			( await inspectFixture( requestUtils, 'post', en ) ).translations.de
		).toBe( de );
		const after = await requestUtils.rest( {
			path: `/wp/v2/posts/${ de }?context=edit`,
		} );
		expect( after.title.raw ).toBe( before.title.raw );
		expect( after.content.raw ).toBe( before.content.raw );
		expect( after.excerpt.raw ).toBe( before.excerpt.raw );

		await sidebar
			.getByRole( 'button', { name: 'Remove from translations' } )
			.click();
		await expect(
			sidebar.getByRole( 'button', { name: 'Remove from translations' } )
		).toHaveCount( 0 );
		expect(
			( await inspectFixture( requestUtils, 'post', en ) ).translations
		).toEqual( [] );
		expect(
			( await inspectFixture( requestUtils, 'post', de ) ).translations.de
		).toBe( de );
	} );

	test( 'finds an unassigned post by ID and respects cancellation', async ( {
		page,
		requestUtils,
	} ) => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-console-errors',
			description:
				'The expected confirmation handshake returns HTTP 409 once.',
		} );
		const { en } = await setup( requestUtils );
		const existing = await createPostTranslation( requestUtils, en, 'de' );
		const replacement = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: '',
			unassigned: true,
			post_type: 'post',
			status: 'draft',
			exact_title: 'Unassigned replacement',
		} );
		const sidebar = await openGroup( page, en );
		await choosePost(
			sidebar,
			String( replacement.ids[ 0 ] ),
			'Unassigned replacement'
		);
		await sidebar.getByLabel( 'Translation language' ).selectOption( 'de' );
		await expect(
			sidebar.getByText(
				'No language assigned. It will use Deutsch when linked.'
			)
		).toBeVisible();
		page.once( 'dialog', async ( dialog ) => {
			expect( dialog.message() ).toBe(
				'This language already has a translation. Replace it in this group? No post will be deleted.'
			);
			await dialog.dismiss();
		} );
		await sidebar
			.getByRole( 'button', { name: 'Add translation' } )
			.click();
		expect(
			( await inspectFixture( requestUtils, 'post', en ) ).translations.de
		).toBe( existing.id );
		expect(
			(
				await inspectFixture(
					requestUtils,
					'post',
					replacement.ids[ 0 ]
				)
			).language
		).toBe( '' );
	} );

	test( 'shows the chain warning and confirms both membership effects', async ( {
		page,
		requestUtils,
	} ) => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-console-errors',
			description:
				'The expected confirmation handshake returns HTTP 409 once.',
		} );
		const { en } = await setup( requestUtils );
		const occupied = await createPostTranslation( requestUtils, en, 'de' );
		const otherSource = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'draft',
			exact_title: 'Other English',
		} );
		const moving = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'draft',
			exact_title: 'Moving German',
		} );
		await linkPostTranslations(
			requestUtils,
			otherSource.ids[ 0 ],
			moving.ids[ 0 ],
			'de'
		);
		const sidebar = await openGroup( page, en );
		await sidebar
			.getByRole( 'combobox', { name: 'Post' } )
			.fill( 'Moving German' );
		const option = sidebar.getByRole( 'option', { name: /Moving German/ } );
		await expect(
			option.getByLabel( 'In another translation group' )
		).toBeVisible();
		await option.click();
		await sidebar.getByLabel( 'Translation language' ).selectOption( 'de' );
		page.once( 'dialog', async ( dialog ) => {
			expect( dialog.message() ).toBe(
				'This post is in another translation group, and this language already has a translation here. Move it to this group and replace the current translation? No post will be deleted.'
			);
			await dialog.accept();
		} );
		await sidebar
			.getByRole( 'button', { name: 'Add translation' } )
			.click();
		await expect(
			sidebar.getByText( 'Translations updated.' )
		).toBeVisible();
		await expect(
			sidebar.getByRole( 'link', { name: 'Edit Deutsch translation' } )
		).toBeVisible();
		expect(
			( await inspectFixture( requestUtils, 'post', en ) ).translations.de
		).toBe( moving.ids[ 0 ] );
		expect(
			( await inspectFixture( requestUtils, 'post', occupied.id ) )
				.translations
		).toEqual( [] );
		expect(
			(
				await inspectFixture(
					requestUtils,
					'post',
					otherSource.ids[ 0 ]
				)
			).translations.en
		).toBe( otherSource.ids[ 0 ] );
	} );

	test( 'serializes concurrent mutations without admitting two members for one language', async ( {
		requestUtils,
	} ) => {
		const { en, de } = await setup( requestUtils );
		const competing = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'draft',
			exact_title: 'Concurrent German candidate',
		} );
		const outcomes = await Promise.allSettled( [
			linkPostTranslations( requestUtils, en, de, 'de' ),
			linkPostTranslations( requestUtils, en, competing.ids[ 0 ], 'de' ),
		] );
		expect(
			outcomes.filter( ( outcome ) => outcome.status === 'fulfilled' )
		).toHaveLength( 1 );
		const rejected = outcomes.filter(
			( outcome ) => outcome.status === 'rejected'
		);
		expect( rejected ).toHaveLength( 1 );
		expect( rejected[ 0 ].reason.code ).toBe(
			'pwmlang_confirmation_required'
		);
		const winner = ( await inspectFixture( requestUtils, 'post', en ) )
			.translations.de;
		expect( [ de, competing.ids[ 0 ] ] ).toContain( winner );
		const loser = winner === de ? competing.ids[ 0 ] : de;
		expect(
			( await inspectFixture( requestUtils, 'post', loser ) ).translations
		).toEqual( [] );
	} );

	test( 'changes post language through the explicit spaced control', async ( {
		page,
		requestUtils,
	} ) => {
		const { en } = await setup( requestUtils );
		const sidebar = await openGroup( page, en );
		await sidebar.getByRole( 'button', { name: 'Post language' } ).click();
		const panel = sidebar
			.locator( '.components-panel__body' )
			.filter( { hasText: 'Post language' } );
		await panel
			.getByLabel( 'Language', { exact: true } )
			.selectOption( 'de' );
		await expect(
			panel.locator( 'img[src*="/flags/de.svg"]' )
		).toBeVisible();
		await expect(
			panel.locator( '.pwmlang-editor__language-control' )
		).toHaveCSS( 'gap', '12px' );
		await panel.getByRole( 'button', { name: 'Change language' } ).click();
		await expect(
			sidebar
				.locator( '.pwmlang-editor__languages' )
				.getByText( 'Deutsch', { exact: true } )
		).toBeVisible();
		expect(
			( await inspectFixture( requestUtils, 'post', en ) ).language
		).toBe( 'de' );
	} );
} );
