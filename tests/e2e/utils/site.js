/**
 * Hardened WordPress Playwright fixtures and URL helpers.
 *
 * @package
 */

const wordpress = require( '@wordpress/e2e-test-utils-playwright' );

const defaultBaseURL =
	process.env.WP_FRONTEND_BASE_URL ||
	process.env.WP_BASE_URL ||
	'http://localhost:8999';

/**
 * Preserve the configured WordPress base pathname for every frontend route.
 *
 * @param {string} path    Site-relative path.
 * @param {string} baseURL Full WordPress home URL.
 * @return {string} Absolute URL.
 */
function siteUrl( path = '/', baseURL = defaultBaseURL ) {
	if ( /^https?:\/\//.test( String( path ) ) ) {
		return String( path );
	}

	const normalizedBase = `${ baseURL.replace( /\/+$/, '' ) }/`;
	const normalizedPath = String( path ).replace( /^\/+/, '' );

	return new URL( normalizedPath, normalizedBase ).href;
}

/**
 * Navigate without dropping a subdirectory installation's base pathname.
 *
 * @param {import('@playwright/test').Page} page Browser page.
 * @param {string}                          path Site-relative path.
 * @return {Promise<import('@playwright/test').Response|null>} Navigation response.
 */
function gotoSite( page, path = '/' ) {
	return page.goto( siteUrl( path ) );
}

/**
 * Whether a browser response belongs to the public production frontend.
 *
 * REST and admin responses have their own contract assertions and are excluded
 * from frontend routing diagnostics.
 *
 * @param {import('@playwright/test').Response} response Browser response.
 * @return {boolean} Whether the response is a frontend production response.
 */
function isProductionResponse( response ) {
	const responseURL = new URL( response.url() );
	const baseURL = new URL( defaultBaseURL );
	if ( responseURL.origin !== baseURL.origin ) {
		return false;
	}
	const basePath = baseURL.pathname.replace( /\/+$/, '' );
	if (
		basePath &&
		responseURL.pathname !== basePath &&
		! responseURL.pathname.startsWith( `${ basePath }/` )
	) {
		return false;
	}
	const relativePath = responseURL.pathname.slice( basePath.length ) || '/';

	return (
		! relativePath.startsWith( '/wp-admin/' ) &&
		! relativePath.startsWith( '/wp-json/' ) &&
		! responseURL.searchParams.has( 'rest_route' )
	);
}

/**
 * Match one response against a scoped expected-response contract.
 *
 * @param {import('@playwright/test').Response}                                                response Response.
 * @param {{ status: number|number[], url?: string|RegExp|((...args: unknown[]) => unknown) }} expected Expected response.
 * @return {boolean} Whether it matches.
 */
function matchesExpectedResponse( response, expected ) {
	const statuses = Array.isArray( expected.status )
		? expected.status
		: [ expected.status ];
	if ( ! statuses.includes( response.status() ) ) {
		return false;
	}
	if ( expected.url === undefined ) {
		return true;
	}
	if ( expected.url instanceof RegExp ) {
		return expected.url.test( response.url() );
	}
	if ( typeof expected.url === 'function' ) {
		return expected.url( response.url() );
	}

	return response.url() === siteUrl( expected.url );
}

const test = wordpress.test.extend( {
	pwmlangReset: [
		async ( { requestUtils }, use ) => {
			await requestUtils.rest( {
				path: '/pwmlang-e2e/v1/reset',
				method: 'POST',
				data: {},
			} );
			await use();
		},
		{ auto: true },
	],
	pwmlangDiagnostics: [
		async ( { page }, use, testInfo ) => {
			const diagnostics = {
				console: [],
				pageErrors: [],
				clientErrors: [],
				serverErrors: [],
				requestFailures: [],
			};
			const expectedResponses = [];
			const api = {
				...diagnostics,
				allowExpectedResponse: ( expected ) => {
					if (
						! expected ||
						! [ expected.status ].flat().every( Number.isInteger )
					) {
						throw new TypeError(
							'Expected responses require an integer status or status array.'
						);
					}
					expectedResponses.push( { expected, matched: false } );
				},
			};
			page.on( 'console', ( message ) => {
				if ( [ 'warning', 'error' ].includes( message.type() ) ) {
					diagnostics.console.push( {
						type: message.type(),
						text: message.text(),
						location: message.location()?.url || '',
					} );
				}
			} );
			page.on( 'pageerror', ( error ) => {
				diagnostics.pageErrors.push( error.message );
			} );
			page.on( 'response', ( response ) => {
				if (
					response.status() >= 400 &&
					response.status() < 500 &&
					isProductionResponse( response )
				) {
					const allowance = expectedResponses.find(
						( candidate ) =>
							! candidate.matched &&
							matchesExpectedResponse(
								response,
								candidate.expected
							)
					);
					if ( allowance ) {
						allowance.matched = true;
					} else {
						diagnostics.clientErrors.push( {
							status: response.status(),
							url: response.url(),
						} );
					}
				}
				if ( response.status() >= 500 ) {
					diagnostics.serverErrors.push( {
						status: response.status(),
						url: response.url(),
					} );
				}
			} );
			page.on( 'requestfailed', ( request ) => {
				const failure = request.failure();
				if ( failure?.errorText === 'net::ERR_ABORTED' ) {
					return;
				}
				diagnostics.requestFailures.push( {
					error: failure ? failure.errorText : 'unknown',
					url: request.url(),
				} );
			} );

			await use( api );

			const hasDiagnostics = Object.values( diagnostics ).some(
				( entries ) => entries.length > 0
			);
			if ( hasDiagnostics ) {
				await testInfo.attach( 'pwmlang-browser-diagnostics', {
					body: Buffer.from( JSON.stringify( diagnostics, null, 2 ) ),
					contentType: 'application/json',
				} );
			}

			const annotations = new Set(
				testInfo.annotations.map( ( annotation ) => annotation.type )
			);
			const unexpected = {
				console: annotations.has( 'pwmlang-allow-console-errors' )
					? []
					: diagnostics.console.filter(
							( message ) =>
								message.type === 'error' &&
								! (
									message.text ===
										'Permissions policy violation: unload is not allowed in this document.' &&
									message.location.includes(
										'/wp-includes/js/tinymce/'
									)
								)
						),
				pageErrors: diagnostics.pageErrors,
				clientErrors: diagnostics.clientErrors,
				serverErrors: annotations.has( 'pwmlang-allow-5xx' )
					? []
					: diagnostics.serverErrors,
				requestFailures: annotations.has(
					'pwmlang-allow-request-failures'
				)
					? []
					: diagnostics.requestFailures,
				unusedExpectedResponses: expectedResponses
					.filter( ( allowance ) => ! allowance.matched )
					.map( ( allowance ) => allowance.expected ),
			};
			if (
				testInfo.status === testInfo.expectedStatus &&
				Object.values( unexpected ).some(
					( entries ) => entries.length > 0
				)
			) {
				throw new Error(
					`Unexpected browser diagnostics:\n${ JSON.stringify(
						unexpected,
						null,
						2
					) }`
				);
			}
		},
		{ auto: true },
	],
	allowExpectedResponse: async ( { pwmlangDiagnostics }, provide ) => {
		await provide( pwmlangDiagnostics.allowExpectedResponse );
	},
} );

module.exports = {
	...wordpress,
	test,
	siteUrl,
	gotoSite,
};
