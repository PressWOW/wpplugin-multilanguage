/**
 * Empty activation contract.
 *
 * @package
 */

const { test, expect, RequestUtils, gotoSite } = require( '../../utils/site' );
const {
	configureSite,
	inspectFixture,
	resetSite,
} = require( '../../utils/fixtures' );

const PLUGIN = 'presswow-multi-language';

test.describe( 'empty activation', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await resetSite( requestUtils, { baseline: true } );
		await requestUtils.deactivatePlugin( PLUGIN );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( PLUGIN );
	} );

	test( 'is inert until an administrator configures it', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.activatePlugin( PLUGIN );
		await admin.visitAdminPage(
			'options-general.php?page=pwmlang-settings'
		);

		await expect( page ).toHaveURL(
			/options-general\.php\?page=pwmlang-settings(?:&|$)/
		);
		await expect(
			page.getByRole( 'heading', { name: 'Multi-Language' } )
		).toBeVisible();
		await expect( page.getByRole( 'tab' ) ).toHaveCount( 4 );
		await expect(
			page.locator( '.pwmlang-languages tbody tr' )
		).toHaveCount( 0 );

		const settings = await requestUtils.rest( {
			path: '/pwmlang/v1/settings',
			method: 'GET',
		} );
		expect( settings ).toEqual( {
			languages: [],
			default_language: '',
			post_type_modes: [],
			taxonomy_modes: [],
		} );

		const frontend = await gotoSite( page );
		expect( frontend.status() ).toBe( 200 );
		expect( new URL( page.url() ).pathname ).toBe(
			new URL(
				process.env.WP_FRONTEND_BASE_URL || process.env.WP_BASE_URL
			).pathname.replace( /\/?$/, '/' )
		);
		await expect( page.locator( 'body' ) ).toContainText( 'Hello world!' );
	} );

	test( 'test-only mutation routes reject anonymous and subscriber callers', async ( {
		playwright,
		requestUtils,
	} ) => {
		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		const subscriberName = `pwmlang-subscriber-${ Date.now() }`;
		const subscriberPassword = 'Pwmlang-E2E-only-strong-password-1!';
		const subscriber = await requestUtils.createUser( {
			username: subscriberName,
			email: `${ subscriberName }@example.test`,
			password: subscriberPassword,
			roles: [ 'subscriber' ],
		} );
		const subscriberRequests = await RequestUtils.setup( {
			baseURL: process.env.WP_BASE_URL,
			user: {
				username: subscriberName,
				password: subscriberPassword,
			},
		} );

		try {
			expect(
				(
					await anonymous.post( '/wp-json/pwmlang-e2e/v1/reset' )
				).status()
			).toBe( 401 );
			await expect(
				subscriberRequests.rest( {
					path: '/pwmlang-e2e/v1/reset',
					method: 'POST',
					data: {},
				} )
			).rejects.toMatchObject( { code: 'pwmlang_e2e_forbidden' } );
			await expect(
				requestUtils.rest( {
					path: '/pwmlang-e2e/v1/faults',
					method: 'POST',
					data: {
						fault: 'single_item_batches',
						enabled: true,
					},
				} )
			).rejects.toMatchObject( {
				code: 'pwmlang_e2e_secret_required',
			} );
			await expect(
				requestUtils.rest( {
					path: '/pwmlang-e2e/v1/reset',
					method: 'POST',
					data: { unexpected: true },
				} )
			).rejects.toMatchObject( {
				code: 'pwmlang_e2e_unknown_property',
			} );
			expect( subscriber.roles ).toContain( 'subscriber' );
		} finally {
			await subscriberRequests.request.dispose();
			await anonymous.dispose();
		}
	} );

	test( 'reset restores site configuration that can affect later specs', async ( {
		requestUtils,
	} ) => {
		await configureSite( requestUtils, {
			posts_per_page: 1,
			date_format: 'd.m.Y',
			locale: 'de_DE',
		} );

		await resetSite( requestUtils );
		const state = await inspectFixture( requestUtils, 'state' );

		expect( state ).toMatchObject( {
			posts_per_page: 10,
			date_format: 'F j, Y',
			locale: '',
		} );
	} );
} );
