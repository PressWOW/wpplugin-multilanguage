/**
 * Durable background-job progress, failure visibility, and retry controls.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const { createFixtures } = require( '../../utils/fixtures' );
const {
	configureMedia,
	jobs,
	runJob,
	runPendingJobs,
} = require( '../media/_setup' );

test.describe( 'background job persistence', () => {
	test( 'persists progress between requests and drains queued work in bounded batches', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		await createFixtures( requestUtils, 'attachments', {
			count: 12,
			title: 'Durable job cursor',
		} );
		await requestUtils.rest( {
			path: '/pwmlang/v1/settings',
			method: 'POST',
			data: {
				action: 'set_post_type_mode',
				object_type: 'attachment',
				mode: 'linked',
			},
		} );
		const queued = ( await jobs( requestUtils ) ).find( ( job ) =>
			job.type.includes( 'attachment' )
		);
		expect( queued ).toBeDefined();
		const first = await runJob( requestUtils, queued.id );
		const reread = ( await jobs( requestUtils ) ).find(
			( job ) => job.id === queued.id
		);
		expect( reread.cursor ).toBe( first.cursor );
		expect( reread.processed ).toBe( first.processed );

		await runPendingJobs( requestUtils );
		const complete = ( await jobs( requestUtils ) ).find(
			( job ) => job.id === queued.id
		);
		expect( complete.status ).toBe( 'complete' );
		expect( complete.processed ).toBeGreaterThanOrEqual( 12 );
	} );

	test( 'keeps bounded failure details visible and resets them through the production retry endpoint', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		const seeded = await createFixtures(
			requestUtils,
			'jobs',
			{ count: 1, state: 'failed', marker: 'retry-browser-contract' },
			true
		);
		const failed = ( await jobs( requestUtils ) ).find(
			( job ) => job.id === seeded.ids[ 0 ]
		);
		expect( failed.status ).toBe( 'failed' );
		expect( failed.last_error.length ).toBeGreaterThan( 0 );
		expect( failed.failed_ids.length ).toBeLessThanOrEqual( 100 );

		const retried = await requestUtils.rest( {
			path: `/pwmlang/v1/jobs/${ failed.id }/retry`,
			method: 'POST',
		} );
		expect( retried.status ).toBe( 'pending' );
		expect( retried.last_error ).toBe( '' );
		expect( retried.failed_ids ).toEqual( [] );
	} );

	test( 'does not let one unsupported failed probe prevent later real work', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		await createFixtures(
			requestUtils,
			'jobs',
			{ count: 1, state: 'pending', marker: 'poison-browser-probe' },
			true
		);
		await createFixtures( requestUtils, 'attachments', {
			count: 2,
			title: 'Healthy work after probe',
		} );
		await requestUtils.rest( {
			path: '/pwmlang/v1/settings',
			method: 'POST',
			data: {
				action: 'set_post_type_mode',
				object_type: 'attachment',
				mode: 'linked',
			},
		} );

		const real = ( await jobs( requestUtils ) ).find( ( job ) =>
			job.type.includes( 'attachment' )
		);
		expect( real ).toBeDefined();
		await runJob( requestUtils, real.id );
		const persisted = ( await jobs( requestUtils ) ).find(
			( job ) => job.id === real.id
		);
		expect( [ 'pending', 'complete' ] ).toContain( persisted.status );
	} );
} );
