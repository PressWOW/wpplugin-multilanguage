const { expect, test } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );

const { LANGUAGES: L } = fx;
const seedCat = ( r, lang, name ) =>
	fx.termBy(
		r,
		lang,
		name,
		`${ lang }-${ name.toLowerCase().replace( /[^a-z0-9]+/g, '-' ) }`
	);

test.describe( 'Quick Edit and Bulk Edit language scoping', () => {
	test( 'scopes Quick Edit categories, new tags, and page parents, and restricts Bulk Edit on same vs mixed languages', async ( {
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'post', 'page' ],
			taxonomies: [ 'category', 'post_tag' ],
		} );
		const suffix = Date.now();
		const enCat = `English category ${ suffix }`;
		const deCat = `German category ${ suffix }`;
		const tagName = `German Quick Edit tag ${ suffix }`;
		await seedCat( r, 'en', enCat );
		await seedCat( r, 'de', deCat );

		const dePostId = await fx.postBy(
			r,
			'de',
			'German quick-edit post',
			'',
			{
				status: 'draft',
			}
		);
		const deBulk = await fx.createFixtures( r, 'posts', {
			count: 2,
			language: 'de',
			post_type: 'post',
			title_prefix: 'German bulk post',
		} );
		const enPostId = await fx.postBy( r, 'en', 'English mixed bulk post' );

		await page.goto( '/wp-admin/edit.php?language=all' );
		await page
			.locator( `#post-${ dePostId } .editinline` )
			.evaluate( ( el ) => el.click() );
		const editor = page.locator( `#edit-${ dePostId }` );
		await expect( editor.getByText( deCat ) ).toBeVisible();
		await expect( editor.getByText( enCat ) ).toBeHidden();
		await editor
			.locator( 'textarea[name="tax_input[post_tag]"]' )
			.fill( tagName );
		await editor.getByRole( 'button', { name: 'Update' } ).click();
		await expect( editor ).toHaveCount( 0 );

		const tags = await fx.restGet(
			r,
			`/wp/v2/tags?context=edit&language=all&search=${ encodeURIComponent(
				tagName
			) }`
		);
		expect( tags ).toHaveLength( 1 );
		expect( tags[ 0 ].language ).toBe( 'de' );
		expect( ( await fx.editGet( r, 'posts', dePostId ) ).tags ).toEqual( [
			tags[ 0 ].id,
		] );

		for ( const id of deBulk.ids ) {
			await page.locator( `#cb-select-${ id }` ).check();
		}
		await page
			.locator( '#bulk-action-selector-top' )
			.selectOption( 'edit' );
		await page.locator( '#doaction' ).click();
		const bulk = page.locator( '#bulk-edit' );
		await expect( bulk.getByText( deCat ) ).toBeVisible();
		await expect( bulk.getByText( enCat ) ).toBeHidden();

		await page.reload();
		await page.locator( `#cb-select-${ enPostId }` ).check();
		await page.locator( `#cb-select-${ deBulk.ids[ 0 ] }` ).check();
		await page
			.locator( '#bulk-action-selector-top' )
			.selectOption( 'edit' );
		await page.locator( '#doaction' ).click();
		await expect( bulk.getByRole( 'status' ) ).toBeVisible();
		await expect( bulk.getByRole( 'status' ) ).not.toBeEmpty();
		const controls = bulk.locator( '[data-pwmlang-linked-taxonomy]' );
		expect( await controls.count() ).toBeGreaterThan( 0 );
		for ( let i = 0; i < ( await controls.count() ); i++ ) {
			await expect( controls.nth( i ) ).toBeHidden();
		}
		const inputs = bulk.locator(
			'[data-pwmlang-linked-taxonomy] :is(input, textarea, select, button)'
		);
		expect( await inputs.count() ).toBeGreaterThan( 0 );
		for ( let i = 0; i < ( await inputs.count() ); i++ ) {
			await expect( inputs.nth( i ) ).toBeDisabled();
		}

		await fx.postBy( r, 'en', 'English quick parent', '', {
			post_type: 'page',
		} );
		await fx.postBy( r, 'de', 'German quick parent', '', {
			post_type: 'page',
		} );
		const childId = await fx.postBy( r, 'de', 'German quick child', '', {
			post_type: 'page',
		} );
		await page.goto( '/wp-admin/edit.php?post_type=page&language=all' );
		await expect( page.locator( `#post-${ childId }` ) ).toHaveClass(
			/pwmlang-language-de/
		);
		await page
			.locator( `#post-${ childId } .editinline` )
			.evaluate( ( el ) => el.click() );
		const parentSel = page.locator(
			`#edit-${ childId } select[name="post_parent"]`
		);
		await expect( parentSel ).toContainText( 'German quick parent' );
		await expect( parentSel ).not.toContainText( 'English quick parent' );
	} );
} );
