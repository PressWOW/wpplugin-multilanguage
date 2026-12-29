const { expect, test } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );

const { LANGUAGES: L } = fx;
const TAX = 'pwmlang_e2e_topic';

test.describe( 'Gutenberg page parent and taxonomy language scoping', () => {
	test( 'scopes page parents and taxonomy selectors and assigns new editor terms to the post language in All context', async ( {
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'page', 'pwmlang_e2e_book' ],
			taxonomies: [ TAX ],
		} );
		await fx.postBy( r, 'en', 'English parent', '', { post_type: 'page' } );
		const childId = await fx.postBy( r, 'en', 'English child', '', {
			post_type: 'page',
		} );
		await fx.postBy( r, 'de', 'German parent', '', { post_type: 'page' } );

		await page.goto( `/wp-admin/post.php?post=${ childId }&action=edit` );
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language' )
		).toContainText( 'All languages' );
		await fx.dismissWelcomeGuide( page );
		const parentToggle = page.getByRole( 'button', {
			name: 'Edit Parent',
			exact: true,
		} );
		if ( ! ( await parentToggle.isVisible() ) ) {
			await page
				.getByRole( 'button', { name: 'Settings', exact: true } )
				.click();
		}
		await parentToggle.click();
		const parent = page.getByRole( 'combobox', { name: 'Parent' } );
		await expect( parent ).toBeVisible();
		await parent.click();
		await expect(
			page.getByRole( 'option', { name: 'English parent' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'option', { name: 'German parent' } )
		).toHaveCount( 0 );

		await fx.termBy(
			r,
			'en',
			'English editor topic',
			'english-editor-topic',
			{ taxonomy: TAX }
		);
		await fx.termBy(
			r,
			'de',
			'German editor topic',
			'german-editor-topic',
			{
				taxonomy: TAX,
			}
		);
		const bookId = await fx.postBy( r, 'de', 'German taxonomy editor', '', {
			post_type: 'pwmlang_e2e_book',
			status: 'draft',
			content:
				'<!-- wp:paragraph --><p>Editor taxonomy boundary</p><!-- /wp:paragraph -->',
		} );

		await page.goto( `/wp-admin/post.php?post=${ bookId }&action=edit` );
		await fx.dismissWelcomeGuide( page );
		const topics = page.getByRole( 'button', { name: 'E2E Topics' } );
		if ( ! ( await topics.isVisible() ) ) {
			await page.getByRole( 'button', { name: 'Settings' } ).click();
		}
		if ( 'true' !== ( await topics.getAttribute( 'aria-expanded' ) ) ) {
			await topics.click();
		}
		const panel = page
			.locator( '.components-panel__body' )
			.filter( { hasText: 'E2E Topics' } );
		const deTopic = panel.getByRole( 'checkbox', {
			name: 'German editor topic',
		} );
		await expect( deTopic ).toBeVisible();
		await expect(
			panel.getByRole( 'checkbox', { name: 'English editor topic' } )
		).toHaveCount( 0 );
		await deTopic.check();
		await expect( deTopic ).toBeChecked();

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
		const created = await fx.restGet(
			r,
			`/wp/v2/${ TAX }?search=German%20editor-created%20topic&language=all&context=edit`
		);
		expect( created ).toHaveLength( 1 );
		expect( created[ 0 ].language ).toBe( 'de' );
	} );
} );
