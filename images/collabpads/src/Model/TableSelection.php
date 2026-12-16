<?php

namespace MediaWiki\Extension\CollabPads\Backend\Model;

class TableSelection extends Selection {

	/** @var Range */
	private Range $tableRange;

	/** @var mixed */
	private $fromCol;

	/** @var mixed */
	private $fromRow;

	/** @var mixed */
	private $toCol;

	/** @var mixed */
	private $toRow;

	/**
	 * @param Range $tableRange
	 * @param mixed $fromCol
	 * @param mixed $fromRow
	 * @param mixed $toCol
	 * @param mixed $toRow
	 */
	public function __construct( Range $tableRange, $fromCol, $fromRow, $toCol, $toRow ) {
		$this->tableRange = $tableRange;
		$this->fromCol = $fromCol;
		$this->fromRow = $fromRow;
		$this->toCol = $toCol;
		$this->toRow = $toRow;
	}

	/**
	 * @inheritDoc
	 */
	public function translateByTransactionWithAuthor( Transaction $transaction, int $authorId ): Selection {
		$newRange = $transaction->translateRangeWithAuthor( $this->tableRange, $authorId );
		if ( $newRange->isCollapsed() ) {
			return new NullSelection();
		}
		return new self( $newRange, $this->fromCol, $this->fromRow, $this->toCol, $this->toRow );
	}

	/**
	 * @return array
	 */
	public function jsonSerialize(): array {
		return [
			'type' => 'table',
			'tableRange' => $this->tableRange,
			'fromCol' => $this->fromCol,
			'fromRow' => $this->fromRow,
			'toCol' => $this->toCol,
			'toRow' => $this->toRow
		];
	}
}
