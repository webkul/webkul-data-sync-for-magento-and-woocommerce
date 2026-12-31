const wpConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );
const { name: textDomain } = require( './package.json' );

module.exports = [
	...wpConfig,
	// WordPress already excludes build, node_modules and vendor.
	{ ignores: [ 'bin/**' ] },
	{
		files: [ 'src/**/*.{js,jsx}' ],
		rules: {
			'@wordpress/i18n-text-domain': [
				'error',
				{ allowedTextDomain: textDomain },
			],
			// WordPress supplies these runtime packages; webpack externalizes them.
			'import/no-unresolved': [ 'error', { ignore: [ '^@wordpress/' ] } ],
			'import/no-extraneous-dependencies': 'off',
		},
	},
];
