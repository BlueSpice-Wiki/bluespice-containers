<?php

namespace MediaWiki\Extension\CollabPads\Backend\Session;

use RuntimeException;

/**
 * Thrown when rebasing needs history that was dropped from memory
 */
class HistoryUnavailableException extends RuntimeException {

	/** @var int */
	private int $neededStart;

	/**
	 * @param int $neededStart
	 */
	public function __construct( int $neededStart ) {
		parent::__construct( "History from $neededStart is not in memory" );
		$this->neededStart = $neededStart;
	}

	/**
	 * @return int
	 */
	public function getNeededStart(): int {
		return $this->neededStart;
	}
}
