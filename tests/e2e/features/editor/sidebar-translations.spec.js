const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	createPostTranslation,
	inspectFixture,
} = require( '../../utils/fixtures' );
const {
	assertNoAccessibilityViolations,
} = require( '../../utils/accessibility' );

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

async function setupPost( requestUtils, overrides = {} ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes: [ 'post' ],
	} );
	return createFixtures( requestUtils, 'posts', {
		count: 1,
		language: 'en',
		post_type: 'post',
		status: 'draft',
		exact_title: 'Editor source',
		content:
			'<!-- wp:paragraph --><p>Never begin empty</p><!-- /wp:paragraph -->',
		...overrides,
	} );
}

async function openSidebar( page, id, waitForState = true ) {
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	const closeGuide = page.getByRole( 'button', { name: 'Close' } );
	if ( await closeGuide.isVisible() ) {
		await closeGuide.click();
	}
	await page.getByRole( 'button', { name: /Translations/ } ).click();
	const sidebar = page.locator( '.interface-complementary-area' ).filter( {
		hasText: 'Translations',
	} );
	await expect( sidebar ).toBeVisible();
	if ( waitForState ) {
		await expect(
			sidebar.locator( '.pwmlang-editor__current' )
		).toBeVisible();
	}
	return sidebar;
}

async function openNewBookSidebar( page ) {
	await page.goto( '/wp-admin/post-new.php?post_type=pwmlang_e2e_book' );
	const closeGuide = page.getByRole( 'button', { name: 'Close' } );
	if ( await closeGuide.isVisible() ) {
		await closeGuide.click();
	}
	await page.waitForFunction( () => {
		const editor = window.wp?.data?.select( 'core/editor' );
		return (
			editor?.__unstableIsEditorReady?.() && editor.getCurrentPostId() > 0
		);
	} );
	const sourceId = await page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	await page.getByRole( 'button', { name: /Translations/ } ).click();
	const sidebar = page.locator( '.interface-complementary-area' ).filter( {
		hasText: 'Translations',
	} );
	await expect( sidebar ).toBeVisible();
	await expect( sidebar.locator( '.pwmlang-editor__current' ) ).toBeVisible( {
		timeout: 30000,
	} );

	return { sidebar, sourceId };
}

