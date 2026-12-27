/**
 * Browser accessibility assertions for PressWOW-owned interfaces.
 *
 * @package
 */

const AxeBuilder = require( '@axe-core/playwright' ).default;

const WCAG_TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ];

/**
 * Render axe violations with selectors and remediation details in test output.
 *
 * @param {import('axe-core').Result[]} violations Axe violations.
 * @return {string} Actionable failure report.
 */
function formatViolations( violations ) {
	return violations
		.map( ( violation ) => {
			const nodes = violation.nodes
				.map( ( node ) =>
					[
						`  Target: ${ node.target.join( ' -> ' ) }`,
						`  Fix: ${
							node.failureSummary || 'See rule documentation.'
						}`,
					].join( '\n' )
				)
				.join( '\n' );

			return [
				`[${ violation.impact || 'unknown' }] ${ violation.id }: ${
					violation.help
				}`,
				`Rule: ${ violation.helpUrl }`,
				nodes,
			].join( '\n' );
		} )
		.join( '\n\n' );
}

/**
 * Assert that a rendered PressWOW surface meets WCAG 2.0/2.1 A and AA rules.
 *
 * @param {Object}                              options          Options.
 * @param {import('@playwright/test').Page}     options.page     Browser page.
 * @param {import('@playwright/test').TestInfo} options.testInfo Test metadata.
 * @param {string}                              options.include  Owned surface selector.
 * @return {Promise<void>}
 */
async function assertNoAccessibilityViolations( { page, testInfo, include } ) {
	const results = await new AxeBuilder( { page } )
		.include( include )
		.withTags( WCAG_TAGS )
		.analyze();

	if ( results.violations.length === 0 ) {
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

module.exports = {
	assertNoAccessibilityViolations,
};
