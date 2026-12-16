<?php

namespace MediaWiki\Extension\CollabPads\Backend\Model;

class LinearSelection extends Selection {

	/** @var Range */
	private Range $range;

	/**
	 * @param Range $range
	 */
	public function __construct( Range $range ) {
		$this->range = $range;
	}

	/**
	 * @return Range
	 */
	public function getRange(): Range {
		return $this->range;
	}

	/**
	 * @inheritDoc
	 */
	public function translateByTransactionWithAuthor( Transaction $transaction, int $authorId ): Selection {
		return new self( $transaction->translateRangeWithAuthor( $this->range, $authorId ) );
	}

	/**
	 * @return array
	 */
	public function jsonSerialize(): array {
		return [
			'type' => 'linear',
			'range' => $this->range
		];
	}
}
