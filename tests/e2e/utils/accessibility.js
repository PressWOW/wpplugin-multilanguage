const AxeBuilder = require( '@axe-core/playwright' ).default;

const WCAG_TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ];

const formatViolations = ( violations ) =>
	violations
		.map( ( v ) =>
			[
				`[${ v.impact || 'unknown' }] ${ v.id }: ${ v.help }`,
				`Rule: ${ v.helpUrl }`,
				...v.nodes.map(
					( n ) =>
						`  Target: ${ n.target.join( ' -> ' ) }\n  Fix: ${
							n.failureSummary || 'See rule documentation.'
						}`
				),
			].join( '\n' )
		)
		.join( '\n\n' );

async function assertNoAccessibilityViolations( {
	page,
	testInfo,
	include,
	exclude = [],
} ) {
	let builder = new AxeBuilder( { page } )
		.include( include )
		.withTags( WCAG_TAGS );
	for ( const sel of [ exclude ].flat().filter( Boolean ) ) {
		builder = builder.exclude( sel );
	}
	const results = await builder.analyze();
	if ( ! results.violations.length ) {
		return;
	}
	await testInfo.attach( 'axe-accessibility-violations', {
		body: Buffer.from( JSON.stringify( results.violations, null, 2 ) ),
		contentType: 'application/json',
	} );
	throw new Error(
		`Accessibility violations in ${ include }:\n\n${ formatViolations(
			results.violations
		) }`
	);
}

const axe = ( page, testInfo, include, exclude ) =>
	assertNoAccessibilityViolations( { page, testInfo, include, exclude } );

module.exports = { assertNoAccessibilityViolations, axe };
