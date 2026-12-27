/**
 * Task 23 media and background-operation browser fixtures.
 *
 * @package
 */

const crypto = require( 'node:crypto' );

const {
	configureMultilanguage,
	createFixtures,
	inspectFixture,
	updateSettings,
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

const additionalLanguage = {
	code: 'fr',
	locale: 'fr_FR',
	name: 'French',
	native_name: 'Français',
	direction: 'ltr',
	position: 2,
	active: true,
	flag: 'fr',
};

async function configureMedia( requestUtils, enabled = true ) {
	await requestUtils.activatePlugin( 'presswow-multi-language' );
	await configureMultilanguage( requestUtils, {
		languages,
		defaultLanguage: 'en',
		postTypes: enabled ? [ 'post', 'attachment' ] : [ 'post' ],
	} );
}

async function attachmentMap( requestUtils, id ) {
	const attachment = await inspectFixture( requestUtils, 'attachment', id );
	return attachment.translations;
}

async function mediaItem( requestUtils, id ) {
	return requestUtils.rest( {
		path: `/wp/v2/media/${ id }?context=edit`,
		method: 'GET',
	} );
}

async function jobs( requestUtils ) {
	return requestUtils.rest( {
		path: '/pwmlang/v1/jobs',
		method: 'GET',
	} );
}

async function runJob( requestUtils, id ) {
	return requestUtils.rest( {
		path: `/pwmlang/v1/jobs/${ id }/run`,
		method: 'POST',
	} );
}

async function runToTerminal( requestUtils, id, limit = 250 ) {
	let result;
	for ( let attempt = 0; attempt < limit; attempt++ ) {
		result = await runJob( requestUtils, id );
		if ( [ 'complete', 'failed' ].includes( result.status ) ) {
			return result;
		}
	}
	throw new Error( `Job ${ id } exceeded ${ limit } bounded runs.` );
}

async function runPendingJobs( requestUtils ) {
	const observed = [];
	for ( let sweep = 0; sweep < 50; sweep++ ) {
		const pending = ( await jobs( requestUtils ) ).filter( ( job ) =>
			[ 'pending', 'running' ].includes( job.status )
		);
		if ( pending.length === 0 ) {
			return observed;
		}
		for ( const job of pending ) {
			observed.push( await runToTerminal( requestUtils, job.id ) );
		}
	}
	throw new Error( 'Background queue did not drain after 50 sweeps.' );
}

async function sha256Response( response ) {
	const bytes = Buffer.from( await response.body() );
	return crypto.createHash( 'sha256' ).update( bytes ).digest( 'hex' );
}

module.exports = {
	languages,
	additionalLanguage,
	configureMedia,
	createFixtures,
	inspectFixture,
	updateSettings,
	attachmentMap,
	mediaItem,
	jobs,
	runJob,
	runToTerminal,
	runPendingJobs,
	sha256Response,
};
