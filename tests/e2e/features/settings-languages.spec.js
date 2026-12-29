const {
	expect,
	expectLoadedFlagImages,
	siteUrl,
	test,
	visitOk,
} = require( '../utils/site' );
const fx = require( '../utils/fixtures' );
const { routeIs } = require( '../utils/assertions' );
const { axe } = require( '../utils/accessibility' );

const { LANGUAGES: L } = fx;
const btn = ( root, name ) => root.getByRole( 'button', { name } );
const openLanguages = async ( page ) => {
	await page.goto(
		'/wp-admin/options-general.php?page=pwmlang-settings&tab=languages'
	);
	await expect( page.locator( '[data-pwmlang-settings]' ) ).toBeVisible();
};
const openEditor = async ( page, code ) => {
	const trigger = page.locator( `[data-pwmlang-edit-language="${ code }"]` );
	await expect( trigger ).toBeVisible();
	await page.waitForLoadState( 'load' );
	await trigger.click();
	await expect(
		page.locator( `[data-pwmlang-language-editor="${ code }"]` )
	).toBeVisible();
};
const langCodes = async ( r ) =>
	( await fx.restGet( r, '/pwmlang/v1/settings' ) ).languages.map(
		( l ) => l.code
	);

async function fillNewLang( form, [ code, locale, name, native ] ) {
	await form.getByLabel( 'Choose a language' ).selectOption( 'custom' );
	await form.getByLabel( 'Language URL code' ).fill( code );
	await form.getByLabel( 'WordPress locale' ).fill( locale );
	await form.getByLabel( 'English name' ).fill( name );
	await form.getByLabel( 'Name in this language' ).fill( native );
}

async function dragBefore( page, src, tgt ) {
	const a = await page
		.locator(
			`[data-pwmlang-language-row="${ src }"] [data-pwmlang-drag-handle]`
		)
		.boundingBox();
	const b = await page
		.locator( `[data-pwmlang-language-row="${ tgt }"]` )
		.boundingBox();
	expect( a && b ).toBeTruthy();
	await page.mouse.move( a.x + a.width / 2, a.y + a.height / 2 );
	await page.mouse.down();
	await page.mouse.move( b.x + b.width / 2, b.y + b.height / 2, {
		steps: 10,
	} );
	await page.mouse.up();
}

