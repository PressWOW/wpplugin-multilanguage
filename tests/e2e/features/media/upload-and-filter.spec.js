/**
 * Attachment creation, shared bytes, and media collection filtering.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const fs = require( 'node:fs' );
const os = require( 'node:os' );
const path = require( 'node:path' );
const {
	configureMedia,
	createFixtures,
	inspectFixture,
	attachmentMap,
	mediaItem,
	sha256Response,
} = require( './_setup' );
const { setFault } = require( '../../utils/fixtures' );

const IMAGE = path.resolve(
	__dirname,
	'../../../../node_modules/playwright-core/lib/server/chromium/appIcon.png'
);

function temporaryImage( name ) {
	const target = path.join( os.tmpdir(), `${ name }-${ process.pid }.png` );
	fs.copyFileSync( IMAGE, target );
	return target;
}

test.describe( 'multilingual attachment upload and filtering', () => {
	test( 'leaves attachment translation entirely disabled until Media is enabled', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		const fixture = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			title: 'Disabled media',
			slug: 'shared-media-slug',
		} );

		expect( await attachmentMap( requestUtils, fixture.ids[ 0 ] ) ).toEqual(
			[]
		);
		const all = await requestUtils.rest( {
			path: '/wp/v2/media?context=edit&language=all&per_page=100',
			method: 'GET',
		} );
		expect( all.map( ( item ) => item.id ) ).toEqual( fixture.ids );
	} );

	test( 'creates one active-language record from a core REST upload with identical URL, bytes, MIME type, metadata, and slug', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const uploaded = await requestUtils.uploadMedia( IMAGE );
		const map = await attachmentMap( requestUtils, uploaded.id );
		expect( Object.keys( map ).sort() ).toEqual( [ 'de', 'en' ] );
		for ( const id of Object.values( map ) ) {
			await requestUtils.rest( {
				path: `/wp/v2/media/${ id }`,
				method: 'POST',
				data: { slug: 'same-physical-image' },
			} );
		}

		const members = await Promise.all(
			Object.values( map ).map( ( id ) => mediaItem( requestUtils, id ) )
		);
		expect(
			new Set( members.map( ( item ) => item.source_url ) ).size
		).toBe( 1 );
		expect( new Set( members.map( ( item ) => item.slug ) ).size ).toBe(
			1
		);
		expect( new Set( members.map( ( item ) => item.mime_type ) ) ).toEqual(
			new Set( [ 'image/png' ] )
		);
		expect( members[ 0 ].media_details ).toEqual(
			members[ 1 ].media_details
		);

		const browser = await playwright.request.newContext();
		try {
			const responses = await Promise.all(
				members.map( ( item ) => browser.get( item.source_url ) )
			);
			expect(
				responses.every( ( response ) => response.status() === 200 )
			).toBe( true );
			const hashes = await Promise.all(
				responses.map( ( response ) => sha256Response( response ) )
			);
			expect( new Set( hashes ).size ).toBe( 1 );
		} finally {
			await browser.dispose();
		}
	} );

	test( 'honors the frozen opt-out decision and enforces same-language slug uniqueness', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		await setFault( requestUtils, 'attachment_opt_out', true );
		const optOutImage = temporaryImage(
			'[PWMLANG E2E OPT OUT] independent'
		);
		let uploaded;
		try {
			uploaded = await requestUtils.uploadMedia( optOutImage );
		} finally {
			fs.unlinkSync( optOutImage );
		}
		await requestUtils.rest( {
			path: `/wp/v2/media/${ uploaded.id }`,
			method: 'POST',
			data: { slug: 'occupied-media-slug' },
		} );
		expect(
			( await inspectFixture( requestUtils, 'attachment', uploaded.id ) )
				.translations
		).toEqual( [] );
		await setFault( requestUtils, 'attachment_opt_out', false );

		const translated = await requestUtils.uploadMedia( IMAGE );
		const map = await attachmentMap( requestUtils, translated.id );
		await requestUtils.rest( {
			path: `/wp/v2/media/${ map.en }`,
			method: 'POST',
			data: { slug: 'occupied-media-slug' },
		} );
		const groupSlug = ( await mediaItem( requestUtils, map.en ) ).slug;
		expect( groupSlug ).not.toBe( 'occupied-media-slug' );
		await requestUtils.rest( {
			path: `/wp/v2/media/${ map.de }`,
			method: 'POST',
			data: { slug: groupSlug },
		} );
		expect( ( await mediaItem( requestUtils, map.de ) ).slug ).toBe(
			groupSlug
		);
	} );

	test( 'shows duplicate records in All and only the selected member in each language', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const first = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Filtered one',
		} );
		const second = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Filtered two',
		} );
		const expected = new Set( [
			...Object.values(
				await attachmentMap( requestUtils, first.ids[ 0 ] )
			),
			...Object.values(
				await attachmentMap( requestUtils, second.ids[ 0 ] )
			),
		] );

		const all = await requestUtils.rest( {
			path: '/wp/v2/media?context=edit&language=all&per_page=100',
			method: 'GET',
		} );
		const english = await requestUtils.rest( {
			path: '/wp/v2/media?context=edit&language=en&per_page=100',
			method: 'GET',
		} );
		const german = await requestUtils.rest( {
			path: '/wp/v2/media?context=edit&language=de&per_page=100',
			method: 'GET',
		} );

		expect( new Set( all.map( ( item ) => item.id ) ) ).toEqual( expected );
		expect( english ).toHaveLength( 2 );
		expect( german ).toHaveLength( 2 );
		expect( english.every( ( item ) => item.language === 'en' ) ).toBe(
			true
		);
		expect( german.every( ( item ) => item.language === 'de' ) ).toBe(
			true
		);
	} );

	test( 'offers only exact-language parents in the native Attach dialog', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			exact_title: 'English media parent candidate',
		} );
		const german = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			exact_title: 'German media parent candidate',
		} );
		const uploaded = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Native attach media',
		} );
		const attachments = await attachmentMap(
			requestUtils,
			uploaded.ids[ 0 ]
		);
		await requestUtils.rest( {
			path: `/wp/v2/media/${ attachments.de }`,
			method: 'POST',
			data: { title: 'German native attach media' },
		} );

		await page.goto( '/wp-admin/upload.php?mode=list&language=all' );
		const row = page.locator( `#post-${ attachments.de }` );
		await row
			.locator( 'a[href="#the-list"]' )
			.evaluate( ( element ) => element.click() );
		const dialog = page.locator( '#find-posts' );
		await expect( dialog ).toBeVisible();
		await dialog
			.locator( '#find-posts-input' )
			.fill( 'media parent candidate' );
		await dialog.getByRole( 'button', { name: 'Search' } ).click();
		await expect( dialog ).toContainText( 'German media parent candidate' );
		await expect( dialog ).not.toContainText(
			'English media parent candidate'
		);

		await dialog
			.getByRole( 'radio', { name: 'German media parent candidate' } )
			.check();
		await dialog.getByRole( 'button', { name: 'Select' } ).click();
		await page.waitForLoadState( 'domcontentloaded' );

		const attached = await mediaItem( requestUtils, attachments.de );
		expect( attached.post ).toBe( german.ids[ 0 ] );
	} );

	test( 'uses the attachment language for each View link in the All-languages list', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const uploaded = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Exact media view link',
			slug: 'exact-media-view-link',
		} );
		const attachments = await attachmentMap(
			requestUtils,
			uploaded.ids[ 0 ]
		);
		await requestUtils.rest( {
			path: `/wp/v2/media/${ attachments.de }`,
			method: 'POST',
			data: { title: 'German exact media view link' },
		} );

		await page.goto( '/wp-admin/upload.php?mode=list&language=all' );
		const view = page
			.locator( `#post-${ attachments.de }` )
			.getByRole( 'link', {
				name: 'View “German exact media view link”',
			} );
		await expect( view ).toHaveAttribute( 'href', /\/de\// );
		await expect( view ).not.toHaveAttribute( 'href', /\/en\// );
	} );
} );
