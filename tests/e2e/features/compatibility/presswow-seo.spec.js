/**
 * Canonical and hreflang coexistence with simulated and real PressWOW SEO.
 *
 * @package
 */

const { test, expect, gotoSite, siteUrl } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	inspectFixture,
	setSimulatedSeoOwnership,
} = require( '../../utils/fixtures' );
const {
	expectSingleCanonical,
	expectHreflang,
} = require( '../../utils/assertions' );

const realSeo = process.env.PRESSWOW_E2E_REAL_SEO === '1';

test.describe(
	realSeo ? 'real PressWOW SEO compatibility' : 'simulated SEO ownership',
	() => {
		test( 'emits one canonical and one multilingual hreflang set', async ( {
			page,
			requestUtils,
		} ) => {
			await requestUtils.activatePlugin( 'presswow-multi-language' );
			if ( realSeo ) {
				await requestUtils.activatePlugin( 'presswow-seo' );
			}

			await configureMultilanguage( requestUtils, {
				languages: [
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
				],
				defaultLanguage: 'en',
				postTypes: [ 'page' ],
			} );

			const source = await createFixtures( requestUtils, 'posts', {
				count: 1,
				post_type: 'page',
				status: 'publish',
				title_prefix: 'SEO coexistence',
				slug_prefix: 'seo-coexistence',
			} );
			const created = await requestUtils.rest( {
				path: `/pwmlang/v1/translations/posts/${ source.ids[ 0 ] }/create`,
				method: 'POST',
				data: { language: 'de' },
			} );
			await requestUtils.rest( {
				path: `/wp/v2/pages/${ created.id }`,
				method: 'POST',
				data: { status: 'publish' },
			} );

			const translations = await requestUtils.rest( {
				path: `/pwmlang/v1/translations/post/${ source.ids[ 0 ] }?context=edit`,
				method: 'GET',
			} );
			const urls = Object.fromEntries(
				translations.translations.map( ( translation ) => [
					translation.language,
					translation.url,
				] )
			);
			expect( Object.keys( urls ).sort() ).toEqual( [ 'de', 'en' ] );

			if ( ! realSeo ) {
				await setSimulatedSeoOwnership( requestUtils, true );
			}

			const response = await gotoSite( page, urls.en );
			expect( response.status() ).toBe( 200 );
			await expectSingleCanonical( page, urls.en );
			await expectHreflang( page, {
				'de-DE': urls.de,
				'en-US': urls.en,
			} );

			const state = await inspectFixture( requestUtils, 'state' );
			if ( realSeo ) {
				expect( state.seo_version ).not.toBe( '' );
				expect( state.simulated_seo ).toBe( false );
			} else {
				expect( state.seo_version ).toBe( 'e2e-simulated' );
				expect( state.simulated_seo ).toBe( true );
				await expect(
					page.locator(
						'link[rel="canonical"][data-pwmlang-e2e-owner="presswow-seo"]'
					)
				).toHaveCount( 1 );
			}

			const sitemap = await page.request.get(
				siteUrl( '/wp-sitemap-posts-page-1.xml' ),
				{ maxRedirects: 0 }
			);
			expect( sitemap.status() ).toBe( 200 );
			const xml = await sitemap.text();
			expect( xml ).toContain( `<loc>${ urls.en }</loc>` );
			expect( xml ).toContain( `<loc>${ urls.de }</loc>` );
		} );
	}
);
