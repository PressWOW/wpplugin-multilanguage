/**
 * Explicit internal Gutenberg post-type eligibility.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const {
	configureMultilanguage,
	updateSettings,
} = require( '../../utils/fixtures' );

const INTERNAL_TYPES = [
	'wp_template',
	'wp_template_part',
	'wp_block',
	'wp_navigation',
];

test.describe( 'internal post types', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-multi-language' );
		await configureMultilanguage( requestUtils, {
			languages: [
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
			],
			defaultLanguage: 'en',
		} );
	} );

	test( 'starts with every internal type disabled', async ( {
		requestUtils,
	} ) => {
		const settings = await requestUtils.rest( {
			path: '/pwmlang/v1/settings',
			method: 'GET',
		} );
		for ( const postType of INTERNAL_TYPES ) {
			expect( settings.post_type_modes[ postType ] ).toBeUndefined();
		}
	} );

	test( 'allows explicit activation only for block-editor-eligible internal types', async ( {
		requestUtils,
	} ) => {
		for ( const postType of INTERNAL_TYPES ) {
			const settings = await updateSettings( requestUtils, {
				action: 'set_post_type_mode',
				object_type: postType,
				mode: 'linked',
			} );
			expect( settings.post_type_modes[ postType ] ).toBe( 'linked' );
		}

		const classic = await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'pwmlang_e2e_classic',
			mode: 'linked',
		} ).catch( ( error ) => error );
		expect( classic ).toMatchObject( {
			code: 'pwmlang_invalid_assignment',
		} );
	} );

	test( 'adds language fields to explicitly enabled internal REST resources', async ( {
		requestUtils,
	} ) => {
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'wp_block',
			mode: 'linked',
		} );
		const created = await requestUtils.rest( {
			path: '/wp/v2/blocks',
			method: 'POST',
			data: {
				title: 'Reusable multilingual block',
				content:
					'<!-- wp:paragraph --><p>Block content</p><!-- /wp:paragraph -->',
				status: 'draft',
			},
		} );
		expect( created.language ).toBe( 'en' );
		expect( created.translations ).toEqual( [] );
	} );
} );
