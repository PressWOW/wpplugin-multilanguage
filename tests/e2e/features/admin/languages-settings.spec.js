const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
const {
	configureMultilanguage,
	inspectFixture,
} = require( '../../utils/fixtures' );
const {
	assertNoAccessibilityViolations,
} = require( '../../utils/accessibility' );

const english = {
	code: 'en',
	locale: 'en_US',
	name: 'English',
	native_name: 'English',
	direction: 'ltr',
	flag: 'en',
	active: true,
	position: 0,
};
const german = {
	code: 'de',
	locale: 'de_DE',
	name: 'German',
	native_name: 'Deutsch',
	direction: 'ltr',
	flag: 'de',
	active: true,
	position: 1,
};

async function openLanguages( page ) {
	await page.goto(
		'/wp-admin/options-general.php?page=pwmlang-settings&tab=languages'
	);
	await expect( page.locator( '[data-pwmlang-settings]' ) ).toBeVisible();
}

async function openLanguageEditor( page, languageName ) {
	await page
		.locator( '.pwmlang-languages tbody tr' )
		.filter( { hasText: languageName } )
		.getByRole( 'button', { name: 'Edit' } )
		.click();
}

async function dragLanguageBefore( page, sourceCode, targetCode ) {
	const source = page.locator(
		`[data-pwmlang-language-row="${ sourceCode }"]`
	);
	const target = page.locator(
		`[data-pwmlang-language-row="${ targetCode }"]`
	);
	const handleBox = await source
		.locator( '[data-pwmlang-drag-handle]' )
		.boundingBox();
	const targetBox = await target.boundingBox();
	expect( handleBox ).not.toBeNull();
	expect( targetBox ).not.toBeNull();
	await page.mouse.move(
		handleBox.x + handleBox.width / 2,
		handleBox.y + handleBox.height / 2
	);
	await page.mouse.down();
	await page.mouse.move(
		targetBox.x + targetBox.width / 2,
		targetBox.y + targetBox.height / 2,
		{
			steps: 10,
		}
	);
	await page.mouse.up();
}

