/**
 * Gutenberg featured-image language boundaries.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const path = require( 'node:path' );
const { configureMedia, createFixtures, attachmentMap } = require( './_setup' );
const { mediaAction } = require( '../../utils/fixtures' );

const IMAGE = path.resolve(
	__dirname,
	'../../../../node_modules/playwright-core/lib/server/chromium/appIcon.png'
);

test.describe( 'Gutenberg featured-image language boundary', () => {
	test( 'scopes the real media modal to the existing post language', async ( {
		page,
		requestUtils,
		editor,
	} ) => {
		await configureMedia( requestUtils );
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'draft',
			exact_title: 'English featured image boundary',
		} );
		const uploaded = await requestUtils.uploadMedia( IMAGE );
		const attachments = await attachmentMap( requestUtils, uploaded.id );
		await requestUtils.rest( {
			path: `/wp/v2/media/${ attachments.en }`,
			method: 'POST',
			data: { title: 'English featured image' },
		} );
		await requestUtils.rest( {
			path: `/wp/v2/media/${ attachments.de }`,
			method: 'POST',
			data: { title: 'German featured image' },
		} );

		await page.goto(
			`/wp-admin/post.php?post=${ post.ids[ 0 ] }&action=edit`
		);
		const closeGuide = page.getByRole( 'button', { name: 'Close' } );
		if ( await closeGuide.isVisible() ) {
			await closeGuide.click();
		}
		const featuredImageButton = page.getByRole( 'button', {
			name: 'Set featured image',
		} );
		if ( ! ( await featuredImageButton.isVisible() ) ) {
			await page.getByRole( 'button', { name: 'Settings' } ).click();
		}
		await featuredImageButton.click();
		const modal = page.getByRole( 'dialog', { name: 'Featured image' } );
		await expect( modal ).toBeVisible();
		await modal.getByRole( 'tab', { name: 'Media Library' } ).click();
		await expect(
			modal.getByRole( 'checkbox', { name: 'English featured image' } )
		).toBeVisible();
		await expect(
			modal.getByRole( 'checkbox', { name: 'German featured image' } )
		).toHaveCount( 0 );
		await modal
			.getByRole( 'checkbox', { name: 'English featured image' } )
			.click();
		await modal
			.getByRole( 'button', { name: 'Set featured image' } )
			.click();
		await editor.saveDraft();

		const saved = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.ids[ 0 ] }?context=edit`,
			method: 'GET',
		} );
		const englishAttachment = await requestUtils.rest( {
			path: `/wp/v2/media/${ attachments.en }?context=edit`,
			method: 'GET',
		} );
		const germanAttachment = await requestUtils.rest( {
			path: `/wp/v2/media/${ attachments.de }?context=edit`,
			method: 'GET',
		} );
		expect( englishAttachment.language ).toBe( 'en' );
		expect( germanAttachment.language ).toBe( 'de' );
		expect( saved.language ).toBe( 'en' );
		expect( saved.featured_media ).toBe( attachments.en );
	} );

	test( 'maps a wrong-language featured-media REST write to the post language', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'draft',
		} );
		const uploaded = await requestUtils.uploadMedia( IMAGE );
		const attachments = await attachmentMap( requestUtils, uploaded.id );

		const saved = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.ids[ 0 ] }`,
			method: 'POST',
			data: { featured_media: attachments.de },
		} );

		expect( saved.language ).toBe( 'en' );
		expect( saved.featured_media ).toBe( attachments.en );
	} );

	test( 'rejects a wrong-language attachment without a same-language member', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils );
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'draft',
		} );
		const uploaded = await requestUtils.uploadMedia( IMAGE );
		const attachments = await attachmentMap( requestUtils, uploaded.id );
		await mediaAction( requestUtils, 'damage-membership', attachments.de );

		let error;
		try {
			await requestUtils.rest( {
				path: `/wp/v2/posts/${ post.ids[ 0 ] }`,
				method: 'POST',
				data: { featured_media: attachments.de },
			} );
		} catch ( caught ) {
			error = caught;
		}
		expect( error?.code ).toBe( 'rest_invalid_featured_media' );

		const saved = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.ids[ 0 ] }?context=edit`,
			method: 'GET',
		} );
		expect( saved.featured_media ).toBe( 0 );
	} );
} );
