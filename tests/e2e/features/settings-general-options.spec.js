const { expect, test, visitOk } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );

const { LANGUAGES: L } = fx;

async function saveGeneral( page, [ title, tagline, date, time ] ) {
	await page.locator( '#blogname' ).fill( title );
	await page.locator( '#blogdescription' ).fill( tagline );
	await page.locator( '#date_format_custom_radio' ).check();
	await page.locator( '#date_format_custom' ).fill( date );
	await page.locator( '#time_format_custom_radio' ).check();
	await page.locator( '#time_format_custom' ).fill( time );
	await Promise.all( [
		page.waitForNavigation(),
		page.getByRole( 'button', { name: 'Save Changes' } ).click(),
	] );
}

async function expectGeneral( page, [ title, tagline, date, time ] ) {
	await expect( page.locator( '#blogname' ) ).toHaveValue( title );
	await expect( page.locator( '#blogdescription' ) ).toHaveValue( tagline );
	await expect( page.locator( '#date_format_custom' ) ).toHaveValue( date );
	await expect( page.locator( '#time_format_custom' ) ).toHaveValue( time );
}

test.describe( 'language-aware General Settings', () => {
	test( 'applies per-language fallback semantics, renders localized frontend titles, and preserves concurrent multi-session writes', async ( {
		admin,
		attachDiagnostics,
		browser,
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE, L.FR ] );
		const en = [ 'English Site', 'English Tagline', 'Y-m-d', 'H:i' ];
		const de = [
			'Deutsche Website',
			'Deutscher Untertitel',
			'd.m.Y',
			'H.i',
		];
		const all = [
			'All Writes Default',
			'Default from All',
			'F j, Y',
			'g:i a',
		];

		await admin.visitAdminPage( 'options-general.php' );
		await fx.selectAdminLanguage( page, 'en' );
		await saveGeneral( page, en );
		await fx.selectAdminLanguage( page, 'de' );
		await saveGeneral( page, de );
		await expectGeneral( page, de );
		await fx.selectAdminLanguage( page, 'fr' );
		await expectGeneral( page, en );
		await fx.selectAdminLanguage( page, 'all' );
		await saveGeneral( page, all );
		await fx.selectAdminLanguage( page, 'en' );
		await expectGeneral( page, all );
		await fx.selectAdminLanguage( page, 'de' );
		await expectGeneral( page, de );

		for ( const [ path, title, absent ] of [
			[ '/en/', 'All Writes Default', 'Deutsche Website' ],
			[ '/de/', 'Deutsche Website', 'All Writes Default' ],
			[ '/fr/', 'All Writes Default', null ],
		] ) {
			await visitOk( page, path );
			await expect( page ).toHaveTitle( new RegExp( title ) );
			if ( absent ) {
				const h = page.locator( '[data-pwmlang-test-title]' );
				await expect( h ).toContainText( title );
				await expect( h ).not.toContainText( absent );
			}
		}

		const pw = 'Pwmlang-E2E-only-strong-password-1!';
		const stamp = Date.now();
		const users = await Promise.all(
			[ 'de', 'fr' ].map( ( code ) =>
				r.createUser( {
					username: `pwmlang-options-${ code }-${ stamp }`,
					email: `pwmlang-options-${ code }-${ stamp }@example.test`,
					password: pw,
					roles: [ 'administrator' ],
				} )
			)
		);
		const contexts = [];
		try {
			for ( let i = 0; i < users.length; i++ ) {
				const ctx = await browser.newContext();
				contexts.push( ctx );
				const p = await ctx.newPage();
				attachDiagnostics( p );
				await p.goto( '/wp-login.php' );
				await p.locator( '#user_login' ).fill( users[ i ].username );
				await p.locator( '#user_pass' ).fill( pw );
				await Promise.all( [
					p.waitForNavigation(),
					p.locator( '#wp-submit' ).click(),
				] );
				await p.goto( '/wp-admin/options-general.php' );
				await fx.selectAdminLanguage( p, [ 'de', 'fr' ][ i ] );
			}
			const pages = contexts.map( ( c ) => c.pages()[ 0 ] );
			const cDe = [
				'Concurrent Deutsch',
				'Deutsch bleibt',
				'd.m.Y',
				'H.i',
			];
			const cFr = [
				'Concurrent Français',
				'Français reste',
				'd/m/Y',
				'H\\hi',
			];
			await Promise.all( [
				saveGeneral( pages[ 0 ], cDe ),
				saveGeneral( pages[ 1 ], cFr ),
			] );
			await Promise.all( [
				expectGeneral( pages[ 0 ], cDe ),
				expectGeneral( pages[ 1 ], cFr ),
			] );
		} finally {
			await Promise.all( contexts.map( ( c ) => c.close() ) );
		}
	} );
} );