test.describe( 'language settings', () => {
	test( 'meets WCAG A and AA across settings and the language table', async ( {
		page,
		requestUtils,
	}, testInfo ) => {
		await configureMultilanguage( requestUtils, {
			languages: [ english, german ],
			defaultLanguage: 'en',
		} );
		await openLanguages( page );
		await expect( page.locator( '.pwmlang-languages' ) ).toBeVisible();
		const stateHeadingAlignment = await page
			.locator(
				'.pwmlang-languages thead th.pwmlang-column-state, .pwmlang-languages tfoot th.pwmlang-column-state'
			)
			.evaluateAll( ( cells ) =>
				cells.map(
					( cell ) => window.getComputedStyle( cell ).textAlign
				)
			);
		expect( stateHeadingAlignment ).toEqual( [
			'center',
			'center',
			'center',
			'center',
		] );

		await assertNoAccessibilityViolations( {
			page,
			testInfo,
			include: '[data-pwmlang-settings]',
		} );
	} );

	test( 'adds a complete language and exposes only the bundled flag set', async ( {
		page,
	} ) => {
		await openLanguages( page );
		const form = page.locator( '.pwmlang-add-language form' );
		await form.getByLabel( 'Choose a language' ).selectOption( 'custom' );
		await form.getByLabel( 'Language URL code' ).fill( 'de' );
		await form.getByLabel( 'WordPress locale' ).fill( 'de_DE' );
		await form.getByLabel( 'English name' ).fill( 'German' );
		await form.getByLabel( 'Name in this language' ).fill( 'Deutsch' );
		const flagPicker = form.getByRole( 'group', { name: 'Flag' } );
		await flagPicker.getByRole( 'radio', { name: 'DE' } ).check();
		await form.getByLabel( 'Text direction' ).selectOption( 'ltr' );
		await form.getByLabel( 'Activate this language' ).check();

		const flagOptions = await flagPicker
			.getByRole( 'radio' )
			.evaluateAll( ( nodes ) => nodes.map( ( node ) => node.value ) );
		expect( flagOptions ).toEqual( [
			'',
			'de',
			'en',
			'es',
			'fr',
			'it',
			'ja',
			'ko',
			'nl',
			'pt',
			'ru',
			'zh',
		] );
		await expect( flagPicker.locator( 'img' ) ).toHaveCount( 11 );
		await form.getByRole( 'button', { name: 'Add language' } ).click();

		await openLanguageEditor( page, 'German' );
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
	} );

	test( 'edits properties and persists drag order, active state, and default', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages: [ english, german ],
			defaultLanguage: 'en',
		} );
		await openLanguages( page );
		await openLanguageEditor( page, 'German' );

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
			.poll( async () => {
				const state = await requestUtils.rest( {
					path: '/pwmlang/v1/settings',
					method: 'GET',
				} );
				return state.default_language;
			} )
			.toBe( 'de' );
		await page.getByRole( 'button', { name: 'Done' } ).click();
		await expect(
			page.locator( '[data-pwmlang-settings-status]' )
		).toContainText( 'Saved.' );
		await dragLanguageBefore( page, 'de', 'en' );
		await expect(
			page.locator( '[data-pwmlang-language-row]' ).first()
		).toHaveAttribute( 'data-pwmlang-language-row', 'de' );
		await expect
			.poll( async () => {
				const state = await requestUtils.rest( {
					path: '/pwmlang/v1/settings',
					method: 'GET',
				} );
				return state.languages.map( ( language ) => language.code );
			} )
			.toEqual( [ 'de', 'en' ] );
		await page.reload();
		await expect(
			page.locator( '[data-pwmlang-language-row]' ).first()
		).toHaveAttribute( 'data-pwmlang-language-row', 'de' );
		await expect(
			page.getByLabel( 'Use German updated as default' )
		).toBeChecked();
		await openLanguageEditor( page, 'German updated' );
		await expect( page.getByLabel( 'German updated locale' ) ).toHaveValue(
			'de_DE'
		);
		await expect(
			page.getByLabel( 'German updated direction' )
		).toHaveValue( 'rtl' );
		await expect(
			page
				.getByRole( 'group', { name: 'German updated flag' } )
				.getByRole( 'radio', { name: 'EN' } )
		).toBeChecked();
		const state = await requestUtils.rest( {
			path: '/pwmlang/v1/settings',
			method: 'GET',
		} );
		expect( state.default_language ).toBe( 'de' );
		expect( state.languages.map( ( language ) => language.code ) ).toEqual(
			[ 'de', 'en' ]
		);
	} );

	test( 'merges focused saves from two browser tabs', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages: [
				{
					...english,
					name: 'English Gamma',
					native_name: 'English Original',
				},
				german,
			],
			defaultLanguage: 'en',
		} );
		const stalePage = await page.context().newPage();

		try {
			await Promise.all( [
				openLanguages( page ),
				openLanguages( stalePage ),
			] );
			await Promise.all( [
				openLanguageEditor( page, 'English Gamma' ),
				openLanguageEditor( stalePage, 'German' ),
			] );
			await page
				.getByLabel( 'English Gamma name' )
				.fill( 'English Concurrent A' );
			await stalePage
				.getByLabel( 'German native name' )
				.fill( 'Deutsch Concurrent B' );

			await page.getByRole( 'button', { name: 'Done' } ).click();
			await expect(
				page.locator( '[data-pwmlang-settings-status]' )
			).toContainText( 'Saved.' );

			await stalePage.getByRole( 'button', { name: 'Done' } ).click();
			await expect(
				stalePage.locator( '[data-pwmlang-settings-status]' )
			).toContainText( 'Saved.' );

			const state = await requestUtils.rest( {
				path: '/pwmlang/v1/settings',
				method: 'GET',
			} );
			const savedEnglish = state.languages.find(
				( language ) => language.code === 'en'
			);
			const savedGerman = state.languages.find(
				( language ) => language.code === 'de'
			);
			expect( savedEnglish.name ).toBe( 'English Concurrent A' );
			expect( savedGerman.native_name ).toBe( 'Deutsch Concurrent B' );
		} finally {
			await stalePage.close();
		}
	} );

	test( 'rejects an inactive default and focuses the server error', async ( {
		page,
		requestUtils,
	}, testInfo ) => {
		testInfo.annotations.push( {
			type: 'pwmlang-allow-console-errors',
			description:
				'The intentional settings rejection logs its REST 400.',
		} );
		await configureMultilanguage( requestUtils, {
			languages: [ english, german ],
			defaultLanguage: 'en',
		} );
		await openLanguages( page );
		await page.getByLabel( 'English active' ).uncheck();

		const error = page.locator( '[data-pwmlang-settings-status]' );
		await expect( error ).toContainText( 'default' );
		await expect( error ).toBeFocused();
	} );

	test( 'confirms deletion on its own page and stages non-default deletion', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages: [ english, german ],
			defaultLanguage: 'en',
		} );
		await openLanguages( page );
		await openLanguageEditor( page, 'German' );
		await page.getByRole( 'link', { name: 'Delete language' } ).click();
		await expect( page ).toHaveURL(
			/page=pwmlang-delete-language&language=de/
		);
		await expect(
			page.getByText(
				'Posts, pages, media, terms, and comments are preserved.'
			)
		).toBeVisible();
		await page
			.getByLabel( 'Move existing content to' )
			.selectOption( 'en' );
		const jobsBeforeConfirmation = (
			await inspectFixture( requestUtils, 'jobs' )
		).jobs;

		page.once( 'dialog', ( dialog ) => dialog.dismiss() );
		await page.getByRole( 'button', { name: 'Confirm deletion' } ).click();
		await expect( page ).toHaveURL(
			/page=pwmlang-delete-language&language=de/
		);
		expect( ( await inspectFixture( requestUtils, 'jobs' ) ).jobs ).toEqual(
			jobsBeforeConfirmation
		);

		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: 'Confirm deletion' } ).click();
		await expect( page ).toHaveURL(
			/page=pwmlang-settings&tab=operations/
		);
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Language deletion started.'
		);
		const state = await requestUtils.rest( {
			path: '/pwmlang/v1/settings',
			method: 'GET',
		} );
		expect(
			state.languages.find( ( language ) => language.code === 'de' )
				.active
		).toBeFalsy();
		expect(
			( await inspectFixture( requestUtils, 'jobs' ) ).jobs
		).not.toEqual( [] );
	} );

	test( 'stages a code change and presents its operation', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages: [ english, german ],
			defaultLanguage: 'en',
		} );
		await openLanguages( page );
		await openLanguageEditor( page, 'German' );
		await page.getByLabel( 'German code' ).fill( 'fr' );
		await page.getByRole( 'button', { name: 'Done' } ).click();
		await expect(
			page.locator( '[data-pwmlang-settings-status]' )
		).toContainText( 'Saved.' );
		await page.getByRole( 'tab', { name: 'Background Tasks' } ).click();

		await expect(
			page.locator( '[data-pwmlang-job-id^="language-code-de-fr-"]' )
		).toContainText( 'Change language code from DE to FR' );
		const jobs = ( await inspectFixture( requestUtils, 'jobs' ) ).jobs;
		expect(
			jobs.some(
				( job ) =>
					JSON.stringify( job ).includes( 'de' ) &&
					JSON.stringify( job ).includes( 'fr' )
			)
		).toBeTruthy();
	} );
} );
