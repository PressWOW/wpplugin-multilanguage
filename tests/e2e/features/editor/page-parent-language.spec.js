const { expect } = require( '@playwright/test' );
const { test } = require( '../../utils/site' );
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

async function setupPages( requestUtils ) {
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes: [ 'page' ],
	} );
	const englishParent = await createFixtures( requestUtils, 'posts', {
		count: 1,
		language: 'en',
		post_type: 'page',
		status: 'publish',
		exact_title: 'English parent',
	} );
	const englishChild = await createFixtures( requestUtils, 'posts', {
		count: 1,
		language: 'en',
		post_type: 'page',
		status: 'publish',
		exact_title: 'English child',
	} );
	const germanParent = await createFixtures( requestUtils, 'posts', {
		count: 1,
		language: 'de',
		post_type: 'page',
		status: 'publish',
		exact_title: 'German parent',
	} );

	return {
		englishParent: englishParent.ids[ 0 ],
		englishChild: englishChild.ids[ 0 ],
		germanParent: germanParent.ids[ 0 ],
	};
}

test.describe( 'linked page parent language boundary', () => {
	test( 'offers only exact-language parents in Quick Edit while admin context is All', async ( {
		page,
		requestUtils,
	} ) => {
		await configureMultilanguage( requestUtils, {
			languages,
			defaultLanguage: 'en',
			postTypes: [ 'page' ],
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'en',
			post_type: 'page',
			exact_title: 'English quick parent',
		} );
		await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'page',
			exact_title: 'German quick parent',
		} );
		const child = await createFixtures( requestUtils, 'posts', {
			count: 1,
			language: 'de',
			post_type: 'page',
			exact_title: 'German quick child',
		} );

		await page.goto( '/wp-admin/edit.php?post_type=page&language=all' );
		await expect( page.locator( `#post-${ child.ids[ 0 ] }` ) ).toHaveClass(
			/pwmlang-language-de/
		);
		await page
			.locator( `#post-${ child.ids[ 0 ] } .editinline` )
			.evaluate( ( element ) => element.click() );
		const parent = page.locator(
			`#edit-${ child.ids[ 0 ] } select[name="post_parent"]`
		);
		await expect( parent ).toContainText( 'German quick parent' );
		await expect( parent ).not.toContainText( 'English quick parent' );
	} );

	test( 'offers only exact-language parents in the editor while admin context is All', async ( {
		page,
		requestUtils,
	} ) => {
		test.info().annotations.push( {
			type: 'pwmlang-allow-request-failures',
			description:
				'The editor can abort in-flight entity reads when Playwright closes the page.',
		} );
		const fixtures = await setupPages( requestUtils );
		await page.goto(
			`/wp-admin/post.php?post=${ fixtures.englishChild }&action=edit`
		);
		await expect(
			page.locator( '#wp-admin-bar-pwmlang-language' )
		).toContainText( 'All languages' );
		const closeGuide = page
			.locator( '.components-modal__screen-overlay' )
			.getByRole( 'button', { name: 'Close', exact: true } );
		if ( await closeGuide.isVisible() ) {
			await closeGuide.click();
		}
		const parentToggle = page.getByRole( 'button', {
			name: 'Edit Parent',
			exact: true,
		} );
		if ( ! ( await parentToggle.isVisible() ) ) {
			await page
				.getByRole( 'button', { name: 'Settings', exact: true } )
				.click();
		}
		await parentToggle.click();
		const parent = page.getByRole( 'combobox', { name: 'Parent' } );
		await expect( parent ).toBeVisible();
		await parent.click();
		await expect(
			page.getByRole( 'option', { name: 'English parent' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'option', { name: 'German parent' } )
		).toHaveCount( 0 );
	} );

	test( 'does not persist a cross-language parent submitted directly through REST', async ( {
		requestUtils,
	} ) => {
		const fixtures = await setupPages( requestUtils );
		const response = await requestUtils.rest( {
			path: `/wp/v2/pages/${ fixtures.englishChild }`,
			method: 'POST',
			data: { parent: fixtures.germanParent },
		} );
		expect( response.parent ).toBe( 0 );
		const persisted = await requestUtils.rest( {
			path: `/wp/v2/pages/${ fixtures.englishChild }?context=edit`,
			method: 'GET',
		} );
		expect( persisted.parent ).toBe( 0 );
	} );
} );
