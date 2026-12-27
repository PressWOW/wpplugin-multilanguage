const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	createPostTranslation,
	createTermTranslation,
	inspectFixture,
	setFault,
} = require( '../../utils/fixtures' );
const { jobs, runJob, runPendingJobs } = require( '../media/_setup' );

const languages = [
	{
		code: 'en',
		locale: 'en_US',
		name: 'English',
		native_name: 'English',
		direction: 'ltr',
		flag: 'en',
		active: true,
		position: 0,
	},
	{
		code: 'de',
		locale: 'de_DE',
		name: 'German',
		native_name: 'Deutsch',
		direction: 'ltr',
		flag: 'de',
		active: true,
		position: 1,
	},
];

async function openContentTypes( page ) {
	await page.goto(
		'/wp-admin/options-general.php?page=pwmlang-settings&tab=content'
	);
	await expect(
		page.getByRole( 'heading', { name: 'Post types' } )
	).toBeVisible();
}

function modeControl( page, name, value ) {
	return page.locator( `input[name="${ name }"][value="${ value }"]` );
}

async function tableCellPadding( page ) {
	return page
		.locator(
			'.pwmlang-settings .widefat th, .pwmlang-settings .widefat td'
		)
		.evaluateAll( ( cells ) => [
			...new Set(
				cells.map( ( cell ) => {
					const style = window.getComputedStyle( cell );
					return `${ style.paddingLeft } ${ style.paddingRight }`;
				} )
			),
		] );
}

