<?php

namespace MediaWiki\Extension\CollabPads\Backend\Session;

use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Model\Store;
use MediaWiki\Extension\CollabPads\Backend\Model\Transaction;
use UnexpectedValueException;

/**
 * Confirmed history of a session, kept compact in memory.
 *
 * Transactions as PHP objects take about 50 times the memory of their JSON
 * form (each character of inserted text is an array element). So every
 * transaction is kept as its JSON string, and only the most recent ones,
 * which rebasing needs, are also kept as objects.
 *
 * Stores follow ve.dm.Change semantics: a hash appears in the store of the
 * first transaction that uses it only.
 */
class History {

	/** @var int History position of the first entry */
	private int $start;

	/** @var string[] JSON of each transaction */
	private array $transactions = [];

	/** @var array<int,string|null> JSON of each transaction's store, null if empty */
	private array $stores = [];

	/** @var Store All hashes seen in the history */
	private Store $allHashes;

	/** @var Change Deserialized most recent transactions */
	private Change $tail;

	/** @var int Number of transactions to keep deserialized */
	private int $tailSize;

	/** @var int Bytes of JSON held */
	private int $bytes = 0;

	/**
	 * @param int $start
	 * @param int $tailSize
	 */
	public function __construct( int $start = 0, int $tailSize = 256 ) {
		$this->start = $start;
		$this->tailSize = max( 1, $tailSize );
		$this->allHashes = new Store();
		$this->tail = new Change( $start );
	}

	/**
	 * @param Change $change
	 * @param int $tailSize
	 * @return self
	 */
	public static function fromChange( Change $change, int $tailSize = 256 ): self {
		$history = new self( $change->getStart(), $tailSize );
		$history->push( $change );
		return $history;
	}

	/**
	 * @return int
	 */
	public function getStart(): int {
		return $this->start;
	}

	/**
	 * @return int Number of transactions held
	 */
	public function getLength(): int {
		return count( $this->transactions );
	}

	/**
	 * @return int Position after the last transaction
	 */
	public function getHeadLength(): int {
		return $this->start + count( $this->transactions );
	}

	/**
	 * @return int Approximate memory held by the JSON strings
	 */
	public function getBytes(): int {
		return $this->bytes;
	}

	/**
	 * Append a change, which must start at the head
	 *
	 * @param Change $change
	 */
	public function push( Change $change ): void {
		if ( $change->getStart() !== $this->getHeadLength() ) {
			throw new UnexpectedValueException( 'History ends at ' . $this->getHeadLength() .
				' but change starts at ' . $change->getStart() );
		}
		// An empty change still replaces the selections, as in ve.dm.Change#push
		$stores = $change->getStores();
		$transactions = $change->getTransactions();
		$deduplicated = [];
		foreach ( $transactions as $i => $transaction ) {
			$store = $stores[$i]->difference( $this->allHashes );
			$this->allHashes->merge( $store );
			$deduplicated[] = $store;
			$json = JsonCodec::encode( $transaction->jsonSerialize() );
			$serializedStore = $store->serialize();
			$storeJson = $serializedStore === null ? null : JsonCodec::encode( $serializedStore );
			$this->transactions[] = $json;
			$this->stores[] = $storeJson;
			$this->bytes += strlen( $json ) + strlen( (string)$storeJson );
		}
		$this->tail->push( new Change( $change->getStart(), $transactions, $deduplicated, $change->getSelections() ) );
		if ( $this->tail->getLength() > 2 * $this->tailSize ) {
			$this->tail->dropBefore( $this->getHeadLength() - $this->tailSize );
		}
	}

	/**
	 * Prepend older history, which must end where this history starts
	 *
	 * @param Change $older
	 */
	public function prepend( Change $older ): void {
		if ( $older->getStart() + $older->getLength() !== $this->start ) {
			throw new UnexpectedValueException( 'Older history ends at ' .
				( $older->getStart() + $older->getLength() ) . ' but history starts at ' . $this->start );
		}
		$prefix = new self( $older->getStart(), $this->tailSize );
		$prefix->push( $older );
		$this->transactions = array_merge( $prefix->transactions, $this->transactions );
		$this->stores = array_merge( $prefix->stores, $this->stores );
		$this->bytes += $prefix->bytes;
		$this->start = $older->getStart();
		$this->allHashes->merge( $prefix->allHashes );
	}

	/**
	 * Drop transactions before $start from memory
	 *
	 * @param int $start
	 */
	public function dropBefore( int $start ): void {
		$start = min( $start, $this->getHeadLength() );
		if ( $start <= $this->start ) {
			return;
		}
		$count = $start - $this->start;
		foreach ( array_slice( $this->transactions, 0, $count ) as $i => $json ) {
			$this->bytes -= strlen( $json ) + strlen( (string)$this->stores[$i] );
		}
		$this->transactions = array_slice( $this->transactions, $count );
		$this->stores = array_slice( $this->stores, $count );
		$this->start = $start;
		$this->tail->dropBefore( $start );
	}

	/**
	 * History from $from to the head, as objects
	 *
	 * @param int $from
	 * @return Change
	 */
	public function mostRecent( int $from ): Change {
		if ( $from < $this->start || $from > $this->getHeadLength() ) {
			throw new UnexpectedValueException( "Position $from is not in the history ({$this->start} to " .
				$this->getHeadLength() . ')' );
		}
		$tailStart = $this->tail->getStart();
		if ( $from < $tailStart ) {
			// Deserialize the missing part and keep it in the tail until it is trimmed again
			$older = $this->decode( $from, $tailStart );
			$older->push( $this->tail );
			$this->tail = $older;
		}
		return $this->tail->mostRecent( $from );
	}

	/**
	 * An empty change at the start, as ve.dm.Change#truncate( 0 ) of the history
	 *
	 * @return Change
	 */
	public function emptyChange(): Change {
		return new Change( $this->start );
	}

	/**
	 * @param int $from
	 * @param int $until
	 * @return Change
	 */
	private function decode( int $from, int $until ): Change {
		$transactions = [];
		$stores = [];
		for ( $i = $from - $this->start; $i < $until - $this->start; $i++ ) {
			$transactions[] = Transaction::deserialize( JsonCodec::decode( $this->transactions[$i] ) );
			$stores[] = $this->stores[$i] === null
				? new Store()
				: Store::deserialize( JsonCodec::decode( $this->stores[$i] ) );
		}
		return new Change( $from, $transactions, $stores );
	}

	/**
	 * @return Change All held transactions as objects
	 */
	public function toChange(): Change {
		$change = $this->decode( $this->start, $this->getHeadLength() );
		$change->setSelections( $this->tail->getSelections() );
		return $change;
	}

	/**
	 * Serialized change (as Change::serialize() would produce it) built from
	 * the JSON strings, without deserializing
	 *
	 * @return string JSON
	 */
	public function serializeJson(): string {
		$json = '{"start":' . $this->start . ',"transactions":[' . implode( ',', $this->transactions ) . ']';
		if ( array_filter( $this->stores, static fn ( $s ) => $s !== null ) ) {
			$json .= ',"stores":[' . implode( ',', array_map(
				static fn ( $s ) => $s ?? 'null',
				$this->stores
			) ) . ']';
		}
		// As ve.dm.Change#push: the selections of the most recent change
		$selections = $this->tail->getSelections();
		if ( $selections ) {
			$serialized = [];
			foreach ( $selections as $authorId => $selection ) {
				$serialized[(string)$authorId] = $selection->jsonSerialize();
			}
			$json .= ',"selections":' . JsonCodec::encode( (object)$serialized );
		}
		return $json . '}';
	}
}
