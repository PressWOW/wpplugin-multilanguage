/**
 * Comment inheritance, movement, remapping, and language filtering.
 *
 * @package
 */

const { test, expect, gotoSite } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
} = require( '../../utils/fixtures' );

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

async function expectCommentLanguage( requestUtils, id, language ) {
	const comments = await requestUtils.rest( {
		path: `/wp/v2/comments?include=${ id }&language=${ language }&context=edit`,
		method: 'GET',
	} );
	expect( comments.map( ( comment ) => comment.id ) ).toContain( id );
}

async function selectAdminLanguage( page, code ) {
	const link = page
		.locator( `#wp-admin-bar-pwmlang-language-${ code }` )
		.locator( '> .ab-item' );
	await page.locator( '#wp-admin-bar-pwmlang-language' ).hover();
	await Promise.all( [
		page.waitForEvent( 'framenavigated', ( frame ) => {
			return frame === page.mainFrame();
		} ),
		link.evaluate( ( element ) => element.click() ),
	] );
	await page.waitForLoadState( 'domcontentloaded' );
}

test.describe( 'comment language', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-multi-language' );
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'post' ],
		} );
	} );

	test( 'inherits the post language and recalculates after a move', async ( {
		requestUtils,
	} ) => {
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'English comments',
			slug_prefix: 'english-comments',
		} );
		const german = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German comments',
			slug_prefix: 'german-comments',
		} );
		const comments = await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: english.ids[ 0 ],
			status: '1',
		} );
		await expectCommentLanguage( requestUtils, comments.ids[ 0 ], 'en' );

		await requestUtils.rest( {
			path: `/wp/v2/comments/${ comments.ids[ 0 ] }`,
			method: 'POST',
			data: { post: german.ids[ 0 ] },
		} );
		const moved = await requestUtils.rest( {
			path: `/wp/v2/comments/${ comments.ids[ 0 ] }?context=edit`,
			method: 'GET',
		} );
		expect( moved.post ).toBe( german.ids[ 0 ] );
		await expectCommentLanguage( requestUtils, comments.ids[ 0 ], 'de' );
	} );

	test( 'updates every comment when its post language changes', async ( {
		requestUtils,
	} ) => {
		const post = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Remapped comments',
			slug_prefix: 'remapped-comments',
		} );
		const comments = await createFixtures( requestUtils, 'comments', {
			count: 3,
			post_id: post.ids[ 0 ],
			status: '1',
		} );

		await requestUtils.rest( {
			path: `/pwmlang/v1/objects/post/${ post.ids[ 0 ] }/language`,
			method: 'POST',
			data: { language: 'de' },
		} );
		for ( const id of comments.ids ) {
			await expectCommentLanguage( requestUtils, id, 'de' );
		}
	} );

	test( 'keeps translated posts as separate public comment threads', async ( {
		page,
		requestUtils,
	} ) => {
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'English thread',
			slug_prefix: 'english-thread',
		} );
		const german = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German thread',
			slug_prefix: 'german-thread',
		} );
		await createFixtures( requestUtils, 'comments', {
			count: 2,
			post_id: english.ids[ 0 ],
			status: '1',
		} );
		await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: german.ids[ 0 ],
			status: '1',
		} );

		const enComments = await requestUtils.rest( {
			path: `/wp/v2/comments?post=${ english.ids[ 0 ] }&language=en`,
			method: 'GET',
		} );
		const deComments = await requestUtils.rest( {
			path: `/wp/v2/comments?post=${ german.ids[ 0 ] }&language=de`,
			method: 'GET',
		} );
		expect( enComments ).toHaveLength( 2 );
		expect( deComments ).toHaveLength( 1 );
		expect(
			enComments.every( ( item ) => item.post === english.ids[ 0 ] )
		).toBe( true );
		expect(
			deComments.every( ( item ) => item.post === german.ids[ 0 ] )
		).toBe( true );

		const feed = await gotoSite( page, '/de/comments/feed/' );
		expect( feed.status() ).toBe( 200 );
		const body = await page.locator( 'body' ).textContent();
		expect( body ).toContain( 'Fixture comment 1' );
	} );

	test( 'filters global REST comment collections by language while editors may request all', async ( {
		requestUtils,
	} ) => {
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'English global',
			slug_prefix: 'english-global',
		} );
		const german = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German global',
			slug_prefix: 'german-global',
		} );
		await createFixtures( requestUtils, 'comments', {
			count: 2,
			post_id: english.ids[ 0 ],
			status: '1',
		} );
		await createFixtures( requestUtils, 'comments', {
			count: 3,
			post_id: german.ids[ 0 ],
			status: '1',
		} );

		expect(
			await requestUtils.rest( {
				path: '/wp/v2/comments?language=en',
				method: 'GET',
			} )
		).toHaveLength( 2 );
		expect(
			await requestUtils.rest( {
				path: '/wp/v2/comments?language=de',
				method: 'GET',
			} )
		).toHaveLength( 3 );
		expect(
			await requestUtils.rest( {
				path: '/wp/v2/comments?language=all',
				method: 'GET',
			} )
		).toHaveLength( 5 );
	} );

	test( 'filters the normal comment administration screen and shows its language column', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'English admin comments',
			slug_prefix: 'english-admin-comments',
		} );
		const german = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German admin comments',
			slug_prefix: 'german-admin-comments',
		} );
		const enComments = await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: english.ids[ 0 ],
			status: '1',
		} );
		const deComments = await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: german.ids[ 0 ],
			status: '1',
		} );

		await admin.visitAdminPage( 'edit-comments.php' );
		await expect(
			page.getByRole( 'columnheader', { name: 'Language' } ).first()
		).toBeVisible();
		const href = await page
			.locator( '#wp-admin-bar-pwmlang-language-de a' )
			.getAttribute( 'href' );
		expect( href ).toBeTruthy();
		await page.goto( href );
		await expect(
			page.locator( `#comment-${ deComments.ids[ 0 ] }` )
		).toBeVisible();
		await expect(
			page.locator( `#comment-${ enComments.ids[ 0 ] }` )
		).toHaveCount( 0 );
	} );

	test( 'comment status counts follow the selected language and remain global in All languages', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			exact_title: 'English comment count post',
		} );
		const german = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			exact_title: 'German comment count post',
		} );
		await createFixtures( requestUtils, 'comments', {
			count: 2,
			post_id: english.ids[ 0 ],
			status: '1',
		} );
		await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: german.ids[ 0 ],
			status: '1',
		} );
		await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: german.ids[ 0 ],
			status: '0',
		} );

		await admin.visitAdminPage( 'edit-comments.php' );
		await expect( page.locator( '.subsubsub .all .count' ) ).toHaveText(
			'(4)'
		);
		await expect(
			page.locator( '.subsubsub .approved .count' )
		).toHaveText( '(3)' );
		await expect(
			page.locator( '.subsubsub .moderated .count' )
		).toHaveText( '(1)' );

		await selectAdminLanguage( page, 'de' );
		await expect( page.locator( '.subsubsub .all .count' ) ).toHaveText(
			'(2)'
		);
		await expect(
			page.locator( '.subsubsub .approved .count' )
		).toHaveText( '(1)' );
		await expect(
			page.locator( '.subsubsub .moderated .count' )
		).toHaveText( '(1)' );

		await selectAdminLanguage( page, 'all' );
		await expect( page.locator( '.subsubsub .all .count' ) ).toHaveText(
			'(4)'
		);
	} );
} );
