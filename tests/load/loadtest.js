'use strict';

/**
 * Load test for the CollabPads backend.
 *
 * Simulates editing users over real WebSocket connections, speaking the
 * socket.io v2 protocol like the browser client. Every user is a SimClient
 * (tests/parity/simLib.js) that mixes in VisualEditor's own
 * ve.dm.RebaseClient, so rebasing, rejections and resubmissions behave as in
 * the browser. A built-in fake ACL endpoint stands in for the wiki.
 *
 * At the end, all users of a session must have identical documents.
 *
 * Usage:
 *   node loadtest.js --ve <VisualEditor/lib/ve> --url ws://127.0.0.1:8081/socket.io/ \
 *     [--sessions 10] [--users 5] [--duration 60] [--rate 2] [--ramp 10] \
 *     [--acl-port 18099] [--health http://127.0.0.1:8090/health] [--seed 1] [--json out.json]
 *
 * --cursor-rate is cursor moves per second per user (default: rate / 2). Like
 * ve.dm.SurfaceSynchronizer, a user submits only after an edit or a cursor move.
 *
 * --acl-port 0 skips the fake ACL endpoint (when another process serves it).
 * --acl-only serves only the fake ACL endpoint, until the process is terminated.
 * --user-offset shifts user numbers, so that parallel processes do not collide.
 *
 * --rate is edits per second per user; edits are submitted at most every
 * 250 ms per user (as ve.dm.SurfaceSynchronizer throttles), so one submission
 * can contain several transactions.
 *
 * Needs Node.js >= 22.4 (global WebSocket). No npm dependencies.
 */

const http = require( 'http' );
const fs = require( 'fs' );
const path = require( 'path' );
const loadVe = require( '../parity/loadVe.js' );

function parseArgs( argv ) {
	const parsed = {};
	for ( let i = 0; i < argv.length; i++ ) {
		if ( argv[ i ].startsWith( '--' ) ) {
			parsed[ argv[ i ].slice( 2 ) ] = argv[ i + 1 ];
			i++;
		}
	}
	return parsed;
}

const args = parseArgs( process.argv.slice( 2 ) );
const opts = {
	ve: args.ve,
	url: args.url || 'ws://127.0.0.1:8081/socket.io/',
	sessions: +( args.sessions || 10 ),
	users: +( args.users || 5 ),
	duration: +( args.duration || 60 ),
	rate: +( args.rate || 2 ),
	cursorRate: args[ 'cursor-rate' ] === undefined ? null : +args[ 'cursor-rate' ],
	ramp: +( args.ramp || 10 ),
	aclPort: args[ 'acl-port' ] === undefined ? 18099 : +args[ 'acl-port' ],
	health: args.health || null,
	seed: +( args.seed || 1 ),
	json: args.json || null,
	userOffset: +( args[ 'user-offset' ] || 0 ),
	page: args.page || ( 'Load test ' + Date.now() )
};
if ( !opts.ve ) {
	throw new Error( '--ve <path to VisualEditor/lib/ve> is required' );
}
const extDir = path.resolve( __dirname, '../../..' );
const ve = loadVe( opts.ve, {
	rebaseClientFile: path.join( extDir, 'resources/ve/dm/ve.dm.RebaseClient.js' ),
	extraFiles: [ path.join( extDir, 'resources/ve/dm/ve.dm.Change.fixes.js' ) ]
} );
const { makeRandom, SimClient, INITIAL_DATA } = require( '../parity/simLib.js' )( ve );

/* Statistics */
const stats = {
	connected: 0,
	joinMs: [],
	latencyMs: [],
	submissions: 0,
	transactionsSubmitted: 0,
	newChangesReceived: 0,
	bytesReceived: 0,
	errors: [],
	closedUnexpectedly: 0
};

function percentile( values, p ) {
	if ( !values.length ) {
		return null;
	}
	const sorted = values.slice().sort( ( a, b ) => a - b );
	return Math.round( sorted[ Math.min( sorted.length - 1, Math.floor( p / 100 * sorted.length ) ) ] * 10 ) / 10;
}

