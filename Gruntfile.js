/** Build a single WordPress translation template from PHP and JSX sources. */
const fs = require( 'node:fs' );
const babel = require( '@babel/core' );
const { po } = require( 'gettext-parser' );
const { name } = require( './package.json' );

module.exports = function ( grunt ) {
	const phpFile = `.${ name }-${ process.pid }-php.pot`;
	const jsFile = `languages/.${ name }-${ process.pid }-js.pot`;
	const output = `languages/${ name }.pot`;

	grunt.initConfig( {
		makepot: {
			plugin: {
				options: {
					type: 'wp-plugin',
					mainFile: `${ name }.php`,
					domainPath: '/languages',
					potFilename: phpFile,
					include: [
						'includes/.*',
						`${ name }[.]php`,
						'uninstall[.]php',
					],
					exclude: [
						'[.].*',
						'tests',
						'vendor',
						'build',
						'docs',
						'node_modules',
					],
					potHeaders: {
						'x-domain': name,
						'report-msgid-bugs-to': `https://wordpress.org/support/plugin/${ name }`,
					},
				},
			},
		},
	} );
	grunt.loadNpmTasks( 'grunt-wp-i18n' );

	grunt.registerTask( 'merge-pot', function () {
		const phpPath = `languages/${ phpFile }`;
		try {
			const template = po.parse( fs.readFileSync( phpPath ) );
			const options = {
				babelrc: false,
				configFile: false,
				code: false,
				parserOpts: { plugins: [ 'jsx' ] },
				plugins: [
					[ '@wordpress/babel-plugin-makepot', { output: jsFile } ],
				],
			};
			for ( const file of grunt.file.expand( 'src/**/*.{js,jsx}' ) ) {
				babel.transformFileSync( file, options );
			}

			const js = po.parse( fs.readFileSync( jsFile ) );
			for ( const [ context, entries ] of Object.entries(
				js.translations
			) ) {
				const group = ( template.translations[ context ] ??= {} );
				for ( const [ id, entry ] of Object.entries( entries ) ) {
					if ( ! id ) {
						continue;
					}
					// Keep Babel's developer notes as extracted gettext comments.
					const { reference, translator } = entry.comments;
					if ( ! group[ id ] ) {
						group[ id ] = entry;
						entry.comments = {};
					}
					const comments = ( group[ id ].comments ??= {} );
					comments.reference = [ comments.reference, reference ]
						.filter( Boolean )
						.join( '\n' );
					if ( translator ) {
						comments.extracted = [
							comments.extracted,
							`translators: ${ translator }`,
						]
							.filter( Boolean )
							.join( '\n' );
					}
				}
			}
			fs.writeFileSync( phpPath, po.compile( template ) );
			fs.renameSync( phpPath, output );
			grunt.log.ok( `Created ${ output }` );
		} finally {
			fs.rmSync( phpPath, { force: true } );
			fs.rmSync( jsFile, { force: true } );
		}
	} );

	grunt.registerTask( 'i18n', [ 'makepot:plugin', 'merge-pot' ] );
};
