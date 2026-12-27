/**
 * Production REST schemas, permissions, privacy, and hostile input.
 *
 * @package
 */

const { test, expect, RequestUtils } = require( '../../utils/site' );
const {
	applyUserProfile,
	configureMultilanguage,
	createFixtures,
	createPostTranslation,
	createTermTranslation,
	updateSettings,
} = require( '../../utils/fixtures' );

const language = ( code, locale, position ) => ( {
	code,
	locale,
	name: code.toUpperCase(),
	native_name: code.toUpperCase(),
	direction: 'ltr',
	position,
	active: true,
	flag: code,
} );

async function configure( requestUtils ) {
	await requestUtils.activatePlugin( 'presswow-multi-language' );
	await configureMultilanguage( requestUtils, {
		languages: [
			language( 'en', 'en_US', 0 ),
			language( 'de', 'de_DE', 1 ),
			language( 'fr', 'fr_FR', 2 ),
			language( 'it', 'it_IT', 3 ),
			language( 'es', 'es_ES', 4 ),
		],
		defaultLanguage: 'en',
		postTypes: [ 'post' ],
		taxonomies: [ 'category' ],
	} );
}

test.describe( 'REST contracts and security', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await configure( requestUtils );
	} );

	test( 'publishes OPTIONS schemas for every production route family', async ( {
		playwright,
	} ) => {
		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		try {
			const routes = {
				'/wp-json/pwmlang/v1/languages': [ 'GET' ],
				'/wp-json/pwmlang/v1/context': [ 'GET', 'POST' ],
				'/wp-json/pwmlang/v1/settings': [ 'GET', 'POST' ],
				'/wp-json/pwmlang/v1/fields': [ 'GET' ],
				'/wp-json/pwmlang/v1/jobs': [ 'GET' ],
				'/wp-json/pwmlang/v1/jobs/example/run': [ 'POST' ],
				'/wp-json/pwmlang/v1/jobs/example/retry': [ 'POST' ],
				'/wp-json/pwmlang/v1/translations/post/1': [ 'GET' ],
				'/wp-json/pwmlang/v1/translations/term/1': [ 'GET' ],
				'/wp-json/pwmlang/v1/translations/posts/1/create': [ 'POST' ],
				'/wp-json/pwmlang/v1/translations/terms/1/create': [ 'POST' ],
				'/wp-json/pwmlang/v1/translations/post/1/link': [
					'POST',
					'DELETE',
				],
				'/wp-json/pwmlang/v1/translations/term/1/link': [
					'POST',
					'DELETE',
				],
				'/wp-json/pwmlang/v1/objects/post/1/language': [ 'POST' ],
				'/wp-json/pwmlang/v1/objects/term/1/language': [ 'POST' ],
			};
			for ( const [ path, expectedMethods ] of Object.entries(
				routes
			) ) {
				const response = await anonymous.fetch( path, {
					method: 'OPTIONS',
				} );
				expect( response.status(), path ).toBe( 200 );
				const schema = await response.json();
				expect( schema.namespace, path ).toBe( 'pwmlang/v1' );
				expect( schema.endpoints.length, path ).toBeGreaterThan( 0 );
				const methods = [
					...new Set(
						schema.endpoints.flatMap( ( endpoint ) =>
							Array.isArray( endpoint.methods )
								? endpoint.methods
								: Object.keys( endpoint.methods )
						)
					),
				];
				expect( methods, path ).toEqual(
					expect.arrayContaining( expectedMethods )
				);
			}
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'enforces anonymous, subscriber, editor, and administrator roles', async ( {
		playwright,
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'REST permissions',
			slug_prefix: 'rest-permissions',
		} );
		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		const password = 'Pwmlang-E2E-only-strong-password-1!';
		const subscriberName = `pwmlang-rest-subscriber-${ Date.now() }`;
		const editorName = `pwmlang-rest-editor-${ Date.now() }`;
		await requestUtils.createUser( {
			username: subscriberName,
			email: `${ subscriberName }@example.test`,
			password,
			roles: [ 'subscriber' ],
		} );
		await requestUtils.createUser( {
			username: editorName,
			email: `${ editorName }@example.test`,
			password,
			roles: [ 'editor' ],
		} );
		const subscriber = await RequestUtils.setup( {
			baseURL: process.env.WP_BASE_URL,
			user: { username: subscriberName, password },
		} );
		const editor = await RequestUtils.setup( {
			baseURL: process.env.WP_BASE_URL,
			user: { username: editorName, password },
		} );
		try {
			expect(
				(
					await anonymous.get(
						`/wp-json/pwmlang/v1/translations/post/${ source.ids[ 0 ] }`
					)
				).status()
			).toBe( 200 );
			expect(
				(
					await anonymous.post(
						`/wp-json/pwmlang/v1/translations/posts/${ source.ids[ 0 ] }/create`,
						{ data: { language: 'de' } }
					)
				).status()
			).toBe( 401 );
			await expect(
				subscriber.rest( {
					path: `/pwmlang/v1/translations/posts/${ source.ids[ 0 ] }/create`,
					method: 'POST',
					data: { language: 'de' },
				} )
			).rejects.toMatchObject( { code: 'pwmlang_forbidden' } );

			const created = await editor.rest( {
				path: `/pwmlang/v1/translations/posts/${ source.ids[ 0 ] }/create`,
				method: 'POST',
				data: { language: 'de' },
			} );
			expect( created.id ).toBeGreaterThan( 0 );
			expect(
				await requestUtils.rest( {
					path: '/pwmlang/v1/settings',
					method: 'GET',
				} )
			).toHaveProperty( 'default_language', 'en' );
			await expect(
				editor.rest( {
					path: '/pwmlang/v1/settings',
					method: 'GET',
				} )
			).rejects.toMatchObject( { code: 'pwmlang_forbidden' } );
		} finally {
			await anonymous.dispose();
			await subscriber.request.dispose();
			await editor.request.dispose();
		}
	} );

	test( 'links a draft through an application password without a REST nonce', async ( {
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Application password source',
			slug_prefix: 'application-password-source',
		} );
		const target = await requestUtils.rest( {
			path: '/wp/v2/posts',
			method: 'POST',
			data: { title: 'Application password target', status: 'draft' },
		} );
		const user = await requestUtils.rest( {
			path: '/wp/v2/users/me?context=edit',
			method: 'GET',
		} );
		const credential = await requestUtils.rest( {
			path: '/wp/v2/users/me/application-passwords?context=edit',
			method: 'POST',
			data: { name: 'Multilanguage REST test' },
		} );
		expect( typeof user.username ).toBe( 'string' );
		expect( typeof credential.password ).toBe( 'string' );
		const authorization = `Basic ${ Buffer.from(
			`${ user.username }:${ credential.password }`
		).toString( 'base64' ) }`;
		try {
			const identity = await fetch(
				`${ process.env.WP_BASE_URL }/?rest_route=/wp/v2/users/me`,
				{ headers: { Authorization: authorization } }
			);
			expect( identity.status, await identity.text() ).toBe( 200 );
			const response = await fetch(
				`${ process.env.WP_BASE_URL }/?rest_route=/pwmlang/v1/translations/post/${ source.ids[ 0 ] }/link`,
				{
					method: 'POST',
					headers: {
						Authorization: authorization,
						'Content-Type': 'application/json',
					},
					body: JSON.stringify( {
						target_id: target.id,
						language: 'de',
					} ),
				}
			);
			expect( response.status, await response.text() ).toBe( 200 );
			const linked = await requestUtils.rest( {
				path: `/pwmlang/v1/translations/post/${ source.ids[ 0 ] }?context=edit`,
				method: 'GET',
			} );
			expect( linked.translations ).toEqual(
				expect.arrayContaining( [
					expect.objectContaining( {
						id: target.id,
						language: 'de',
					} ),
				] )
			);
		} finally {
			await requestUtils.rest( {
				path: `/wp/v2/users/me/application-passwords/${ credential.uuid }`,
				method: 'DELETE',
			} );
		}
	} );

	test( 'rejects invalid nonces and hostile codes, IDs, kinds, and paths', async ( {
		admin,
		page,
		playwright,
		requestUtils,
	}, testInfo ) => {
		testInfo.annotations.push( { type: 'pwmlang-allow-console-errors' } );
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Hostile REST',
			slug_prefix: 'hostile-rest',
		} );
		await admin.visitAdminPage( 'edit.php' );
		const missingNonce = await page.evaluate( async ( id ) => {
			const response = await fetch(
				`/wp-json/pwmlang/v1/objects/post/${ id }/language`,
				{
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { language: 'de' } ),
				}
			);
			return { status: response.status, body: await response.json() };
		}, source.ids[ 0 ] );
		expect( missingNonce ).toMatchObject( {
			status: 401,
			body: { code: 'pwmlang_forbidden' },
		} );
		const invalidNonce = await page.evaluate( async ( id ) => {
			const response = await fetch(
				`/wp-json/pwmlang/v1/objects/post/${ id }/language`,
				{
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': 'invalid',
					},
					body: JSON.stringify( { language: 'de' } ),
				}
			);
			return { status: response.status, body: await response.json() };
		}, source.ids[ 0 ] );
		expect( invalidNonce ).toMatchObject( {
			status: 403,
			body: { code: 'rest_cookie_invalid_nonce' },
		} );
		const invalidJobNonce = await page.evaluate( async () => {
			const response = await fetch(
				'/wp-json/pwmlang/v1/jobs/missing-job/retry',
				{
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': 'invalid' },
				}
			);
			return { status: response.status, body: await response.json() };
		} );
		expect( invalidJobNonce ).toMatchObject( {
			status: 403,
			body: { code: 'rest_cookie_invalid_nonce' },
		} );

		await expect(
			requestUtils.rest( {
				path: `/pwmlang/v1/objects/post/${ source.ids[ 0 ] }/language`,
				method: 'POST',
				data: { language: 'ZZ' },
			} )
		).rejects.toMatchObject( { code: 'rest_invalid_param' } );
		await expect(
			requestUtils.rest( {
				path: `/pwmlang/v1/objects/post/${ source.ids[ 0 ] }/language`,
				method: 'POST',
				data: { language: 'zz' },
			} )
		).rejects.toMatchObject( { code: 'pwmlang_invalid_language' } );

		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		try {
			for ( const path of [
				'/wp-json/pwmlang/v1/translations/post/0',
				'/wp-json/pwmlang/v1/translations/post/999999999999999999999',
				'/wp-json/pwmlang/v1/translations/comment/1',
				'/wp-json/pwmlang/v1/translations/..%2Fpost/1',
				'/wp-json/pwmlang/v1/translations/post/not-an-id',
			] ) {
				expect(
					( await anonymous.get( path ) ).status(),
					path
				).toBeGreaterThanOrEqual( 400 );
			}
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'omits draft, private, trashed, and inactive siblings from anonymous payloads', async ( {
		playwright,
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Public source',
			slug_prefix: 'public-source',
		} );
		const draft = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		const privatePost = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'fr'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ privatePost.id }`,
			method: 'POST',
			data: { status: 'private' },
		} );
		const inactive = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'it'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ inactive.id }`,
			method: 'POST',
			data: { status: 'publish' },
		} );
		await updateSettings( requestUtils, {
			action: 'activate_language',
			code: 'it',
			active: false,
		} );
		const trashed = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'es'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ trashed.id }`,
			method: 'DELETE',
			data: { force: false },
		} );
		expect( draft.id ).toBeGreaterThan( 0 );

		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		try {
			const response = await anonymous.get(
				`/wp-json/pwmlang/v1/translations/post/${ source.ids[ 0 ] }`
			);
			expect( response.status() ).toBe( 200 );
			const payload = await response.json();
			expect(
				payload.translations.map( ( item ) => item.language )
			).toEqual( [ 'en' ] );
			expect( JSON.stringify( payload ) ).not.toContain(
				String( privatePost.id )
			);
			expect( JSON.stringify( payload ) ).not.toContain(
				String( inactive.id )
			);
			expect( JSON.stringify( payload ) ).not.toContain(
				String( trashed.id )
			);
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'keeps duplicate creation idempotent and requires confirmation to replace a member', async ( {
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Idempotent source',
			slug_prefix: 'idempotent-source',
		} );
		const created = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		const repeated = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		expect( repeated.id ).toBe( created.id );

		const replacement = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'draft',
			title_prefix: 'Replacement member',
			slug_prefix: 'replacement-member',
		} );
		const confirmation = await requestUtils
			.rest( {
				path: `/pwmlang/v1/translations/post/${ source.ids[ 0 ] }/link`,
				method: 'POST',
				data: {
					target_id: replacement.ids[ 0 ],
					language: 'de',
				},
			} )
			.catch( ( error ) => error );
		expect( confirmation.code ).toBe( 'pwmlang_confirmation_required' );
		expect( confirmation.data.confirmation_token ).toEqual(
			expect.any( String )
		);
		const replaced = await requestUtils.rest( {
			path: `/pwmlang/v1/translations/post/${ source.ids[ 0 ] }/link`,
			method: 'POST',
			data: {
				target_id: replacement.ids[ 0 ],
				language: 'de',
				confirmation_token: confirmation.data.confirmation_token,
			},
		} );
		expect( replaced.translations ).toEqual( {
			en: source.ids[ 0 ],
			de: replacement.ids[ 0 ],
		} );
	} );

	test( 'links two compatible standalone posts without confirmation', async ( {
		requestUtils,
	} ) => {
		const english = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'draft',
			title_prefix: 'Standalone English',
			slug_prefix: 'standalone-english',
		} );
		const german = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'post',
			status: 'draft',
			title_prefix: 'Standalone German',
			slug_prefix: 'standalone-german',
		} );

		const linked = await requestUtils.rest( {
			path: `/pwmlang/v1/translations/post/${ english.ids[ 0 ] }/link`,
			method: 'POST',
			data: {
				target_id: german.ids[ 0 ],
				language: 'de',
				confirmed: false,
			},
		} );

		expect( linked.translations ).toEqual( {
			en: english.ids[ 0 ],
			de: german.ids[ 0 ],
		} );
	} );

	test( 'gets, creates, links, unlinks, and changes term translations through production routes', async ( {
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: 'category',
			exact_name: 'REST term source',
		} );
		const created = await createTermTranslation(
			requestUtils,
			source.ids[ 0 ],
			'category',
			'de'
		);
		const state = await requestUtils.rest( {
			path: `/pwmlang/v1/translations/term/${ source.ids[ 0 ] }?taxonomy=category`,
			method: 'GET',
		} );
		expect( state.translations.map( ( item ) => item.id ) ).toEqual(
			expect.arrayContaining( [ source.ids[ 0 ], created.id ] )
		);
		const unlinked = await requestUtils.rest( {
			path: `/pwmlang/v1/translations/term/${ created.id }/link?taxonomy=category`,
			method: 'DELETE',
		} );
		expect( unlinked.translations ).toEqual( {} );
		const changed = await requestUtils.rest( {
			path: `/pwmlang/v1/objects/term/${ created.id }/language`,
			method: 'POST',
			data: { taxonomy: 'category', language: 'fr' },
		} );
		expect( changed.language ).toBe( 'fr' );
		const linked = await requestUtils.rest( {
			path: `/pwmlang/v1/translations/term/${ source.ids[ 0 ] }/link`,
			method: 'POST',
			data: {
				taxonomy: 'category',
				target_id: created.id,
				language: 'fr',
				confirmed: false,
			},
		} );
		expect( linked.translations ).toEqual( {
			en: source.ids[ 0 ],
			fr: created.id,
		} );
	} );

	test( 'keeps hostile and inactive term resources private with stable errors', async ( {
		playwright,
		requestUtils,
	} ) => {
		const source = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'en',
			taxonomy: 'category',
			exact_name: 'Public REST term',
		} );
		const hidden = await createTermTranslation(
			requestUtils,
			source.ids[ 0 ],
			'category',
			'de'
		);
		await updateSettings( requestUtils, {
			action: 'activate_language',
			code: 'de',
			active: false,
		} );
		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		try {
			const visible = await anonymous.get(
				`/wp-json/pwmlang/v1/translations/term/${ source.ids[ 0 ] }?taxonomy=category`
			);
			expect( visible.status() ).toBe( 200 );
			const payload = await visible.json();
			expect( payload.translations.map( ( item ) => item.id ) ).toEqual( [
				source.ids[ 0 ],
			] );
			expect( JSON.stringify( payload ) ).not.toContain(
				String( hidden.id )
			);
			for ( const path of [
				`/wp-json/pwmlang/v1/translations/term/${ source.ids[ 0 ] }`,
				'/wp-json/pwmlang/v1/translations/term/99999999?taxonomy=category',
				`/wp-json/pwmlang/v1/translations/term/${ source.ids[ 0 ] }?taxonomy=post_tag`,
			] ) {
				const response = await anonymous.get( path );
				expect( response.status(), path ).toBe( 404 );
				expect( ( await response.json() ).code, path ).toBe(
					'pwmlang_forbidden'
				);
			}
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'authorizes an exact inactive term collection by object meta capability', async ( {
		requestUtils,
	} ) => {
		const allowed = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'de',
			taxonomy: 'category',
			exact_name: 'Allowed inactive REST term',
			slug_prefix: `allowed-inactive-rest-${ Date.now() }`,
		} );
		const denied = await createFixtures( requestUtils, 'terms', {
			count: 1,
			language: 'de',
			taxonomy: 'category',
			exact_name: 'Denied inactive REST term',
			slug_prefix: `denied-inactive-rest-${ Date.now() }`,
		} );
		await updateSettings( requestUtils, {
			action: 'activate_language',
			code: 'de',
			active: false,
		} );
		const password = 'Pwmlang-E2E-only-strong-password-1!';
		const username = `pwmlang-exact-term-${ Date.now() }`;
		const user = await requestUtils.createUser( {
			username,
			email: `${ username }@example.test`,
			password,
			roles: [ 'subscriber' ],
		} );
		await applyUserProfile(
			requestUtils,
			user.id,
			'term_member_limited',
			denied.ids[ 0 ]
		);
		const editor = await RequestUtils.setup( {
			baseURL: process.env.WP_BASE_URL,
			user: { username, password },
		} );
		try {
			const allowedCollection = await editor.rest( {
				path: `/wp/v2/categories?include=${ allowed.ids[ 0 ] }&language=de&context=edit`,
				method: 'GET',
			} );
			expect( allowedCollection.map( ( item ) => item.id ) ).toEqual( [
				allowed.ids[ 0 ],
			] );
			const deniedResponse = await editor.request.get(
				`/wp-json/wp/v2/categories?include=${ denied.ids[ 0 ] }&language=de&context=edit`
			);
			expect( deniedResponse.status() ).toBe( 400 );
			const deniedPayload = await deniedResponse.json();
			expect( deniedPayload.code ).toBe( 'rest_invalid_param' );
			expect( JSON.stringify( deniedPayload ) ).not.toContain(
				String( denied.ids[ 0 ] )
			);
		} finally {
			await editor.request.dispose();
		}
	} );

	test( 'lists, retries, and runs jobs with stable missing-job errors', async ( {
		requestUtils,
	} ) => {
		const seeded = await createFixtures(
			requestUtils,
			'jobs',
			{ count: 1, state: 'failed', marker: 'rest-route-matrix' },
			true
		);
		const listed = await requestUtils.rest( {
			path: '/pwmlang/v1/jobs',
			method: 'GET',
		} );
		expect( listed.map( ( job ) => job.id ) ).toContain( seeded.ids[ 0 ] );
		const retried = await requestUtils.rest( {
			path: `/pwmlang/v1/jobs/${ seeded.ids[ 0 ] }/retry`,
			method: 'POST',
		} );
		expect( retried.status ).toBe( 'pending' );
		let run;
		for ( let attempt = 0; attempt < 10; attempt++ ) {
			run = await requestUtils.rest( {
				path: `/pwmlang/v1/jobs/${ seeded.ids[ 0 ] }/run`,
				method: 'POST',
			} );
			if ( [ 'complete', 'failed' ].includes( run.status ) ) {
				break;
			}
		}
		expect( run.status ).toBe( 'failed' );
		await expect(
			requestUtils.rest( {
				path: '/pwmlang/v1/jobs/missing-job/retry',
				method: 'POST',
			} )
		).rejects.toMatchObject( { code: 'pwmlang_job_failed' } );
		await expect(
			requestUtils.rest( {
				path: '/pwmlang/v1/jobs/missing-job/run',
				method: 'POST',
			} )
		).rejects.toMatchObject( { code: 'pwmlang_job_locked' } );
	} );

	test( 'supports collection language and privileged all queries with resource fields', async ( {
		playwright,
		requestUtils,
	} ) => {
		const english = await createFixtures( requestUtils, 'posts', {
			count: 2,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'REST English',
			slug_prefix: 'rest-english',
		} );
		const german = await createFixtures( requestUtils, 'posts', {
			count: 3,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'REST German',
			slug_prefix: 'rest-german',
		} );
		const enCollection = await requestUtils.rest( {
			path: '/wp/v2/posts?language=en&per_page=100',
			method: 'GET',
		} );
		const deCollection = await requestUtils.rest( {
			path: '/wp/v2/posts?language=de&per_page=100',
			method: 'GET',
		} );
		const allCollection = await requestUtils.rest( {
			path: '/wp/v2/posts?language=all&per_page=100',
			method: 'GET',
		} );
		expect( enCollection ).toHaveLength( 2 );
		expect( deCollection ).toHaveLength( 3 );
		expect( allCollection ).toHaveLength( 5 );
		expect( enCollection.every( ( item ) => item.language === 'en' ) ).toBe(
			true
		);
		expect( deCollection.every( ( item ) => item.language === 'de' ) ).toBe(
			true
		);
		expect( enCollection[ 0 ].translations ).toEqual( [] );
		expect( english.ids ).toHaveLength( 2 );
		expect( german.ids ).toHaveLength( 3 );

		const anonymous = await playwright.request.newContext( {
			baseURL: process.env.WP_BASE_URL,
		} );
		try {
			const response = await anonymous.get(
				'/wp-json/wp/v2/posts?language=all&per_page=100'
			);
			expect( response.status() ).toBe( 200 );
			const anonymousIds = ( await response.json() ).map(
				( item ) => item.id
			);
			expect( anonymousIds ).toEqual(
				expect.arrayContaining( english.ids )
			);
			expect( anonymousIds ).not.toEqual(
				expect.arrayContaining( german.ids )
			);
		} finally {
			await anonymous.dispose();
		}
	} );

	test( 'requires edit access to every affected group member', async ( {
		requestUtils,
	} ) => {
		const password = 'Pwmlang-E2E-only-strong-password-1!';
		const username = `pwmlang-rest-author-${ Date.now() }`;
		const author = await requestUtils.createUser( {
			username,
			email: `${ username }@example.test`,
			password,
			roles: [ 'author' ],
		} );
		const source = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'Author source',
			slug_prefix: 'author-source',
			author: author.id,
		} );
		const sibling = await createPostTranslation(
			requestUtils,
			source.ids[ 0 ],
			'de'
		);
		await requestUtils.rest( {
			path: `/wp/v2/posts/${ sibling.id }`,
			method: 'POST',
			data: { author: 1 },
		} );
		const authorRequests = await RequestUtils.setup( {
			baseURL: process.env.WP_BASE_URL,
			user: { username, password },
		} );
		try {
			await expect(
				authorRequests.rest( {
					path: `/pwmlang/v1/translations/post/${ source.ids[ 0 ] }/link`,
					method: 'DELETE',
				} )
			).rejects.toMatchObject( { code: 'pwmlang_forbidden' } );
		} finally {
			await authorRequests.request.dispose();
		}
	} );
} );
