const path = require( 'node:path' );
const { test, expect } = require( '../../utils/site' );
const {
	configureMedia,
	createFixtures,
	inspectFixture,
} = require( './_setup' );

const IMAGE = path.resolve(
	__dirname,
	'../../../../node_modules/playwright-core/lib/server/chromium/appIcon.png'
);

test( 'an upload inside an existing editor uses the edited post language', async ( {
	page,
	editor,
	requestUtils,
} ) => {
	await configureMedia( requestUtils );
	const post = await createFixtures( requestUtils, 'posts', {
		count: 1,
		language: 'de',
		post_type: 'post',
		status: 'draft',
		exact_title: 'German inline upload owner',
	} );

	await page.goto( `/wp-admin/post.php?post=${ post.ids[ 0 ] }&action=edit` );
	const closeGuide = page.getByRole( 'button', { name: 'Close' } );
	if ( await closeGuide.isVisible() ) {
		await closeGuide.click();
	}
	await editor.insertBlock( { name: 'core/image' } );
	await editor.canvas
		.getByRole( 'button', { name: 'Media Library' } )
		.click();
	const modal = page.getByRole( 'dialog' );
	await modal.getByRole( 'tab', { name: 'Upload files' } ).click();
	await modal.locator( 'input[type="file"]' ).setInputFiles( IMAGE );
	await modal.getByRole( 'button', { name: 'Select', exact: true } ).click();
	await expect(
		editor.canvas.locator( '.wp-block-image img' )
	).toBeVisible();
	await editor.saveDraft();

	const saved = await requestUtils.rest( {
		path: `/wp/v2/posts/${ post.ids[ 0 ] }?context=edit`,
		method: 'GET',
	} );
	const idMatch = saved.content.raw.match( /"id":(\d+)/ );
	expect( idMatch ).not.toBeNull();
	const attachmentId = Number( idMatch[ 1 ] );
	const attachment = await requestUtils.rest( {
		path: `/wp/v2/media/${ attachmentId }?context=edit`,
		method: 'GET',
	} );
	expect( attachment.language ).toBe( 'de' );
	expect( attachment.post ).toBe( post.ids[ 0 ] );

	const source = await inspectFixture(
		requestUtils,
		'attachment',
		attachmentId
	);
	expect( Object.keys( source.translations ).sort() ).toEqual( [
		'de',
		'en',
	] );
	expect( source.translations.de ).toBe( attachmentId );
	const english = await requestUtils.rest( {
		path: `/wp/v2/media/${ source.translations.en }?context=edit`,
		method: 'GET',
	} );
	expect( english.language ).toBe( 'en' );
	expect( english.post ).toBeNull();
	expect(
		(
			await inspectFixture(
				requestUtils,
				'attachment',
				source.translations.en
			)
		).translations
	).toEqual( source.translations );
} );
