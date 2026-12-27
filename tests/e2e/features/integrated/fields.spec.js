/**
 * Integrated frontend core-field projection.
 *
 * @package
 */

const { test, expect, gotoSite } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	updateSettings,
} = require( '../../utils/fixtures' );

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
];

test.describe( 'integrated frontend fields', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-multi-language' );
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
		} );
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'post',
			mode: 'integrated',
		} );
	} );

	test( 'keeps REST fields raw and renders the selected frontend segments', async ( {
		page,
		requestUtils,
	} ) => {
		const rawTitle = '[de]Deutscher Titel[/de][en]English title[/en]';
		const rawContent =
			'[de]<!-- wp:paragraph --><p>Deutscher Block</p><!-- /wp:paragraph -->[caption width="1"]Deutsche Bildunterschrift[/caption][/de]' +
			'[en]<!-- wp:paragraph --><p>English block</p><!-- /wp:paragraph -->[caption width="1"]English caption[/caption][/en]';
		const rawExcerpt = '[de]Deutscher Auszug[/de][en]English excerpt[/en]';
		const rawPostMeta =
			'[de]Deutsche Metadaten[/de][en]English metadata[/en]';
		const rawTermMeta =
			'[de]Deutsche Begriffsmetadaten[/de][en]English term metadata[/en]';
		const rawAttachmentMeta =
			'[de]Deutsche Medienmetadaten[/de][en]English media metadata[/en]';
		await updateSettings( requestUtils, {
			action: 'set_taxonomy_mode',
			object_type: 'category',
			mode: 'integrated',
		} );
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'attachment',
			mode: 'integrated',
		} );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			post_type: 'post',
			status: 'publish',
			exact_title: rawTitle,
			exact_slug: 'integrated-fields',
			content: rawContent,
			excerpt: rawExcerpt,
			linked_meta: rawPostMeta,
		} );
		const postId = fixture.ids[ 0 ];
		const term = await createFixtures( requestUtils, 'terms', {
			count: 1,
			taxonomy: 'category',
			exact_name: '[de]Kategorie[/de][en]Category[/en]',
			exact_slug: 'integrated-rest-category',
			linked_meta: rawTermMeta,
		} );
		const attachment = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			title: '[de]Medium[/de][en]Media[/en]',
			slug: 'integrated-rest-media',
			linked_meta: rawAttachmentMeta,
		} );
		const resources = [
			{
				path: `/wp-json/wp/v2/posts/${ postId }`,
				metaKey: 'pwmlang_e2e_linked_value',
				rawMeta: rawPostMeta,
			},
			{
				path: `/wp-json/wp/v2/categories/${ term.ids[ 0 ] }`,
				metaKey: 'pwmlang_e2e_term_value',
				rawMeta: rawTermMeta,
			},
			{
				path: `/wp-json/wp/v2/media/${ attachment.ids[ 0 ] }`,
				metaKey: 'pwmlang_e2e_attachment_note',
				rawMeta: rawAttachmentMeta,
			},
		];
		const restNonce = requestUtils.storageState?.nonce;
		expect( restNonce ).toBeTruthy();

		for ( const resource of resources ) {
			for ( const context of [ 'view', 'embed', 'edit' ] ) {
				const response = await requestUtils.request.get(
					`${ resource.path }?context=${ context }`,
					{
						failOnStatusCode: false,
						headers: { 'X-WP-Nonce': restNonce },
					}
				);
				expect(
					response.status(),
					`${ resource.path } ${ context } external REST status`
				).toBe( 200 );
				const body = await response.json();
				if ( 'embed' === context ) {
					expect( body.meta ).toBeUndefined();
				} else {
					expect(
						body.meta,
						`${ resource.path } ${ context } REST metadata`
					).toBeDefined();
					expect( body.meta[ resource.metaKey ] ).toBe(
						resource.rawMeta
					);
				}
			}
		}

		const postEdit = await requestUtils.request.get(
			`/wp-json/wp/v2/posts/${ postId }?context=edit`,
			{ headers: { 'X-WP-Nonce': restNonce } }
		);
		const post = await postEdit.json();
		expect( post.title.raw ).toContain( '[de]Deutscher Titel[/de]' );
		expect( post.content.raw ).toContain( '<!-- wp:paragraph -->' );
		expect( post.content.raw ).toContain( '[de]' );
		expect( post.content.raw ).toContain( '[en]' );
		expect( post.excerpt.raw ).toContain( '[de]Deutscher Auszug[/de]' );

		for ( const [ code, title, block, caption, metadata ] of [
			[
				'de',
				'Deutscher Titel',
				'Deutscher Block',
				'Deutsche Bildunterschrift',
				'Deutsche Metadaten',
			],
			[
				'en',
				'English title',
				'English block',
				'English caption',
				'English metadata',
			],
		] ) {
			const response = await gotoSite(
				page,
				`/${ code }/integrated-fields/`
			);
			expect( response.status() ).toBe( 200 );
			await expect(
				page.locator( '[data-pwmlang-test-title]' )
			).toHaveText( title );
			const content = page.locator( '[data-pwmlang-test-content]' );
			await expect( content ).toContainText( block );
			await expect( content ).toContainText( caption );
			await expect( content ).not.toContainText( '[de]' );
			await expect( content ).not.toContainText( '[en]' );
			await expect(
				page.locator( '[data-pwmlang-test-meta]' )
			).toHaveText( metadata );
		}
	} );

	test( 'projects localized archive, search, and feed collections from one shared object', async ( {
		page,
		requestUtils,
	} ) => {
		await updateSettings( requestUtils, {
			action: 'set_taxonomy_mode',
			object_type: 'category',
			mode: 'integrated',
		} );
		const term = await createFixtures( requestUtils, 'terms', {
			count: 1,
			taxonomy: 'category',
			language: '',
			exact_name: '[de]Nachrichten[/de][en]News[/en]',
			exact_slug: 'shared-news',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			post_type: 'post',
			status: 'publish',
			exact_title: '[de]Deutsche Suche[/de][en]English Search[/en]',
			excerpt: '[de]Deutscher Auszug[/de][en]English excerpt[/en]',
			content: '[de]Deutscher Feed[/de][en]English feed[/en]',
			taxonomy: 'category',
			term_ids: term.ids,
		} );

		await gotoSite( page, '/de/category/shared-news/' );
		await expect(
			page.locator( '[data-pwmlang-test-collection]' )
		).toContainText( 'Deutsche Suche' );
		await expect(
			page.locator( '[data-pwmlang-test-collection]' )
		).not.toContainText( 'English Search' );

		await gotoSite( page, '/de/?s=Suche' );
		await expect(
			page.locator( '[data-pwmlang-test-collection]' )
		).toContainText( 'Deutsche Suche' );

		const feed = await page.request.get( '/de/feed/' );
		expect( feed.status() ).toBe( 200 );
		const xml = await feed.text();
		expect( xml ).toContain( 'Deutsche Suche' );
		expect( xml ).toMatch( /Deutscher (?:Feed|Auszug)/ );
		expect( xml ).not.toContain( 'English Search' );
	} );
} );
