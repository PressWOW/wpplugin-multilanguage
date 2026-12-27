/**
 * Closed E2E user-profile fixture contract.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const {
	E2E_SECRET,
	applyUserProfile,
	createFixtures,
} = require( '../../utils/fixtures' );
const { configureMedia } = require( '../media/_setup' );

test.describe( 'closed user profile fixtures', () => {
	test( 'publishes the allowlist and requires the control secret', async ( {
		playwright,
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		try {
			const response = await anonymous.fetch(
				'/wp-json/pwmlang-e2e/v1/users/profile',
				{ method: 'OPTIONS' }
			);
			expect( response.status() ).toBe( 200 );
			const schema = await response.json();
			expect( schema.namespace ).toBe( 'pwmlang-e2e/v1' );
			expect( schema.endpoints[ 0 ].args.profile.enum ).toEqual( [
				'source_editor_no_create',
				'target_editor',
				'member_limited',
				'term_member_limited',
			] );
		} finally {
			await anonymous.dispose();
		}

		await expect(
			requestUtils.rest( {
				path: '/pwmlang-e2e/v1/users/profile',
				method: 'POST',
				data: { id: 2, profile: 'target_editor' },
			} )
		).rejects.toMatchObject( { code: 'pwmlang_e2e_secret_required' } );
		await expect(
			requestUtils.rest( {
				path: '/pwmlang-e2e/v1/users/profile',
				method: 'POST',
				headers: { 'X-PWMLANG-E2E-Secret': E2E_SECRET },
				data: { id: 2, profile: 'arbitrary_role' },
			} )
		).rejects.toMatchObject( { code: 'rest_invalid_param' } );
	} );

	test( 'applies only the bounded disposable-user profiles', async ( {
		requestUtils,
	} ) => {
		await configureMedia( requestUtils, false );
		const user = await requestUtils.createUser( {
			username: `pwmlang-profile-${ Date.now() }`,
			email: `pwmlang-profile-${ Date.now() }@example.test`,
			password: 'Pwmlang-E2E-only-strong-password-1!',
			roles: [ 'subscriber' ],
		} );
		expect(
			await applyUserProfile(
				requestUtils,
				user.id,
				'source_editor_no_create'
			)
		).toMatchObject( { roles: [ 'editor' ] } );
		expect(
			await applyUserProfile( requestUtils, user.id, 'target_editor' )
		).toMatchObject( { roles: [ 'editor' ] } );
		expect(
			await applyUserProfile( requestUtils, user.id, 'member_limited' )
		).toMatchObject( { roles: [ 'contributor' ] } );
		await expect(
			applyUserProfile( requestUtils, user.id, 'term_member_limited' )
		).rejects.toMatchObject( { code: 'pwmlang_e2e_term_required' } );
		const term = await createFixtures( requestUtils, 'terms', {
			count: 1,
			taxonomy: 'category',
			exact_name: 'Denied member',
		} );
		expect(
			await applyUserProfile(
				requestUtils,
				user.id,
				'term_member_limited',
				term.ids[ 0 ]
			)
		).toMatchObject( {
			roles: [ 'editor' ],
			object_id: term.ids[ 0 ],
		} );
	} );
} );
