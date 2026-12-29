const { expect } = require( './site' );

const E2E_SECRET =
	process.env.PWMLANG_E2E_SECRET || 'pwmlang-e2e-9f3d0a4c1b7e6d2f8a5c';
const mk = (
	code,
	locale,
	name,
	nat,
	position,
	flag = code,
	direction = 'ltr'
) => ( {
	code,
	locale,
	name,
	native_name: nat,
	direction,
	flag,
	active: true,
	position,
} );
const LANGUAGES = {
	EN: mk( 'en', 'en_US', 'English', 'English', 0 ),
	DE: mk( 'de', 'de_DE', 'German', 'Deutsch', 1 ),
	FR: mk( 'fr', 'fr_FR', 'French', 'Français', 2 ),
	AR: mk( 'ar', 'ar', 'Arabic', 'العربية', 3, '', 'rtl' ),
};
const BASES = { page: 'pages', post: 'posts' };

const restGet = ( r, path ) => r.rest( { path, method: 'GET' } );
const restPost = ( r, path, data = {}, headers ) =>
	r.rest( { path, method: 'POST', data, headers } );
const restDelete = ( r, path, data ) =>
	r.rest( { path, method: 'DELETE', data } );
const editGet = ( r, res, id ) =>
	restGet( r, `/wp/v2/${ res }/${ id }?context=edit` );
const resetSite = ( r, opts = {} ) =>
	restPost( r, '/pwmlang-e2e/v1/reset', opts );
const updateSettings = ( r, data ) =>
	restPost( r, '/pwmlang/v1/settings', data );
const setup = ( r, languages, extra = {} ) =>
	resetSite( r, {
		languages,
		defaultLanguage: languages[ 0 ]?.code,
		...extra,
	} );
const configureSite = ( r, cfg ) =>
	restPost( r, '/pwmlang-e2e/v1/site-config', cfg );
const createFixtures = ( r, kind, data, priv = false ) =>
	restPost(
		r,
		`/pwmlang-e2e/v1/fixtures/${ kind }`,
		data,
		priv ? { 'X-PWMLANG-E2E-Secret': E2E_SECRET } : undefined
	);
const firstId = async ( r, kind, data ) =>
	( await createFixtures( r, kind, { count: 1, ...data } ) ).ids[ 0 ];
const seedPost = ( r, opts = {} ) =>
	firstId( r, 'posts', { post_type: 'post', status: 'publish', ...opts } );
const seedTerm = ( r, opts = {} ) =>
	firstId( r, 'terms', { taxonomy: 'category', ...opts } );
const seedAtt = ( r, opts = {} ) => firstId( r, 'attachments', opts );
const postBy = ( r, language, title, slug = '', extra = {} ) =>
	seedPost( r, {
		language,
		exact_title: title,
		...( slug ? { exact_slug: slug } : {} ),
		...extra,
	} );
const termBy = ( r, language, name, slug = '', extra = {} ) =>
	seedTerm( r, {
		language,
		exact_name: name,
		...( slug ? { exact_slug: slug } : {} ),
		...extra,
	} );
const createPostTranslation = ( r, id, language ) =>
	restPost( r, `/pwmlang/v1/translations/posts/${ id }/create`, {
		language,
	} );
const createTermTranslation = ( r, id, taxonomy, language ) =>
	restPost( r, `/pwmlang/v1/translations/terms/${ id }/create`, {
		taxonomy,
		language,
	} );
const saveAndPublish = ( r, base, id, data = {} ) =>
	restPost( r, `/wp/v2/${ base }/${ id }`, { status: 'publish', ...data } );

async function linkPostTranslations( r, srcId, tgtId, language, ok = false ) {
	const send = ( token = '' ) =>
		restPost( r, `/pwmlang/v1/translations/post/${ srcId }/link`, {
			target_id: tgtId,
			language,
			confirmation_token: token,
		} );
	try {
		return await send();
	} catch ( e ) {
		if (
			ok &&
			'pwmlang_confirmation_required' === e?.code &&
			'string' === typeof e?.data?.confirmation_token
		) {
			return send( e.data.confirmation_token );
		}
		throw e;
	}
}