/* Fake ACL endpoint: token "a<n>" is user "LoadUser<n>" */
function startAclServer( port ) {
	const server = http.createServer( ( req, res ) => {
		const m = req.url.match( /\/rest\.php\/collabpads\/acl\/([^/]+)\/a(\d+)$/ );
		if ( !m ) {
			res.writeHead( 404 );
			res.end();
			return;
		}
		const page = decodeURIComponent( m[ 1 ] ).replace( /\|/g, '/' ).replace( / /g, '_' );
		res.writeHead( 200, { 'Content-Type': 'application/json' } );
		res.end( JSON.stringify( {
			access: true,
			user: { userName: 'LoadUser' + m[ 2 ], realName: '' },
			pageTitle: page,
			pageNamespace: 0,
			message: 'Access granted!'
		} ) );
	} );
	return new Promise( ( resolve ) => {
		server.listen( port, '0.0.0.0', () => resolve( server ) );
	} );
}

/**
 * A simulated user: SimClient over a WebSocket
 */
class User {
	constructor( sessionIndex, userIndex, rnd ) {
		this.sessionIndex = sessionIndex;
		this.userIndex = userIndex;
		this.userNumber = opts.userOffset + sessionIndex * 1000 + userIndex;
		this.rnd = rnd;
		this.client = null;
		this.ws = null;
		this.pendingSubmits = [];
		this.editing = false;
		this.closed = false;
		this.initialized = false;
	}

	connect() {
		return new Promise( ( resolve, reject ) => {
			const docName = `/w|a${ this.userNumber }|${ opts.page } ${ this.sessionIndex }`;
			const url = opts.url + '?' + new URLSearchParams( { docName, EIO: 3, transport: 'websocket' } );
			const started = performance.now();
			this.ws = new WebSocket( url );
			this.ws.onmessage = ( event ) => {
				stats.bytesReceived += event.data.length;
				this.onFrame( event.data, () => {
					stats.joinMs.push( performance.now() - started );
					resolve();
				} );
			};
			this.ws.onerror = () => reject( new Error( 'WebSocket error for user ' + this.userNumber ) );
			this.ws.onclose = () => {
				if ( !this.closed ) {
					stats.closedUnexpectedly++;
					reject( new Error( 'Connection closed for user ' + this.userNumber ) );
				}
				clearInterval( this.pingTimer );
			};
		} );
	}

	send( frame ) {
		if ( this.ws.readyState === WebSocket.OPEN ) {
			this.ws.send( frame );
		}
	}

	onFrame( frame, onInit ) {
		if ( frame[ 0 ] === '0' ) {
			const settings = JSON.parse( frame.slice( 1 ) );
			this.pingTimer = setInterval( () => this.send( '2' ), settings.pingInterval );
			return;
		}
		if ( !frame.startsWith( '42' ) ) {
			return;
		}
		const [ name, data ] = JSON.parse( frame.slice( 2 ) );
		try {
			this.onEvent( name, data, onInit );
		} catch ( e ) {
			stats.errors.push( `user ${ this.userNumber } ${ name }: ${ e.message }` );
		}
	}

