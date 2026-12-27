/**
 * Product-level browser assertions shared across E2E suites.
 *
 * @package
 */

const { expect } = require( './site' );

/**
 * Assert one canonical owner and URL.
 *
 * @param {import('@playwright/test').Page} page     Browser page.
 * @param {string|RegExp}                   expected Expected href.
 */
async function expectSingleCanonical( page, expected ) {
	const canonical = page.locator( 'link[rel="canonical"]' );
	await expect( canonical ).toHaveCount( 1 );
	await expect( canonical ).toHaveAttribute( 'href', expected );
}

/**
 * Read and assert the complete hreflang map.
 *
 * @param {import('@playwright/test').Page} page     Browser page.
 * @param {Object}                          expected Locale-to-URL map.
 */
async function expectHreflang( page, expected ) {
	const entries = await page
		.locator( 'link[rel="alternate"][hreflang]' )
		.evaluateAll( ( links ) =>
			Object.fromEntries(
				links.map( ( link ) => [
					link.getAttribute( 'hreflang' ),
					link.getAttribute( 'href' ),
				] )
			)
		);
	expect( entries ).toEqual( expected );
	expect( entries ).not.toHaveProperty( 'x-default' );
}

/**
 * Assert the minimal theme's routing diagnostics.
 *
 * @param {import('@playwright/test').Page} page     Browser page.
 * @param {Object}                          expected Expected diagnostics.
 */
async function expectRouteState( page, expected ) {
	const root = page.locator( '[data-pwmlang-test-view]' );
	if ( expected.view !== undefined ) {
		await expect( root ).toHaveAttribute(
			'data-pwmlang-test-view',
			expected.view
		);
	}
	if ( expected.language !== undefined ) {
		await expect( root ).toHaveAttribute(
			'data-pwmlang-language',
			expected.language
		);
	}
	if ( expected.locale !== undefined ) {
		await expect( root ).toHaveAttribute(
			'data-pwmlang-locale',
			expected.locale
		);
	}
	if ( expected.objectId !== undefined ) {
		await expect( root ).toHaveAttribute(
			'data-pwmlang-object-id',
			String( expected.objectId )
		);
	}
}

module.exports = {
	expectSingleCanonical,
	expectHreflang,
	expectRouteState,
};
