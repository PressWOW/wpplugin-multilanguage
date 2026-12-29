const { expect, test } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );
const { axe } = require( '../utils/accessibility' );

const { LANGUAGES: L } = fx;
const btn = ( root, name ) => root.getByRole( 'button', { name } );
const openContent = async ( page ) => {
	await page.goto(
		'/wp-admin/options-general.php?page=pwmlang-settings&tab=content'
	);
	await expect(
		page.getByRole( 'heading', { name: 'Post types' } )
	).toBeVisible();
};
const mode = ( page, name, val ) =>
	page.locator( `input[name="${ name }"][value="${ val }"]` );

test.describe( 'content types and background operations settings', () => {
	test( 'starts disabled without an active default language (WCAG A/AA), then exposes modes only for eligible Gutenberg post types', async ( {
		page,
		requestUtils: r,
	}, testInfo ) => {
		await openContent( page );
		await expect(
			mode( page, 'post_type_modes[post]', 'off' )
		).toBeChecked();
		await expect(
			mode( page, 'post_type_modes[page]', 'off' )
		).toBeChecked();
		await expect(
			mode( page, 'post_type_modes[post]', 'linked' )
		).toBeDisabled();
		await expect(
			page.getByRole( 'link', { name: 'Go to Languages' } )
		).toBeVisible();
		await axe( page, testInfo, '[data-pwmlang-settings]' );

		await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'post' ] } );
		await openContent( page );
		await expect(
			page.locator( 'input[name="post_type_modes[pwmlang_e2e_classic]"]' )
		).toHaveCount( 0 );
		for ( const pt of [ 'attachment', 'pwmlang_e2e_book' ] ) {
			await expect(
				page.locator( `input[name="post_type_modes[${ pt }]"]` )
			).toHaveCount( 3 );
		}
		await btn( page, 'Save content types' ).click();
		await expect( page.locator( '.notice-success' ) ).toBeVisible();

		const classicId = await fx.postBy( r, '', 'Classic CPT record', '', {
			post_type: 'pwmlang_e2e_classic',
		} );
		await page.goto( `/wp-admin/post.php?post=${ classicId }&action=edit` );
		await expect( page.locator( '#title' ) ).toHaveValue(
			'Classic CPT record'
		);
		await page.locator( '#title' ).fill( 'Classic CPT updated' );
		await Promise.all( [
			page.waitForNavigation(),
			page.locator( '#publish' ).click(),
		] );
		await expect( page.locator( '#title' ) ).toHaveValue(
			'Classic CPT updated'
		);
	} );

	test( 'backfills default languages, preserves language when disabled, and preserves raw content and memberships across mode transitions', async ( {
		editor,
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ] );
		const posts = await fx.createFixtures( r, 'posts', {
			count: 2,
			language: '',
			post_type: 'post',
		} );
		const terms = await fx.createFixtures( r, 'terms', {
			count: 2,
			language: '',
			taxonomy: 'category',
		} );

		const saveContent = async () => {
			await btn( page, 'Save content types' ).click();
			await expect( page.locator( '.notice-success' ) ).toBeVisible();
		};
		await openContent( page );
		for ( const name of [
			'post_type_modes[post]',
			'post_type_modes[page]',
			'post_type_modes[attachment]',
			'post_type_modes[pwmlang_e2e_book]',
			'taxonomy_modes[category]',
			'taxonomy_modes[post_tag]',
			'taxonomy_modes[pwmlang_e2e_topic]',
		] ) {
			const radio = mode( page, name, 'linked' );
			if ( await radio.count() ) {
				await radio.check();
			}
		}
		await saveContent();

		const settings = await fx.restGet( r, '/pwmlang/v1/settings' );
		expect( settings.post_type_modes ).toMatchObject( {
			post: 'linked',
			page: 'linked',
			attachment: 'linked',
		} );
		expect( settings.taxonomy_modes ).toMatchObject( {
			category: 'linked',
			post_tag: 'linked',
		} );
		expect(
			( await fx.restGet( r, '/pwmlang/v1/jobs' ) ).filter(
				( j ) => j.type === 'type-backfill'
			).length
		).toBeGreaterThanOrEqual( 2 );
		await fx.drainPendingJobs( r );

		for ( const id of posts.ids ) {
			expect( ( await fx.editGet( r, 'posts', id ) ).language ).toBe(
				'en'
			);
		}
		for ( const id of terms.ids ) {
			expect( ( await fx.editGet( r, 'categories', id ) ).language ).toBe(
				'en'
			);
		}

		await openContent( page );
		await mode( page, 'post_type_modes[post]', 'off' ).check();
		await btn( page, 'Save content types' ).click();
		await page.goto( '/wp-admin/edit.php' );
		await expect(
			page.getByRole( 'columnheader', { name: /translation/i } )
		).toHaveCount( 0 );
		await fx.updateSettings( r, {
			action: 'set_post_type_mode',
			object_type: 'post',
			mode: 'linked',
		} );
		expect(
			( await fx.editGet( r, 'posts', posts.ids[ 0 ] ) ).language
		).toBe( 'en' );

		const rawTitle = '[de]Roh[/de][en]Raw[/en]';
		const rawTerm = '[de]Thema[/de][en]Topic[/en]';
		const rawContent =
			'<!-- wp:paragraph --><p>[de]Gespeicherter Block[/de][en]Saved block[/en]</p><!-- /wp:paragraph -->';
		const rawDesc =
			'[de]Gespeicherte Beschreibung[/de][en]Saved description[/en]';
		const uniq = Date.now().toString( 36 );
		const postId = await fx.postBy( r, 'en', rawTitle, '', {
			status: 'draft',
		} );
		const termId = await fx.termBy(
			r,
			'en',
			`Membership topic ${ uniq }`,
			`membership-topic-${ uniq }`
		);
		const trPost = await fx.createPostTranslation( r, postId, 'de' );
		const trTerm = await fx.createTermTranslation(
			r,
			termId,
			'category',
			'de'
		);
		await fx.restPost( r, `/wp/v2/categories/${ trTerm.id }`, {
			slug: `membership-topic-${ uniq }-de`,
		} );

		const setModes = async ( m ) => {
			await openContent( page );
			await mode( page, 'post_type_modes[post]', m ).check();
			await mode( page, 'taxonomy_modes[category]', m ).check();
			await saveContent();
		};
		await setModes( 'integrated' );

		await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
		await fx.dismissWelcomeGuide( page );
		await editor.setContent( rawContent );
		await editor.saveDraft();

		await page.goto(
			`/wp-admin/term.php?taxonomy=category&tag_ID=${ termId }&post_type=post`
		);
		await page.locator( '#name' ).fill( rawTerm );
		await page.locator( '#description' ).fill( rawDesc );
		await Promise.all( [
			page.waitForNavigation(),
			btn( page, 'Update' ).click(),
		] );

		await setModes( 'off' );
		await setModes( 'linked' );

		const savedPost = await fx.editGet( r, 'posts', postId );
		expect( savedPost.title.raw ).toBe( rawTitle );
		expect( savedPost.content.raw ).toContain(
			'[de]Gespeicherter Block[/de]'
		);
		expect(
			Object.values( await fx.postTranslationMap( r, postId ) )
		).toContain( trPost.id );

		const savedTerm = await fx.editGet( r, 'categories', termId );
		expect( [ savedTerm.name, savedTerm.description ] ).toEqual( [
			rawTerm,
			rawDesc,
		] );
		const tGrp = await fx.restGet(
			r,
			`/pwmlang/v1/translations/term/${ termId }?taxonomy=category`
		);
		expect( tGrp.translations.map( ( i ) => i.id ) ).toContain( trTerm.id );
	} );

	test( 'meets WCAG A/AA on Background Tasks and cancels or retries jobs from the UI', async ( {
		page,
		requestUtils: r,
	}, testInfo ) => {
		await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'post' ] } );
		await fx.createFixtures( r, 'posts', {
			count: 2,
			language: 'de',
			post_type: 'post',
			status: 'publish',
		} );
		const seeded = await fx.createFixtures(
			r,
			'jobs',
			{ count: 1, state: 'failed', marker: 'ui-retry' },
			true
		);
		await fx.updateSettings( r, {
			action: 'change_code',
			code: 'de',
			target_code: 'fr',
		} );
		const codeChange = ( await fx.restGet( r, '/pwmlang/v1/jobs' ) ).find(
			( j ) => j.type === 'language-code-change'
		);
		expect( codeChange ).toBeDefined();

		const opsUrl =
			'/wp-admin/options-general.php?page=pwmlang-settings&tab=operations';
		await page.goto( opsUrl );
		const jobRow = page.locator(
			`[data-pwmlang-job-id="${ codeChange.id }"]`
		);
		await expect( jobRow ).toBeVisible();
		await axe( page, testInfo, '[data-pwmlang-settings]' );

		await btn( jobRow, 'Cancel' ).click();
		await expect( page.locator( '.notice-success' ) ).toBeVisible();
		await fx.drainPendingJobs( r );
		const codes = (
			await fx.restGet( r, '/pwmlang/v1/languages?active=false' )
		).map( ( l ) => l.code );
		expect( codes ).toContain( 'de' );
		expect( codes ).not.toContain( 'fr' );

		await page.goto( opsUrl );
		const failedRow = page.locator(
			`[data-pwmlang-job-id="${ seeded.ids[ 0 ] }"]`
		);
		await expect( failedRow ).toContainText( /failed/i );
		await btn( failedRow, /retry/i ).click();
		await expect( page.locator( '.notice-success' ) ).toBeVisible();
		expect(
			( await fx.restGet( r, '/pwmlang/v1/jobs' ) ).find(
				( j ) => j.id === seeded.ids[ 0 ]
			).status
		).toBe( 'pending' );
	} );
} );
