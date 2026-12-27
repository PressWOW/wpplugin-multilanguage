/**
 * Resumable attachment backfills and active-language reconciliation.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const { setFault } = require( '../../utils/fixtures' );
const {
	additionalLanguage,
	configureMedia,
	createFixtures,
	updateSettings,
	attachmentMap,
	mediaItem,
	jobs,
	runJob,
	runPendingJobs,
} = require( './_setup' );

test.describe( 'attachment backfills', () => {
	test( 'clones existing media when attachment translation is enabled and is idempotent', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		const fixture = await createFixtures( requestUtils, 'attachments', {
			count: 2,
			title: 'Enable backfill',
		} );
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'attachment',
			mode: 'linked',
		} );
		await runPendingJobs( requestUtils );
		for ( const id of fixture.ids ) {
			expect(
				Object.keys( await attachmentMap( requestUtils, id ) ).sort()
			).toEqual( [ 'de', 'en' ] );
		}

		const before = await requestUtils.rest( {
			path: '/wp/v2/media?context=edit&language=all&per_page=100',
			method: 'GET',
		} );
		await runPendingJobs( requestUtils );
		const after = await requestUtils.rest( {
			path: '/wp/v2/media?context=edit&language=all&per_page=100',
			method: 'GET',
		} );
		expect( after.map( ( item ) => item.id ).sort() ).toEqual(
			before.map( ( item ) => item.id ).sort()
		);
	} );

	test( 'fills newly added and reactivated languages while uploads remain immediate', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const existing = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'New language backfill',
		} );
		await updateSettings( requestUtils, {
			action: 'add_language',
			language: additionalLanguage,
		} );
		const during = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Upload during backfill',
		} );
		expect(
			Object.keys( await attachmentMap( requestUtils, during.ids[ 0 ] ) )
		).toEqual( expect.arrayContaining( [ 'en', 'de', 'fr' ] ) );
		await runPendingJobs( requestUtils );
		expect(
			await attachmentMap( requestUtils, existing.ids[ 0 ] )
		).toHaveProperty( 'fr' );

		await updateSettings( requestUtils, {
			action: 'activate_language',
			code: 'fr',
			active: false,
		} );
		const inactive = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			language: 'en',
			title: 'Reactivation backfill',
		} );
		expect(
			await attachmentMap( requestUtils, inactive.ids[ 0 ] )
		).not.toHaveProperty( 'fr' );
		await updateSettings( requestUtils, {
			action: 'activate_language',
			code: 'fr',
			active: true,
		} );
		await runPendingJobs( requestUtils );
		expect(
			await attachmentMap( requestUtils, inactive.ids[ 0 ] )
		).toHaveProperty( 'fr' );
	} );

	test( 'copies the latest values when a delayed clone is created', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		const fixture = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			title: 'Old delayed value',
		} );
		await requestUtils.rest( {
			path: `/wp/v2/media/${ fixture.ids[ 0 ] }`,
			method: 'POST',
			data: {
				title: 'Latest delayed value',
				alt_text: 'Latest delayed alt',
			},
		} );
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'attachment',
			mode: 'linked',
		} );
		await runPendingJobs( requestUtils );
		const map = await attachmentMap( requestUtils, fixture.ids[ 0 ] );
		for ( const id of Object.values( map ) ) {
			const item = await mediaItem( requestUtils, id );
			expect( item.title.raw ).toBe( 'Latest delayed value' );
			expect( item.alt_text ).toBe( 'Latest delayed alt' );
		}
	} );

	test( 'exposes bounded progress across interruption and resumes from its durable cursor', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		await createFixtures( requestUtils, 'attachments', {
			count: 32,
			title: 'Bounded backfill',
		} );
		await setFault( requestUtils, 'single_item_batches', true );
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'attachment',
			mode: 'linked',
		} );
		const backfill = ( await jobs( requestUtils ) ).find( ( job ) =>
			job.type.includes( 'attachment' )
		);
		expect( backfill ).toBeDefined();

		const first = await runJob( requestUtils, backfill.id );
		expect( first.status ).toBe( 'pending' );
		expect( first.processed ).toBeGreaterThan( 0 );
		const durableCursor = first.cursor;

		const resumed = await runJob( requestUtils, backfill.id );
		expect( resumed.cursor ).toBeGreaterThan( durableCursor );
		await setFault( requestUtils, 'single_item_batches', false );
		await runPendingJobs( requestUtils );
		const complete = ( await jobs( requestUtils ) ).find(
			( job ) => job.id === backfill.id
		);
		expect( complete.status ).toBe( 'complete' );
		expect( complete.failed_ids ).toEqual( [] );
	} );
} );
