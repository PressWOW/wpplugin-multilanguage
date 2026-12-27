/**
 * Deterministic creation faults and recoverable media jobs.
 *
 * @package
 */

const fs = require( 'node:fs' );
const os = require( 'node:os' );
const path = require( 'node:path' );

const { test, expect } = require( '../../utils/site' );
const {
	createPostTranslation,
	createTermTranslation,
	inspectFixture,
	mediaAction,
	setFault,
	updateSettings,
} = require( '../../utils/fixtures' );
const {
	configureMedia,
	createFixtures,
	jobs,
	runToTerminal,
} = require( '../media/_setup' );

const IMAGE = path.resolve(
	__dirname,
	'../../../../node_modules/playwright-core/lib/server/chromium/appIcon.png'
);

test.describe( 'deterministic faults and retries', () => {
	test( 'rolls back failed post and term creation while retaining durable observer results', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		await updateSettings( requestUtils, {
			action: 'set_taxonomy_mode',
			object_type: 'category',
			mode: 'linked',
		} );
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			exact_title: 'Fault source',
		} );
		const term = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: 'category',
			exact_name: 'Fault term',
		} );

		await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.ids[ 0 ] }`,
			method: 'POST',
			data: { title: '[PWMLANG E2E FAULT] post' },
		} );
		await setFault( requestUtils, 'post_insert', true );
		await expect(
			createPostTranslation( requestUtils, post.ids[ 0 ], 'de' )
		).rejects.toMatchObject( { code: expect.any( String ) } );
		await setFault( requestUtils, 'post_insert', false );
		expect(
			( await inspectFixture( requestUtils, 'post', post.ids[ 0 ] ) )
				.translations
		).toEqual( { en: post.ids[ 0 ] } );

		await requestUtils.rest( {
			path: `/wp/v2/categories/${ term.ids[ 0 ] }`,
			method: 'POST',
			data: { name: '[PWMLANG E2E FAULT] term' },
		} );
		await setFault( requestUtils, 'term_insert', true );
		await expect(
			createTermTranslation(
				requestUtils,
				term.ids[ 0 ],
				'category',
				'de'
			)
		).rejects.toMatchObject( { code: expect.any( String ) } );
		await setFault( requestUtils, 'term_insert', false );

		await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.ids[ 0 ] }`,
			method: 'POST',
			data: { title: 'Durable observer source' },
		} );
		await setFault( requestUtils, 'translation_observer', true );
		const translated = await createPostTranslation(
			requestUtils,
			post.ids[ 0 ],
			'de'
		);
		await setFault( requestUtils, 'translation_observer', false );
		expect( getPostId( translated ) ).toBeGreaterThan( 0 );
		expect(
			( await inspectFixture( requestUtils, 'post', post.ids[ 0 ] ) )
				.translations.de
		).toBe( getPostId( translated ) );
	} );

	test( 'surfaces core upload failure without leaving attachment IDs', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const before = await inspectFixture( requestUtils, 'state' );
		const file = path.join(
			os.tmpdir(),
			`pwmlang-e2e-fault-upload-${ process.pid }.png`
		);
		fs.copyFileSync( IMAGE, file );
		await setFault( requestUtils, 'upload', true );
		try {
			await expect(
				requestUtils.uploadMedia( file )
			).rejects.toBeDefined();
		} finally {
			await setFault( requestUtils, 'upload', false );
			fs.unlinkSync( file );
		}
		const after = await inspectFixture( requestUtils, 'state' );
		expect( after.posts ).toBe( before.posts );
		expect( after.post_memberships ).toBe( before.post_memberships );
	} );

	test( 'reports failed attachment IDs and completes after the file reference is repaired and retried', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		const fixture = await createFixtures( requestUtils, 'attachments', {
			count: 1,
			title: 'Recoverable attachment',
		} );
		await mediaAction(
			requestUtils,
			'break-file-reference',
			fixture.ids[ 0 ]
		);
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'attachment',
			mode: 'linked',
		} );
		const queued = ( await jobs( requestUtils ) ).filter( ( job ) =>
			job.type.includes( 'attachment' )
		);
		expect( queued.length ).toBeGreaterThan( 0 );
		const outcomes = [];
		for ( const job of queued ) {
			outcomes.push( await runToTerminal( requestUtils, job.id ) );
		}
		const failedJobs = outcomes.filter( ( job ) =>
			job.failed_ids.includes( fixture.ids[ 0 ] )
		);
		const failed = failedJobs[ 0 ];
		expect( failed ).toBeDefined();
		expect( failed.status ).toBe( 'failed' );
		expect( failed.failed_ids ).toContain( fixture.ids[ 0 ] );

		await mediaAction(
			requestUtils,
			'restore-file-reference',
			fixture.ids[ 0 ]
		);
		for ( const failedJob of failedJobs ) {
			await requestUtils.rest( {
				path: `/pwmlang/v1/jobs/${ failedJob.id }/retry`,
				method: 'POST',
			} );
			const complete = await runToTerminal( requestUtils, failedJob.id );
			expect( complete.status ).toBe( 'complete' );
			expect( complete.failed_ids ).toEqual( [] );
		}
		expect(
			Object.keys(
				(
					await inspectFixture(
						requestUtils,
						'attachment',
						fixture.ids[ 0 ]
					)
				).translations
			).sort()
		).toEqual( [ 'de', 'en' ] );
	} );
} );

function getPostId( translation ) {
	return Number( translation.id );
}
