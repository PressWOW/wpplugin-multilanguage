/**
 * Singular and front-page route families.
 *
 * @package
 */

const { test, expect, gotoSite, siteUrl } = require( '../../utils/site' );
const {
	configureMultilanguage,
	configureSite,
	createFixtures,
	createPostTranslation,
	inspectFixture,
} = require( '../../utils/fixtures' );
const { expectRouteState } = require( '../../utils/assertions' );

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

async function configure( requestUtils, postTypes ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes,
	} );
}

test.describe( 'content routes', () => {
	test( 'routes translated static front pages at each language root and 404s a missing translation', async ( {
		allowExpectedResponse,
		page,
		requestUtils,
	} ) => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-console-errors',
			description: 'The scenario intentionally renders a frontend 404.',
		} );
		await configure( requestUtils, [ 'page' ] );
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			status: 'publish',
			exact_title: 'English front',
			exact_slug: 'english-front',
		} );
		const german = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/pages/${ german.id }`,
			method: 'POST',
			data: {
				status: 'publish',
				title: 'German front',
				slug: 'german-front',
			},
		} );
		await configureSite( requestUtils, {
			show_on_front: 'page',
			page_on_front: source.ids[ 0 ],
		} );

		for ( const [ code, locale, id, title ] of [
			[ 'en', 'en_US', source.ids[ 0 ], 'English front' ],
			[ 'de', 'de_DE', german.id, 'German front' ],
		] ) {
			const response = await gotoSite( page, `/${ code }/` );
			expect( response.status() ).toBe( 200 );
			await expectRouteState( page, {
				view: 'front-page',
				language: code,
				objectId: id,
			} );
			await expect(
				page.locator( '[data-pwmlang-test-title]' )
			).toHaveText( title );
			await expect( page.locator( 'main' ) ).toHaveAttribute(
				'data-pwmlang-init-language',
				code
			);
			await expect( page.locator( 'main' ) ).toHaveAttribute(
				'data-pwmlang-init-locale',
				locale
			);
		}

		// Visiting the translated DE front-page slug 301-redirects to /de/.
		const slugRedirect = await page.request.get(
			siteUrl( '/de/german-front/' ),
			{ maxRedirects: 0 }
		);
		expect( slugRedirect.status() ).toBe( 301 );
		expect( slugRedirect.headers().location ).toBe( siteUrl( '/de/' ) );

		allowExpectedResponse( { status: 404, url: '/fr/' } );
		const missing = await gotoSite( page, '/fr/' );
		expect( missing.status() ).toBe( 404 );
		await expectRouteState( page, { view: '404', language: 'fr' } );
	} );

	test( 'serves page, post, and CPT translations with identical cross-language slugs', async ( {
		page,
		requestUtils,
	} ) => {
		await configureSite( requestUtils, {
			show_on_front: 'posts',
			page_on_front: 0,
		} );
		await configure( requestUtils, [ 'page', 'post', 'pwmlang_e2e_book' ] );

		for ( const postType of [ 'page', 'post', 'pwmlang_e2e_book' ] ) {
			const english = await createFixtures( requestUtils, 'posts', {
				count: 1,
				language: 'en',
				post_type: postType,
				status: 'publish',
				exact_title: `${ postType } English`,
				exact_slug: `shared-${ postType.replaceAll( '_', '-' ) }`,
			} );
			const german = await createPostTranslation(
				requestUtils,
				english.ids[ 0 ],
				'de'
			);
			const restBase = {
				page: 'pages',
				post: 'posts',
				pwmlang_e2e_book: 'pwmlang_e2e_book',
			}[ postType ];
			await requestUtils.rest( {
				path: `/wp/v2/${ restBase }/${ german.id }`,
				method: 'POST',
				data: {
					status: 'publish',
					title: `${ postType } German`,
					slug: `shared-${ postType.replaceAll( '_', '-' ) }`,
				},
			} );

			for ( const [ code, id ] of [
				[ 'en', english.ids[ 0 ] ],
				[ 'de', german.id ],
			] ) {
				const object = await inspectFixture( requestUtils, 'post', id );
				const response = await gotoSite( page, object.exact_url );
				expect( response.status() ).toBe( 200 );
				await expectRouteState( page, {
					view: 'singular',
					language: code,
					objectId: id,
				} );
			}
		}
	} );

	test( 'serves translated attachment pages without duplicating the file', async ( {
		page,
		requestUtils,
	} ) => {
		await configure( requestUtils, [ 'post', 'attachment' ] );
		await configureSite( requestUtils, { attachment_pages: true } );
		const parentEnglish = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			exact_title: 'Attachment parent English',
			exact_slug: 'attachment-parent',
		} );
		const parentGerman = await createPostTranslation(
			requestUtils,
			parentEnglish.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ parentGerman.id }`,
			method: 'POST',
			data: {
				status: 'publish',
				slug: 'attachment-parent',
			},
		} );
		const english = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			parent: parentEnglish.ids[ 0 ],
			title: 'Shared image English',
			slug: '',
		} );
		const first = await inspectFixture(
			requestUtils,
			'attachment',
			english.ids[ 0 ]
		);
		const germanId = first.translations.de;
		expect( germanId ).toBeGreaterThan( 0 );

		const second = await inspectFixture(
			requestUtils,
			'attachment',
			germanId
		);
		expect( first.file ).toBe( second.file );

		for ( const [ code, object ] of [
			[ 'en', first ],
			[ 'de', second ],
		] ) {
			const direct = await page.request.get( object.exact_url, {
				maxRedirects: 0,
			} );
			expect(
				direct.status(),
				`${ object.exact_url } -> ${
					direct.headers().location || 'no location'
				} by ${ direct.headers()[ 'x-redirect-by' ] || 'unknown' }`
			).toBe( 200 );
			const response = await gotoSite( page, object.exact_url );
			expect( response.status() ).toBe( 200 );
			await expectRouteState( page, {
				view: 'singular',
				language: code,
				objectId: object.id,
			} );
		}
	} );

	test( '404s absent translations and never cross-resolves a slug from another language folder', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configure( requestUtils, [ 'post' ] );
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			exact_title: 'English only route',
			exact_slug: 'folder-isolated-route',
		} );
		const object = await inspectFixture(
			requestUtils,
			'post',
			english.ids[ 0 ]
		);
		const anonymous = await playwright.request.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		try {
			const wrongFolder = await anonymous.get(
				object.exact_url.replace( '/en/', '/de/' ),
				{ maxRedirects: 0 }
			);
			expect( wrongFolder.status() ).toBe( 404 );
			expect( wrongFolder.headers().location ).toBeUndefined();
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'keeps same-language post and attachment slug collisions on distinct valid routes', async ( {
		page,
		requestUtils,
	} ) => {
		await configure( requestUtils, [ 'post', 'attachment' ] );
		await configureSite( requestUtils, { attachment_pages: true } );
		const posts = await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Same-language collision',
			slug_prefix: 'same-language-collision',
		} );
		const postObjects = await Promise.all(
			posts.ids.map( ( id ) =>
				inspectFixture( requestUtils, 'post', id )
			)
		);
		expect(
			new Set( postObjects.map( ( object ) => object.slug ) ).size
		).toBe( 2 );

		const attachment = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Same-language collision',
			slug: postObjects[ 0 ].slug,
		} );
		const attachmentObject = await inspectFixture(
			requestUtils,
			'attachment',
			attachment.ids[ 0 ]
		);
		expect( attachmentObject.slug ).not.toBe( postObjects[ 0 ].slug );

		for ( const object of [ ...postObjects, attachmentObject ] ) {
			const response = await gotoSite( page, object.exact_url );
			expect( response.status() ).toBe( 200 );
			await expectRouteState( page, {
				view: 'singular',
				language: 'en',
				objectId: object.id,
			} );
		}
	} );
} );
