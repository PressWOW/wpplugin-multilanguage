const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

module.exports = {
	...defaultConfig,
	entry: {
		admin: path.resolve( __dirname, 'src/js/admin/index.js' ),
		editor: path.resolve( __dirname, 'src/js/editor/index.js' ),
		settings: path.resolve( __dirname, 'src/js/settings/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
		clean: false,
	},
};