test.describe( 'Gutenberg translation sidebar', () => {
	test.beforeEach( () => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-request-failures',
			description:
				'The editor aborts in-flight reads when Playwright closes the page.',
		} );
	} );

	test( 'meets WCAG A and AA with the translation sidebar open', async ( {
		page,
		requestUtils,
	}, testInfo ) => {
		const source = await setupPost( requestUtils );
		await createPostTranslation( requestUtils, source.ids[ 0 ], 'de' );
		const sidebar = await openSidebar( page, source.ids[ 0 ] );
		await expect( sidebar.locator( '.pwmlang-editor' ) ).toBeVisible();

		await assertNoAccessibilityViolations( {
			page,
			testInfo,
			include: '.pwmlang-editor',
		} );
	} );

	test( 'is absent until a block-editor post type is enabled', async ( {
		page,
		requestUtils,
	} ) => {
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: '',
			post_type: 'post',
			status: 'draft',
		} );
		await page.goto(
			`/wp-admin/post.php?post=${ post.ids[ 0 ] }&action=edit`
		);
		await expect(
			page.getByRole( 'button', { name: 'Translations' } )
		).toHaveCount( 0 );
	} );

	test( 'shows current, active, and existing translation states', async ( {
		page,
		requestUtils,
	} ) => {
		const source = await setupPost( requestUtils );
		const translation = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		const sidebar = await openSidebar( page, source.ids[ 0 ] );
		await expect(
			sidebar
				.locator( '.pwmlang-editor__language-row' )
				.filter( { hasText: 'English' } )
				.getByText( 'Current', { exact: true } )
		).toBeVisible();
		await expect(
			sidebar.getByRole( 'link', { name: 'Edit Deutsch translation' } )
		).toHaveAttribute( 'href', new RegExp( `post=${ translation.id }` ) );
		await expect(
			sidebar.locator( '.pwmlang-editor__language-row' )
		).toHaveCount( 2 );
	} );

	test( 'reserves a trashed translation until WordPress restores it', async ( {
		page,
		requestUtils,
	} ) => {
		const source = await setupPost( requestUtils );
		const translation = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ translation.id }`,
			method: 'DELETE',
		} );

		let sidebar = await openSidebar( page, source.ids[ 0 ] );
		await expect(
			sidebar.getByLabel( 'Deutsch translation is unavailable' )
		).toBeVisible();
		await expect(
			sidebar.getByRole( 'link', { name: 'Edit Deutsch translation' } )
		).toHaveCount( 0 );
		await expect(
			sidebar.getByRole( 'button', {
				name: 'Create Deutsch translation',
			} )
		).toHaveCount( 0 );

		await requestUtils.rest( {
			path: `/wp/v2/posts/${ translation.id }`,
			method: 'POST',
			data: { status: 'draft' },
		} );
		sidebar = await openSidebar( page, source.ids[ 0 ] );
		await expect(
			sidebar.getByRole( 'link', { name: 'Edit Deutsch translation' } )
		).toHaveAttribute( 'href', new RegExp( `post=${ translation.id }` ) );

		await requestUtils.rest( {
			path: `/wp/v2/posts/${ translation.id }`,
			method: 'DELETE',
			data: { force: true },
		} );
		sidebar = await openSidebar( page, source.ids[ 0 ] );
		await expect(
			sidebar.getByRole( 'button', {
				name: 'Create Deutsch translation',
			} )
		).toBeVisible();
	} );

	test( 'saves dirty content, creates a non-empty draft, and opens it', async ( {
		editor,
		page,
		requestUtils,
	} ) => {
		const source = await setupPost( requestUtils );
		const sidebar = await openSidebar( page, source.ids[ 0 ] );
		await editor.setContent(
			'<!-- wp:paragraph --><p>Saved dirty content</p><!-- /wp:paragraph -->'
		);
		await sidebar
			.getByRole( 'button', { name: 'Create Deutsch translation' } )
			.click();
		await page.waitForURL( ( url ) => {
			const id = Number( url.searchParams.get( 'post' ) );
			return id > 0 && id !== source.ids[ 0 ];
		} );
		const translatedId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		const translated = await requestUtils.rest( {
			path: `/wp/v2/posts/${ translatedId }?context=edit`,
			method: 'GET',
		} );
		const sourceAfterSave = await requestUtils.rest( {
			path: `/wp/v2/posts/${ source.ids[ 0 ] }?context=edit`,
			method: 'GET',
		} );
		expect( sourceAfterSave.content.raw ).toContain(
			'Saved dirty content'
		);
		expect( translated.title.raw ).toBe( 'Editor source' );
		expect( translated.content.raw ).toContain( 'Saved dirty content' );
		expect( translated.status ).toBe( 'draft' );
		expect(
			( await inspectFixture( requestUtils, 'post', translatedId ) )
				.language
		).toBe( 'de' );
	} );

	test( 'creates a durable untitled translation from a pristine auto-draft', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'pwmlang_e2e_book' ],
		} );
		const { sidebar, sourceId } = await openNewBookSidebar( page );
		await expect( page ).toHaveURL( /post-new\.php/ );

		await sidebar
			.getByRole( 'button', { name: 'Create Deutsch translation' } )
			.click();
		await page.waitForURL( ( url ) => {
			const id = Number( url.searchParams.get( 'post' ) );
			return id > 0 && id !== sourceId;
		} );
		const targetId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		const source = await inspectFixture( requestUtils, 'post', sourceId );
		const target = await inspectFixture( requestUtils, 'post', targetId );

		expect( source ).toMatchObject( {
			id: sourceId,
			type: 'pwmlang_e2e_book',
			status: 'draft',
			title: '',
			language: 'en',
		} );
		expect( target ).toMatchObject( {
			id: targetId,
			type: 'pwmlang_e2e_book',
			status: 'draft',
			title: '',
			language: 'de',
		} );
		expect( source.translations ).toEqual( {
			de: targetId,
			en: sourceId,
		} );
		expect( target.translations ).toEqual( source.translations );
	} );

	test( 'persists a language change on a pristine auto-draft', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'pwmlang_e2e_book' ],
		} );
		const { sidebar, sourceId } = await openNewBookSidebar( page );
		await sidebar.getByRole( 'button', { name: 'Post language' } ).click();
		await sidebar.getByLabel( 'Language' ).selectOption( 'de' );
		await sidebar
			.getByRole( 'button', { name: 'Change language' } )
			.click();
		await expect( page ).toHaveURL(
			new RegExp( `post\\.php\\?post=${ sourceId }&action=edit` )
		);

		await page.reload();
		const reloadedSidebar = page
			.locator( '.interface-complementary-area' )
			.filter( { hasText: 'Translations' } );
		if ( ! ( await reloadedSidebar.isVisible() ) ) {
			await page.getByRole( 'button', { name: /Translations/ } ).click();
		}
		await expect(
			reloadedSidebar
				.locator( '.pwmlang-editor__language-row' )
				.filter( { hasText: 'Deutsch' } )
				.getByText( 'Current', { exact: true } )
		).toBeVisible();
		const reloadedContent = await page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).getEditedPostContent()
		);
		expect( reloadedContent ).toBe( '' );
		const source = await inspectFixture( requestUtils, 'post', sourceId );
		expect( source ).toMatchObject( {
			id: sourceId,
			type: 'pwmlang_e2e_book',
			status: 'draft',
			title: '',
			language: 'de',
		} );
	} );

	test( 'keeps the sidebar authoritative when its state reload fails', async ( {
		page,
		requestUtils,
	} ) => {
		const source = await setupPost( requestUtils );
		await page.route(
			'**/wp-json/pwmlang/v1/translations/post/**',
			async ( route ) => {
				await route.fulfill( {
					status: 503,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'pwmlang_e2e_reload',
						message: 'Authoritative reload failed.',
					} ),
				} );
			}
		);
		test.info().annotations.push( {
			type: 'pwmlang-allow-5xx',
			description: 'Expected editor-state failure.',
		} );
		test.info().annotations.push( {
			type: 'pwmlang-allow-console-errors',
			description: 'The expected 503 is reported by the browser console.',
		} );
		const sidebar = await openSidebar( page, source.ids[ 0 ], false );
		await expect( sidebar.getByRole( 'alert' ) ).toContainText(
			'translation request failed'
		);
		await expect(
			sidebar.getByRole( 'button', { name: /create/i } )
		).toHaveCount( 0 );
	} );
} );
