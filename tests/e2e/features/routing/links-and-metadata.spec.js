/**
 * Contextual links, canonical ownership, hreflang, and document locale.
 *
 * @package
 */

const { test, expect, gotoSite } = require( '../../utils/site' );
const {
	configureMultilanguage,
	configureSite,
	createFixtures,
	createPostTranslation,
	inspectFixture,
	setSimulatedSeoOwnership,
} = require( '../../utils/fixtures' );
const {
	expectSingleCanonical,
	expectHreflang,
	expectRouteState,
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
		active: true,
		flag: 'fr',
	},
];

async function configure( requestUtils ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes: [ 'post', 'page', 'attachment' ],
		taxonomies: [ 'category' ],
	} );
}

test.describe( 'links and metadata', () => {
	test( 'resolves contextual links current, default, then original while exact URLs never change identity', async ( {
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			status: 'publish',
			exact_title: 'Context English',
			exact_slug: 'context-english',
		} );
		const german = await createPostTranslation(
			requestUtils,
			english.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/pages/${ german.id }`,
			method: 'POST',
			data: {
				status: 'publish',
				title: 'Context German',
				slug: 'context-german',
			},
		} );
		const inspected = await inspectFixture(
			requestUtils,
			'post',
			english.ids[ 0 ]
		);
		const germanObject = await inspectFixture(
			requestUtils,
			'post',
			german.id
		);

		expect( inspected.contextual_urls.de ).toBe( germanObject.exact_url );
		expect( inspected.contextual_urls.fr ).toBe( inspected.exact_url );
		expect( inspected.exact_url ).toContain( '/en/' );

		const original = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'fr',
			post_type: 'page',
			status: 'publish',
			exact_title: 'Ungrouped original',
			exact_slug: 'ungrouped-original',
		} );
		const originalFallback = await inspectFixture(
			requestUtils,
			'post',
			original.ids[ 0 ]
		);
		expect( originalFallback.contextual_urls.de ).toBe(
			originalFallback.exact_url
		);
		expect( originalFallback.exact_url ).toContain( '/fr/' );
	} );

	test( 'emits exact canonical and published active hreflang with document language and localized date', async ( {
		page,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		await configureSite( requestUtils, {
			date_format: 'F j, Y',
			locale: 'en_US',
		} );
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			exact_title: 'Metadata English',
			exact_slug: 'metadata-english',
			date: '2024-01-02 12:00:00',
		} );
		const german = await createPostTranslation(
			requestUtils,
			english.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ german.id }`,
			method: 'POST',
			data: {
				status: 'publish',
				title: 'Metadata German',
				date: '2024-01-02T12:00:00',
			},
		} );
		const englishObject = await inspectFixture(
			requestUtils,
			'post',
			english.ids[ 0 ]
		);
		const germanObject = await inspectFixture(
			requestUtils,
			'post',
			german.id
		);

		const response = await gotoSite( page, germanObject.exact_url );
		expect( response.status() ).toBe( 200 );
		await expectRouteState( page, {
			view: 'singular',
			language: 'de',
			locale: 'de_DE',
			objectId: german.id,
		} );
		await expect( page.locator( 'html' ) ).toHaveAttribute(
			'lang',
			'de-DE'
		);
		await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'ltr' );
		await expectSingleCanonical( page, germanObject.exact_url );
		await expectHreflang( page, {
			'de-DE': germanObject.exact_url,
			'en-US': englishObject.exact_url,
		} );
		await expect(
			page.locator( '[data-pwmlang-test-published]' )
		).toContainText( 'Januar' );
	} );

	test( 'uses language-root alternates for every static front-page translation', async ( {
		page,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			status: 'publish',
			exact_title: 'Front metadata English',
			exact_slug: 'front-metadata-english',
		} );
		const german = await createPostTranslation(
			requestUtils,
			english.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/pages/${ german.id }`,
			method: 'POST',
			data: { status: 'publish', title: 'Front metadata German' },
		} );
		await configureSite( requestUtils, {
			show_on_front: 'page',
			page_on_front: english.ids[ 0 ],
		} );

		await gotoSite( page, '/de/' );
		await expectSingleCanonical( page, /\/de\/$/ );
		await expectHreflang( page, {
			'de-DE': expect.stringMatching( /\/de\/$/ ),
			'en-US': expect.stringMatching( /\/en\/$/ ),
		} );
	} );

	test( 'excludes draft and inactive siblings and emits one canonical under an SEO owner', async ( {
		page,
		requestUtils,
	} ) => {
		await configure( requestUtils );
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			status: 'publish',
			exact_title: 'Visibility English',
			exact_slug: 'visibility-english',
		} );
		await createPostTranslation( requestUtils, source.ids[ 0 ], 'de' );
		const english = await inspectFixture(
			requestUtils,
			'post',
			source.ids[ 0 ]
		);
		await setSimulatedSeoOwnership( requestUtils, true );
		await gotoSite( page, english.exact_url );
		await expectSingleCanonical( page, english.exact_url );
		await expectHreflang( page, { 'en-US': english.exact_url } );
	} );
} );
