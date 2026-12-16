<?php

namespace MediaWiki\Extension\CollabPads\Backend\Model;

use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use UnexpectedValueException;

/**
 * Port of the parts of ve.dm.Change that the rebase server needs.
 *
 * As in VisualEditor, there is one store per transaction (possibly empty);
 * storeLengthAtTransaction[i] is the length of the merged store after
 * transaction i.
 */
class Change {

	/** @var int */
	private int $start;

	/** @var Transaction[] */
	private array $transactions;

	/** @var Store */
	private Store $store;

	/** @var int[] */
	private array $storeLengthAtTransaction = [];

	/** @var Selection[] authorId => Selection */
	private array $selections;

	/**
	 * @param int $start
	 * @param Transaction[] $transactions
	 * @param Store[] $stores One per transaction; missing entries are treated as empty
	 * @param Selection[] $selections authorId => Selection
	 */
	public function __construct(
		int $start = 0, array $transactions = [], array $stores = [], array $selections = []
	) {
		$this->start = $start;
		$this->transactions = array_values( $transactions );
		$this->store = new Store();
		$stores = array_values( $stores );
		foreach ( $this->transactions as $i => $transaction ) {
			if ( isset( $stores[$i] ) ) {
				$this->store->merge( $stores[$i] );
			}
			$this->storeLengthAtTransaction[] = $this->store->getLength();
		}
		$this->selections = $selections;
	}

	/**
	 * Port of ve.dm.Change.static.deserialize (with preserveStoreValues)
	 *
	 * @param array $data
	 * @return Change
	 * @throws UnexpectedValueException
	 */
	public static function deserialize( array $data ): Change {
		if ( !isset( $data['start'] ) || !is_numeric( $data['start'] ) ) {
			throw new UnexpectedValueException( 'Change without start' );
		}
		$transactions = [];
		$prevInfo = null;
		foreach ( (array)( $data['transactions'] ?? [] ) as $serialized ) {
			if ( is_string( $serialized ) ) {
				// Abbreviated insertion that continues the previous one
				if ( !$prevInfo ) {
					throw new UnexpectedValueException( 'Abbreviated transaction without predecessor' );
				}
				$insertion = JsonCodec::splitCodeUnits( $serialized );
				$annotations = $prevInfo['uniformInsert']['annotations'] ?? null;
				if ( $annotations ) {
					$insertion = array_map( static function ( $unit ) use ( $annotations ) {
						return [ $unit, $annotations ];
					}, $insertion );
				}
				$ops = [
					[ 'type' => 'retain', 'length' => $prevInfo['end'] ],
					[ 'type' => 'replace', 'remove' => [], 'insert' => $insertion ],
					[ 'type' => 'retain', 'length' => $prevInfo['docLength'] - $prevInfo['end'] ]
				];
				if ( $ops[2]['length'] === 0 ) {
					array_pop( $ops );
				}
				$transaction = new Transaction( $ops, $prevInfo['authorId'] );
			} elseif ( is_array( $serialized ) ) {
				$transaction = Transaction::deserialize( $serialized );
				if ( $prevInfo && !array_key_exists( 'a', $serialized ) ) {
					$transaction->setAuthor( $prevInfo['authorId'] );
				}
			} else {
				throw new UnexpectedValueException( 'Invalid serialized transaction' );
			}
			$transactions[] = $transaction;
			$prevInfo = self::getTransactionInfo( $transaction );
		}

		$stores = [];
		foreach ( (array)( $data['stores'] ?? [] ) as $i => $store ) {
			$stores[$i] = Store::deserialize( $store );
		}

		$selections = [];
		foreach ( (array)( $data['selections'] ?? [] ) as $authorId => $selection ) {
			$selections[(int)$authorId] = Selection::newFromHash( (array)$selection );
		}

		return new self( (int)$data['start'], $transactions, $stores, $selections );
	}

	/**
	 * Port of ve.dm.Change#serialize (with preserveStoreValues), but without
	 * abbreviating transactions, which is optional for the receiver
	 *
	 * @return array
	 */
	public function serialize(): array {
		$data = [
			'start' => $this->start,
			'transactions' => array_map( static function ( Transaction $tx ) {
				return $tx->jsonSerialize();
			}, $this->transactions )
		];
		$stores = array_map( static function ( Store $store ) {
			return $store->serialize();
		}, $this->getStores() );
		if ( array_filter( $stores, static fn ( $s ) => $s !== null ) ) {
			$data['stores'] = $stores;
		}
		if ( $this->selections ) {
			$selections = [];
			foreach ( $this->selections as $authorId => $selection ) {
				$selections[(string)$authorId] = $selection->jsonSerialize();
			}
			$data['selections'] = (object)$selections;
		}
		return $data;
	}

	/**
	 * Port of ve.dm.Change.static.getTransactionInfo (unpatched: removals are
	 * ignored, as by the senders that may abbreviate)
	 *
	 * @param Transaction $tx
	 * @return array|null
	 */
	private static function getTransactionInfo( Transaction $tx ): ?array {
		$ops = $tx->getOperations();
		$op0 = $ops[0] ?? null;
		$op1 = $ops[1] ?? null;
		$op2 = $ops[2] ?? null;
		if ( $op0 && $op0['type'] === 'replace' && ( !$op1 || $op1['type'] === 'retain' ) && !$op2 ) {
			$replaceOp = $op0;
			$start = 0;
			$end = count( $replaceOp['insert'] );
			$docLength = $end;
		} elseif (
			$op0 && $op0['type'] === 'retain' && $op1 && $op1['type'] === 'replace' &&
			( !$op2 || $op2['type'] === 'retain' )
		) {
			$replaceOp = $op1;
			$start = $op0['length'];
			$end = $start + count( $replaceOp['insert'] );
			$docLength = $end + ( $op2 ? $op2['length'] : 0 );
		} else {
			return null;
		}
		return [
			'start' => $start,
			'end' => $end,
			'docLength' => $docLength,
			'authorId' => $tx->getAuthor(),
			'uniformInsert' => self::getUniformText( $replaceOp['insert'] )
		];
	}

