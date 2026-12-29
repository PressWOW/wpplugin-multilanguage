const { expect, test } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );

const { LANGUAGES: L } = fx;
// Small 1x1 PNG so Gutenberg's client-side media pipeline and REST uploads finish quickly without external fixture files.
const SMALL_UPLOAD_PNG = Buffer.from(
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
	'base64'
);
const FIXTURE_PNG = {
	name: 'fixture.png',
	mimeType: 'image/png',
	buffer: SMALL_UPLOAD_PNG,
};

test.describe( 'multilingual media workflows', () => {
	test.beforeEach( async ( { requestUtils: r } ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'post', 'attachment' ],
		} );
	} );

	test( 'filters Media Library in list/grid views, uses exact-language View links, and scopes Attach dialog candidates', async ( {
		page,
		requestUtils: r,
	} ) => {
		await fx.postBy( r, 'en', 'English media parent candidate' );
		const dePostId = await fx.postBy(
			r,
			'de',
			'German media parent candidate'
		);
		const attId = await fx.seedAtt( r, {
			language: 'en',
			title: 'English media item',
			slug: 'exact-media-view-link',
		} );
		const atts = await fx.postTranslationMap( r, attId );
		await fx.restPost( r, `/wp/v2/media/${ atts.de }`, {
			title: 'German media item',
		} );

		await page.goto( '/wp-admin/upload.php?mode=list&language=all' );
		await expect(
			page.locator(
				`#post-${ atts.en } a.pwmlang-list-action--edit[aria-label="Edit German translation"]`
			)
		).toBeVisible();
		const view = page
			.locator( `#post-${ atts.de }` )
			.getByRole( 'link', { name: 'View “German media item”' } );
		await expect( view ).toHaveAttribute( 'href', /\/de\// );
		await expect( view ).not.toHaveAttribute( 'href', /\/en\// );

		await page
			.locator( `#post-${ atts.de } a[href="#the-list"]` )
			.evaluate( ( el ) => el.click() );
		const dialog = page.locator( '#find-posts' );
		await expect( dialog ).toBeVisible();
		await dialog
			.locator( '#find-posts-input' )
			.fill( 'media parent candidate' );
		await dialog.getByRole( 'button', { name: 'Search' } ).click();
		await expect( dialog ).toContainText( 'German media parent candidate' );
		await expect( dialog ).not.toContainText(
			'English media parent candidate'
		);
		await dialog
			.getByRole( 'radio', { name: 'German media parent candidate' } )
			.check();
		await dialog.getByRole( 'button', { name: 'Select' } ).click();
		await page.waitForLoadState( 'domcontentloaded' );
		expect( ( await fx.editGet( r, 'media', atts.de ) ).post ).toBe(
			dePostId
		);

		await page.goto( '/wp-admin/upload.php?mode=grid' );
		const grid = ( id ) =>
			page.locator( `.attachments .attachment[data-id="${ id }"]` );
		await expect( grid( atts.en ) ).toBeVisible();
		await expect( grid( atts.de ) ).toBeVisible();
		await fx.selectAdminLanguage( page, 'de' );
		await expect( grid( atts.de ) ).toBeVisible();
		await expect( grid( atts.en ) ).toHaveCount( 0 );
	} );

	test( 'assigns Gutenberg uploads to the edited post language with shared siblings and scopes Featured Image modal', async ( {
		editor,
		page,
		requestUtils: r,
	} ) => {
		const dePostId = await fx.postBy(
			r,
			'de',
			'German inline upload owner',
			'',
			{ status: 'draft' }
		);
		await page.goto( `/wp-admin/post.php?post=${ dePostId }&action=edit` );
		await fx.dismissWelcomeGuide( page );
		await editor.insertBlock( { name: 'core/image' } );
		await editor.canvas
			.getByRole( 'button', { name: 'Media Library' } )
			.click();
		const uploadModal = page.getByRole( 'dialog' );
		await uploadModal.getByRole( 'tab', { name: 'Upload files' } ).click();
		await uploadModal
			.locator( 'input[type="file"]' )
			.setInputFiles( FIXTURE_PNG );
		const selectBtn = uploadModal.getByRole( 'button', {
			name: 'Select',
			exact: true,
		} );
		await expect( selectBtn ).toBeEnabled( { timeout: 30000 } );
		await selectBtn.click();
		await expect(
			editor.canvas.locator( '.wp-block-image img' )
		).toBeVisible();
		await editor.saveDraft();

		const idMatch = (
			await fx.editGet( r, 'posts', dePostId )
		).content.raw.match( /"id":(\d+)/ );
		expect( idMatch ).not.toBeNull();
		const attId = Number( idMatch[ 1 ] );
		const att = await fx.editGet( r, 'media', attId );
		expect( [ att.language, att.post ] ).toEqual( [ 'de', dePostId ] );

		const map = await fx.postTranslationMap( r, attId );
		expect( Object.keys( map ).sort() ).toEqual( [ 'de', 'en' ] );
		expect( map.de ).toBe( attId );
		const enSib = await fx.editGet( r, 'media', map.en );
		expect( [ enSib.language, enSib.post, enSib.source_url ] ).toEqual( [
			'en',
			null,
			att.source_url,
		] );

		const enPostId = await fx.postBy(
			r,
			'en',
			'English featured image boundary',
			'',
			{ status: 'draft' }
		);
		const uploaded = await r.uploadMedia( FIXTURE_PNG );
		const feat = await fx.postTranslationMap( r, uploaded.id );
		await fx.restPost( r, `/wp/v2/media/${ feat.en }`, {
			title: 'English featured image',
		} );
		await fx.restPost( r, `/wp/v2/media/${ feat.de }`, {
			title: 'German featured image',
		} );

		await page.goto( `/wp-admin/post.php?post=${ enPostId }&action=edit` );
		await fx.dismissWelcomeGuide( page );
		const setBtn = page.getByRole( 'button', {
			name: 'Set featured image',
		} );
		if ( ! ( await setBtn.isVisible() ) ) {
			await page.getByRole( 'button', { name: 'Settings' } ).click();
		}
		await setBtn.click();
		const modal = page.getByRole( 'dialog', { name: 'Featured image' } );
		await expect( modal ).toBeVisible();
		await modal.getByRole( 'tab', { name: 'Media Library' } ).click();
		const enOpt = modal.getByRole( 'checkbox', {
			name: 'English featured image',
		} );
		await expect( enOpt ).toBeVisible();
		await expect(
			modal.getByRole( 'checkbox', { name: 'German featured image' } )
		).toHaveCount( 0 );
		await enOpt.click();
		await modal
			.getByRole( 'button', { name: 'Set featured image' } )
			.click();
		await editor.saveDraft();
		const savedEn = await fx.editGet( r, 'posts', enPostId );
		expect( [ savedEn.language, savedEn.featured_media ] ).toEqual( [
			'en',
			feat.en,
		] );
	} );

	test( 'preserves a shared physical upload file until the last linked sibling is permanently deleted', async ( {
		page,
		playwright,
		requestUtils: r,
	} ) => {
		const uploaded = await r.uploadMedia( FIXTURE_PNG );
		const atts = await fx.postTranslationMap( r, uploaded.id );
		expect( Object.keys( atts ).sort() ).toEqual( [ 'de', 'en' ] );
		const [ enBefore, deBefore ] = await Promise.all( [
			fx.editGet( r, 'media', atts.en ),
			fx.editGet( r, 'media', atts.de ),
		] );
		expect( deBefore.source_url ).toBe( enBefore.source_url );
		const fileUrl = deBefore.source_url;

		await fx.withAnonymousRequest( playwright, async ( anon ) => {
			expect( ( await anon.get( fileUrl ) ).status() ).toBe( 200 );
			await page.goto( '/wp-admin/upload.php?mode=list&language=all' );
			page.once( 'dialog', ( d ) => d.accept() );
			await Promise.all( [
				page.waitForNavigation(),
				page
					.locator( `#post-${ atts.en } a.submitdelete` )
					.evaluate( ( el ) => el.click() ),
			] );
			expect( ( await anon.get( fileUrl ) ).status() ).toBe( 200 );
			expect(
				( await fx.editGet( r, 'media', atts.de ) ).source_url
			).toBe( fileUrl );
			await fx.restDelete( r, `/wp/v2/media/${ atts.de }`, {
				force: true,
			} );
			expect( ( await anon.get( fileUrl ) ).status() ).toBe( 404 );
		} );
	} );
} );