async function createTranslatedPair( r, o ) {
	const pt = o.postType || 'post';
	const sourceId = await postBy( r, o.language || 'en', o.title, o.slug, {
		post_type: pt,
		...o.extra,
	} );
	const tr = await createPostTranslation( r, sourceId, o.target || 'de' );
	const slug = o.targetSlug ?? o.slug;
	await saveAndPublish( r, o.restBase || BASES[ pt ] || pt, tr.id, {
		...( o.targetTitle ? { title: o.targetTitle } : {} ),
		...( slug ? { slug } : {} ),
		...o.targetData,
	} );
	return { sourceId, targetId: tr.id };
}

const pair = ( r, title, targetTitle, slug, targetSlug = slug, extra = {} ) =>
	createTranslatedPair( r, {
		title,
		targetTitle,
		slug,
		targetSlug,
		...extra,
	} );

async function postTranslationMap( r, id ) {
	const res = await restGet( r, `/pwmlang/v1/translations/post/${ id }` );
	return Object.fromEntries(
		res.translations.map( ( i ) => [ i.language, i.id ] )
	);
}

async function dismissWelcomeGuide( page ) {
	const close = page
		.locator( '.components-modal__screen-overlay' )
		.getByRole( 'button', { name: 'Close', exact: true } );
	if ( await close.isVisible() ) {
		await close.click();
	}
}

async function openTranslationsSidebar( page, postId = null, wait = true ) {
	if ( postId ) {
		await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
	}
	await dismissWelcomeGuide( page );
	await page.getByRole( 'button', { name: /Translations/ } ).click();
	const sb = page
		.locator( '.interface-complementary-area' )
		.filter( { hasText: 'Translations' } );
	await expect( sb ).toBeVisible();
	if ( wait ) {
		await expect( sb.locator( '.pwmlang-editor__current' ) ).toBeVisible( {
			timeout: 30000,
		} );
	}
	return sb;
}

async function selectAdminLanguage( page, code ) {
	await page.locator( '#wp-admin-bar-pwmlang-language' ).hover();
	await Promise.all( [
		page.waitForEvent( 'framenavigated', ( f ) => f === page.mainFrame() ),
		page
			.locator( `#wp-admin-bar-pwmlang-language-${ code } > .ab-item` )
			.evaluate( ( el ) => el.click() ),
	] );
	await page.waitForLoadState( 'domcontentloaded' );
}

async function withAnonymousRequest( pw, fn, opts = {} ) {
	const anon = await pw.request.newContext( {
		storageState: { cookies: [], origins: [] },
		...opts,
	} );
	try {
		return await fn( anon );
	} finally {
		await anon.dispose();
	}
}

async function drainPendingJobs( r ) {
	for ( let s = 0; s < 50; s++ ) {
		const pending = ( await restGet( r, '/pwmlang/v1/jobs' ) ).filter(
			( j ) => [ 'pending', 'running' ].includes( j.status )
		);
		if ( ! pending.length ) {
			return;
		}
		for ( const job of pending ) {
			for ( let step = 0; step < 200; step++ ) {
				const run = await restPost(
					r,
					`/pwmlang/v1/jobs/${ job.id }/run`
				);
				if ( [ 'complete', 'failed' ].includes( run.status ) ) {
					break;
				}
			}
		}
	}
	throw new Error( 'Background queue did not drain.' );
}

module.exports = {
	E2E_SECRET,
	LANGUAGES,
	restGet,
	restPost,
	restDelete,
	editGet,
	resetSite,
	updateSettings,
	configureMultilanguage: resetSite,
	setup,
	createFixtures,
	seedPost,
	seedTerm,
	seedAtt,
	postBy,
	termBy,
	configureSite,
	createPostTranslation,
	linkPostTranslations,
	createTermTranslation,
	saveAndPublish,
	createTranslatedPair,
	pair,
	postTranslationMap,
	dismissWelcomeGuide,
	openTranslationsSidebar,
	selectAdminLanguage,
	withAnonymousRequest,
	drainPendingJobs,
};
