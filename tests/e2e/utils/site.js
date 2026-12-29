const wp = require( '@wordpress/e2e-test-utils-playwright' );

const baseURL =
	process.env.WP_FRONTEND_BASE_URL ||
	process.env.WP_BASE_URL ||
	'http://localhost:8999';
const ADMIN_ASSET =
	/^\/wp-admin\/.*\.(?:css|js|svg|png|jpe?g|gif|webp|woff2?|ttf|ico)$/i;
const MONITORED = [ '/wp-content/', '/wp-includes/', '/wp-json/pwmlang/' ];
const TINYMCE_UNLOAD =
	'Permissions policy violation: unload is not allowed in this document.';

const siteUrl = ( p = '/', base = baseURL ) =>
	/^https?:\/\//.test( `${ p }` )
		? `${ p }`
		: new URL(
				`${ p }`.replace( /^\/+/, '' ),
				`${ base.replace( /\/+$/, '' ) }/`
			).href;
const gotoSite = ( page, p = '/' ) => page.goto( siteUrl( p ) );
const visitOk = async ( page, p, status = 200 ) => {
	const res = await gotoSite( page, p );
	wp.expect( res.status(), `${ p }` ).toBe( status );
	return res;
};
const isMon = ( p ) =>
	MONITORED.some( ( x ) => p.startsWith( x ) ) ||
	ADMIN_ASSET.test( p ) ||
	p === '/wp-admin/admin-ajax.php';

function isProdResponse( res ) {
	const u = new URL( res.url() );
	const b = new URL( baseURL );
	if ( u.origin !== b.origin ) {
		return false;
	}
	if (
		isMon( u.pathname ) ||
		( u.searchParams.get( 'rest_route' ) || '' ).startsWith( '/pwmlang/' )
	) {
		return true;
	}
	const bp = b.pathname.replace( /\/+$/, '' );
	if ( bp && u.pathname !== bp && ! u.pathname.startsWith( `${ bp }/` ) ) {
		return false;
	}
	const rel = u.pathname.slice( bp.length ) || '/';
	return (
		isMon( rel ) ||
		( ! rel.startsWith( '/wp-admin/' ) &&
			! rel.startsWith( '/wp-json/' ) &&
			! u.searchParams.has( 'rest_route' ) )
	);
}

const isPat = ( v ) => typeof v === 'string' || v instanceof RegExp;
const matchUrl = ( act, exp ) => {
	if ( exp === undefined ) {
		return true;
	}
	if ( exp instanceof RegExp ) {
		return exp.test( act );
	}
	return typeof exp === 'function' ? exp( act ) : act === siteUrl( exp );
};
const matchCon = ( m, exp ) => {
	const pat = isPat( exp ) ? exp : exp.text;
	const ok =
		pat instanceof RegExp
			? pat.test( m.text )
			: m.text.includes( `${ pat }` );
	return ok && ( pat === exp || matchUrl( m.location, exp.url ) );
};
const ser = ( exp ) => {
	if ( exp instanceof RegExp ) {
		return exp.toString();
	}
	if ( ! exp || typeof exp !== 'object' ) {
		return exp;
	}
	return Object.fromEntries(
		Object.entries( exp ).map( ( [ k, v ] ) => [
			k,
			v instanceof RegExp ? v.toString() : v,
		] )
	);
};
const hasAny = ( o ) => Object.values( o ).some( ( l ) => l.length );

