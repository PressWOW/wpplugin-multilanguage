/**
 * Staged language code changes, deletion, cancellation, and freeze semantics.
 *
 * @package
 */

const { test, expect, gotoSite } = require( '../../utils/site' );
const path = require( 'node:path' );
const {
	createPostTranslation,
	createTermTranslation,
	setFault,
} = require( '../../utils/fixtures' );
const {
	configureMedia,
	createFixtures,
	inspectFixture,
	updateSettings,
	jobs,
	runJob,
	runPendingJobs,
} = require( '../media/_setup' );

const IMAGE = path.resolve(
	__dirname,
	'../../../../node_modules/playwright-core/lib/server/chromium/appIcon.png'
);

function adminReferer() {
	return new URL( '/wp-admin/options-general.php', process.env.WP_BASE_URL )
		.href;
}

async function selectAdminLanguage( page, code ) {
	await page.goto( '/wp-admin/' );
	const link = page.locator(
		`#wp-admin-bar-pwmlang-language-${ code } > .ab-item`
	);
	const href = await link.getAttribute( 'href' );
	expect( href ).toBeTruthy();
	await page.goto( href );
}

test.describe( 'staged language operations', () => {
	test( 'migrates every persisted surface through observable stages while old-code reads stay authoritative', async ( {
		page,
		playwright,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		await updateSettings( requestUtils, {
			action: 'set_taxonomy_mode',
			object_type: 'category',
			mode: 'linked',
		} );
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Staged code migration',
			slug_prefix: 'staged-code-migration',
		} );
		await createPostTranslation( requestUtils, post.ids[ 0 ], 'en' );
		const term = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'de',
			taxonomy: 'category',
			exact_name: 'Staged German term',
		} );
		await createTermTranslation(
			requestUtils,
			term.ids[ 0 ],
			'category',
			'en'
		);
		const comments = await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: post.ids[ 0 ],
			status: '1',
		} );
		const uploaded = await requestUtils.uploadMedia( IMAGE );
		const uploadedState = await inspectFixture(
			requestUtils,
			'attachment',
			uploaded.id
		);
		const germanAttachment = uploadedState.translations.de;
		const queuedProbe = await createFixtures(
			requestUtils,
			'jobs',
			{
				count: 1,
				state: 'failed',
				marker: 'language-reference',
				language: 'de',
			},
			true
		);
		await selectAdminLanguage( page, 'de' );
		await requestUtils.rest( {
			path: '/wp/v2/settings',
			method: 'POST',
			headers: { Referer: adminReferer() },
			data: { title: 'German staged option' },
		} );
		const before = await inspectFixture(
			requestUtils,
			'post',
			post.ids[ 0 ]
		);
		await updateSettings( requestUtils, {
			action: 'change_code',
			code: 'de',
			target_code: 'fr',
		} );
		const operation = ( await jobs( requestUtils ) ).find(
			( job ) => job.type === 'language-code-change'
		);
		expect( operation ).toBeDefined();
		await setFault( requestUtils, 'single_item_batches', true );

		const oldRead = await requestUtils.rest( {
			path: `/wp/v2/posts?include=${ post.ids[ 0 ] }&language=de&context=edit`,
			method: 'GET',
		} );
		const dualRead = await requestUtils.rest( {
			path: `/wp/v2/posts?include=${ post.ids[ 0 ] }&language=fr&context=edit`,
			method: 'GET',
		} );
		expect( oldRead.map( ( item ) => item.id ) ).toContain( post.ids[ 0 ] );
		expect( dualRead.map( ( item ) => item.id ) ).toContain(
			post.ids[ 0 ]
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.ids[ 0 ] }`,
			method: 'POST',
			data: { title: 'Write through old code while staged' },
		} );
		expect(
			(
				await gotoSite( page, new URL( before.exact_url ).pathname )
			).status()
		).toBe( 200 );

		const phases = new Set();
		let result = operation;
		for ( let attempt = 0; attempt < 100; attempt++ ) {
			result = await runJob( requestUtils, operation.id );
			const raw = (
				await inspectFixture( requestUtils, 'jobs' )
			).jobs.find( ( job ) => job.id === operation.id );
			if ( Number.isInteger( raw?.payload?.phase ) ) {
				phases.add( raw.payload.phase );
			}
			if ( [ 'complete', 'failed' ].includes( result.status ) ) {
				break;
			}
		}
		await setFault( requestUtils, 'single_item_batches', false );
		expect( result.status ).toBe( 'complete' );
		expect( phases ).toEqual( new Set( [ 0, 1, 2, 3, 4, 5, 6, 7, 8, 9 ] ) );
		const after = await inspectFixture(
			requestUtils,
			'post',
			post.ids[ 0 ]
		);
		expect( after.language ).toBe( 'fr' );
		expect(
			( await inspectFixture( requestUtils, 'term', term.ids[ 0 ] ) )
				.language
		).toBe( 'fr' );
		expect(
			(
				await inspectFixture(
					requestUtils,
					'comment',
					comments.ids[ 0 ]
				)
			).language
		).toBe( 'fr' );
		expect(
			(
				await inspectFixture(
					requestUtils,
					'attachment',
					germanAttachment
				)
			).language
		).toBe( 'fr' );
		const context = await requestUtils.rest( {
			path: '/pwmlang/v1/context',
			method: 'GET',
			headers: { Referer: adminReferer() },
		} );
		expect( context.language ).toBe( 'fr' );
		const settings = await requestUtils.rest( {
			path: '/wp/v2/settings',
			method: 'GET',
			headers: { Referer: adminReferer() },
		} );
		expect( settings.title ).toBe( 'German staged option' );
		const migratedProbe = (
			await inspectFixture( requestUtils, 'jobs' )
		).jobs.find( ( job ) => job.id === queuedProbe.ids[ 0 ] );
		expect( migratedProbe.payload.language ).toBe( 'fr' );
		expect(
			( await gotoSite( page, `/fr/${ after.slug }/` ) ).status()
		).toBe( 200 );
		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		try {
			const obsolete = await anonymous.get( `/de/${ after.slug }/`, {
				maxRedirects: 0,
			} );
			expect( obsolete.status() ).toBe( 404 );
			expect( obsolete.headers().location ).toBeUndefined();
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'cancels a partially progressed code change through repeat-safe inverse batches', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		await createFixtures( requestUtils, 'posts', {
			count: 3,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Cancellation fixture',
			slug_prefix: 'cancellation-fixture',
		} );
		await setFault( requestUtils, 'single_item_batches', true );
		await updateSettings( requestUtils, {
			action: 'change_code',
			code: 'de',
			target_code: 'fr',
		} );
		const operation = ( await jobs( requestUtils ) ).find(
			( job ) => job.type === 'language-code-change'
		);
		await runJob( requestUtils, operation.id );

		await page.goto(
			'/wp-admin/options-general.php?page=pwmlang-settings&tab=operations'
		);
		const operationRow = page.locator(
			`[data-pwmlang-job-id="${ operation.id }"]`
		);
		await operationRow.getByRole( 'button', { name: 'Cancel' } ).click();
		await setFault( requestUtils, 'single_item_batches', false );
		await runPendingJobs( requestUtils );

		const languages = await requestUtils.rest( {
			path: '/pwmlang/v1/languages?active=false',
			method: 'GET',
		} );
		expect( languages.map( ( language ) => language.code ) ).toContain(
			'de'
		);
		expect( languages.map( ( language ) => language.code ) ).not.toContain(
			'fr'
		);
		const german = await requestUtils.rest( {
			path: '/wp/v2/posts?language=de&context=edit&per_page=100',
			method: 'GET',
		} );
		expect( german ).toHaveLength( 3 );
	} );

	test( 'deletes by reassignment across every surface, detaching occupied groups and suffixing collisions', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		await updateSettings( requestUtils, {
			action: 'set_taxonomy_mode',
			object_type: 'category',
			mode: 'linked',
		} );
		const english = await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Deleted language content',
			slug_prefix: 'deleted-language-content',
		} );
		const translatedPost = await createPostTranslation(
			requestUtils,
			english.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ translatedPost.id }`,
			method: 'POST',
			data: { slug: 'deletion-collision' },
		} );
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ english.ids[ 0 ] }`,
			method: 'POST',
			data: { slug: 'deletion-collision' },
		} );
		const term = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: 'category',
			exact_name: 'Deletion collision',
			exact_slug: 'deletion-collision',
		} );
		const translatedTerm = await createTermTranslation(
			requestUtils,
			term.ids[ 0 ],
			'category',
			'de'
		);
		const comments = await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: english.ids[ 0 ],
			status: '1',
		} );
		const uploaded = await requestUtils.uploadMedia( IMAGE );
		const mediaBefore = await inspectFixture(
			requestUtils,
			'attachment',
			uploaded.id
		);
		const englishAttachment = mediaBefore.translations.en;
		const germanAttachment = mediaBefore.translations.de;
		const queuedProbe = await createFixtures(
			requestUtils,
			'jobs',
			{
				count: 1,
				state: 'failed',
				marker: 'deleted-language-reference',
				language: 'en',
			},
			true
		);
		await selectAdminLanguage( page, 'en' );
		await requestUtils.rest( {
			path: '/wp/v2/settings',
			method: 'POST',
			headers: { Referer: adminReferer() },
			data: { title: 'Reassigned English option' },
		} );
		await expect(
			updateSettings( requestUtils, {
				action: 'delete_language',
				code: 'en',
				replacement: '',
			} )
		).rejects.toMatchObject( { code: 'rest_invalid_param' } );
		await updateSettings( requestUtils, {
			action: 'set_default',
			code: 'de',
		} );

		await updateSettings( requestUtils, {
			action: 'delete_language',
			code: 'en',
			replacement: 'de',
		} );
		const operation = ( await jobs( requestUtils ) ).find(
			( job ) => job.type === 'language-delete'
		);
		expect( operation ).toBeDefined();
		await expect(
			createFixtures( requestUtils, 'posts', {
				count: 1,
				language: 'en',
				post_type: 'post',
				status: 'publish',
				title_prefix: 'Blocked staged write',
				slug_prefix: 'blocked-staged-write',
			} )
		).rejects.toMatchObject( { code: expect.any( String ) } );

		await runPendingJobs( requestUtils );
		const state = await inspectFixture( requestUtils, 'state' );
		expect( state.languages ).toEqual( [ 'de' ] );
		expect( state.default_language ).toBe( 'de' );
		for ( const id of english.ids ) {
			const post = await inspectFixture( requestUtils, 'post', id );
			expect( post.language ).toBe( 'de' );
		}
		const reassigned = await inspectFixture(
			requestUtils,
			'post',
			english.ids[ 0 ]
		);
		expect( reassigned.slug ).not.toBe( 'deletion-collision' );
		expect( reassigned.translations ).toEqual( [] );
		expect(
			( await inspectFixture( requestUtils, 'post', translatedPost.id ) )
				.language
		).toBe( 'de' );
		const reassignedTerm = await inspectFixture(
			requestUtils,
			'term',
			term.ids[ 0 ]
		);
		expect( reassignedTerm.language ).toBe( 'de' );
		expect( reassignedTerm.slug ).not.toBe( 'deletion-collision' );
		expect(
			( await inspectFixture( requestUtils, 'term', translatedTerm.id ) )
				.language
		).toBe( 'de' );
		expect(
			(
				await inspectFixture(
					requestUtils,
					'comment',
					comments.ids[ 0 ]
				)
			).language
		).toBe( 'de' );
		expect(
			(
				await inspectFixture(
					requestUtils,
					'attachment',
					englishAttachment
				)
			).language
		).toBe( 'de' );
		expect(
			(
				await inspectFixture(
					requestUtils,
					'attachment',
					germanAttachment
				)
			).language
		).toBe( 'de' );
		expect(
			(
				await requestUtils.rest( {
					path: '/pwmlang/v1/context',
					method: 'GET',
					headers: { Referer: adminReferer() },
				} )
			).language
		).toBe( 'de' );
		expect(
			(
				await requestUtils.rest( {
					path: '/wp/v2/settings',
					method: 'GET',
					headers: { Referer: adminReferer() },
				} )
			).title
		).toBe( 'Reassigned English option' );
		const migratedProbe = (
			await inspectFixture( requestUtils, 'jobs' )
		).jobs.find( ( job ) => job.id === queuedProbe.ids[ 0 ] );
		expect( migratedProbe.payload.language ).toBe( 'de' );
	} );
} );