test.describe( 'content type settings', () => {
	test( 'starts disabled and cannot enable without an active default', async ( {
		page,
	} ) => {
		await openContentTypes( page );
		await expect(
			modeControl( page, 'post_type_modes[post]', 'off' )
		).toBeChecked();
		await expect(
			modeControl( page, 'post_type_modes[page]', 'off' )
		).toBeChecked();
		await expect(
			modeControl( page, 'post_type_modes[post]', 'linked' )
		).toBeDisabled();
		await expect(
			page.getByRole( 'link', { name: 'Go to Languages' } )
		).toBeVisible();
		expect( await tableCellPadding( page ) ).toEqual( [ '16px 16px' ] );

		await page.setViewportSize( { width: 760, height: 900 } );
		expect( await tableCellPadding( page ) ).toEqual( [ '16px 16px' ] );
	} );

	test( 'offers multilingual modes only for eligible Gutenberg post types', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
		} );
		await openContentTypes( page );

		await expect(
			page.locator( 'input[name="post_type_modes[pwmlang_e2e_classic]"]' )
		).toHaveCount( 0 );

		for ( const postType of [ 'attachment', 'pwmlang_e2e_book' ] ) {
			await expect(
				page.locator( `input[name="post_type_modes[${ postType }]"]` )
			).toHaveCount( 3 );
		}

		await page
			.getByRole( 'button', { name: 'Save content types' } )
			.click();
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Settings saved'
		);
	} );

	test( 'enables each supported kind and queues default-language backfills', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
		} );
		const posts = await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: '',
			post_type: 'post',
		} );
		const terms = await createFixtures( requestUtils, 'terms', {
			count: 2,
			language: '',
			taxonomy: 'category',
		} );
		await setFault( requestUtils, 'single_item_batches', true );
		await openContentTypes( page );
		for ( const name of [
			'post_type_modes[post]',
			'post_type_modes[page]',
			'post_type_modes[attachment]',
			'post_type_modes[pwmlang_e2e_book]',
			'taxonomy_modes[category]',
			'taxonomy_modes[post_tag]',
			'taxonomy_modes[pwmlang_e2e_topic]',
		] ) {
			const mode = modeControl( page, name, 'linked' );
			if ( await mode.count() ) {
				await mode.check();
			}
		}
		await page
			.getByRole( 'button', { name: 'Save content types' } )
			.click();

		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Settings saved'
		);
		const state = await inspectFixture( requestUtils, 'state' );
		expect( state.post_type_modes ).toMatchObject( {
			post: 'linked',
			page: 'linked',
			attachment: 'linked',
		} );
		expect( state.taxonomy_modes ).toMatchObject( {
			category: 'linked',
			post_tag: 'linked',
		} );
		const backfills = ( await jobs( requestUtils ) ).filter(
			( job ) => 'type-backfill' === job.type
		);
		expect( backfills.length ).toBeGreaterThanOrEqual( 2 );
		const observedRuns = [];
		for ( const job of backfills ) {
			for ( let attempt = 0; attempt < 250; attempt++ ) {
				const run = await runJob( requestUtils, job.id );
				observedRuns.push( run );
				if (
					0 < run.processed ||
					[ 'complete', 'failed' ].includes( run.status )
				) {
					break;
				}
			}
		}
		expect( observedRuns.some( ( job ) => 0 < job.processed ) ).toBe(
			true
		);
		expect(
			observedRuns.some(
				( job ) => 0 < job.processed && 'pending' === job.status
			)
		).toBe( true );
		await runPendingJobs( requestUtils );
		await setFault( requestUtils, 'single_item_batches', false );
		for ( const id of posts.ids ) {
			expect(
				( await inspectFixture( requestUtils, 'post', id ) ).language
			).toBe( 'en' );
		}
		for ( const id of terms.ids ) {
			expect(
				( await inspectFixture( requestUtils, 'term', id ) ).language
			).toBe( 'en' );
		}
		const completed = ( await jobs( requestUtils ) ).filter(
			( job ) => 'type-backfill' === job.type
		);
		expect( completed.every( ( job ) => 'complete' === job.status ) ).toBe(
			true
		);
	} );

	test( 'disabling a type preserves assigned languages and removes its controls', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'post' ],
		} );
		const fixture = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
		} );
		await openContentTypes( page );
		await modeControl( page, 'post_type_modes[post]', 'off' ).check();
		await page
			.getByRole( 'button', { name: 'Save content types' } )
			.click();
		const post = await inspectFixture(
			requestUtils,
			'post',
			fixture.ids[ 0 ]
		);
		expect( post.language ).toBe( 'de' );
		await page.goto( '/wp-admin/edit.php' );
		await expect(
			page.getByRole( 'columnheader', { name: /translation/i } )
		).toHaveCount( 0 );
	} );

	test( 'saves Integrated in the UI and preserves raw tagged content across mode transitions', async ( {
		editor,
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'post' ],
			taxonomies: [ 'category' ],
		} );
		const rawTitle = '[de]Roh[/de][en]Raw[/en]';
		const rawTerm = '[de]Thema[/de][en]Topic[/en]';
		const rawContent =
			'<!-- wp:paragraph --><p>[de]Gespeicherter Block[/de][en]Saved block[/en]</p><!-- /wp:paragraph -->';
		const rawDescription =
			'[de]Gespeicherte Beschreibung[/de][en]Saved description[/en]';
		const unique = Date.now().toString( 36 );
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'draft',
			exact_title: rawTitle,
		} );
		const term = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: 'category',
			exact_name: `Membership topic ${ unique }`,
			exact_slug: `membership-topic-${ unique }`,
		} );
		await createPostTranslation( requestUtils, post.ids[ 0 ], 'de' );
		const translatedTerm = await createTermTranslation(
			requestUtils,
			term.ids[ 0 ],
			'category',
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/categories/${ translatedTerm.id }`,
			method: 'POST',
			data: { slug: `membership-topic-${ unique }-de` },
		} );
		const membershipsBefore = await inspectFixture( requestUtils, 'state' );
		expect( membershipsBefore.post_memberships ).toBeGreaterThanOrEqual(
			1
		);
		expect( membershipsBefore.term_memberships ).toBeGreaterThanOrEqual(
			1
		);

		await openContentTypes( page );
		await modeControl(
			page,
			'post_type_modes[post]',
			'integrated'
		).check();
		await modeControl(
			page,
			'taxonomy_modes[category]',
			'integrated'
		).check();
		await page
			.getByRole( 'button', { name: 'Save content types' } )
			.click();
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Settings saved'
		);
		let state = await inspectFixture( requestUtils, 'state' );
		expect( state.post_type_modes.post ).toBe( 'integrated' );
		expect( state.taxonomy_modes.category ).toBe( 'integrated' );

		await page.goto(
			`/wp-admin/post.php?post=${ post.ids[ 0 ] }&action=edit`
		);
		const closeGuide = page.getByRole( 'button', { name: 'Close' } );
		if ( await closeGuide.isVisible() ) {
			await closeGuide.click();
		}
		await editor.setContent( rawContent );
		await editor.saveDraft();
		const savedPost = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.ids[ 0 ] }?context=edit`,
			method: 'GET',
		} );
		expect( savedPost.content.raw ).toContain(
			'[de]Gespeicherter Block[/de]'
		);
		expect( savedPost.content.raw ).toContain( '[en]Saved block[/en]' );
		expect( savedPost.content.raw ).toContain( '<!-- wp:paragraph -->' );

		await page.goto(
			`/wp-admin/term.php?taxonomy=category&tag_ID=${ term.ids[ 0 ] }&post_type=post`
		);
		await page.locator( '#name' ).fill( rawTerm );
		await page.locator( '#description' ).fill( rawDescription );
		await Promise.all( [
			page.waitForNavigation(),
			page.getByRole( 'button', { name: 'Update' } ).click(),
		] );

		await openContentTypes( page );
		await modeControl( page, 'post_type_modes[post]', 'off' ).check();
		await modeControl( page, 'taxonomy_modes[category]', 'off' ).check();
		await page
			.getByRole( 'button', { name: 'Save content types' } )
			.click();
		await modeControl( page, 'post_type_modes[post]', 'linked' ).check();
		await modeControl( page, 'taxonomy_modes[category]', 'linked' ).check();
		await page
			.getByRole( 'button', { name: 'Save content types' } )
			.click();

		state = await inspectFixture( requestUtils, 'state' );
		expect( state.post_type_modes.post ).toBe( 'linked' );
		expect( state.taxonomy_modes.category ).toBe( 'linked' );
		expect( state.post_memberships ).toBe(
			membershipsBefore.post_memberships
		);
		expect( state.term_memberships ).toBe(
			membershipsBefore.term_memberships
		);
		expect(
			( await inspectFixture( requestUtils, 'post', post.ids[ 0 ] ) )
				.title
		).toBe( rawTitle );
		expect(
			( await inspectFixture( requestUtils, 'term', term.ids[ 0 ] ) ).name
		).toBe( rawTerm );
		const savedTerm = await requestUtils.rest( {
			path: `/wp/v2/categories/${ term.ids[ 0 ] }?context=edit`,
			method: 'GET',
		} );
		expect( savedTerm.description ).toBe( rawDescription );
	} );

	test( 'failed jobs are visible and retryable from Background Tasks', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
		} );
		await createFixtures(
			requestUtils,
			'jobs',
			{ count: 1, state: 'failed', marker: 'content-retry' },
			true
		);
		await page.goto(
			'/wp-admin/options-general.php?page=pwmlang-settings&tab=operations'
		);
		const job = page
			.locator( '[data-pwmlang-job-id]' )
			.filter( { hasText: 'Failed' } )
			.first();
		await expect( job ).toContainText( /failed/i );
		await job.getByRole( 'button', { name: /retry/i } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Settings saved'
		);
	} );
} );
