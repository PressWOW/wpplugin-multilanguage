/**
 * Term translation workflows through normal WordPress and production REST APIs.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	createTermTranslation,
	inspectFixture,
} = require( '../../utils/fixtures' );

const TAXONOMY = 'pwmlang_e2e_topic';

async function configure( requestUtils ) {
	await requestUtils.activatePlugin( 'presswow-multi-language' );
	await configureMultilanguage( requestUtils, {
		languages: [
			{
				code: 'en',
				locale: 'en_US',
				name: 'English',
				native_name: 'English',
				direction: 'ltr',
				position: 0,
				active: true,
				flag: 'en',
			},
			{
				code: 'de',
				locale: 'de_DE',
				name: 'German',
				native_name: 'Deutsch',
				direction: 'ltr',
				position: 1,
				active: true,
				flag: 'de',
			},
		],
		defaultLanguage: 'en',
		postTypes: [ 'post' ],
		taxonomies: [ TAXONOMY ],
	} );
}

test.describe( 'term translations', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await configure( requestUtils );
	} );

	test( 'normal term screens expose language columns and translation actions', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			exact_name: 'Services',
			exact_slug: 'services',
		} );

		await admin.visitAdminPage( `edit-tags.php?taxonomy=${ TAXONOMY }` );
		await expect(
			page.getByRole( 'heading', { name: /E2E Topics/i } )
		).toBeVisible();
		await expect(
			page
				.getByRole( 'columnheader', { name: 'English translation' } )
				.first()
		).toBeVisible();
		await expect(
			page
				.getByRole( 'columnheader', { name: 'Deutsch translation' } )
				.first()
		).toBeVisible();
		const row = page.getByRole( 'row', { name: /Services/ } );
		await expect(
			row.getByRole( 'link', { name: 'Edit English translation' } )
		).toBeVisible();
		await expect(
			row.locator( '.pwmlang-list-action--create' )
		).toBeVisible();

		await page.locator( '#tag-name' ).fill( 'Normal UI term' );
		await page.locator( '#tag-slug' ).fill( 'normal-ui-term' );
		await page.locator( '#submit' ).click();
		const createdRow = page.getByRole( 'row', { name: /Normal UI term/ } );
		await expect( createdRow ).toBeVisible();
		await Promise.all( [
			page.waitForNavigation(),
			createdRow
				.getByRole( 'link', { name: 'Normal UI term', exact: true } )
				.click(),
		] );
		await page.locator( '#name' ).fill( 'Normal UI term edited' );
		await Promise.all( [
			page.waitForNavigation(),
			page.getByRole( 'button', { name: 'Update' } ).click(),
		] );
		await expect( page.locator( '#name' ) ).toHaveValue(
			'Normal UI term edited'
		);
	} );

	test( 'creates, opens, unlinks, relinks, and changes a term language', async ( {
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			exact_name: 'Support',
			exact_slug: 'support',
		} );
		const created = await createTermTranslation(
			requestUtils,
			source.ids[ 0 ],
			TAXONOMY,
			'de'
		);
		expect( created.id ).toBeGreaterThan( 0 );

		const lookup = await requestUtils.rest( {
			path: `/pwmlang/v1/translations/term/${ source.ids[ 0 ] }?taxonomy=${ TAXONOMY }`,
			method: 'GET',
		} );
		expect(
			Object.fromEntries(
				lookup.translations.map( ( item ) => [
					item.language,
					item.id,
				] )
			)
		).toEqual( { en: source.ids[ 0 ], de: created.id } );

		const unlinked = await requestUtils.rest( {
			path: `/pwmlang/v1/translations/term/${ created.id }/link?taxonomy=${ TAXONOMY }`,
			method: 'DELETE',
		} );
		expect( unlinked.translations ).toEqual( {} );

		const linked = await requestUtils.rest( {
			path: `/pwmlang/v1/translations/term/${ source.ids[ 0 ] }/link`,
			method: 'POST',
			data: {
				target_id: created.id,
				taxonomy: TAXONOMY,
				language: 'de',
			},
		} );
		expect( linked.translations ).toEqual( {
			en: source.ids[ 0 ],
			de: created.id,
		} );

		await requestUtils.rest( {
			path: `/pwmlang/v1/translations/term/${ created.id }/link?taxonomy=${ TAXONOMY }`,
			method: 'DELETE',
		} );
		await requestUtils.rest( {
			path: `/pwmlang/v1/objects/term/${ created.id }/language`,
			method: 'POST',
			data: { taxonomy: TAXONOMY, language: 'en' },
		} );
		expect(
			( await inspectFixture( requestUtils, 'term', created.id ) )
				.language
		).toBe( 'en' );
	} );

	test( 'copies fields, maps translated parents, and preserves cross-language slugs', async ( {
		requestUtils,
	} ) => {
		const parent = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			exact_name: 'Parent',
			exact_slug: 'shared-parent',
		} );
		const parentDe = await createTermTranslation(
			requestUtils,
			parent.ids[ 0 ],
			TAXONOMY,
			'de'
		);
		const child = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			exact_name: 'Child',
			exact_slug: 'shared-child',
			parent: parent.ids[ 0 ],
		} );
		const childDe = await createTermTranslation(
			requestUtils,
			child.ids[ 0 ],
			TAXONOMY,
			'de'
		);

		const copied = await inspectFixture( requestUtils, 'term', childDe.id );
		expect( copied.name ).toBe( 'Child' );
		expect( copied.slug ).toBe( 'shared-child' );
		expect( Number( copied.parent ) ).toBe( parentDe.id );

		const sourceParent = await inspectFixture(
			requestUtils,
			'term',
			parent.ids[ 0 ]
		);
		const targetParent = await inspectFixture(
			requestUtils,
			'term',
			parentDe.id
		);
		expect( sourceParent.slug ).toBe( targetParent.slug );
	} );

	test( 'copies selected fields once and synchronizes linked fields bidirectionally', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwmlang-settings&tab=fields'
		);
		const section = page
			.locator( '.pwmlang-fields' )
			.filter( { hasText: 'E2E Topics' } );
		const nameRow = section
			.locator( 'tbody tr' )
			.filter( { hasText: 'Name' } );
		await nameRow.getByLabel( 'Keep Name synchronized' ).check();
		await Promise.all( [
			page.waitForNavigation(),
			page.getByRole( 'button', { name: 'Save field behavior' } ).click(),
		] );

		const source = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			exact_name: 'Linked source',
			exact_slug: 'linked-source',
		} );
		const target = await createTermTranslation(
			requestUtils,
			source.ids[ 0 ],
			TAXONOMY,
			'de'
		);

		await requestUtils.rest( {
			path: `/wp/v2/${ TAXONOMY }/${ target.id }`,
			method: 'POST',
			data: { name: 'German-origin linked value' },
		} );
		await expect
			.poll(
				async () =>
					(
						await inspectFixture(
							requestUtils,
							'term',
							source.ids[ 0 ]
						)
					).name
			)
			.toBe( 'German-origin linked value' );

		await requestUtils.rest( {
			path: `/wp/v2/${ TAXONOMY }/${ source.ids[ 0 ] }`,
			method: 'POST',
			data: { name: 'English-origin linked value' },
		} );
		await expect
			.poll(
				async () =>
					( await inspectFixture( requestUtils, 'term', target.id ) )
						.name
			)
			.toBe( 'English-origin linked value' );
	} );

	test( 'allows an identical slug in another language and rejects it in the same language', async ( {
		requestUtils,
	} ) => {
		await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			exact_name: 'English Services',
			exact_slug: 'same-services',
		} );
		const german = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'de',
			taxonomy: TAXONOMY,
			exact_name: 'Deutsche Dienste',
			exact_slug: 'same-services',
		} );
		expect(
			( await inspectFixture( requestUtils, 'term', german.ids[ 0 ] ) )
				.slug
		).toBe( 'same-services' );

		await expect(
			createFixtures( requestUtils, 'terms', {
				count: 1,
				language: 'en',
				taxonomy: TAXONOMY,
				exact_name: 'Duplicate Services',
				exact_slug: 'same-services',
			} )
		).rejects.toMatchObject( { code: 'term_exists' } );
	} );
} );