	onEvent( name, data, onInit ) {
		const user = this;
		if ( name === 'registered' ) {
			this.client = new SimClient( data.authorId, INITIAL_DATA, this.rnd );
			// Attach a selection only if the cursor moved, as ve.dm.SurfaceSynchronizer does
			this.client.getChangeSince = function ( start, toSubmit ) {
				const change = this.doc.completeHistory.mostRecent( start );
				change.selections = {};
				if ( toSubmit && user.cursorMoved ) {
					user.cursorMoved = false;
					const len = this.doc.data.length;
					change.selections[ this.getAuthorId() ] = new ve.dm.LinearSelection(
						new ve.Range( this.rnd.int( 1, len - 3 ), this.rnd.int( 1, len - 3 ) )
					);
				}
				return change;
			};
			this.client.sendChange = function ( backtrack, change ) {
				stats.submissions++;
				stats.transactionsSubmitted += change.getLength();
				if ( change.getLength() ) {
					// Confirmed when commitLength reaches the end of this change
					user.pendingSubmits.push( { time: performance.now(), mark: change.start + change.getLength() } );
				}
				user.send( '42' + JSON.stringify( [ 'submitChange', { backtrack, change: change.serialize() } ] ) );
			};
		} else if ( name === 'initDoc' ) {
			this.client.acceptChange( ve.dm.Change.static.unsafeDeserialize( data.history ) );
			this.initialized = true;
			onInit();
		} else if ( name === 'newChange' ) {
			stats.newChangesReceived++;
			const change = ve.dm.Change.static.deserialize( data );
			const own = change.firstAuthorId() === this.client.getAuthorId();
			if ( !own ) {
				// Our unconfirmed transactions are rebased behind the remote change
				this.pendingSubmits.forEach( ( p ) => {
					p.mark += change.getLength();
				} );
			}
			this.client.acceptChange( change );
			// Rejected transactions are dropped from the history
			const historyLength = this.client.doc.completeHistory.getLength();
			const now = performance.now();
			while ( this.pendingSubmits.length &&
				Math.min( this.pendingSubmits[ 0 ].mark, historyLength ) <= this.client.commitLength
			) {
				stats.latencyMs.push( now - this.pendingSubmits.shift().time );
			}
		} else if ( name === 'alreadyLoggedIn' ) {
			stats.errors.push( `user ${ this.userNumber }: alreadyLoggedIn` );
		}
	}

	startEditing() {
		this.editing = true;
		const interval = 1000 / opts.rate;
		const tick = () => {
			if ( !this.editing ) {
				return;
			}
			try {
				if ( this.userIndex === 0 && this.client.doc.data.length <= INITIAL_DATA.length ) {
					this.client.importDocument();
				} else {
					this.client.randomEdit();
				}
			} catch ( e ) {
				stats.errors.push( `user ${ this.userNumber } edit: ${ e.message }` );
			}
			this.dirty = true;
			// Jitter: exponential inter-arrival times
			this.editTimer = setTimeout( tick, -Math.log( 1 - this.rnd() ) * interval );
		};
		this.editTimer = setTimeout( tick, this.rnd() * interval );
		const cursorRate = opts.cursorRate === null ? opts.rate / 2 : opts.cursorRate;
		const cursorTick = () => {
			if ( !this.editing || !cursorRate ) {
				return;
			}
			this.cursorMoved = true;
			this.dirty = true;
			this.cursorTimer = setTimeout( cursorTick, -Math.log( 1 - this.rnd() ) * 1000 / cursorRate );
		};
		this.cursorTimer = setTimeout( cursorTick, cursorRate ? this.rnd() * 1000 / cursorRate : 0 );
		// Submissions are throttled to one per 250 ms
		this.submitTimer = setInterval( () => {
			if ( this.dirty || this.client.sentLength < this.client.doc.completeHistory.getLength() ) {
				this.dirty = false;
				this.client.submitChange();
			}
		}, 250 );
	}

	stopEditing() {
		this.editing = false;
		clearTimeout( this.editTimer );
		clearTimeout( this.cursorTimer );
	}

	close() {
		this.closed = true;
		clearInterval( this.submitTimer );
		clearInterval( this.pingTimer );
		this.send( '41' );
		this.ws.close();
	}
}

const sleep = ( ms ) => new Promise( ( resolve ) => {
	setTimeout( resolve, ms );
} );

