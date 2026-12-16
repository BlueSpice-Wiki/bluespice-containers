<?php

namespace MediaWiki\Extension\CollabPads\Backend\Model;

use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use UnexpectedValueException;

/**
 * Port of the parts of ve.dm.Transaction that the rebase server needs.
 *
 * Linear data items are opaque, except that text is split into UTF-16 code
 * units (see JsonCodec), so that lengths match VisualEditor's.
 */
class Transaction implements \JsonSerializable {

	/** @var array[] */
	private array $operations;

	/** @var int|null */
	private ?int $author;

	/**
	 * @param array[] $operations Deminified operations
	 * @param int|null $author
	 */
	public function __construct( array $operations, ?int $author = null ) {
		$this->operations = array_values( $operations );
		$this->author = $author;
	}

	/**
	 * Port of ve.dm.Transaction.static.deserialize
	 *
	 * @param array $data Either a list of minified operations, or [ 'o' => ops, 'a' => authorId ]
	 * @return Transaction
	 */
	public static function deserialize( array $data ): Transaction {
		if ( array_is_list( $data ) ) {
			return new self( array_map( [ self::class, 'deminifyOperation' ], $data ) );
		}
		if ( !isset( $data['o'] ) || !is_array( $data['o'] ) ) {
			throw new UnexpectedValueException( 'Invalid serialized transaction' );
		}
		$author = isset( $data['a'] ) ? (int)$data['a'] : null;
		return new self( array_map( [ self::class, 'deminifyOperation' ], $data['o'] ), $author );
	}

	/**
	 * @param mixed $op
	 * @return array
	 */
	private static function deminifyOperation( $op ): array {
		if ( is_int( $op ) || is_float( $op ) ) {
			return [ 'type' => 'retain', 'length' => (int)$op ];
		}
		if ( is_array( $op ) && array_is_list( $op ) ) {
			return [
				'type' => 'replace',
				'remove' => self::deminifyLinearData( $op[0] ?? [] ),
				'insert' => self::deminifyLinearData( $op[1] ?? [] )
			];
		}
		if ( is_array( $op ) && isset( $op['type'] ) ) {
			return $op;
		}
		throw new UnexpectedValueException( 'Invalid operation: ' . json_encode( $op ) );
	}

	/**
	 * @param mixed $data
	 * @return array
	 */
	public static function deminifyLinearData( $data ): array {
		if ( is_string( $data ) ) {
			return JsonCodec::splitCodeUnits( $data );
		}
		return is_array( $data ) ? $data : [];
	}

	/**
	 * @return array[]
	 */
	public function getOperations(): array {
		return $this->operations;
	}

	/**
	 * @return int|null
	 */
	public function getAuthor(): ?int {
		return $this->author;
	}

	/**
	 * @param int|null $author
	 */
	public function setAuthor( ?int $author ): void {
		$this->author = $author;
	}

	/**
	 * Port of ve.dm.Transaction#getActiveRangeAndLengthDiff
	 *
	 * Offsets refer to the document before the transaction.
	 *
	 * @return array with keys start, end, startOpIndex, endOpIndex (null if no-op) and diff
	 */
	public function getActiveRangeAndLengthDiff(): array {
		$offset = 0;
		$diff = 0;
		$start = $end = $startOpIndex = $endOpIndex = null;
		foreach ( $this->operations as $i => $op ) {
			$active = $op['type'] !== 'retain';
			if ( $active && $start === null ) {
				$start = $offset;
				$startOpIndex = $i;
			}
			if ( $op['type'] === 'retain' ) {
				$offset += $op['length'];
			} elseif ( $op['type'] === 'replace' ) {
				$offset += count( $op['remove'] );
				$diff += count( $op['insert'] ) - count( $op['remove'] );
			}
			if ( $op['type'] === 'attribute' || $op['type'] === 'replaceMetadata' ) {
				// Op with length 0 but that effectively modifies 1 position
				$end = $offset + 1;
				$endOpIndex = $i + 1;
			} elseif ( $active ) {
				$end = $offset;
				$endOpIndex = $i + 1;
			}
		}
		return [
			'start' => $start,
			'end' => $end,
			'startOpIndex' => $startOpIndex,
			'endOpIndex' => $endOpIndex,
			'diff' => $diff
		];
	}

	/**
	 * Port of ve.dm.Transaction#adjustRetain
	 *
	 * @param string $place 'start' or 'end'
	 * @param int $diff
	 * @throws UnexpectedValueException
	 */
	public function adjustRetain( string $place, int $diff ): void {
		if ( $diff === 0 ) {
			return;
		}
		$start = $place === 'start';
		$i = $start ? 0 : count( $this->operations ) - 1;
		if ( !$start && isset( $this->operations[$i] ) && $this->operations[$i]['type'] === 'retainMetadata' ) {
			$i = count( $this->operations ) - 2;
		}
		if ( isset( $this->operations[$i] ) && $this->operations[$i]['type'] === 'retain' ) {
			$this->operations[$i]['length'] += $diff;
			if ( $this->operations[$i]['length'] < 0 ) {
				throw new UnexpectedValueException( 'Negative retain length' );
			} elseif ( $this->operations[$i]['length'] === 0 ) {
				array_splice( $this->operations, $i, 1 );
			}
			return;
		}
		if ( $diff < 0 ) {
			throw new UnexpectedValueException( 'Negative retain length' );
		}
		array_splice(
			$this->operations,
			$start ? 0 : count( $this->operations ),
			0,
			[ [ 'type' => 'retain', 'length' => $diff ] ]
		);
	}

