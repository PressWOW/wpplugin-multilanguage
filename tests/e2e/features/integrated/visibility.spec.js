/**
 * Mixed-mode visibility and shared integrated comments.
 *
 * @package
 */

const { test, expect } = require( '../../utils/site' );
const {
	configureMultilanguage,
	createFixtures,
	inspectFixture,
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

test.describe( 'integrated visibility', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-multi-language' );
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'post' ],
		} );
		await requestUtils.rest( {
			path: '/pwmlang/v1/settings',
			method: 'POST',
			data: {
				action: 'set_post_type_mode',
				object_type: 'page',
				mode: 'integrated',
			},
		} );
	} );

	test( 'returns the same integrated object from every active-language collection and raw search', async ( {
		requestUtils,
	} ) => {
		const integrated = await createFixtures( requestUtils, 'posts', {
			count: 1,
			post_type: 'page',
			status: 'publish',
			title_prefix: '[en]Conference[/en][de]Tagung[/de]',
			slug_prefix: 'shared-page',
		} );

		for ( const language of [ 'en', 'de' ] ) {
			const pages = await requestUtils.rest( {
				path: `/wp/v2/pages?include=${ integrated.ids[ 0 ] }&language=${ language }&context=edit`,
				method: 'GET',
			} );
			expect( pages.map( ( page ) => page.id ) ).toEqual(
				integrated.ids
			);
			expect( pages[ 0 ].title.raw ).toContain( '[de]Tagung' );
		}

		const search = await requestUtils.rest( {
			path: '/wp/v2/pages?search=Tagung&language=en',
			method: 'GET',
		} );
		expect( search.map( ( page ) => page.id ) ).toContain(
			integrated.ids[ 0 ]
		);
	} );

	test( 'keeps one language-neutral integrated comment thread while linked comments remain isolated', async ( {
		requestUtils,
	} ) => {
		const integrated = await createFixtures( requestUtils, 'posts', {
			count: 1,
			post_type: 'page',
			status: 'publish',
			title_prefix: 'Shared comments',
			slug_prefix: 'shared-comments',
		} );
		const linkedEnglish = await createFixtures( requestUtils, 'posts', {
			count: 1,
			post_type: 'post',
			status: 'publish',
			language: 'en',
			title_prefix: 'English comments',
			slug_prefix: 'english-comments',
		} );
		const linkedGerman = await createFixtures( requestUtils, 'posts', {
			count: 1,
			post_type: 'post',
			status: 'publish',
			language: 'de',
			title_prefix: 'German comments',
			slug_prefix: 'german-comments',
		} );
		const sharedComment = await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: integrated.ids[ 0 ],
			status: '1',
		} );
		const englishComment = await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: linkedEnglish.ids[ 0 ],
			status: '1',
		} );
		const germanComment = await createFixtures( requestUtils, 'comments', {
			count: 1,
			post_id: linkedGerman.ids[ 0 ],
			status: '1',
		} );

		const storedComment = await inspectFixture(
			requestUtils,
			'comment',
			sharedComment.ids[ 0 ]
		);
		expect( storedComment.language ).toBe( '' );

		for ( const language of [ 'en', 'de' ] ) {
			const thread = await requestUtils.rest( {
				path: `/wp/v2/comments?post=${ integrated.ids[ 0 ] }&language=${ language }`,
				method: 'GET',
			} );
			expect( thread.map( ( comment ) => comment.id ) ).toEqual(
				sharedComment.ids
			);
		}

		const english = await requestUtils.rest( {
			path: '/wp/v2/comments?language=en',
			method: 'GET',
		} );
		const englishIds = english.map( ( comment ) => comment.id );
		expect( englishIds ).toContain( sharedComment.ids[ 0 ] );
		expect( englishIds ).toContain( englishComment.ids[ 0 ] );
		expect( englishIds ).not.toContain( germanComment.ids[ 0 ] );

		const german = await requestUtils.rest( {
			path: '/wp/v2/comments?language=de',
			method: 'GET',
		} );
		const germanIds = german.map( ( comment ) => comment.id );
		expect( germanIds ).toContain( sharedComment.ids[ 0 ] );
		expect( germanIds ).toContain( germanComment.ids[ 0 ] );
		expect( germanIds ).not.toContain( englishComment.ids[ 0 ] );
		expect(
			germanIds.filter( ( id ) => id === sharedComment.ids[ 0 ] )
		).toHaveLength( 1 );
	} );
} );
