const { expect, test } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );
const { axe } = require( '../utils/accessibility' );

const { LANGUAGES: L } = fx;
const TAX = 'pwmlang_e2e_topic';

const openCopyRules = async ( page ) => {
	await page.goto(
		'/wp-admin/options-general.php?page=pwmlang-settings&tab=fields'
	);
	await expect( page.locator( '[data-pwmlang-settings]' ) ).toBeVisible();
};
const section = ( page, heading ) =>
	page
		.locator( '.pwmlang-fields' )
		.filter( { has: page.getByRole( 'heading', { name: heading } ) } );
const saveRules = async ( page ) => {
	await Promise.all( [
		page.waitForNavigation(),
		page.getByRole( 'button', { name: 'Save field behavior' } ).click(),
	] );
	await expect( page.locator( '.notice-success' ) ).toBeVisible();
};

test.describe( 'copy rules settings', () => {
	test( 'meets WCAG A/AA, exposes safe controls, and applies saved post copy/sync rules bidirectionally', async ( {
		page,
		requestUtils: r,
	}, testInfo ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'post', 'page', 'attachment' ],
			taxonomies: [ 'category' ],
		} );
		await openCopyRules( page );

		const posts = section( page, 'Posts' );
		for ( const field of [ 'title', 'content', 'excerpt' ] ) {
			await expect(
				posts.locator(
					`input[name="fields[post][post][copy][]"][value="${ field }"]`
				)
			).toBeChecked();
		}
		const postFieldValues = await posts
			.locator( 'input[type="checkbox"]' )
			.evaluateAll( ( inputs ) =>
				Array.from(
					new Set( inputs.map( ( i ) => i.value.toLowerCase() ) )
				)
			);
		expect( postFieldValues ).not.toContain( 'guid' );
		expect( postFieldValues ).not.toContain( 'id' );
		expect( postFieldValues ).toContain( 'publication_date' );
		expect( postFieldValues ).toContain( 'taxonomy_assignments' );
		await axe( page, testInfo, '[data-pwmlang-settings]' );

		await posts
			.locator(
				'input[name="fields[post][post][link][]"][value="status"]'
			)
			.check();
		await posts
			.getByLabel( 'Copy Taxonomy assignments to a new translation' )
			.check();
		await saveRules( page );

		const mappedEnId = await fx.termBy(
			r,
			'en',
			'Mapped News EN',
			'mapped-news-en'
		);
		const mappedDe = await fx.createTermTranslation(
			r,
			mappedEnId,
			'category',
			'de'
		);
		const unmappedId = await fx.termBy(
			r,
			'en',
			'Unmapped Only EN',
			'unmapped-only-en'
		);
		const srcId = await fx.seedPost( r, {
			language: 'en',
			taxonomy: 'category',
			term_ids: [ mappedEnId, unmappedId ],
		} );
		const tr = await fx.createPostTranslation( r, srcId, 'de' );

		const target = await fx.editGet( r, 'posts', tr.id );
		expect( target.categories ).toEqual( [ mappedDe.id ] );
		expect( target.categories ).not.toContain( unmappedId );

		const sync = async ( writeId, readId, status ) => {
			await fx.restPost( r, `/wp/v2/posts/${ writeId }`, { status } );
			expect( ( await fx.editGet( r, 'posts', readId ) ).status ).toBe(
				status
			);
		};
		await sync( tr.id, tr.id, 'publish' );
		await sync( srcId, tr.id, 'draft' );
		await sync( tr.id, srcId, 'publish' );
		await sync( tr.id, srcId, 'draft' );
	} );

	test( 'saves term and media sync rules in the UI and synchronizes bidirectionally', async ( {
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'post', 'attachment' ],
			taxonomies: [ TAX ],
		} );
		await openCopyRules( page );
		await section( page, 'E2E Topics' )
			.getByLabel( 'Keep Name synchronized' )
			.check();
		const media = section( page, 'Media' );
		await media.getByLabel( 'Keep Title synchronized' ).check();
		await media
			.getByLabel( 'Keep E2E attachment note synchronized' )
			.check();
		await saveRules( page );

		const srcTermId = await fx.termBy(
			r,
			'en',
			'Linked term source',
			'linked-term-source',
			{ taxonomy: TAX }
		);
		const tgtTerm = await fx.createTermTranslation(
			r,
			srcTermId,
			TAX,
			'de'
		);
		await fx.restPost( r, `/wp/v2/${ TAX }/${ tgtTerm.id }`, {
			name: 'German-origin synced term',
		} );
		await expect
			.poll( async () => ( await fx.editGet( r, TAX, srcTermId ) ).name )
			.toBe( 'German-origin synced term' );

		const attId = await fx.seedAtt( r, {
			language: 'en',
			title: 'Configured attachment',
		} );
		const map = await fx.postTranslationMap( r, attId );
		await fx.restPost( r, `/wp/v2/media/${ map.de }`, {
			title: 'German linked title',
			meta: { pwmlang_e2e_attachment_note: 'German linked note' },
		} );
		const enMedia = await fx.editGet( r, 'media', map.en );
		expect( [
			enMedia.title.raw,
			enMedia.meta.pwmlang_e2e_attachment_note,
		] ).toEqual( [ 'German linked title', 'German linked note' ] );
	} );
} );
