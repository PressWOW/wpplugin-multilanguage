const { expect } = require( '@playwright/test' );
const { test, RequestUtils } = require( '../../utils/site' );
const {
	applyUserProfile,
	configureMultilanguage,
	createFixtures,
	createTermTranslation,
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

async function setup( requestUtils, overrides = {}, postTypes = [ 'post' ] ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes,
	} );
	return createFixtures( requestUtils, 'posts', {
		count: 1,
		language: 'en',
		post_type: 'post',
		status: 'draft',
		exact_title: 'Permission source',
		...overrides,
	} );
}

async function userRequests( requestUtils, role ) {
	const password = 'Pwmlang-E2E-only-strong-password-1!';
	const username = `pwmlang-${ role }-${ Date.now() }-${ Math.random()
		.toString( 16 )
		.slice( 2 ) }`;
	const user = await requestUtils.createUser( {
		username,
		email: `${ username }@example.test`,
		password,
		roles: [ role ],
	} );
	const requests = await RequestUtils.setup( {
		baseURL: process.env.WP_BASE_URL,
		user: { username, password },
	} );

	return { user, requests };
}

async function openSidebar( page, id ) {
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	const closeGuide = page.getByRole( 'button', { name: 'Close' } );
	if ( await closeGuide.isVisible() ) {
		await closeGuide.click();
	}
	await page.getByRole( 'button', { name: /Translations/ } ).click();
	return page.locator( '.interface-complementary-area' ).filter( {
		hasText: 'Translations',
	} );
}