async function main() {
	if ( args[ 'acl-only' ] !== undefined ) {
		const server = await startAclServer( opts.aclPort );
		process.on( 'SIGTERM', () => server.close( () => process.exit( 0 ) ) );
		return;
	}
	const acl = opts.aclPort ? await startAclServer( opts.aclPort ) : null;
	const rnd = makeRandom( opts.seed );
	const sessions = [];
	const all = [];
	for ( let s = 0; s < opts.sessions; s++ ) {
		const users = [];
		for ( let u = 0; u < opts.users; u++ ) {
			users.push( new User( s, u, makeRandom( Math.floor( rnd() * 2 ** 32 ) ) ) );
		}
		sessions.push( users );
		all.push( ...users );
	}
	const total = all.length;
	console.log( `Connecting ${ total } users in ${ opts.sessions } sessions over ${ opts.ramp } s...` );
	const t0 = performance.now();
	// The first user of each session joins first and imports the document
	const order = sessions.map( ( users ) => users[ 0 ] ).concat( ...sessions.map( ( users ) => users.slice( 1 ) ) );
	const connects = [];
	for ( let i = 0; i < order.length; i++ ) {
		const user = order[ i ];
		connects.push( user.connect().then( () => {
			stats.connected++;
			user.startEditing();
		} ).catch( ( e ) => stats.errors.push( e.message ) ) );
		await sleep( opts.ramp * 1000 / order.length );
	}
	await Promise.all( connects );
	const tConnected = performance.now();
	console.log( `${ stats.connected }/${ total } connected after ${ Math.round( ( tConnected - t0 ) / 1000 ) } s; editing for ${ opts.duration } s` );
	stats.latencyMs = [];
	const before = { submissions: stats.submissions, transactionsSubmitted: stats.transactionsSubmitted };
	await sleep( opts.duration * 1000 );
	const tEdited = performance.now();
	const submissions = stats.submissions - before.submissions;
	const transactions = stats.transactionsSubmitted - before.transactionsSubmitted;
	all.forEach( ( user ) => user.stopEditing() );

	// Drain: wait until every client has nothing unsent or unconfirmed
	console.log( 'Draining...' );
	const drainStart = performance.now();
	for ( ;; ) {
		await sleep( 500 );
		const busy = all.filter( ( u ) => u.client && (
			u.client.sentLength !== u.client.doc.completeHistory.getLength() ||
			u.client.commitLength !== u.client.doc.completeHistory.getLength()
		) );
		if ( !busy.length || performance.now() - drainStart > 60000 ) {
			if ( busy.length ) {
				stats.errors.push( `${ busy.length } users did not drain` );
			}
			break;
		}
	}
	await sleep( 1000 );

	// Convergence
	let diverged = 0;
	for ( const users of sessions ) {
		const docs = users.filter( ( u ) => u.client ).map( ( u ) => JSON.stringify( u.client.doc.data ) );
		if ( new Set( docs ).size > 1 ) {
			diverged++;
		}
	}
	let health = null;
	if ( opts.health ) {
		try {
			health = await ( await fetch( opts.health ) ).json();
		} catch ( e ) {
			stats.errors.push( 'health: ' + e.message );
		}
	}
	all.forEach( ( user ) => user.close() );
	if ( acl ) {
		acl.close();
	}

	const seconds = ( tEdited - tConnected ) / 1000;
	const result = {
		options: { ...opts, ve: undefined },
		users: total,
		connected: stats.connected,
		joinMs: { p50: percentile( stats.joinMs, 50 ), p95: percentile( stats.joinMs, 95 ), max: percentile( stats.joinMs, 100 ) },
		submissionsPerSecond: Math.round( submissions / seconds * 10 ) / 10,
		transactionsPerSecond: Math.round( transactions / seconds * 10 ) / 10,
		confirmLatencyMs: {
			p50: percentile( stats.latencyMs, 50 ),
			p95: percentile( stats.latencyMs, 95 ),
			p99: percentile( stats.latencyMs, 99 ),
			max: percentile( stats.latencyMs, 100 )
		},
		newChangesReceived: stats.newChangesReceived,
		mbReceived: Math.round( stats.bytesReceived / 1e5 ) / 10,
		sessionsDiverged: diverged,
		closedUnexpectedly: stats.closedUnexpectedly,
		errors: stats.errors.slice( 0, 20 ),
		errorCount: stats.errors.length,
		backend: health && {
			memoryMB: Math.round( health.memory / 1e6 ),
			memoryPeakMB: Math.round( health.memoryPeak / 1e6 ),
			server: health.server,
			writer: health.writer,
			sessions: health.sessions
		}
	};
	console.log( JSON.stringify( result, null, 2 ) );
	if ( opts.json ) {
		fs.writeFileSync( opts.json, JSON.stringify( result, null, 2 ) );
	}
	process.exit( diverged || stats.errors.length ? 1 : 0 );
}

main().catch( ( e ) => {
	console.error( e );
	process.exit( 1 );
} );