test.describe( 'language settings', () => {
	test( 'adds a custom language with the bundled flag picker and meets WCAG A/AA on the Languages tab', async ( {
		page,
		requestUtils: r,
	}, testInfo ) => {
		await openLanguages( page );
		const form = page.locator( '.pwmlang-add-language form' );
		await fillNewLang( form, [ 'de', 'de_DE', 'German', 'Deutsch' ] );
		const flags = form.getByRole( 'group', { name: 'Flag' } );
		await expectLoadedFlagImages(
			page,
			'.pwmlang-add-language img[src*="/assets/flags/"]'
		);
		await flags.getByRole( 'radio', { name: 'DE' } ).check();
		await form.getByLabel( 'Text direction' ).selectOption( 'ltr' );
		await form.getByLabel( 'Activate this language' ).check();
		expect(
			await flags
				.getByRole( 'radio' )
				.evaluateAll( ( ns ) => ns.map( ( n ) => n.value ) )
		).toEqual( ',de,en,es,fr,it,ja,ko,nl,pt,ru,zh'.split( ',' ) );
		await btn( form, 'Add language' ).click();

		await openEditor( page, 'de' );
		await expect( page.getByLabel( 'German code' ) ).toHaveValue( 'de' );
		await expect( page.getByLabel( 'German locale' ) ).toHaveValue(
			'de_DE'
		);
		await expect(
			page
				.getByRole( 'group', { name: 'German flag' } )
				.getByRole( 'radio', { name: 'DE' } )
		).toBeChecked();
		await expect( page.getByLabel( 'German active' ) ).toBeChecked();

		await fx.updateSettings( r, {
			action: 'add_language',
			language: L.EN,
		} );
		await openLanguages( page );
		await expect( page.locator( '.pwmlang-languages' ) ).toBeVisible();
		await expectLoadedFlagImages(
			page,
			'.pwmlang-languages img[src*="/assets/flags/"]'
		);
		await axe( page, testInfo, '[data-pwmlang-settings]' );
	} );

	test( 'rejects default deactivation and slug conflicts, edits properties, sets default, and persists pointer and keyboard reorder', async ( {
		allowExpectedConsole,
		allowExpectedResponse,
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'page' ] } );
		await fx.postBy( r, 'en', 'Conflicting French slug page', 'fr', {
			post_type: 'page',
		} );
		await openLanguages( page );

		allowExpectedResponse( {
			status: 400,
			url: /\/pwmlang\/v1\/settings/,
		} );
		allowExpectedConsole( {
			text: /Failed to load resource.*400/i,
			url: /\/pwmlang\/v1\/settings/,
		} );
		const expectAlert = async ( el, focus = false ) => {
			await expect( el ).toHaveAttribute( 'role', 'alert' );
			await expect( el ).toBeVisible();
			await expect( el ).not.toBeEmpty();
			if ( focus ) {
				await expect( el ).toBeFocused();
			}
		};
		await page.getByLabel( 'English active' ).uncheck();
		const status = page.locator( '[data-pwmlang-settings-status]' );
		await expectAlert( status, true );
		await expect( page.getByLabel( 'English active' ) ).toBeChecked();

		const add = page.locator( '.pwmlang-add-language' );
		await add.locator( '> summary' ).click();
		const form = add.locator( 'form' );
		await fillNewLang( form, [ 'fr', 'fr_FR', 'French', 'Français' ] );
		await form.getByLabel( 'Activate this language' ).check();
		await Promise.all( [
			page.waitForNavigation(),
			btn( form, 'Add language' ).click(),
		] );
		await expectAlert(
			page.locator( '.notice-error[data-pwmlang-error]' )
		);
		expect( await langCodes( r ) ).not.toContain( 'fr' );

		await openEditor( page, 'de' );
		await page.getByLabel( 'German locale' ).fill( 'de_DE' );
		await page.getByLabel( 'German name' ).fill( 'German updated' );
		await page
			.getByLabel( 'German native name' )
			.fill( 'Deutsch aktualisiert' );
		await page.getByLabel( 'German direction' ).selectOption( 'rtl' );
		await page
			.getByRole( 'group', { name: 'German flag' } )
			.getByRole( 'radio', { name: 'EN' } )
			.check();
		await page.getByLabel( 'Use German as default' ).check();
		await expect
			.poll(
				async () =>
					( await fx.restGet( r, '/pwmlang/v1/settings' ) )
						.default_language
			)
			.toBe( 'de' );
		await btn( page, 'Done' ).click();
		await expect( status ).toHaveClass( /notice-success/ );

		const firstRow = page.locator( '[data-pwmlang-language-row]' ).first();
		await dragBefore( page, 'de', 'en' );
		await expect( firstRow ).toHaveAttribute(
			'data-pwmlang-language-row',
			'de'
		);
		await expect.poll( () => langCodes( r ) ).toEqual( [ 'de', 'en' ] );

		await page.reload();
		await expect( firstRow ).toHaveAttribute(
			'data-pwmlang-language-row',
			'de'
		);
		await expect(
			page.getByLabel( 'Use German updated as default' )
		).toBeChecked();
		await openEditor( page, 'de' );
		await expect(
			page.getByLabel( 'German updated direction' )
		).toHaveValue( 'rtl' );
		await expect(
			page
				.getByRole( 'group', { name: 'German updated flag' } )
				.getByRole( 'radio', { name: 'EN' } )
		).toBeChecked();

		await page
			.locator(
				'[data-pwmlang-language-row="de"] [data-pwmlang-drag-handle]'
			)
			.focus();
		await page.keyboard.press( 'ArrowDown' );
		await expect( firstRow ).toHaveAttribute(
			'data-pwmlang-language-row',
			'en'
		);
		await expect.poll( () => langCodes( r ) ).toEqual( [ 'en', 'de' ] );
	} );

	test( 'merges concurrent saves from two browser tabs', async ( {
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [
			{ ...L.EN, name: 'English Gamma', native_name: 'English Original' },
			L.DE,
		] );
		const stale = await page.context().newPage();
		try {
			await Promise.all( [
				openLanguages( page ),
				openLanguages( stale ),
			] );
			await Promise.all( [
				openEditor( page, 'en' ),
				openEditor( stale, 'de' ),
			] );
			await page
				.getByLabel( 'English Gamma name' )
				.fill( 'English Concurrent A' );
			await stale
				.getByLabel( 'German native name' )
				.fill( 'Deutsch Concurrent B' );
			for ( const tab of [ page, stale ] ) {
				await btn( tab, 'Done' ).click();
				await expect(
					tab.locator( '[data-pwmlang-settings-status]' )
				).toHaveClass( /notice-success/ );
			}
			const state = await fx.restGet( r, '/pwmlang/v1/settings' );
			expect(
				state.languages.find( ( l ) => l.code === 'en' ).name
			).toBe( 'English Concurrent A' );
			expect(
				state.languages.find( ( l ) => l.code === 'de' ).native_name
			).toBe( 'Deutsch Concurrent B' );
		} finally {
			await stale.close();
		}
	} );

	test( 'stages and completes a language code change, then meets WCAG A/AA on Delete Language page and confirms deletion', async ( {
		page,
		playwright: pw,
		requestUtils: r,
	}, testInfo ) => {
		await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'post' ] } );
		const migratedId = await fx.postBy(
			r,
			'de',
			'Migrated code change post',
			'migrated-code-change'
		);
		await openLanguages( page );
		await openEditor( page, 'de' );
		await page.getByLabel( 'German code' ).fill( 'fr' );
		await btn( page, 'Done' ).click();
		await expect(
			page.locator( '[data-pwmlang-settings-status]' )
		).toHaveClass( /notice-success/ );
		await page.getByRole( 'tab', { name: 'Background Tasks' } ).click();
		await expect(
			page.locator( '[data-pwmlang-job-id^="language-code-de-fr-"]' )
		).toBeVisible();
		await fx.drainPendingJobs( r );
		expect(
			( await fx.restGet( r, '/pwmlang/v1/jobs' ) ).find(
				( j ) => j.type === 'language-code-change'
			)?.status
		).toBe( 'complete' );

		await visitOk( page, '/fr/migrated-code-change/' );
		await routeIs( page, 'singular', 'fr', migratedId );
		await fx.withAnonymousRequest( pw, async ( anon ) => {
			expect(
				(
					await anon.get( siteUrl( '/de/migrated-code-change/' ), {
						maxRedirects: 0,
					} )
				).status()
			).toBe( 404 );
		} );

		await openLanguages( page );
		await openEditor( page, 'fr' );
		await page.getByRole( 'link', { name: 'Delete language' } ).click();
		await expect( page ).toHaveURL(
			/page=pwmlang-delete-language&language=fr/
		);
		await expect(
			page.locator( '[data-pwmlang-language-deletion-page]' )
		).toBeVisible();
		await axe( page, testInfo, '[data-pwmlang-language-deletion-page]' );

		await page
			.getByLabel( 'Move existing content to' )
			.selectOption( 'en' );
		const jobsBefore = await fx.restGet( r, '/pwmlang/v1/jobs' );
		page.once( 'dialog', ( d ) => d.dismiss() );
		await btn( page, 'Confirm deletion' ).click();
		await expect( page ).toHaveURL(
			/page=pwmlang-delete-language&language=fr/
		);
		expect( await fx.restGet( r, '/pwmlang/v1/jobs' ) ).toEqual(
			jobsBefore
		);

		page.once( 'dialog', ( d ) => d.accept() );
		await btn( page, 'Confirm deletion' ).click();
		await expect( page ).toHaveURL(
			/page=pwmlang-settings&tab=operations/
		);
		await expect( page.locator( '.notice-success' ) ).toBeVisible();
		expect(
			( await fx.restGet( r, '/pwmlang/v1/settings' ) ).languages.find(
				( l ) => l.code === 'fr'
			).active
		).toBeFalsy();
		expect(
			( await fx.restGet( r, '/pwmlang/v1/jobs' ) ).some(
				( j ) => j.type === 'language-delete'
			)
		).toBe( true );
	} );
} );
