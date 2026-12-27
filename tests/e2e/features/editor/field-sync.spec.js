const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	createPostTranslation,
	inspectFixture,
	setFault,
} = require( '../../utils/fixtures' );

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

async function setup( requestUtils ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes: [ 'post' ],
		taxonomies: [ 'category' ],
	} );
}

async function enableField( page, sectionName, fieldName, mode ) {
	await page.goto(
		'/wp-admin/options-general.php?page=pwmlang-settings&tab=fields'
	);
	const section = page.locator( '.pwmlang-fields' ).filter( {
		has: page.getByRole( 'heading', { name: sectionName } ),
	} );
	const row = section.locator( 'tbody tr' ).filter( {
		hasText: fieldName,
	} );
	const label =
		mode === 'Keep linked' || mode === 'Keep synchronized'
			? `Keep ${ fieldName } synchronized`
			: `Copy ${ fieldName } to a new translation`;
	await row.getByLabel( label ).check();
	await Promise.all( [
		page.waitForNavigation(),
		page.getByRole( 'button', { name: 'Save field behavior' } ).click(),
	] );
}

test.describe( 'copy-once and linked fields', () => {
	test( 'always copies title, content, and excerpt without copying identity', async ( {
		requestUtils,
	} ) => {
		await setup( requestUtils );
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			exact_title: 'Mandatory copy',
			exact_slug: 'mandatory-copy',
			content: '<p>Mandatory content</p>',
			excerpt: 'Mandatory excerpt',
		} );
		const created = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		const target = await requestUtils.rest( {
			path: `/wp/v2/posts/${ created.id }?context=edit`,
			method: 'GET',
		} );
		expect( target.title.raw ).toBe( 'Mandatory copy' );
		expect( target.content.raw ).toContain( 'Mandatory content' );
		expect( target.excerpt.raw ).toBe( 'Mandatory excerpt' );
		expect( target.status ).toBe( 'draft' );
		expect( target.slug ).not.toBe( 'mandatory-copy' );
	} );

	test( 'offers only technically safe copy/link choices with mandatory fields locked', async ( {
		page,
		requestUtils,
	} ) => {
		await setup( requestUtils );
		await page.goto(
			'/wp-admin/options-general.php?page=pwmlang-settings&tab=fields'
		);
		const posts = page.locator( '.pwmlang-fields' ).filter( {
			has: page.getByRole( 'heading', { name: 'Posts' } ),
		} );
		await expect(
			posts.getByLabel( 'Copy Title to a new translation' )
		).toBeChecked();
		await expect(
			posts.getByLabel( 'Copy Content to a new translation' )
		).toBeChecked();
		await expect(
			posts.getByLabel( 'Copy Excerpt to a new translation' )
		).toBeChecked();
		await expect( posts ).not.toContainText( 'GUID' );
		await expect( posts ).not.toContainText( 'ID' );
		await expect( posts ).toContainText( 'Publication date' );
		await expect( posts ).toContainText( 'Taxonomy assignments' );
	} );

	test( 'selected linked status is bidirectional only after the target reaches its threshold', async ( {
		page,
		requestUtils,
	} ) => {
		await setup( requestUtils );
		await page.goto(
			'/wp-admin/options-general.php?page=pwmlang-settings&tab=fields'
		);
		const posts = page.locator( '.pwmlang-fields' ).filter( {
			has: page.getByRole( 'heading', { name: 'Posts' } ),
		} );
		const statusRow = posts.locator( 'tbody tr' ).filter( {
			hasText: 'Status',
		} );
		await statusRow
			.locator(
				'input[name="fields[post][post][link][]"][value="status"]'
			)
			.check();
		await page
			.getByRole( 'button', { name: 'Save field behavior' } )
			.click();
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
		} );
		const translated = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ source.ids[ 0 ] }`,
			method: 'POST',
			data: { status: 'draft' },
		} );
		expect(
			( await inspectFixture( requestUtils, 'post', translated.id ) )
				.status
		).toBe( 'draft' );
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ translated.id }`,
			method: 'POST',
			data: { status: 'publish' },
		} );
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ translated.id }`,
			method: 'POST',
			data: { status: 'draft' },
		} );
		expect(
			( await inspectFixture( requestUtils, 'post', source.ids[ 0 ] ) )
				.status
		).toBe( 'draft' );
	} );

	test( 'initializes linked fields from the default member and otherwise the oldest member', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages: [
				...languages,
				{
					code: 'fr',
					locale: 'fr_FR',
					name: 'French',
					native_name: 'Français',
					direction: 'ltr',
					flag: 'fr',
					active: true,
					position: 2,
				},
			],
			defaultLanguage: 'en',
			postTypes: [ 'post' ],
		} );
		await enableField( page, 'Posts', 'Comment status', 'Keep linked' );
		await enableField( page, 'Posts', 'Ping status', 'Keep linked' );
		const posts = page.locator( '.pwmlang-fields' ).filter( {
			has: page.getByRole( 'heading', { name: 'Posts' } ),
		} );
		await posts
			.getByLabel( 'Copy Comment status to a new translation' )
			.uncheck();
		await posts
			.getByLabel( 'Copy Ping status to a new translation' )
			.uncheck();
		await Promise.all( [
			page.waitForNavigation(),
			page.getByRole( 'button', { name: 'Save field behavior' } ).click(),
		] );

		const germanDefaultGroup = await createFixtures(
			requestUtils,
			'posts',
			{
				count: 1,
				language: 'de',
				post_type: 'post',
				status: 'draft',
				exact_title: 'Default initialization source',
			}
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ germanDefaultGroup.ids[ 0 ] }`,
			method: 'POST',
			data: { comment_status: 'closed' },
		} );
		const english = await createPostTranslation(
			requestUtils,
			germanDefaultGroup.ids[ 0 ],
			'en'
		);
		for ( const id of [ germanDefaultGroup.ids[ 0 ], english.id ] ) {
			expect(
				(
					await requestUtils.rest( {
						path: `/wp/v2/posts/${ id }?context=edit`,
						method: 'GET',
					} )
				).comment_status
			).toBe( 'open' );
		}

		const germanOldestGroup = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'draft',
			exact_title: 'Oldest initialization source',
		} );
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ germanOldestGroup.ids[ 0 ] }`,
			method: 'POST',
			data: { ping_status: 'closed' },
		} );
		const french = await createPostTranslation(
			requestUtils,
			germanOldestGroup.ids[ 0 ],
			'fr'
		);
		expect(
			(
				await requestUtils.rest( {
					path: `/wp/v2/posts/${ germanOldestGroup.ids[ 0 ] }?context=edit`,
					method: 'GET',
				} )
			).ping_status
		).toBe( 'closed' );
		expect(
			(
				await requestUtils.rest( {
					path: `/wp/v2/posts/${ french.id }?context=edit`,
					method: 'GET',
				} )
			).ping_status
		).toBe( 'closed' );
	} );

	test( 'retries only the failed target of an idempotent partial synchronization', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages: [
				...languages,
				{
					code: 'fr',
					locale: 'fr_FR',
					name: 'French',
					native_name: 'Français',
					direction: 'ltr',
					flag: 'fr',
					active: true,
					position: 2,
				},
			],
			defaultLanguage: 'en',
			postTypes: [ 'post' ],
		} );
		await enableField( page, 'Posts', 'E2E linked value', 'Keep linked' );
		await page
			.locator( '.pwmlang-fields' )
			.filter( {
				has: page.getByRole( 'heading', { name: 'Posts' } ),
			} )
			.getByLabel( 'Keep Publication date synchronized' )
			.uncheck();
		await Promise.all( [
			page.waitForNavigation(),
			page.getByRole( 'button', { name: 'Save field behavior' } ).click(),
		] );
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'draft',
			exact_title: 'Partial synchronization source',
		} );
		const german = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		const french = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'fr'
		);
		const updateMeta = ( id, value, extra = {} ) =>
			requestUtils.rest( {
				path: `/wp/v2/posts/${ id }`,
				method: 'POST',
				data: {
					meta: {
						pwmlang_e2e_linked_value: value,
						...extra,
					},
				},
			} );
		const linkedValue = async ( id ) =>
			(
				await requestUtils.rest( {
					path: `/wp/v2/posts/${ id }?context=edit`,
					method: 'GET',
				} )
			).meta.pwmlang_e2e_linked_value;

		await updateMeta( source.ids[ 0 ], 'baseline' );
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ source.ids[ 0 ] }`,
			method: 'POST',
			data: { title: 'Baseline synchronization trigger' },
		} );
		await updateMeta( french.id, 'baseline', {
			pwmlang_e2e_fail_sync: true,
		} );
		await setFault( requestUtils, 'sync_meta', true );
		await updateMeta( source.ids[ 0 ], 'canonical' );
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ source.ids[ 0 ] }`,
			method: 'POST',
			data: { title: 'Partial synchronization trigger' },
		} );
		expect( await linkedValue( german.id ) ).toBe( 'canonical' );
		expect( await linkedValue( french.id ) ).toBe( 'baseline' );

		await updateMeta( german.id, 'already-complete-sentinel' );
		await setFault( requestUtils, 'sync_meta', false );
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ source.ids[ 0 ] }`,
			method: 'POST',
			data: { title: 'Retry synchronization trigger' },
		} );
		expect( await linkedValue( german.id ) ).toBe(
			'already-complete-sentinel'
		);
		expect( await linkedValue( french.id ) ).toBe( 'canonical' );
	} );

	test( 'omits missing mapped parents when copying a page translation', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'page' ],
		} );
		await enableField( page, 'Pages', 'Parent', 'Copy once' );
		const parent = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			status: 'draft',
			exact_title: 'Untranslated parent',
		} );
		const child = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			status: 'draft',
			exact_title: 'Child with missing mapped parent',
			parent: parent.ids[ 0 ],
		} );
		const translated = await createPostTranslation(
			requestUtils,
			child.ids[ 0 ],
			'de'
		);
		const target = await requestUtils.rest( {
			path: `/wp/v2/pages/${ translated.id }?context=edit`,
			method: 'GET',
		} );
		expect( target.parent ).toBe( 0 );
	} );

	test( 'copies taxonomy assignments only to mapped target-language terms', async ( {
		page,
		requestUtils,
	} ) => {
		await setup( requestUtils );
		await page.goto(
			'/wp-admin/options-general.php?page=pwmlang-settings&tab=fields'
		);
		const posts = page.locator( '.pwmlang-fields' ).filter( {
			has: page.getByRole( 'heading', { name: 'Posts' } ),
		} );
		const row = posts.locator( 'tbody tr' ).filter( {
			hasText: 'Taxonomy assignments',
		} );
		await row
			.getByLabel( 'Copy Taxonomy assignments to a new translation' )
			.check();
		await page
			.getByRole( 'button', { name: 'Save field behavior' } )
			.click();

		const term = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: 'category',
		} );
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			taxonomy: 'category',
			term_ids: term.ids,
		} );
		const translated = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		const target = await requestUtils.rest( {
			path: `/wp/v2/posts/${ translated.id }?context=edit`,
			method: 'GET',
		} );
		expect( target.categories ).toEqual( [] );
	} );
} );
