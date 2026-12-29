const { expect, expectLoadedFlagImages, test } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );
const { axe } = require( '../utils/accessibility' );

const { LANGUAGES: L } = fx;
const btn = ( root, name ) => root.getByRole( 'button', { name } );

const setupPost = async ( r, extra = {} ) => {
	await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'post' ] } );
	return fx.postBy( r, 'en', 'Editor source', '', {
		status: 'draft',
		content:
			'<!-- wp:paragraph --><p>Never begin empty</p><!-- /wp:paragraph -->',
		...extra,
	} );
};

const openNewBook = async ( page ) => {
	await page.goto( '/wp-admin/post-new.php?post_type=pwmlang_e2e_book' );
	await fx.dismissWelcomeGuide( page );
	await page.waitForFunction( () => {
		const ed = window.wp?.data?.select( 'core/editor' );
		return ed?.__unstableIsEditorReady?.() && ed.getCurrentPostId() > 0;
	} );
	const sourceId = await page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).getCurrentPostId()
	);
	return { sb: await fx.openTranslationsSidebar( page ), sourceId };
};

const choosePost = async ( sb, search, title, kb = false ) => {
	const box = sb.locator( '.pwmlang-editor__post-search' );
	const field = box.getByRole( 'combobox', { name: 'Post' } );
	await field.fill( search );
	const opt = box.getByRole( 'option', { name: new RegExp( title ) } );
	await expect( opt ).toBeVisible();
	if ( kb ) {
		await field.press( 'ArrowDown' );
		await field.press( 'Enter' );
	} else {
		await opt.click();
	}
	await expect( field ).toHaveValue( title );
};

const waitNewId = async ( page, prevId ) => {
	await page.waitForURL( ( u ) => {
		const id = Number( u.searchParams.get( 'post' ) );
		return id > 0 && id !== prevId;
	} );
	return Number( new URL( page.url() ).searchParams.get( 'post' ) );
};

const fulfillJson = ( status, code, message ) => ( rt ) =>
	rt.fulfill( {
		status,
		contentType: 'application/json',
		body: JSON.stringify( { code, message } ),
	} );

