/**
 * Integrated object routing, canonical, and hreflang.
 *
 * @package
 */

const { test, expect, gotoSite, siteUrl } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	inspectFixture,
	updateSettings,
} = require( '../../utils/fixtures' );
const {
	expectHreflang,
	expectRouteState,
	expectSingleCanonical,
} = require( '../../utils/assertions' );

const languages = [
	{
		code: 'en',
		locale: 'en_US',
		name: 'English',
		native_name: 'English',
		direction: 'ltr',
		position: 0,
		active: true,
		flag: 'en',
	},
	{
		code: 'de',
		locale: 'de_DE',
		name: 'German',
		native_name: 'Deutsch',
		direction: 'ltr',
		position: 1,
		active: true,
		flag: 'de',
	},
	{
		code: 'fr',
		locale: 'fr_FR',
		name: 'French',
		native_name: 'Français',
		direction: 'ltr',
		position: 2,
		active: false,
		flag: 'fr',
	},
];

async function configure( requestUtils ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
	} );
	await updateSettings( requestUtils, {
		action: 'set_post_type_mode',
		object_type: 'post',
		mode: 'integrated',
	} );
}

test.describe( 'integrated routing', () => {
	test( 'serves one object under every active folder with folder-specific canonical and hreflang', async ( {
		page,
		playwright,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: '',
			post_type: 'post',
			status: 'publish',
			exact_title: '[de]Gemeinsam[/de][en]Shared[/en]',
			exact_slug: 'shared-integrated-route',
		} );
		const object = await inspectFixture(
			requestUtils,
			'post',
			fixture.ids[ 0 ]
		);
		expect( object.language ).toBe( '' );
		expect( object.translations ).toEqual( [] );
		expect( object.contextual_urls.en ).toBe(
			siteUrl( '/en/shared-integrated-route/' )
		);
		expect( object.contextual_urls.de ).toBe(
			siteUrl( '/de/shared-integrated-route/' )
		);

		for ( const code of [ 'en', 'de' ] ) {
			const url = siteUrl( `/${ code }/shared-integrated-route/` );
			const response = await gotoSite( page, url );
			expect( response.status() ).toBe( 200 );
			await expectRouteState( page, {
				view: 'singular',
				language: code,
				objectId: fixture.ids[ 0 ],
			} );
			await expectSingleCanonical( page, url );
			await expectHreflang( page, {
				'de-DE': siteUrl( '/de/shared-integrated-route/' ),
				'en-US': siteUrl( '/en/shared-integrated-route/' ),
			} );
		}

		const anonymous = await playwright.request.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		try {
			expect(
				(
					await anonymous.get(
						siteUrl( '/fr/shared-integrated-route/' ),
						{ maxRedirects: 0 }
					)
				).status()
			).toBe( 404 );
		} finally {
			await anonymous.dispose();
		}
	} );
} );
