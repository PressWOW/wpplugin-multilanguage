/**
 * Shared attachment byte retention and final deletion.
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
const { inspectFixture, mediaAction } = require( '../../utils/fixtures' );

const IMAGE = path.resolve(
	__dirname,
	'../../../../node_modules/playwright-core/lib/server/chromium/appIcon.png'
);

async function deleteMedia( requestUtils, id ) {
	return requestUtils.rest( {
		path: `/wp/v2/media/${ id }?force=true`,
		method: 'DELETE',
	} );
}

test.describe( 'multilingual attachment deletion', () => {
	test( 'preserves real shared bytes, derivatives, and backups until the final reference', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const uploaded = await requestUtils.uploadMedia( IMAGE );
		const map = await attachmentMap( requestUtils, uploaded.id );
		await mediaAction( requestUtils, 'prepare-deletion-paths', map.en );
		const paths = (
			await inspectFixture( requestUtils, 'attachment', map.en )
		).paths;
		expect( paths.map( ( item ) => item.role ) ).toEqual(
			expect.arrayContaining( [
				'main',
				'size:pwmlang-e2e',
				'backup:pwmlang-e2e',
			] )
		);
		const browser = await playwright.request.newContext();
		try {
			await deleteMedia( requestUtils, map.de );
			for ( const item of paths ) {
				expect( ( await browser.get( item.url ) ).status() ).toBe(
					200
				);
			}
			await deleteMedia( requestUtils, map.en );
			for ( const item of paths ) {
				expect( ( await browser.get( item.url ) ).status() ).toBe(
					404
				);
			}
		} finally {
			await browser.dispose();
		}
	} );

	test( 'serializes concurrent final-member deletion and never leaves shared bytes behind', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const fixture = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Concurrent deletion',
		} );
		const map = await attachmentMap( requestUtils, fixture.ids[ 0 ] );
		const url = ( await mediaItem( requestUtils, map.en ) ).source_url;

		const outcomes = await Promise.allSettled(
			Object.values( map ).map( ( id ) =>
				deleteMedia( requestUtils, id )
			)
		);
		expect(
			outcomes.filter( ( outcome ) => outcome.status === 'fulfilled' )
		).toHaveLength( 2 );
		const browser = await playwright.request.newContext();
		try {
			expect( ( await browser.get( url ) ).status() ).toBe( 404 );
		} finally {
			await browser.dispose();
		}
	} );

	test( 'keeps a detached attachment record as an independent physical reference', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		const fixture = await createFixtures( requestUtils, 'attachments', {
			count: 2,
			shared_file: true,
			title: 'Detached physical reference',
		} );
		const first = await mediaItem( requestUtils, fixture.ids[ 0 ] );
		const browser = await playwright.request.newContext();
		try {
			await deleteMedia( requestUtils, fixture.ids[ 0 ] );
			expect( ( await browser.get( first.source_url ) ).status() ).toBe(
				200
			);
			await deleteMedia( requestUtils, fixture.ids[ 1 ] );
			expect( ( await browser.get( first.source_url ) ).status() ).toBe(
				404
			);
		} finally {
			await browser.dispose();
		}
	} );

	test( 'retains bytes referenced by a damaged membership row and deletes them with the last record', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const uploaded = await requestUtils.uploadMedia( IMAGE );
		const map = await attachmentMap( requestUtils, uploaded.id );
		const url = ( await mediaItem( requestUtils, map.en ) ).source_url;
		await mediaAction( requestUtils, 'damage-membership', map.de );
		expect(
			( await inspectFixture( requestUtils, 'attachment', map.de ) )
				.translations
		).toEqual( [] );

		const browser = await playwright.request.newContext();
		try {
			await deleteMedia( requestUtils, map.en );
			expect( ( await browser.get( url ) ).status() ).toBe( 200 );
			await deleteMedia( requestUtils, map.de );
			expect( ( await browser.get( url ) ).status() ).toBe( 404 );
		} finally {
			await browser.dispose();
		}
	} );
} );
