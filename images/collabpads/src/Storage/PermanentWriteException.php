<?php

namespace MediaWiki\Extension\CollabPads\Backend\Storage;

use RuntimeException;

/**
 * A write that will fail again if retried, e.g. a conflicting row, invalid
 * data or a session this node does not own any more. Other failures (e.g. a
 * lost connection) are worth retrying.
 */
class PermanentWriteException extends RuntimeException {

	/** @var int[] Sessions whose changes can not be written, empty if unknown */
	private array $sessionIds;

	/**
	 * @param string $message
	 * @param int[] $sessionIds
	 * @param \Throwable|null $previous
	 */
	public function __construct( string $message, array $sessionIds = [], ?\Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
		$this->sessionIds = $sessionIds;
	}

	/**
	 * @return int[]
	 */
	public function getSessionIds(): array {
		return $this->sessionIds;
	}
}
