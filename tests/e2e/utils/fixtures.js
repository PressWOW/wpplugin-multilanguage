/**
 * Closed client API for the capability-gated test helper.
 *
 * @package
 */

const E2E_SECRET =
	process.env.PWMLANG_E2E_SECRET || 'pwmlang-e2e-9f3d0a4c1b7e6d2f8a5c';

/**
 * Reset browser-owned state.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils     Request helper.
 * @param {Object}                                                      options          Reset options.
 * @param {boolean}                                                     options.baseline Whether to create the ordinary Hello World post.
 * @return {Promise<object>} Reset state.
 */
function resetSite( requestUtils, { baseline = false } = {} ) {
	return requestUtils.rest( {
		path: '/pwmlang-e2e/v1/reset',
		method: 'POST',
		data: { baseline },
	} );
}

/**
 * Invoke one production settings mutation.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request helper.
 * @param {Object}                                                      data         Production settings payload.
 * @return {Promise<object>} Updated settings.
 */
function updateSettings( requestUtils, data ) {
	return requestUtils.rest( {
		path: '/pwmlang/v1/settings',
		method: 'POST',
		data,
	} );
}

/**
 * Configure languages and enabled content through production REST contracts.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils                  Request helper.
 * @param {Object}                                                      configuration                 Configuration.
 * @param {Array<object>}                                               configuration.languages       Languages in desired order.
 * @param {string}                                                      configuration.defaultLanguage Default language.
 * @param {Array<string>}                                               configuration.postTypes       Enabled post types.
 * @param {Array<string>}                                               configuration.taxonomies      Enabled taxonomies.
 * @param {Object<string, string>}                                      configuration.postTypeModes   Explicit post type modes.
 * @param {Object<string, string>}                                      configuration.taxonomyModes   Explicit taxonomy modes.
 */
async function configureMultilanguage(
	requestUtils,
	{
		languages,
		defaultLanguage,
		postTypes = [],
		taxonomies = [],
		postTypeModes = {},
		taxonomyModes = {},
	}
) {
	for ( const language of languages ) {
		await updateSettings( requestUtils, {
			action: 'add_language',
			language,
		} );
	}
	if ( defaultLanguage ) {
		await updateSettings( requestUtils, {
			action: 'set_default',
			code: defaultLanguage,
		} );
	}
	for ( const objectType of postTypes ) {
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: objectType,
			mode: 'linked',
		} );
	}
	for ( const [ objectType, mode ] of Object.entries( postTypeModes ) ) {
		await updateSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: objectType,
			mode,
		} );
	}
	for ( const objectType of taxonomies ) {
		await updateSettings( requestUtils, {
			action: 'set_taxonomy_mode',
			object_type: objectType,
			mode: 'linked',
		} );
	}
	for ( const [ objectType, mode ] of Object.entries( taxonomyModes ) ) {
		await updateSettings( requestUtils, {
			action: 'set_taxonomy_mode',
			object_type: objectType,
			mode,
		} );
	}
}

/**
 * Create bounded helper fixtures.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request helper.
 * @param {'posts'|'terms'|'comments'|'attachments'|'jobs'}             kind         Fixture kind.
 * @param {Object}                                                      data         Closed fixture input.
 * @param {boolean}                                                     privileged   Whether the secret-gated endpoint is used.
 * @return {Promise<object>} Created IDs.
 */
function createFixtures( requestUtils, kind, data, privileged = false ) {
	return requestUtils.rest( {
		path: `/pwmlang-e2e/v1/fixtures/${ kind }`,
		method: 'POST',
		headers: privileged
			? { 'X-PWMLANG-E2E-Secret': E2E_SECRET }
			: undefined,
		data,
	} );
}

/**
 * Inspect one bounded fixture resource.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request helper.
 * @param {'state'|'post'|'term'|'comment'|'attachment'|'jobs'}         resource     Resource kind.
 * @param {number}                                                      id           Optional object ID.
 * @return {Promise<object>} Inspection response.
 */
function inspectFixture( requestUtils, resource, id = 0 ) {
	return requestUtils.rest( {
		path: `/pwmlang-e2e/v1/inspect/${ resource }?id=${ id }`,
		method: 'GET',
	} );
}

/**
 * Configure bounded WordPress routing options and flush rewrites.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils  Request helper.
 * @param {Object}                                                      configuration Closed site configuration.
 * @return {Promise<object>} Persisted configuration.
 */
function configureSite( requestUtils, configuration ) {
	return requestUtils.rest( {
		path: '/pwmlang-e2e/v1/site-config',
		method: 'POST',
		data: configuration,
	} );
}

/**
 * Create a post translation through the production REST contract.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request helper.
 * @param {number}                                                      sourceId     Source post.
 * @param {string}                                                      language     Target language.
 * @return {Promise<object>} Created translation.
 */
