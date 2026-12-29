const { expect } = require( './site' );

async function expectSingleCanonical( page, expected ) {
	const canonical = page.locator( 'link[rel="canonical"]' );
	await expect( canonical ).toHaveCount( 1 );
	await expect( canonical ).toHaveAttribute( 'href', expected );
}

async function expectHreflang( page, expected ) {
	const entries = await page
		.locator( 'link[rel="alternate"][hreflang]' )
		.evaluateAll( ( links ) =>
			Object.fromEntries(
				links.map( ( l ) => [
					l.getAttribute( 'hreflang' ),
					l.getAttribute( 'href' ),
				] )
			)
		);
	expect( entries ).toEqual( expected );
	expect( entries ).not.toHaveProperty( 'x-default' );
}

async function expectRouteState( page, expected ) {
	const root = page.locator( '[data-pwmlang-test-view]' );
	for ( const [ key, attr ] of [
		[ 'view', 'data-pwmlang-test-view' ],
		[ 'language', 'data-pwmlang-language' ],
		[ 'locale', 'data-pwmlang-locale' ],
		[ 'objectId', 'data-pwmlang-object-id' ],
	] ) {
		if ( expected[ key ] !== undefined ) {
			await expect( root ).toHaveAttribute(
				attr,
				String( expected[ key ] )
			);
		}
	}
}

const routeIs = ( page, view, language, objectId, locale ) =>
	expectRouteState( page, { view, language, objectId, locale } );

module.exports = {
	expectSingleCanonical,
	expectHreflang,
	expectRouteState,
	routeIs,
};