function attachPage( p, diag, expRes, seen ) {
	if ( ! p || seen.has( p ) ) {
		return;
	}
	seen.add( p );
	p.on( 'console', ( m ) => {
		if ( m.type() === 'warning' || m.type() === 'error' ) {
			diag.console.push( {
				type: m.type(),
				text: m.text(),
				location: m.location()?.url || '',
			} );
		}
	} );
	p.on( 'pageerror', ( e ) => diag.pageErrors.push( e.message ) );
	p.on( 'response', ( res ) => {
		const status = res.status();
		if ( status < 400 ) {
			return;
		}
		const hit = expRes.find(
			( c ) =>
				! c.matched &&
				[ c.expected.status ].flat().includes( status ) &&
				matchUrl( res.url(), c.expected.url )
		);
		if ( hit ) {
			hit.matched = true;
			return;
		}
		const entry = { status, url: res.url() };
		if ( status >= 500 ) {
			diag.serverErrors.push( entry );
		} else if ( isProdResponse( res ) ) {
			diag.clientErrors.push( entry );
		}
	} );
	p.on( 'requestfailed', ( req ) => {
		const err = req.failure()?.errorText;
		if ( err !== 'net::ERR_ABORTED' ) {
			diag.requestFailures.push( {
				error: err || 'unknown',
				url: req.url(),
			} );
		}
	} );
}

async function expectLoadedFlagImages(
	page,
	sel = 'img[src*="/assets/flags/"]'
) {
	const imgs = page.locator( sel ).locator( 'visible=true' );
	await wp.expect
		.poll( async () => {
			const ok = await imgs.evaluateAll( ( ns ) =>
				ns.map( ( i ) => i.complete && i.naturalWidth > 0 )
			);
			return ok.length > 0 && ok.every( Boolean );
		} )
		.toBe( true );
}

const test = wp.test.extend( {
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
		async ( { context, page }, use, testInfo ) => {
			const diag = {
				console: [],
				pageErrors: [],
				clientErrors: [],
				serverErrors: [],
				requestFailures: [],
			};
			const expRes = [];
			const expCon = [];
			const seen = new WeakSet();
			const attach = ( t ) => attachPage( t, diag, expRes, seen );
			attach( page );
			context.on( 'page', attach );
			await use( {
				...diag,
				attachDiagnostics: attach,
				allowExpectedResponse: ( expected ) => {
					if (
						! [ expected?.status ].flat().every( Number.isInteger )
					) {
						throw new TypeError( 'Expected integer status.' );
					}
					expRes.push( { expected, matched: false } );
				},
				allowExpectedConsole: ( expected ) => {
					if ( ! isPat( expected ) && ! isPat( expected?.text ) ) {
						throw new TypeError( 'Expected console pattern.' );
					}
					expCon.push( { expected, matched: false } );
				},
			} );
			if ( hasAny( diag ) ) {
				await testInfo.attach( 'pwmlang-browser-diagnostics', {
					body: Buffer.from( JSON.stringify( diag, null, 2 ) ),
					contentType: 'application/json',
				} );
			}
			const unexp = ( l ) =>
				l
					.filter( ( c ) => ! c.matched )
					.map( ( c ) => ser( c.expected ) );
			const bad = {
				...diag,
				console: diag.console.filter( ( m ) => {
					if (
						m.type !== 'error' ||
						( m.text === TINYMCE_UNLOAD &&
							m.location.includes( '/wp-includes/js/tinymce/' ) )
					) {
						return false;
					}
					const hit = expCon.find(
						( c ) => ! c.matched && matchCon( m, c.expected )
					);
					if ( hit ) {
						hit.matched = true;
						return false;
					}
					return true;
				} ),
				unusedExpectedResponses: unexp( expRes ),
				unusedExpectedConsoles: unexp( expCon ),
			};
			if (
				testInfo.status === testInfo.expectedStatus &&
				hasAny( bad )
			) {
				throw new Error(
					`Unexpected browser diagnostics:\n${ JSON.stringify( bad, null, 2 ) }`
				);
			}
		},
		{ auto: true },
	],
	attachDiagnostics: async ( { pwmlangDiagnostics: d }, provide ) =>
		provide( d.attachDiagnostics ),
	allowExpectedResponse: async ( { pwmlangDiagnostics: d }, provide ) =>
		provide( d.allowExpectedResponse ),
	allowExpectedConsole: async ( { pwmlangDiagnostics: d }, provide ) =>
		provide( d.allowExpectedConsole ),
} );

module.exports = {
	...wp,
	test,
	siteUrl,
	gotoSite,
	visitOk,
	expectLoadedFlagImages,
};
