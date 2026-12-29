const { expect, test } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );

const { LANGUAGES: L } = fx;
const TAX = 'pwmlang_e2e_topic';

const injectParent = ( locator, parentId ) =>
	locator.evaluate( ( sel, id ) => {
		const opt = document.createElement( 'option' );
		opt.value = String( id );
		opt.textContent = 'Fresh DE';
		opt.selected = true;
		sel.appendChild( opt );
	}, parentId );

test.describe( 'multilingual term workflows', () => {
	test( 'manages language columns, term edits, list translations, parent scoping, and rejects tampered cross-language parents', async ( {
		admin,
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'post' ],
			taxonomies: [ TAX ],
		} );
		const srcId = await fx.termBy( r, 'en', 'Services', 'services', {
			taxonomy: TAX,
		} );

		await admin.visitAdminPage( `edit-tags.php?taxonomy=${ TAX }` );
		for ( const col of [ 'English translation', 'Deutsch translation' ] ) {
			await expect(
				page.getByRole( 'columnheader', { name: col } ).first()
			).toBeVisible();
		}
		await expect(
			page
				.getByRole( 'row', { name: /Services/ } )
				.getByRole( 'link', { name: 'Edit English translation' } )
		).toBeVisible();

		await page.locator( '#tag-name' ).fill( 'Normal UI term' );
		await page.locator( '#tag-slug' ).fill( 'normal-ui-term' );
		await page.locator( '#submit' ).click();
		const row = page.getByRole( 'row', { name: /Normal UI term/ } );
		await expect( row ).toBeVisible();
		await Promise.all( [
			page.waitForNavigation(),
			row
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

		await admin.visitAdminPage( `edit-tags.php?taxonomy=${ TAX }` );
		await page
			.getByRole( 'row', { name: /Services/ } )
			.locator(
				'a.pwmlang-list-action--create[aria-label="Create German translation"]'
			)
			.click();
		await expect( page ).toHaveURL( /term\.php\?/ );
		const trId = Number(
			new URL( page.url() ).searchParams.get( 'tag_ID' )
		);
		expect( trId ).not.toBe( srcId );
		const tr = await fx.editGet( r, TAX, trId );
		expect( [ tr.language, tr.name ] ).toEqual( [ 'de', 'Services' ] );

		const enParentId = await fx.termBy( r, 'en', 'Parent EN', 'parent-en', {
			taxonomy: TAX,
		} );
		const deParentId = await fx.termBy( r, 'de', 'Fresh DE', 'fresh-de', {
			taxonomy: TAX,
		} );
		const enTermId = await fx.termBy(
			r,
			'en',
			'Existing EN',
			'existing-en',
			{ taxonomy: TAX }
		);

		await admin.visitAdminPage(
			`edit-tags.php?taxonomy=${ TAX }&post_type=post`
		);
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language' )
		).toContainText( 'All languages' );
		const parentSel = page.locator( '#parent' );
		await expect(
			parentSel.locator( `option[value="${ enParentId }"]` )
		).toHaveCount( 1 );
		await expect(
			parentSel.locator( `option[value="${ deParentId }"]` )
		).toHaveCount( 0 );
		await page.locator( '#tag-name' ).fill( 'English child of German' );
		await injectParent( parentSel, deParentId );
		await page.locator( '#submit' ).click();
		await expect(
			page.getByRole( 'row', { name: /English child of German/ } )
		).toHaveCount( 0 );

		await admin.visitAdminPage(
			`term.php?taxonomy=${ TAX }&tag_ID=${ enTermId }&post_type=post`
		);
		await expect(
			parentSel.locator( `option[value="${ enParentId }"]` )
		).toHaveCount( 1 );
		await expect(
			parentSel.locator( `option[value="${ deParentId }"]` )
		).toHaveCount( 0 );
		await injectParent( parentSel, deParentId );
		await Promise.all( [
			page.waitForNavigation(),
			page.getByRole( 'button', { name: 'Update' } ).click(),
		] );
		expect( ( await fx.editGet( r, TAX, enTermId ) ).parent ).not.toBe(
			deParentId
		);
	} );
} );
