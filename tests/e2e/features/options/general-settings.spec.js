/**
 * Language-aware WordPress General Settings workflows.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const {
	configureMultilanguage,
	updateSettings,
} = require( '../../utils/fixtures' );

const language = ( code, locale, name, nativeName, position ) => ( {
	code,
	locale,
	name,
	native_name: nativeName,
	direction: 'ltr',
	position,
	active: true,
	flag: code,
} );

async function selectLanguage( page, code ) {
	const link = page.locator( `#wp-admin-bar-pwmlang-language-${ code } a` );
	const href = await link.getAttribute( 'href' );
	expect( href ).toBeTruthy();
	await page.goto( href );
}

async function saveGeneralSettings(
	page,
	{ title, tagline, dateFormat, timeFormat }
) {
	await page.locator( '#blogname' ).fill( title );
	await page.locator( '#blogdescription' ).fill( tagline );
	await page.locator( '#date_format_custom_radio' ).check();
	await page.locator( '#date_format_custom' ).fill( dateFormat );
	await page.locator( '#time_format_custom_radio' ).check();
	await page.locator( '#time_format_custom' ).fill( timeFormat );
	await Promise.all( [
		page.waitForNavigation(),
		page.getByRole( 'button', { name: 'Save Changes' } ).click(),
	] );
}

async function expectGeneralSettings(
	page,
	{ title, tagline, dateFormat, timeFormat }
) {
	await expect( page.locator( '#blogname' ) ).toHaveValue( title );
	await expect( page.locator( '#blogdescription' ) ).toHaveValue( tagline );
	await expect( page.locator( '#date_format_custom' ) ).toHaveValue(
		dateFormat
	);
	await expect( page.locator( '#time_format_custom' ) ).toHaveValue(
		timeFormat
	);
}

test.describe( 'language-aware General Settings', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-multi-language' );
		await configureMultilanguage( requestUtils, {
			languages: [
				language( 'en', 'en_US', 'English', 'English', 0 ),
				language( 'de', 'de_DE', 'German', 'Deutsch', 1 ),
				language( 'fr', 'fr_FR', 'French', 'Français', 2 ),
			],
			defaultLanguage: 'en',
		} );
	} );

	test( 'uses current, default, raw, and All-language fallback semantics', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'options-general.php' );
		await selectLanguage( page, 'en' );
		await saveGeneralSettings( page, {
			title: 'English Site',
			tagline: 'English Tagline',
			dateFormat: 'Y-m-d',
			timeFormat: 'H:i',
		} );

		await selectLanguage( page, 'de' );
		await saveGeneralSettings( page, {
			title: 'Deutsche Website',
			tagline: 'Deutscher Untertitel',
			dateFormat: 'd.m.Y',
			timeFormat: 'H.i',
		} );
		await expectGeneralSettings( page, {
			title: 'Deutsche Website',
			tagline: 'Deutscher Untertitel',
			dateFormat: 'd.m.Y',
			timeFormat: 'H.i',
		} );

		await selectLanguage( page, 'fr' );
		await expectGeneralSettings( page, {
			title: 'English Site',
			tagline: 'English Tagline',
			dateFormat: 'Y-m-d',
			timeFormat: 'H:i',
		} );

		await selectLanguage( page, 'all' );
		await saveGeneralSettings( page, {
			title: 'All Writes Default',
			tagline: 'Default from All',
			dateFormat: 'F j, Y',
			timeFormat: 'g:i a',
		} );
		await selectLanguage( page, 'en' );
		await expectGeneralSettings( page, {
			title: 'All Writes Default',
			tagline: 'Default from All',
			dateFormat: 'F j, Y',
			timeFormat: 'g:i a',
		} );
		await selectLanguage( page, 'de' );
		await expectGeneralSettings( page, {
			title: 'Deutsche Website',
			tagline: 'Deutscher Untertitel',
			dateFormat: 'd.m.Y',
			timeFormat: 'H.i',
		} );
	} );

	test( 'preserves concurrent writes to different language buckets', async ( {
		browser,
		requestUtils,
	} ) => {
		const password = 'Pwmlang-E2E-only-strong-password-1!';
		const users = await Promise.all(
			[ 'de', 'fr' ].map( ( code ) =>
				requestUtils.createUser( {
					username: `pwmlang-options-${ code }-${ Date.now() }`,
					email: `pwmlang-options-${ code }-${ Date.now() }@example.test`,
					password,
					roles: [ 'administrator' ],
				} )
			)
		);
		const contexts = [];
		try {
			for ( let index = 0; index < users.length; index++ ) {
				const context = await browser.newContext();
				contexts.push( context );
				const page = await context.newPage();
				await page.goto( '/wp-login.php' );
				await page
					.locator( '#user_login' )
					.fill( users[ index ].username );
				await page.locator( '#user_pass' ).fill( password );
				await Promise.all( [
					page.waitForNavigation(),
					page.locator( '#wp-submit' ).click(),
				] );
				await page.goto( '/wp-admin/options-general.php' );
				await selectLanguage( page, [ 'de', 'fr' ][ index ] );
			}
			const pages = contexts.map( ( context ) => context.pages()[ 0 ] );
			await Promise.all( [
				saveGeneralSettings( pages[ 0 ], {
					title: 'Concurrent Deutsch',
					tagline: 'Deutsch bleibt',
					dateFormat: 'd.m.Y',
					timeFormat: 'H.i',
				} ),
				saveGeneralSettings( pages[ 1 ], {
					title: 'Concurrent Français',
					tagline: 'Français reste',
					dateFormat: 'd/m/Y',
					timeFormat: 'H\\hi',
				} ),
			] );
			await Promise.all( [
				expectGeneralSettings( pages[ 0 ], {
					title: 'Concurrent Deutsch',
					tagline: 'Deutsch bleibt',
					dateFormat: 'd.m.Y',
					timeFormat: 'H.i',
				} ),
				expectGeneralSettings( pages[ 1 ], {
					title: 'Concurrent Français',
					tagline: 'Français reste',
					dateFormat: 'd/m/Y',
					timeFormat: 'H\\hi',
				} ),
			] );
		} finally {
			await Promise.all( contexts.map( ( context ) => context.close() ) );
		}
	} );

	test( 'rejects hostile option definitions and exposes only the four registered paths', async ( {
		requestUtils,
	} ) => {
		const fields = await requestUtils.rest( {
			path: '/pwmlang/v1/fields?kind=option',
			method: 'GET',
		} );
		expect( fields.map( ( item ) => item.option ).sort() ).toEqual( [
			'blogdescription',
			'blogname',
			'date_format',
			'time_format',
		] );
		expect( fields.every( ( item ) => item.path === '' ) ).toBe( true );

		await expect(
			updateSettings( requestUtils, {
				action: 'set_post_type_mode',
				object_type: '../../blogname',
				mode: 'linked',
			} )
		).rejects.toMatchObject( { code: 'rest_invalid_param' } );
	} );
} );
