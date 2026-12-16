'use strict';

/**
 * Load the parts of VisualEditor's data model that the upstream rebaser uses
 * (same file list as the `rebaser.build` module of VisualEditor) into a
 * sandbox, so that the PHP port can be compared with the JS reference.
 *
 * Usage: const ve = require( './loadVe.js' )( '/path/to/VisualEditor/lib/ve' );
 */

const fs = require( 'fs' );
const path = require( 'path' );
const vm = require( 'vm' );

module.exports = function loadVe( veDir, options = {} ) {
	if ( !veDir || !fs.existsSync( path.join( veDir, 'src/dm/ve.dm.Change.js' ) ) ) {
		throw new Error( 'Pass the path to VisualEditor/lib/ve (got ' + veDir + ')' );
	}
	const sandbox = { console };
	sandbox.window = sandbox;
	vm.createContext( sandbox );
	vm.runInContext( fs.readFileSync( path.join( veDir, 'lib/oojs/oojs.js' ), 'utf8' ), sandbox );
	const OO = sandbox.OO;
	sandbox.ve = {
		dm: {},
		copy: OO.copy,
		cloneObject: OO.cloneObject,
		extendObject: Object.assign,
		// Only used for store values of annotations; irrelevant for rebasing
		sanitizeHtml: ( html ) => html
	};
	const files = [
		'src/dm/ve.dm.HashValueStore.js',
		'src/dm/ve.dm.Transaction.js',
		'src/dm/ve.dm.Change.js',
		'rebaser/src/dm/ve.dm.RebaseDocState.js',
		'rebaser/src/dm/ve.dm.RebaseServer.js',
		'src/ve.Range.js',
		'src/dm/ve.dm.Selection.js',
		'src/dm/selections/ve.dm.NullSelection.js',
		'src/dm/selections/ve.dm.LinearSelection.js',
		'src/dm/selections/ve.dm.TableSelection.js',
		'src/dm/ve.dm.RebaseClient.js'
	];
	for ( const file of files ) {
		let filePath = path.join( veDir, file );
		// Allow testing another copy of the rebase client, e.g. the one shipped with CollabPads
		if ( file === 'src/dm/ve.dm.RebaseClient.js' && options.rebaseClientFile ) {
			filePath = options.rebaseClientFile;
		}
		vm.runInContext( fs.readFileSync( filePath, 'utf8' ), sandbox, { filename: filePath } );
	}
	// Files loaded after VisualEditor's own, e.g. CollabPads' fixes for ve.dm.Change
	for ( const file of options.extraFiles || [] ) {
		vm.runInContext( fs.readFileSync( file, 'utf8' ), sandbox, { filename: file } );
	}
	sandbox.ve.OO = OO;
	return sandbox.ve;
};
