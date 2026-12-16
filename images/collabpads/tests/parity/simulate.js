'use strict';

/**
 * Randomised multi-client editing simulation against VisualEditor's own
 * (JavaScript) rebase server and rebase client.
 *
 * Every call of ve.dm.RebaseServer#applyChange is recorded together with its
 * result. The PHP test `RebaserParityTest` replays these recordings through the
 * PHP port (Rebaser) and expects byte-identical results. The simulation also
 * checks that all clients converge to the server's document.
 *
 * Usage:
 *   node simulate.js <path/to/VisualEditor/lib/ve> <outputDir> [scenarioCount] [firstSeed]
 */

const fs = require( 'fs' );
const path = require( 'path' );
const loadVe = require( './loadVe.js' );

const veDir = process.argv[ 2 ];
const outDir = process.argv[ 3 ];
const scenarioCount = +( process.argv[ 4 ] || 40 );
const firstSeed = +( process.argv[ 5 ] || 1 );
const ve = loadVe( veDir, {
	rebaseClientFile: process.env.REBASE_CLIENT_FILE,
	extraFiles: ( process.env.EXTRA_FILES || '' ).split( ',' ).filter( Boolean )
} );

const { makeRandom, FakeDoc, SimClient, INITIAL_DATA } = require( './simLib.js' )( ve );

function runScenario( seed ) {
	const rnd = makeRandom( seed );
	const docName = 'doc' + seed;
	const initialData = INITIAL_DATA;
	const server = new ve.dm.RebaseServer();
	const clientCount = rnd.int( 2, 6 );
	const clients = [];
	for ( let i = 1; i <= clientCount; i++ ) {
		clients.push( new SimClient( i, initialData, rnd ) );
	}
	const log = [];
	const deliverOne = function ( client ) {
		const message = client.outgoing.shift();
		const change = ve.dm.Change.static.deserialize( message.change, true );
		let applied, error = null;
		try {
			applied = server.applyChange( docName, client.getAuthorId(), message.backtrack, change );
		} catch ( e ) {
			error = e.message;
		}
		log.push( {
			authorId: client.getAuthorId(),
			backtrack: message.backtrack,
			change: message.change,
			applied: applied ? applied.serialize( true ) : null,
			error
		} );
		if ( process.env.SIM_DEBUG ) {
			// eslint-disable-next-line no-console
			console.error( 'deliver', JSON.stringify( [ client.getAuthorId(), message.backtrack, message.change.start, message.change.transactions.length, applied && applied.start, applied && applied.getLength(), error ] ) );
		}
		if ( applied && !applied.isEmpty() ) {
			const serialized = JSON.parse( JSON.stringify( applied.serialize( true ) ) );
			clients.forEach( ( c ) => c.incoming.push( serialized ) );
		}
	};
	const receiveOne = function ( client ) {
		const incoming = client.incoming.shift();
		client.acceptChange( ve.dm.Change.static.deserialize( incoming, true ) );
		if ( process.env.SIM_DEBUG ) {
			const serverHistory = server.getDocState( docName ).history;
			const n = client.commitLength;
			const a = JSON.stringify( client.doc.completeHistory.transactions.slice( 0, n ) );
			const b = JSON.stringify( serverHistory.transactions.slice( 0, n ) );
			if ( a !== b ) {
				// eslint-disable-next-line no-console
				console.error( 'MISMATCH client', client.getAuthorId(), 'commitLength', n, 'incoming', JSON.stringify( incoming ),
					'\nclient', JSON.stringify( client.doc.completeHistory.transactions.slice( incoming.start, n ) ),
					'\nserver', JSON.stringify( serverHistory.transactions.slice( incoming.start, n ) ) );
				process.exit( 1 );
			}
		}
	};

	// Client 1 imports the page content first
	clients[ 0 ].importDocument();
	clients[ 0 ].submitChange();
	deliverOne( clients[ 0 ] );
	clients.forEach( receiveOne );

	const steps = rnd.int( 40, 200 );
	for ( let step = 0; step < steps; step++ ) {
		const client = rnd.pick( clients );
		const action = rnd();
		if ( action < 0.4 ) {
			client.randomEdit();
		} else if ( action < 0.6 ) {
			client.submitChange();
		} else if ( action < 0.8 ) {
			if ( client.outgoing.length ) {
				deliverOne( client );
			}
		} else if ( client.incoming.length ) {
			receiveOne( client );
		}
	}
	// Drain
	for ( let round = 0; round < 50; round++ ) {
		let busy = false;
		for ( const client of clients ) {
			client.submitChange();
			while ( client.outgoing.length ) {
				deliverOne( client );
				busy = true;
			}
		}
		for ( const client of clients ) {
			while ( client.incoming.length ) {
				receiveOne( client );
				busy = true;
			}
		}
		if ( !busy ) {
			break;
		}
	}
	const history = server.getDocState( docName ).history;
	const serverData = ve.copy( initialData );
	history.transactions.forEach( ( tx ) => FakeDoc.applyTransaction( serverData, tx ) );
	clients.forEach( ( client ) => {
		if ( JSON.stringify( client.doc.data ) !== JSON.stringify( serverData ) ) {
			const text = ( data ) => data.map( ( x ) => typeof x === 'string' ? x : Array.isArray( x ) ? x[ 0 ] : '<' + x.type + '>' ).join( '' );
			// eslint-disable-next-line no-console
			console.error( JSON.stringify( {
				rejections: log.filter( ( e ) => e.error || ( e.applied && e.applied.transactions.length < e.change.transactions.length ) )
					.map( ( e ) => [ e.authorId, e.backtrack, e.change.start, e.change.transactions.length, e.applied && e.applied.start, e.applied && e.applied.transactions.length, e.error ] ),
				client: text( client.doc.data ),
				diff: client.doc.data.map( ( x, i ) => [ i, x, serverData[ i ] ] ).filter( ( r ) => JSON.stringify( r[ 1 ] ) !== JSON.stringify( r[ 2 ] ) ),
				server: text( serverData )
			}, null, 1 ) );
			throw new Error( 'Seed ' + seed + ': client ' + client.getAuthorId() + ' diverged from server' );
		}
	} );
	return {
		seed,
		veVersion: 'see README',
		clientCount,
		log,
		finalHistory: history.serialize( true ),
		finalData: serverData
	};
}

fs.mkdirSync( outDir, { recursive: true } );
let total = 0, rejected = 0;
for ( let seed = firstSeed; seed < firstSeed + scenarioCount; seed++ ) {
	const result = runScenario( seed );
	total += result.log.length;
	rejected += result.log.filter( ( e ) => e.error || ( e.applied && e.applied.transactions.length < e.change.transactions.length ) ).length;
	fs.writeFileSync( path.join( outDir, 'scenario-' + String( seed ).padStart( 3, '0' ) + '.json' ), JSON.stringify( result ) );
}
// eslint-disable-next-line no-console
console.log( `Wrote ${ scenarioCount } scenarios, ${ total } applyChange calls (${ rejected } with rejections/errors) to ${ outDir }` );
