<?php

namespace MediaWiki\Extension\CollabPads\Backend\Model;

use UnexpectedValueException;

/**
 * Port of ve.dm.Selection (the parts needed for rebasing)
 */
abstract class Selection implements \JsonSerializable {

	/**
	 * @param array $hash Serialized selection
	 * @return Selection
	 * @throws UnexpectedValueException
	 */
	public static function newFromHash( array $hash ): Selection {
		switch ( $hash['type'] ?? null ) {
			case 'linear':
				return new LinearSelection( Range::newFromHash( $hash['range'] ) );
			case 'table':
				return new TableSelection(
					Range::newFromHash( $hash['tableRange'] ),
					$hash['fromCol'], $hash['fromRow'], $hash['toCol'], $hash['toRow']
				);
			case 'null':
				return new NullSelection();
			default:
				throw new UnexpectedValueException( 'Unknown selection type ' . json_encode( $hash['type'] ?? null ) );
		}
	}

	/**
	 * @param Transaction $transaction
	 * @param int $authorId
	 * @return Selection
	 */
	abstract public function translateByTransactionWithAuthor( Transaction $transaction, int $authorId ): Selection;

	/**
	 * @param Change $change
	 * @param int $authorId
	 * @return Selection
	 */
	public function translateByChange( Change $change, int $authorId ): Selection {
		$selection = $this;
		foreach ( $change->getTransactions() as $transaction ) {
			$selection = $selection->translateByTransactionWithAuthor( $transaction, $authorId );
		}
		return $selection;
	}
}