	/**
	 * @param array $items
	 * @return array|null
	 */
	private static function getUniformText( array $items ): ?array {
		if ( !$items ) {
			return null;
		}
		$annotationString = null;
		$annotations = [];
		foreach ( $items as $item ) {
			if ( is_string( $item ) ) {
				$unit = $item;
				$itemAnnotations = [];
			} elseif ( is_array( $item ) && array_is_list( $item ) && is_string( $item[0] ?? null ) ) {
				$unit = $item[0];
				$itemAnnotations = is_array( $item[1] ?? null ) ? $item[1] : [];
			} else {
				return null;
			}
			if ( !JsonCodec::isSingleCodeUnit( $unit ) ) {
				return null;
			}
			$string = implode( ',', $itemAnnotations );
			if ( $annotationString === null ) {
				$annotationString = $string;
				$annotations = $itemAnnotations;
			} elseif ( $annotationString !== $string ) {
				return null;
			}
		}
		return [ 'annotations' => $annotations, 'annotationString' => $annotationString ];
	}

	/**
	 * @return int
	 */
	public function getStart(): int {
		return $this->start;
	}

	/**
	 * @return int
	 */
	public function getLength(): int {
		return count( $this->transactions );
	}

	/**
	 * @return bool
	 */
	public function isEmpty(): bool {
		return !$this->transactions && !$this->selections;
	}

	/**
	 * @return Transaction[] Copies, so callers can not modify this change
	 */
	public function getTransactions(): array {
		return array_map( static fn ( Transaction $tx ) => clone $tx, $this->transactions );
	}

	/**
	 * @return Selection[]
	 */
	public function getSelections(): array {
		return $this->selections;
	}

	/**
	 * @param int $authorId
	 * @param Selection $selection
	 */
	public function setSelection( int $authorId, Selection $selection ): void {
		$this->selections[$authorId] = $selection;
	}

	/**
	 * @param Selection[] $selections
	 */
	public function setSelections( array $selections ): void {
		$this->selections = $selections;
	}

	/**
	 * Attribute all transactions and selections to one author. The server uses
	 * this so that a client can not submit changes in another author's name.
	 *
	 * @param int $authorId
	 */
	public function forceAuthor( int $authorId ): void {
		foreach ( $this->transactions as $transaction ) {
			$transaction->setAuthor( $authorId );
		}
		$this->selections = isset( $this->selections[$authorId] ) ?
			[ $authorId => $this->selections[$authorId] ] : [];
	}

	/**
	 * @return Store[] One store per transaction
	 */
	public function getStores(): array {
		$stores = [];
		$start = 0;
		foreach ( $this->transactions as $i => $transaction ) {
			$end = $this->storeLengthAtTransaction[$i] ?? null;
			$stores[] = $this->store->slice( $start, $end );
			$start = $end ?? $this->store->getLength();
		}
		return $stores;
	}

	/**
	 * @param int $length
	 * @return Change
	 */
	public function truncate( int $length ): Change {
		return new self(
			$this->start,
			array_slice( $this->getTransactions(), 0, $length ),
			array_slice( $this->getStores(), 0, $length ),
			[]
		);
	}

	/**
	 * @param int $start
	 * @return Change
	 */
	public function mostRecent( int $start ): Change {
		if ( $start < $this->start ) {
			throw new UnexpectedValueException( "Start $start is before the start of this change ({$this->start})" );
		}
		return new self(
			$start,
			array_slice( $this->getTransactions(), $start - $this->start ),
			array_slice( $this->getStores(), $start - $this->start ),
			$this->selections
		);
	}

	/**
	 * @param Change $other
	 * @return Change
	 * @throws UnexpectedValueException
	 */
	public function concat( Change $other ): Change {
		if ( $other->start !== $this->start + $this->getLength() ) {
			throw new UnexpectedValueException( 'this ends at ' . ( $this->start + $this->getLength() ) .
				' but other starts at ' . $other->start );
		}
		return new self(
			$this->start,
			array_merge( $this->getTransactions(), $other->getTransactions() ),
			array_merge( $this->getStores(), $other->getStores() ),
			$other->selections
		);
	}

	/**
	 * @param Change $other
	 * @throws UnexpectedValueException
	 */
	public function push( Change $other ): void {
		if ( $other->start !== $this->start + $this->getLength() ) {
			throw new UnexpectedValueException( 'this ends at ' . ( $this->start + $this->getLength() ) .
				' but other starts at ' . $other->start );
		}
		$stores = $other->getStores();
		foreach ( $other->getTransactions() as $i => $transaction ) {
			$this->store->merge( $stores[$i] );
			$this->transactions[] = $transaction;
			$this->storeLengthAtTransaction[] = $this->store->getLength();
		}
		$this->selections = $other->selections;
	}

	/**
	 * Drop transactions before $start, to bound memory. mostRecent() can then
	 * only be called with a start >= $start.
	 *
	 * @param int $start
	 */
	public function dropBefore( int $start ): void {
		if ( $start <= $this->start ) {
			return;
		}
		$tail = $this->mostRecent( min( $start, $this->start + $this->getLength() ) );
		$this->start = $tail->start;
		$this->transactions = $tail->transactions;
		$this->store = $tail->store;
		$this->storeLengthAtTransaction = $tail->storeLengthAtTransaction;
	}
}