test.describe( 'editor permissions and accessibility', () => {
	test.beforeEach( () => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-request-failures',
			description:
				'The editor aborts in-flight reads when Playwright closes the page.',
		} );
	} );

	test( 'surfaces invalid mutation nonces without losing keyboard focus', async ( {
		page,
		requestUtils,
	} ) => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-console-errors',
			description: 'The expected 403 is reported by the browser console.',
		} );
		const source = await setup( requestUtils );
		await page.route(
			'**/wp-json/pwmlang/v1/translations/posts/**/create*',
			( route ) =>
				route.fulfill( {
					status: 403,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'pwmlang_rest_nonce_required',
						message: 'A valid REST nonce is required.',
					} ),
				} )
		);
		const sidebar = await openSidebar( page, source.ids[ 0 ] );
		const create = sidebar.getByRole( 'button', {
			name: 'Create Deutsch translation',
		} );
		await create.focus();
		await page.keyboard.press( 'Enter' );
		const alert = sidebar.getByRole( 'alert' );
		await expect( alert ).toContainText( 'session expired' );
		await expect( alert ).toBeFocused();
	} );

	test( 'supports keyboard traversal and exposes explicit action names', async ( {
		page,
		requestUtils,
	} ) => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-request-failures',
			description:
				'The editor aborts in-flight reads when Playwright closes the page.',
		} );
		const source = await setup( requestUtils );
		const sidebar = await openSidebar( page, source.ids[ 0 ] );
		const create = sidebar.getByRole( 'button', {
			name: 'Create Deutsch translation',
		} );
		await expect( create ).toBeVisible();
		await create.focus();
		await expect( create ).toBeFocused();
		await page.keyboard.press( 'Shift+Tab' );
		await expect(
			sidebar.getByRole( 'button', { name: 'Languages' } )
		).toBeFocused();
		await expect(
			sidebar.getByRole( 'button', { name: 'Post language' } )
		).toHaveAttribute( 'aria-expanded', 'false' );
	} );

	test( 'denies a subscriber without source edit access while an author can translate their own post', async ( {
		requestUtils,
	} ) => {
		const author = await userRequests( requestUtils, 'author' );
		const subscriber = await userRequests( requestUtils, 'subscriber' );
		try {
			const source = await setup( requestUtils, {
				author: author.user.id,
			} );
			await expect(
				subscriber.requests.rest( {
					path: `/pwmlang/v1/translations/posts/${ source.ids[ 0 ] }/create`,
					method: 'POST',
					data: { language: 'de' },
				} )
			).rejects.toMatchObject( { code: 'pwmlang_forbidden' } );
			const created = await author.requests.rest( {
				path: `/pwmlang/v1/translations/posts/${ source.ids[ 0 ] }/create`,
				method: 'POST',
				data: { language: 'de' },
			} );
			expect( created.id ).toBeGreaterThan( 0 );
		} finally {
			await author.requests.request.dispose();
			await subscriber.requests.request.dispose();
		}
	} );

	test( 'requires the post type mapped create capability after source edit access', async ( {
		requestUtils,
	} ) => {
		const editor = await userRequests( requestUtils, 'subscriber' );
		try {
			const source = await setup(
				requestUtils,
				{
					post_type: 'pwmlang_e2e_book',
					exact_title: 'Mapped capability source',
				},
				[ 'post', 'pwmlang_e2e_book' ]
			);
			await applyUserProfile(
				requestUtils,
				editor.user.id,
				'source_editor_no_create'
			);
			await expect(
				editor.requests.rest( {
					path: `/pwmlang/v1/translations/posts/${ source.ids[ 0 ] }/create`,
					method: 'POST',
					data: { language: 'de' },
				} )
			).rejects.toMatchObject( { code: 'pwmlang_forbidden' } );

			await applyUserProfile(
				requestUtils,
				editor.user.id,
				'target_editor'
			);
			const created = await editor.requests.rest( {
				path: `/pwmlang/v1/translations/posts/${ source.ids[ 0 ] }/create`,
				method: 'POST',
				data: { language: 'de' },
			} );
			expect( created.id ).toBeGreaterThan( 0 );
		} finally {
			await editor.requests.request.dispose();
		}
	} );

	test( 'requires target and every affected post sibling to be editable by a limited role', async ( {
		requestUtils,
	} ) => {
		const limited = await userRequests( requestUtils, 'subscriber' );
		try {
			await applyUserProfile(
				requestUtils,
				limited.user.id,
				'member_limited'
			);
			const source = await setup( requestUtils, {
				author: limited.user.id,
			} );
			const target = await createFixtures( requestUtils, 'posts', {
				count: 1,
				language: 'de',
				post_type: 'post',
				status: 'draft',
				exact_title: 'Admin-owned target',
			} );
			await expect(
				limited.requests.rest( {
					path: `/pwmlang/v1/translations/post/${ source.ids[ 0 ] }/link`,
					method: 'POST',
					data: {
						target_id: target.ids[ 0 ],
						language: 'de',
						confirmed: false,
					},
				} )
			).rejects.toMatchObject( { code: 'pwmlang_forbidden' } );

			const linked = await requestUtils.rest( {
				path: `/pwmlang/v1/translations/post/${ source.ids[ 0 ] }/link`,
				method: 'POST',
				data: {
					target_id: target.ids[ 0 ],
					language: 'de',
					confirmed: false,
				},
			} );
			await expect(
				limited.requests.rest( {
					path: `/pwmlang/v1/translations/post/${ source.ids[ 0 ] }/link`,
					method: 'DELETE',
				} )
			).rejects.toMatchObject( { code: 'pwmlang_forbidden' } );
			expect( linked.translations.de ).toBe( target.ids[ 0 ] );
		} finally {
			await limited.requests.request.dispose();
		}
	} );

	test( 'requires every exact affected term sibling to be editable', async ( {
		requestUtils,
	} ) => {
		const editor = await userRequests( requestUtils, 'subscriber' );
		try {
			await configureMultilanguage( requestUtils, {
				languages,
				defaultLanguage: 'en',
				taxonomies: [ 'category' ],
			} );
			const source = await createFixtures( requestUtils, 'terms', {
				count: 1,
				language: 'en',
				taxonomy: 'category',
				exact_name: 'Permission term source',
			} );
			const sibling = await createTermTranslation(
				requestUtils,
				source.ids[ 0 ],
				'category',
				'de'
			);
			await applyUserProfile(
				requestUtils,
				editor.user.id,
				'term_member_limited',
				sibling.id
			);
			await expect(
				editor.requests.rest( {
					path: `/pwmlang/v1/translations/term/${ source.ids[ 0 ] }/link?taxonomy=category`,
					method: 'DELETE',
				} )
			).rejects.toMatchObject( { code: 'pwmlang_forbidden' } );
		} finally {
			await editor.requests.request.dispose();
		}
	} );
} );
