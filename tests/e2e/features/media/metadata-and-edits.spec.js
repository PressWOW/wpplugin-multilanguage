/**
 * Independent attachment descriptions and linked physical metadata.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const path = require( 'node:path' );
const {
	configureMedia,
	createFixtures,
	attachmentMap,
	mediaItem,
} = require( './_setup' );
const {
	createPostTranslation,
	inspectFixture,
	mediaAction,
} = require( '../../utils/fixtures' );

const IMAGE = path.resolve(
	__dirname,
	'../../../../node_modules/playwright-core/lib/server/chromium/appIcon.png'
);

test.describe( 'multilingual attachment metadata', () => {
	test( 'keeps title, caption, description, and alternative text independent', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const fixture = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Original description',
		} );
		const map = await attachmentMap( requestUtils, fixture.ids[ 0 ] );

		await requestUtils.rest( {
			path: `/wp/v2/media/${ map.de }`,
			method: 'POST',
			data: {
				title: 'Deutscher Titel',
				caption: 'Deutsche Bildunterschrift',
				description: 'Deutsche Beschreibung',
				alt_text: 'Deutscher Alternativtext',
			},
		} );
		const english = await mediaItem( requestUtils, map.en );
		const german = await mediaItem( requestUtils, map.de );
		expect( german.title.raw ).toBe( 'Deutscher Titel' );
		expect( german.caption.raw ).toBe( 'Deutsche Bildunterschrift' );
		expect( german.description.raw ).toBe( 'Deutsche Beschreibung' );
		expect( german.alt_text ).toBe( 'Deutscher Alternativtext' );
		expect( english.title.raw ).toBe( 'Original description' );
		expect( english.alt_text ).toBe( '' );
	} );

	test( 'maps the attachment parent to the corresponding post translation', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const parent = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Attachment parent',
			slug_prefix: 'attachment-parent',
		} );
		const translatedParent = await createPostTranslation(
			requestUtils,
			parent.ids[ 0 ],
			'de'
		);
		const fixture = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			parent: parent.ids[ 0 ],
			title: 'Parented media',
		} );
		const map = await attachmentMap( requestUtils, fixture.ids[ 0 ] );

		expect( ( await mediaItem( requestUtils, map.en ) ).post ).toBe(
			parent.ids[ 0 ]
		);
		expect( ( await mediaItem( requestUtils, map.de ) ).post ).toBe(
			translatedParent.id
		);
	} );

	test( 'links configured descriptive and custom attachment fields bidirectionally', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		await page.goto(
			'/wp-admin/options-general.php?page=pwmlang-settings&tab=fields'
		);
		const media = page.locator( '.pwmlang-fields' ).filter( {
			has: page.getByRole( 'heading', { name: 'Media' } ),
		} );
		for ( const label of [ 'Title', 'E2E attachment note' ] ) {
			await media
				.locator( 'tbody tr' )
				.filter( { hasText: label } )
				.getByLabel( `Keep ${ label } synchronized` )
				.check();
		}
		await Promise.all( [
			page.waitForNavigation(),
			page.getByRole( 'button', { name: 'Save field behavior' } ).click(),
		] );
		const fixture = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Configured attachment fields',
		} );
		const map = await attachmentMap( requestUtils, fixture.ids[ 0 ] );
		await requestUtils.rest( {
			path: `/wp/v2/media/${ map.de }`,
			method: 'POST',
			data: {
				title: 'German linked title',
				meta: {
					pwmlang_e2e_attachment_note: 'German linked note',
				},
			},
		} );
		const english = await mediaItem( requestUtils, map.en );
		expect( english.title.raw ).toBe( 'German linked title' );
		expect( english.meta.pwmlang_e2e_attachment_note ).toBe(
			'German linked note'
		);

		await requestUtils.rest( {
			path: `/wp/v2/media/${ map.en }`,
			method: 'POST',
			data: {
				title: 'English linked title',
				meta: {
					pwmlang_e2e_attachment_note: 'English linked note',
				},
			},
		} );
		const german = await mediaItem( requestUtils, map.de );
		expect( german.title.raw ).toBe( 'English linked title' );
		expect( german.meta.pwmlang_e2e_attachment_note ).toBe(
			'English linked note'
		);
	} );

	test( 'propagates core regeneration and rotation to every member without changing descriptions', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const uploaded = await requestUtils.uploadMedia( IMAGE );
		const map = await attachmentMap( requestUtils, uploaded.id );
		await requestUtils.rest( {
			path: `/wp/v2/media/${ map.de }`,
			method: 'POST',
			data: { title: 'Independent after physical edit' },
		} );
		const before = await Promise.all(
			Object.values( map ).map( ( id ) => mediaItem( requestUtils, id ) )
		);

		await mediaAction( requestUtils, 'regenerate', map.en );
		await mediaAction( requestUtils, 'rotate', map.de );
		const after = await Promise.all(
			Object.values( map ).map( ( id ) => mediaItem( requestUtils, id ) )
		);
		expect( new Set( after.map( ( item ) => item.source_url ) ).size ).toBe(
			1
		);
		expect( after[ 0 ].source_url ).not.toBe( before[ 0 ].source_url );
		expect( after[ 0 ].media_details ).toEqual( after[ 1 ].media_details );
		expect( ( await mediaItem( requestUtils, map.de ) ).title.raw ).toBe(
			'Independent after physical edit'
		);
		const inspected = await Promise.all(
			Object.values( map ).map( ( id ) =>
				inspectFixture( requestUtils, 'attachment', id )
			)
		);
		expect( inspected[ 0 ].metadata ).toEqual( inspected[ 1 ].metadata );
		expect( inspected[ 0 ].paths ).toEqual( inspected[ 1 ].paths );
	} );
} );