function createPostTranslation( requestUtils, sourceId, language ) {
	return requestUtils.rest( {
		path: `/pwmlang/v1/translations/posts/${ sourceId }/create`,
		method: 'POST',
		data: { language },
	} );
}

/**
 * Link existing posts through the production REST contract.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request helper.
 * @param {number}                                                      sourceId     Source post.
 * @param {number}                                                      targetId     Target post.
 * @param {string}                                                      language     Target language.
 * @param {boolean}                                                     confirmed    Whether to confirm returned effects.
 * @return {Promise<object>} Translation map.
 */
async function linkPostTranslations(
	requestUtils,
	sourceId,
	targetId,
	language,
	confirmed = false
) {
	const request = ( confirmationToken = '' ) =>
		requestUtils.rest( {
			path: `/pwmlang/v1/translations/post/${ sourceId }/link`,
			method: 'POST',
			data: {
				target_id: targetId,
				language,
				confirmation_token: confirmationToken,
			},
		} );
	try {
		return await request();
	} catch ( error ) {
		if (
			confirmed &&
			'pwmlang_confirmation_required' === error?.code &&
			'string' === typeof error?.data?.confirmation_token
		) {
			return request( error.data.confirmation_token );
		}
		throw error;
	}
}

/**
 * Create a term translation through the production REST contract.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request helper.
 * @param {number}                                                      sourceId     Source term.
 * @param {string}                                                      taxonomy     Taxonomy.
 * @param {string}                                                      language     Target language.
 * @return {Promise<object>} Created translation.
 */
function createTermTranslation( requestUtils, sourceId, taxonomy, language ) {
	return requestUtils.rest( {
		path: `/pwmlang/v1/translations/terms/${ sourceId }/create`,
		method: 'POST',
		data: { taxonomy, language },
	} );
}

/**
 * Toggle one deterministic failure seam for subsequent requests.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request helper.
 * @param {string}                                                      fault        Closed fault identifier.
 * @param {boolean}                                                     enabled      Desired state.
 * @return {Promise<object>} Enabled fault list.
 */
function setFault( requestUtils, fault, enabled ) {
	return requestUtils.rest( {
		path: '/pwmlang-e2e/v1/faults',
		method: 'POST',
		headers: { 'X-PWMLANG-E2E-Secret': E2E_SECRET },
		data: { fault, enabled },
	} );
}

/**
 * Exercise one closed core media action unavailable through public REST.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils}                                                        requestUtils Request helper.
 * @param {'regenerate'|'rotate'|'prepare-deletion-paths'|'damage-membership'|'break-file-reference'|'restore-file-reference'} action       Closed action.
 * @param {number}                                                                                                             id           Attachment ID.
 * @return {Promise<object>} Action result.
 */
function mediaAction( requestUtils, action, id ) {
	return requestUtils.rest( {
		path: '/pwmlang-e2e/v1/media/action',
		method: 'POST',
		headers: { 'X-PWMLANG-E2E-Secret': E2E_SECRET },
		data: { action, id },
	} );
}

/**
 * Apply one allowlisted role/capability profile to a disposable user.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils}                      requestUtils Request helper.
 * @param {number}                                                                           id           User ID.
 * @param {'source_editor_no_create'|'target_editor'|'member_limited'|'term_member_limited'} profile      Closed profile.
 * @param {number}                                                                           objectId     Exact denied term for term_member_limited.
 * @return {Promise<object>} Applied profile.
 */
function applyUserProfile( requestUtils, id, profile, objectId = 0 ) {
	return requestUtils.rest( {
		path: '/pwmlang-e2e/v1/users/profile',
		method: 'POST',
		headers: { 'X-PWMLANG-E2E-Secret': E2E_SECRET },
		data: { id, profile, object_id: objectId },
	} );
}

/**
 * Toggle simulated PressWOW SEO canonical ownership for subsequent requests.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request helper.
 * @param {boolean}                                                     enabled      Desired state.
 * @return {Promise<object>} Mode response.
 */
function setSimulatedSeoOwnership( requestUtils, enabled ) {
	return requestUtils.rest( {
		path: '/pwmlang-e2e/v1/seo-owner',
		method: 'POST',
		headers: { 'X-PWMLANG-E2E-Secret': E2E_SECRET },
		data: { enabled },
	} );
}

module.exports = {
	E2E_SECRET,
	resetSite,
	updateSettings,
	configureMultilanguage,
	createFixtures,
	inspectFixture,
	configureSite,
	createPostTranslation,
	linkPostTranslations,
	createTermTranslation,
	setFault,
	mediaAction,
	applyUserProfile,
	setSimulatedSeoOwnership,
};
