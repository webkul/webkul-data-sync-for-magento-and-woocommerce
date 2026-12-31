/** WordPress dependency extraction is inherited from wp-scripts. */
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const base = Array.isArray( defaultConfig ) ? defaultConfig[ 0 ] : defaultConfig;

module.exports = {
	...base,
	entry: {
		admin: './src/admin/index.js',
		wizard: './src/wizard/index.js',
	},
	output: {
		...base.output,
		path: path.resolve( __dirname, 'build' ),
	},
};
