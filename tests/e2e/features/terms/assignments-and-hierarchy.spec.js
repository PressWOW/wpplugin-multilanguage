/**
 * Language-safe term assignments and hierarchy.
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
const languages = [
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
];

async function openTopicsPanel( page ) {
	const topics = page.getByRole( 'button', { name: 'E2E Topics' } );
	if ( ! ( await topics.isVisible() ) ) {
		await page.getByRole( 'button', { name: 'Settings' } ).click();
	}
	if ( 'true' !== ( await topics.getAttribute( 'aria-expanded' ) ) ) {
		await topics.click();
	}

	return page
		.locator( '.components-panel__body' )
		.filter( { hasText: 'E2E Topics' } );
}

test.describe( 'term assignments', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-multi-language' );
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'post', 'pwmlang_e2e_book' ],
			taxonomies: [ 'post_tag', TAXONOMY ],
		} );
	} );

	test( 'assigns a Quick Edit-created tag to the German post in All context', async ( {
		page,
		requestUtils,
	} ) => {
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'draft',
			exact_title: 'German Quick Edit tag post',
		} );
		const tagName = `German Quick Edit tag ${ Date.now() }`;

		await page.goto( '/wp-admin/edit.php?language=all' );
		await page
			.locator( `#post-${ post.ids[ 0 ] } .editinline` )
			.evaluate( ( element ) => element.click() );
		const editor = page.locator( `#edit-${ post.ids[ 0 ] }` );
		await editor
			.locator( 'textarea[name="tax_input[post_tag]"]' )
			.fill( tagName );
		await editor.getByRole( 'button', { name: 'Update' } ).click();
		await expect( editor ).toHaveCount( 0 );

		const createdTags = await requestUtils.rest( {
			path: `/wp/v2/tags?context=edit&language=all&search=${ encodeURIComponent(
				tagName
			) }`,
			method: 'GET',
		} );
		const created = await Promise.all(
			createdTags.map( async ( tag ) => ( {
				...tag,
				language: (
					await requestUtils.rest( {
						path: `/pwmlang/v1/translations/term/${ tag.id }?taxonomy=post_tag`,
						method: 'GET',
					} )
				).language,
			} ) )
		);
		const updated = await inspectFixture(
			requestUtils,
			'post',
			post.ids[ 0 ]
		);
		expect( created ).toHaveLength( 1 );
		expect( created[ 0 ].language ).toBe( 'de' );
		expect( updated.post_tag_ids ).toEqual( [ created[ 0 ].id ] );
	} );

	test( 'scopes the Gutenberg taxonomy selector to the edited post language in All context', async ( {
		page,
		requestUtils,
	}, testInfo ) => {
		const english = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			exact_name: 'English editor topic',
			exact_slug: 'english-editor-topic',
		} );
		const german = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'de',
			taxonomy: TAXONOMY,
			exact_name: 'German editor topic',
			exact_slug: 'german-editor-topic',
		} );
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'pwmlang_e2e_book',
			status: 'draft',
			exact_title: 'German taxonomy editor',
			content:
				'<!-- wp:paragraph --><p>Editor taxonomy boundary</p><!-- /wp:paragraph -->',
		} );
		const taxonomyRequests = [];
		page.on( 'request', ( request ) => {
			if ( request.url().includes( `/wp/v2/${ TAXONOMY }` ) ) {
				taxonomyRequests.push( {
					method: request.method(),
					url: request.url(),
				} );
			}
		} );

		await page.goto(
			`/wp-admin/post.php?post=${ post.ids[ 0 ] }&action=edit`
		);
		const closeGuide = page.getByRole( 'button', { name: 'Close' } );
		if ( await closeGuide.isVisible() ) {
			await closeGuide.click();
		}
		const panel = await openTopicsPanel( page );
		await expect(
			panel.getByRole( 'checkbox', { name: 'German editor topic' } )
		).toBeVisible();
		await expect(
			panel.getByRole( 'checkbox', { name: 'English editor topic' } )
		).toHaveCount( 0 );
		await panel
			.getByRole( 'checkbox', { name: 'German editor topic' } )
			.check();
		await expect(
			panel.getByRole( 'checkbox', { name: 'German editor topic' } )
		).toBeChecked();

		await testInfo.attach( 'gutenberg-taxonomy-requests', {
			body: Buffer.from( JSON.stringify( taxonomyRequests, null, 2 ) ),
			contentType: 'application/json',
		} );
		expect( english.ids[ 0 ] ).not.toBe( german.ids[ 0 ] );
	} );

	test( 'assigns a Gutenberg-created taxonomy term to the edited post language in All context', async ( {
		page,
		requestUtils,
	} ) => {
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'pwmlang_e2e_book',
			status: 'draft',
			exact_title: 'German new-term editor',
			content:
				'<!-- wp:paragraph --><p>Editor new-term boundary</p><!-- /wp:paragraph -->',
		} );

		await page.goto(
			`/wp-admin/post.php?post=${ post.ids[ 0 ] }&action=edit`
		);
		const closeGuide = page.getByRole( 'button', { name: 'Close' } );
		if ( await closeGuide.isVisible() ) {
			await closeGuide.click();
		}
		const panel = await openTopicsPanel( page );
		await panel.getByText( 'Add Category', { exact: true } ).click();
		await panel
			.getByRole( 'textbox' )
			.fill( 'German editor-created topic' );
		await panel.locator( 'button[type="submit"]' ).click();

		await expect(
			panel.getByRole( 'checkbox', {
				name: 'German editor-created topic',
			} )
		).toBeChecked();
		const created = await requestUtils.rest( {
			path: `/wp/v2/${ TAXONOMY }?search=German%20editor-created%20topic&language=all&context=edit`,
			method: 'GET',
		} );
		expect( created ).toHaveLength( 1 );
		expect(
			( await inspectFixture( requestUtils, 'term', created[ 0 ].id ) )
				.language
		).toBe( 'de' );
	} );

	test( 'rejects cross-language assignments without partially changing the post', async ( {
		requestUtils,
	} ) => {
		const germanTerm = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'de',
			taxonomy: TAXONOMY,
			name_prefix: 'German only',
			slug_prefix: 'german-only',
		} );

		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'English post',
			slug_prefix: 'english-post',
		} );
		await expect(
			requestUtils.rest( {
				path: `/wp/v2/posts/${ post.ids[ 0 ] }`,
				method: 'POST',
				data: { [ TAXONOMY ]: germanTerm.ids },
			} )
		).rejects.toMatchObject( {
			code: 'pwmlang_term_language_mismatch',
		} );
		const unchanged = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.ids[ 0 ] }?context=edit`,
			method: 'GET',
		} );
		expect( unchanged[ TAXONOMY ] ).toEqual( [] );
	} );

	test( 'maps assignments on post-language changes and omits missing translations', async ( {
		requestUtils,
	} ) => {
		const mappedSource = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			name_prefix: 'Mapped',
			slug_prefix: 'mapped',
		} );
		const mappedTarget = await createTermTranslation(
			requestUtils,
			mappedSource.ids[ 0 ],
			TAXONOMY,
			'de'
		);
		const missing = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			name_prefix: 'Missing',
			slug_prefix: 'missing',
		} );
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Assignment source',
			slug_prefix: 'assignment-source',
		} );
		const assigned = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.ids[ 0 ] }`,
			method: 'POST',
			data: {
				[ TAXONOMY ]: [ mappedSource.ids[ 0 ], missing.ids[ 0 ] ],
			},
		} );
		expect( assigned[ TAXONOMY ].sort( ( a, b ) => a - b ) ).toEqual(
			[ mappedSource.ids[ 0 ], missing.ids[ 0 ] ].sort(
				( a, b ) => a - b
			)
		);

		await requestUtils.rest( {
			path: `/pwmlang/v1/objects/post/${ post.ids[ 0 ] }/language`,
			method: 'POST',
			data: { language: 'de' },
		} );
		await expect
			.poll(
				async () =>
					(
						await requestUtils.rest( {
							path: `/wp/v2/${ TAXONOMY }?post=${ post.ids[ 0 ] }&language=de&per_page=100`,
							method: 'GET',
						} )
					).map( ( term ) => term.id ),
				{ timeout: 5000 }
			)
			.toEqual( [ mappedTarget.id ] );
		const targetTerms = await requestUtils.rest( {
			path: `/wp/v2/${ TAXONOMY }?post=${ post.ids[ 0 ] }&language=de&per_page=100`,
			method: 'GET',
		} );
		expect( targetTerms.map( ( term ) => term.id ) ).toEqual( [
			mappedTarget.id,
		] );
		expect( targetTerms.map( ( term ) => term.id ) ).not.toContain(
			missing.ids[ 0 ]
		);
	} );

	test( 'blocks a term-language change while incompatible posts use it', async ( {
		requestUtils,
	} ) => {
		const term = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			name_prefix: 'Assigned',
			slug_prefix: 'assigned',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Uses assigned term',
			slug_prefix: 'uses-assigned-term',
			taxonomy: TAXONOMY,
			term_ids: term.ids,
		} );

		await expect(
			requestUtils.rest( {
				path: `/pwmlang/v1/objects/term/${ term.ids[ 0 ] }/language`,
				method: 'POST',
				data: { taxonomy: TAXONOMY, language: 'de' },
			} )
		).rejects.toMatchObject( {
			code: 'pwmlang_invalid_assignment',
		} );
		expect(
			( await inspectFixture( requestUtils, 'term', term.ids[ 0 ] ) )
				.language
		).toBe( 'en' );
	} );

	test( 'keeps All-languages term creation and editing inside the child language hierarchy', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const englishParent = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			exact_name: 'Parent EN',
			exact_slug: 'parent-en',
		} );
		const germanParent = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'de',
			taxonomy: TAXONOMY,
			exact_name: 'Fresh DE',
			exact_slug: 'fresh-de',
		} );
		const englishTerm = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: TAXONOMY,
			exact_name: 'Existing EN',
			exact_slug: 'existing-en',
		} );

		await admin.visitAdminPage(
			`edit-tags.php?taxonomy=${ TAXONOMY }&post_type=post`
		);
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language' )
		).toContainText( 'All languages' );
		const addParent = page.locator( '#parent' );
		await expect(
			addParent.locator( `option[value="${ englishParent.ids[ 0 ] }"]` )
		).toHaveCount( 1 );
		await expect(
			addParent.locator( `option[value="${ germanParent.ids[ 0 ] }"]` )
		).toHaveCount( 0 );

		await page.locator( '#tag-name' ).fill( 'English child of German' );
		await addParent.evaluate( ( select, parentId ) => {
			const option = document.createElement( 'option' );
			option.value = String( parentId );
			option.textContent = 'Fresh DE';
			option.selected = true;
			select.appendChild( option );
		}, germanParent.ids[ 0 ] );
		await page.locator( '#submit' ).click();
		await expect(
			page.getByRole( 'row', { name: /English child of German/ } )
		).toHaveCount( 0 );
		await expect(
			requestUtils.rest( {
				path: `/wp/v2/${ TAXONOMY }`,
				method: 'POST',
				data: {
					name: 'REST English child of German',
					parent: germanParent.ids[ 0 ],
				},
			} )
		).rejects.toMatchObject( {
			code: 'pwmlang_term_parent_language_mismatch',
		} );

		await admin.visitAdminPage(
			`term.php?taxonomy=${ TAXONOMY }&tag_ID=${ englishTerm.ids[ 0 ] }&post_type=post`
		);
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language' )
		).toContainText( 'All languages' );
		const editParent = page.locator( '#parent' );
		await expect(
			editParent.locator( `option[value="${ englishParent.ids[ 0 ] }"]` )
		).toHaveCount( 1 );
		await expect(
			editParent.locator( `option[value="${ germanParent.ids[ 0 ] }"]` )
		).toHaveCount( 0 );

		await editParent.evaluate( ( select, parentId ) => {
			const option = document.createElement( 'option' );
			option.value = String( parentId );
			option.textContent = 'Fresh DE';
			option.selected = true;
			select.appendChild( option );
		}, germanParent.ids[ 0 ] );
		await Promise.all( [
			page.waitForNavigation(),
			page.getByRole( 'button', { name: 'Update' } ).click(),
		] );
		await page.reload();
		expect(
			Number(
				(
					await inspectFixture(
						requestUtils,
						'term',
						englishTerm.ids[ 0 ]
					)
				).parent
			)
		).not.toBe( germanParent.ids[ 0 ] );
		await requestUtils.rest( {
			path: `/wp/v2/${ TAXONOMY }/${ englishTerm.ids[ 0 ] }`,
			method: 'POST',
			data: { parent: germanParent.ids[ 0 ] },
		} );
		expect(
			Number(
				(
					await inspectFixture(
						requestUtils,
						'term',
						englishTerm.ids[ 0 ]
					)
				).parent
			)
		).not.toBe( germanParent.ids[ 0 ] );
	} );
} );
