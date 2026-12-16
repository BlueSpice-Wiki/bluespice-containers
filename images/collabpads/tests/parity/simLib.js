'use strict';

/**
 * Building blocks for simulated VisualEditor clients: a deterministic PRNG,
 * a minimal document model and SimClient, which mixes in VisualEditor's own
 * ve.dm.RebaseClient. Used by simulate.js (parity fixtures) and by the load
 * test (tests/load/loadtest.js).
 *
 * @param {Object} ve As returned by loadVe.js
 * @return {Object}
 */
module.exports = function ( ve ) {
	const OO = ve.OO;

	/* Deterministic PRNG (mulberry32) */
	function makeRandom( seed ) {
		let a = seed >>> 0;
		const rnd = function () {
			a = ( a + 0x6D2B79F5 ) >>> 0;
			let t = a;
			t = Math.imul( t ^ ( t >>> 15 ), t | 1 );
			t ^= t + Math.imul( t ^ ( t >>> 7 ), t | 61 );
			return ( ( t ^ ( t >>> 14 ) ) >>> 0 ) / 4294967296;
		};
		rnd.int = ( min, max ) => min + Math.floor( rnd() * ( max - min + 1 ) );
		rnd.pick = ( arr ) => arr[ Math.floor( rnd() * arr.length ) ];
		return rnd;
	}

	const STORE_VALUES = {
		hbold: { type: 'textStyle/bold', attributes: { nodeName: 'b' } },
		hital: { type: 'textStyle/italic', attributes: { nodeName: 'i' } },
		hlink: { type: 'link/mwInternal', attributes: { title: 'Ünïcødé 😀 page', normalizedTitle: 'Ünïcødé 😀 page' } }
	};
	const CHARS = [ 'a', 'b', 'c', 'x', 'y', 'z', ' ', 'ä', 'ß', '€', '😀', '𝒜', '"', '\\', '/' ];

	/**
	 * Minimal stand-in for ve.dm.Document: linear data, store and complete history
	 *
	 * @param {Array} data
	 */
	function FakeDoc( data ) {
		this.data = ve.copy( data );
		this.store = new ve.dm.HashValueStore();
		this.completeHistory = new ve.dm.Change( 0, [], [], {} );
	}

	FakeDoc.applyTransaction = function ( data, tx ) {
		let cursor = 0;
		for ( const op of tx.operations ) {
			if ( op.type === 'retain' ) {
				cursor += op.length;
			} else if ( op.type === 'replace' ) {
				const removed = data.splice( cursor, op.remove.length, ...ve.copy( op.insert ) );
				if ( JSON.stringify( removed ) !== JSON.stringify( op.remove ) ) {
					throw new Error( 'Removal mismatch at ' + cursor + ': ' + JSON.stringify( removed ) + ' vs ' + JSON.stringify( op.remove ) );
				}
				cursor += op.insert.length;
			} else if ( op.type === 'attribute' ) {
				const element = ve.copy( data[ cursor ] );
				element.attributes = element.attributes || {};
				if ( op.to === undefined ) {
					delete element.attributes[ op.key ];
				} else {
					element.attributes[ op.key ] = op.to;
				}
				if ( !Object.keys( element.attributes ).length ) {
					delete element.attributes;
				}
				data[ cursor ] = element;
			} else {
				throw new Error( 'Unsupported op ' + op.type );
			}
		}
		if ( cursor !== data.length ) {
			throw new Error( 'Transaction length ' + cursor + ' does not match document length ' + data.length );
		}
	};

	FakeDoc.prototype.commit = function ( tx ) {
		FakeDoc.applyTransaction( this.data, tx );
		this.completeHistory.pushTransaction( tx, this.store.getLength() );
	};

	/**
	 * Simulated client, using VisualEditor's own ve.dm.RebaseClient logic
	 *
	 * @param {number} authorId
	 * @param {Array} initialData
	 * @param {Function} rnd
	 */
	function SimClient( authorId, initialData, rnd ) {
		ve.dm.RebaseClient.call( this );
		this.setAuthorId( authorId );
		this.doc = new FakeDoc( initialData );
		this.rnd = rnd;
		this.outgoing = [];
		this.incoming = [];
	}
	OO.initClass( SimClient );
	OO.mixinClass( SimClient, ve.dm.RebaseClient );

	SimClient.prototype.getChangeSince = function ( start, toSubmit ) {
		const change = this.doc.completeHistory.mostRecent( start );
		change.selections = {};
		if ( toSubmit && this.rnd() < 0.4 ) {
			const len = this.doc.data.length;
			const from = this.rnd.int( 1, len - 3 );
			const to = this.rnd.int( 1, len - 3 );
			change.selections[ this.getAuthorId() ] = new ve.dm.LinearSelection( new ve.Range( from, to ) );
		}
		return change;
	};

	SimClient.prototype.sendChange = function ( backtrack, change ) {
		// Serialize as the transport does, so both servers see the same wire data
		this.outgoing.push( JSON.parse( JSON.stringify( { backtrack, change: change.serialize() } ) ) );
	};

	SimClient.prototype.applyChange = function ( change ) {
		if ( change.start !== this.doc.completeHistory.getLength() ) {
			throw new Error( 'Change starts at ' + change.start + ', but doc is at ' + this.doc.completeHistory.getLength() );
		}
		change.getStores().forEach( ( store ) => {
			this.doc.store.merge( store );
		} );
		change.transactions.forEach( ( tx ) => {
			this.doc.commit( tx );
		} );
	};

	SimClient.prototype.unapplyChange = function ( change ) {
		const doc = this.doc,
			historyLength = doc.completeHistory.getLength() - change.getLength();
		change.transactions.slice().reverse().forEach( ( tx ) => {
			FakeDoc.applyTransaction( doc.data, tx.reversed() );
		} );
		doc.completeHistory.transactions.length = historyLength;
		doc.completeHistory.storeLengthAtTransaction.length = historyLength;
		doc.store.truncate( doc.completeHistory.storeLengthAtTransaction[ historyLength - 1 ] );
	};

	SimClient.prototype.addToHistory = function ( change ) {
		change.addToHistory( this.doc );
	};

	SimClient.prototype.removeFromHistory = function ( change ) {
		change.removeFromHistory( this.doc );
	};

	SimClient.prototype.logEvent = function () {};

	/**
	 * Create and commit a random local edit
	 */
	SimClient.prototype.randomEdit = function () {
		const rnd = this.rnd,
			data = this.doc.data,
			authorId = this.getAuthorId(),
			contentEnd = data.findIndex( ( item ) => item && item.type === '/paragraph' ),
			len = data.length;
		const kind = rnd();
		let ops, store = null;
		if ( kind < 0.05 ) {
			// Attribute change on the paragraph (zero-length op at offset 0)
			const from = data[ 0 ].attributes && data[ 0 ].attributes.style;
			ops = [
				{ type: 'attribute', key: 'style', from, to: rnd.pick( [ 'a', 'b', 'c' ] ) },
				{ type: 'retain', length: len }
			];
		} else {
			const offset = rnd.int( 1, contentEnd );
			const removeLength = ( kind < 0.45 || offset === contentEnd ) ? 0 : rnd.int( 1, Math.min( 4, contentEnd - offset ) );
			let insert = [];
			if ( removeLength === 0 || rnd() < 0.3 ) {
				const count = rnd.int( 1, 4 );
				const annotation = rnd() < 0.3 ? rnd.pick( Object.keys( STORE_VALUES ) ) : null;
				for ( let i = 0; i < count; i++ ) {
					// Split into UTF-16 code units, as VisualEditor's linear model does
					insert.push( ...rnd.pick( CHARS ).split( '' ) );
				}
				if ( annotation ) {
					insert = insert.map( ( unit ) => [ unit, [ annotation ] ] );
					store = new ve.dm.HashValueStore();
					store.hashes = [ annotation ];
					store.hashStore = { [ annotation ]: ve.copy( STORE_VALUES[ annotation ] ) };
				}
			}
			ops = [];
			if ( offset > 0 ) {
				ops.push( { type: 'retain', length: offset } );
			}
			ops.push( { type: 'replace', remove: ve.copy( data.slice( offset, offset + removeLength ) ), insert } );
			ops.push( { type: 'retain', length: len - offset - removeLength } );
		}
		if ( store ) {
			this.doc.store.merge( store );
		}
		this.doc.commit( new ve.dm.Transaction( ops, authorId ) );
	};

	/**
	 * Initial import: one big transaction without a leading retain, as
	 * CollabPads' insertDocument() at range 0..2 produces
	 */
	SimClient.prototype.importDocument = function () {
		const rnd = this.rnd,
			text = [];
		for ( let i = 0; i < rnd.int( 5, 30 ); i++ ) {
			text.push( ...rnd.pick( CHARS ).split( '' ) );
		}
		const insert = [ { type: 'paragraph' }, ...text.map( ( unit, i ) => i % 7 === 3 ? [ unit, [ 'hbold' ] ] : unit ), { type: '/paragraph' } ];
		const store = new ve.dm.HashValueStore();
		store.hashes = [ 'hbold' ];
		store.hashStore = { hbold: ve.copy( STORE_VALUES.hbold ) };
		this.doc.store.merge( store );
		this.doc.commit( new ve.dm.Transaction( [
			{ type: 'replace', remove: ve.copy( this.doc.data.slice( 0, 2 ) ), insert },
			{ type: 'retain', length: this.doc.data.length - 2 }
		], this.getAuthorId() ) );
	};

	const INITIAL_DATA = [
		{ type: 'paragraph' },
		{ type: '/paragraph' },
		{ type: 'internalList' },
		{ type: '/internalList' }
	];

	return { makeRandom, STORE_VALUES, CHARS, FakeDoc, SimClient, INITIAL_DATA };
};