	/**
	 * Port of ve.dm.Transaction.static.compareElementsForTranslate
	 *
	 * @param mixed $a
	 * @param mixed $b
	 * @return bool
	 */
	private static function compareElementsForTranslate( $a, $b ): bool {
		if ( $a === $b ) {
			return true;
		}
		$aPlain = is_array( $a ) && array_is_list( $a ) ? ( $a[0] ?? null ) : $a;
		$bPlain = is_array( $b ) && array_is_list( $b ) ? ( $b[0] ?? null ) : $b;
		if ( is_string( $aPlain ) && is_string( $bPlain ) ) {
			return $aPlain === $bPlain;
		}
		if ( self::jsType( $a ) !== self::jsType( $b ) ) {
			return false;
		}
		return self::getType( $a ) === self::getType( $b );
	}

	/**
	 * @param mixed $value
	 * @return string The JavaScript "typeof" of a decoded JSON value
	 */
	private static function jsType( $value ): string {
		if ( is_string( $value ) ) {
			return 'string';
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 'number';
		}
		if ( is_bool( $value ) ) {
			return 'boolean';
		}
		return 'object';
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function getType( $value ) {
		if ( is_array( $value ) ) {
			return $value['type'] ?? null;
		}
		if ( $value instanceof \stdClass ) {
			return $value->type ?? null;
		}
		return null;
	}

	/**
	 * @param array $op
	 * @return bool
	 */
	private static function isAnnotationOnlyOperation( array $op ): bool {
		if ( $op['type'] !== 'replace' || count( $op['insert'] ) !== count( $op['remove'] ) ) {
			return false;
		}
		foreach ( $op['insert'] as $j => $insert ) {
			if ( !self::compareElementsForTranslate( $insert, $op['remove'][$j] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Port of ve.dm.Transaction#translateOffset
	 *
	 * @param int $offset
	 * @param bool $excludeInsertion
	 * @return int
	 */
	public function translateOffset( int $offset, bool $excludeInsertion = false ): int {
		$cursor = 0;
		$adjustment = 0;
		foreach ( $this->operations as $op ) {
			if ( $op['type'] === 'retain' || self::isAnnotationOnlyOperation( $op ) ) {
				$retainLength = $op['type'] === 'retain' ? $op['length'] : count( $op['remove'] );
				if ( $offset >= $cursor && $offset < $cursor + $retainLength ) {
					return $offset + $adjustment;
				}
				$cursor += $retainLength;
				continue;
			} elseif ( $op['type'] === 'replace' ) {
				$insertLength = count( $op['insert'] );
				$removeLength = count( $op['remove'] );
				$prevAdjustment = $adjustment;
				$adjustment += $insertLength - $removeLength;
				if ( $offset === $cursor + $removeLength ) {
					if ( $excludeInsertion && $insertLength > $removeLength ) {
						return $offset + $adjustment - $insertLength + $removeLength;
					}
					return $offset + $adjustment;
				} elseif ( $offset === $cursor ) {
					if ( $insertLength === 0 ) {
						return $cursor + $removeLength + $adjustment;
					}
					return $cursor + $prevAdjustment;
				} elseif ( $offset > $cursor && $offset < $cursor + $removeLength ) {
					return $cursor + $removeLength + $adjustment;
				}
				$cursor += $removeLength;
			}
		}
		return $offset + $adjustment;
	}

	/**
	 * Port of ve.dm.Transaction#translateRangeWithAuthor
	 *
	 * @param Range $range
	 * @param int|null $authorId
	 * @return Range
	 */
	public function translateRangeWithAuthor( Range $range, ?int $authorId ): Range {
		$backward = !$this->author || !$authorId || $authorId < $this->author;
		$start = $this->translateOffset( $range->getStart(), $backward );
		$end = $this->translateOffset( $range->getEnd(), $backward );
		return $range->isBackwards() ? new Range( $end, $start ) : new Range( $start, $end );
	}

	/**
	 * Port of ve.dm.Transaction#toJSON
	 *
	 * @return array
	 */
	public function jsonSerialize(): array {
		$operations = array_map( static function ( array $op ) {
			if ( $op['type'] === 'retain' ) {
				return $op['length'];
			}
			if (
				$op['type'] === 'replace' &&
				empty( $op['insertedDataOffset'] ) &&
				( !isset( $op['insertedDataLength'] ) || $op['insertedDataLength'] === count( $op['insert'] ) )
			) {
				return [ self::minifyLinearData( $op['remove'] ), self::minifyLinearData( $op['insert'] ) ];
			}
			return $op;
		}, $this->operations );

		if ( $this->author !== null ) {
			return [ 'o' => $operations, 'a' => $this->author ];
		}
		return $operations;
	}

	/**
	 * @param array $data
	 * @return array|string
	 */
	private static function minifyLinearData( array $data ) {
		foreach ( $data as $item ) {
			if ( !JsonCodec::isSingleCodeUnit( $item ) ) {
				return $data;
			}
		}
		return implode( '', $data );
	}
}
