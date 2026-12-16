<?php

namespace MediaWiki\Extension\CollabPads\Backend\Model;

class NullSelection extends Selection {

	/**
	 * @inheritDoc
	 */
	public function translateByTransactionWithAuthor( Transaction $transaction, int $authorId ): Selection {
		return $this;
	}

	/**
	 * @return array
	 */
	public function jsonSerialize(): array {
		return [ 'type' => 'null' ];
	}
}