test.describe( 'Gutenberg translation sidebar', () => {
	test( 'is absent when disabled, meets WCAG A/AA with combobox open, supports keyboard traversal, and tracks translation states', async ( {
		page,
		requestUtils: r,
	}, testInfo ) => {
		const offId = await fx.seedPost( r, { language: '', status: 'draft' } );
		await page.goto( `/wp-admin/post.php?post=${ offId }&action=edit` );
		await expect( btn( page, 'Translations' ) ).toHaveCount( 0 );

		await page.goto( 'about:blank' );
		const srcId = await setupPost( r );
		const tr = await fx.createPostTranslation( r, srcId, 'de' );
		await fx.postBy( r, 'de', 'Searchable German candidate', '', {
			status: 'draft',
		} );

		let sb = await fx.openTranslationsSidebar( page, srcId );
		await expect( sb.locator( '.pwmlang-editor' ) ).toBeVisible();
		await expectLoadedFlagImages(
			page,
			'.pwmlang-editor img[src*="/assets/flags/"]'
		);
		await axe( page, testInfo, '.pwmlang-editor' );

		await btn( sb, 'Advanced' ).click();
		const search = sb.getByRole( 'combobox', { name: 'Post' } );
		await search.fill( 'Searchable German candidate' );
		await expect( search ).toHaveAttribute( 'aria-expanded', 'true' );
		await expect(
			sb.getByRole( 'option', { name: /Searchable German candidate/ } )
		).toBeVisible();
		// Exclude WP core ComboboxControl input (ARIA 1.1 aria-owns without aria-controls).
		await axe(
			page,
			testInfo,
			'.pwmlang-editor',
			'.pwmlang-editor__post-search input.components-combobox-control__input'
		);

		await expect(
			sb
				.locator( '.pwmlang-editor__language-row' )
				.filter( { hasText: 'English' } )
				.locator( '.pwmlang-editor__current' )
		).toBeVisible();
		const editDe = ( s ) =>
			s.getByRole( 'link', { name: 'Edit Deutsch translation' } );
		await expect( editDe( sb ) ).toHaveAttribute(
			'href',
			new RegExp( `post=${ tr.id }` )
		);

		await fx.restDelete( r, `/wp/v2/posts/${ tr.id }` );
		sb = await fx.openTranslationsSidebar( page, srcId );
		await expect(
			sb.getByLabel( 'Deutsch translation is unavailable' )
		).toBeVisible();
		await expect( editDe( sb ) ).toHaveCount( 0 );
		await expect( btn( sb, 'Create Deutsch translation' ) ).toHaveCount(
			0
		);

		await fx.restPost( r, `/wp/v2/posts/${ tr.id }`, { status: 'draft' } );
		sb = await fx.openTranslationsSidebar( page, srcId );
		await expect( editDe( sb ) ).toHaveAttribute(
			'href',
			new RegExp( `post=${ tr.id }` )
		);

		await fx.restDelete( r, `/wp/v2/posts/${ tr.id }`, { force: true } );
		sb = await fx.openTranslationsSidebar( page, srcId );
		const createDe = btn( sb, 'Create Deutsch translation' );
		await expect( createDe ).toBeVisible();
		await createDe.focus();
		await expect( createDe ).toBeFocused();
		await page.keyboard.press( 'Shift+Tab' );
		await expect( btn( sb, 'Languages' ) ).toBeFocused();
		await expect( btn( sb, 'Post language' ) ).toHaveAttribute(
			'aria-expanded',
			'false'
		);
	} );

	test( 'saves dirty edits on create and persists pristine auto-draft create and language change', async ( {
		editor,
		page,
		requestUtils: r,
	} ) => {
		const srcId = await setupPost( r );
		const sb = await fx.openTranslationsSidebar( page, srcId );
		await editor.setContent(
			'<!-- wp:paragraph --><p>Saved dirty content</p><!-- /wp:paragraph -->'
		);
		await btn( sb, 'Create Deutsch translation' ).click();
		const trId = await waitNewId( page, srcId );
		const [ tr, src ] = await Promise.all( [
			fx.editGet( r, 'posts', trId ),
			fx.editGet( r, 'posts', srcId ),
		] );
		expect( src.content.raw ).toContain( 'Saved dirty content' );
		expect( tr.content.raw ).toContain( 'Saved dirty content' );
		expect( [ tr.title.raw, tr.status, tr.language ] ).toEqual( [
			'Editor source',
			'draft',
			'de',
		] );

		await page.goto( 'about:blank' );
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'pwmlang_e2e_book' ],
		} );
		const auto = await openNewBook( page );
		await expect( page ).toHaveURL( /post-new\.php/ );
		await btn( auto.sb, 'Create Deutsch translation' ).click();
		const tgtBookId = await waitNewId( page, auto.sourceId );
		const [ srcBook, tgtBook ] = await Promise.all( [
			fx.editGet( r, 'pwmlang_e2e_book', auto.sourceId ),
			fx.editGet( r, 'pwmlang_e2e_book', tgtBookId ),
		] );
		expect( [ srcBook.language, tgtBook.language ] ).toEqual( [
			'en',
			'de',
		] );
		expect( await fx.postTranslationMap( r, auto.sourceId ) ).toEqual( {
			en: auto.sourceId,
			de: tgtBookId,
		} );

		const langAuto = await openNewBook( page );
		await btn( langAuto.sb, 'Post language' ).click();
		await langAuto.sb.getByLabel( 'Language' ).selectOption( 'de' );
		await btn( langAuto.sb, 'Change language' ).click();
		await expect( page ).toHaveURL(
			new RegExp( `post\\.php\\?post=${ langAuto.sourceId }&action=edit` )
		);
		expect(
			( await fx.editGet( r, 'pwmlang_e2e_book', langAuto.sourceId ) )
				.language
		).toBe( 'de' );
	} );

	test( 'links, unlinks, confirms replacement/move effects, changes language, and surfaces 403/503 alerts', async ( {
		allowExpectedConsole,
		allowExpectedResponse,
		page,
		requestUtils: r,
	} ) => {
		const srcId = await setupPost( r, { exact_title: 'Group English' } );
		const deId = await fx.postBy( r, 'de', 'Group German', '', {
			status: 'draft',
			content: 'German body must stay unchanged.',
		} );
		const before = await fx.editGet( r, 'posts', deId );
		const candReqs = [];
		page.on( 'request', ( req ) => {
			if ( req.url().includes( '/candidates?' ) ) {
				candReqs.push( req.url() );
			}
		} );

		let sb = await fx.openTranslationsSidebar( page, srcId );
		await btn( sb, 'Advanced' ).click();
		const box = sb.locator( '.pwmlang-editor__post-search' );
		const combo = box.getByRole( 'combobox', { name: 'Post' } );
		await combo.focus();
		await expect( combo ).toBeFocused();
		await expect( combo ).toHaveAttribute( 'aria-expanded', 'false' );
		await expect( box.getByRole( 'option' ) ).toHaveCount( 0 );
		expect( candReqs ).toHaveLength( 0 );

		await choosePost( sb, 'Group German', 'Group German', true );
		expect( candReqs ).toHaveLength( 1 );
		const trLang = sb.getByLabel( 'Translation language' );
		const impact = sb.locator( '.pwmlang-editor__link-impact' );
		await trLang.selectOption( 'en' );
		await expect( impact ).toBeVisible();
		await trLang.selectOption( 'de' );
		await expect( impact ).toHaveCount( 0 );
		const addBtn = btn( sb, 'Add translation' );
		await addBtn.click();
		await expect(
			sb.getByRole( 'link', { name: 'Edit Deutsch translation' } )
		).toBeVisible();
		expect( ( await fx.postTranslationMap( r, srcId ) ).de ).toBe( deId );
		const after = await fx.editGet( r, 'posts', deId );
		expect( [ after.title.raw, after.content.raw ] ).toEqual( [
			before.title.raw,
			before.content.raw,
		] );

		const allowErr = ( status, url ) => {
			allowExpectedResponse( { status, url } );
			allowExpectedConsole( {
				text: new RegExp( `Failed to load resource.*${ status }`, 'i' ),
				url,
			} );
		};
		const unassId = await fx.postBy( r, '', 'Unassigned replacement', '', {
			unassigned: true,
			status: 'draft',
		} );
		const linkRe = new RegExp(
			`/pwmlang/v1/translations/post/${ srcId }/link`
		);
		allowErr( 409, linkRe );
		await choosePost( sb, String( unassId ), 'Unassigned replacement' );
		await trLang.selectOption( 'de' );
		await expect( impact ).toBeVisible();
		const [ conflictRes, dialog ] = await Promise.all( [
			page.waitForResponse(
				( res ) => linkRe.test( res.url() ) && res.status() === 409
			),
			page.waitForEvent( 'dialog' ),
			addBtn.click(),
		] );
		expect( conflictRes.status() ).toBe( 409 );
		await dialog.dismiss();
		await expect( addBtn ).toBeEnabled();
		expect( ( await fx.postTranslationMap( r, srcId ) ).de ).toBe( deId );

		const otherId = await fx.postBy( r, 'en', 'Other English', '', {
			status: 'draft',
		} );
		const movingId = await fx.postBy( r, 'de', 'Moving German', '', {
			status: 'draft',
		} );
		await fx.linkPostTranslations( r, otherId, movingId, 'de' );
		allowErr( 409, linkRe );
		await combo.fill( 'Moving German' );
		const movOpt = sb.getByRole( 'option', { name: /Moving German/ } );
		await expect(
			movOpt.getByLabel( 'In another translation group' )
		).toBeVisible();
		await movOpt.click();
		await trLang.selectOption( 'de' );
		page.once( 'dialog', ( d ) => d.accept() );
		await addBtn.click();
		await expect
			.poll( async () => ( await fx.postTranslationMap( r, srcId ) ).de )
			.toBe( movingId );
		await btn( sb, 'Remove from translations' ).click();
		await expect( btn( sb, 'Remove from translations' ) ).toHaveCount( 0 );

		allowErr( 403, /\/pwmlang\/v1\/translations\/posts\/\d+\/create/ );
		await page.route(
			'**/wp-json/pwmlang/v1/translations/posts/**/create*',
			fulfillJson(
				403,
				'pwmlang_rest_nonce_required',
				'A valid REST nonce is required.'
			)
		);
		const expectAlert = async ( el, focus = false ) => {
			await expect( el ).toBeVisible();
			await expect( el ).not.toBeEmpty();
			if ( focus ) {
				await expect( el ).toBeFocused();
			}
		};
		await btn( sb, 'Create Deutsch translation' ).focus();
		await page.keyboard.press( 'Enter' );
		await expectAlert( sb.getByRole( 'alert' ), true );
		await page.unroute(
			'**/wp-json/pwmlang/v1/translations/posts/**/create*'
		);

		await btn( sb, 'Post language' ).click();
		const panel = sb
			.locator( '.components-panel__body' )
			.filter( { hasText: 'Post language' } );
		await panel
			.getByLabel( 'Language', { exact: true } )
			.selectOption( 'de' );
		await btn( panel, 'Change language' ).click();
		await expect(
			sb
				.locator( '.pwmlang-editor__languages' )
				.getByText( 'Deutsch', { exact: true } )
		).toBeVisible();
		expect( ( await fx.editGet( r, 'posts', srcId ) ).language ).toBe(
			'de'
		);

		allowErr(
			503,
			new RegExp( `/pwmlang/v1/translations/post/${ srcId }` )
		);
		await page.route(
			'**/wp-json/pwmlang/v1/translations/post/**',
			fulfillJson(
				503,
				'pwmlang_e2e_reload',
				'Authoritative reload failed.'
			)
		);
		sb = await fx.openTranslationsSidebar( page, srcId, false );
		await expectAlert( sb.getByRole( 'alert' ) );
		await expect( btn( sb, /create/i ) ).toHaveCount( 0 );
	} );
} );
