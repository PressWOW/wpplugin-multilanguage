/**
 * Plugin lifecycle persistence and route registration.
 *
 * @package
 */

const { test, expect, gotoSite } = require( '../../utils/site' );
const {
	configureMedia,
	createFixtures,
	inspectFixture,
} = require( '../media/_setup' );

test.describe( 'deactivation and reactivation', () => {
	test( 'stops multilingual routes without deleting data and restores them on reactivation', async ( {
		page,
		playwright,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Lifecycle persistence',
			slug_prefix: 'lifecycle-persistence',
		} );
		const before = await inspectFixture(
			requestUtils,
			'post',
			fixture.ids[ 0 ]
		);
		expect(
			( await gotoSite( page, `/de/${ before.slug }/` ) ).status()
		).toBe( 200 );

		await requestUtils.deactivatePlugin( 'presswow-multi-language' );
		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		try {
			expect(
				(
					await anonymous.get( '/wp-json/pwmlang/v1/languages' )
				).status()
			).toBe( 404 );
			const removedRoute = await anonymous.get( `/de/${ before.slug }/`, {
				maxRedirects: 0,
			} );
			expect( removedRoute.status() ).not.toBe( 200 );
		} finally {
			await anonymous.dispose();
		}

		await requestUtils.activatePlugin( 'presswow-multi-language' );
		const after = await inspectFixture(
			requestUtils,
			'post',
			fixture.ids[ 0 ]
		);
		expect( after.language ).toBe( 'de' );
		expect( after.translations ).toEqual( before.translations );
		expect(
			( await gotoSite( page, `/de/${ after.slug }/` ) ).status()
		).toBe( 200 );
	} );
} );
