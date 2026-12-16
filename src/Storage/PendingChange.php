<?php

namespace MediaWiki\Extension\CollabPads\Backend\Storage;

use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;

/**
 * An accepted change that is waiting to be written to the change log
 */
class PendingChange {

	/** @var int */
	public int $sessionId;

	/** @var int History position of the first transaction */
	public int $seq;

	/** @var int Number of transactions */
	public int $length;

	/** @var int */
	public int $authorId;

	/** @var string JSON: { transactions, stores } */
	public string $payload;

	/** @var int */
	public int $created;

	/**
	 * @param int $sessionId
	 * @param int $authorId
	 * @param Change $change Non-empty accepted change
	 */
	public function __construct( int $sessionId, int $authorId, Change $change ) {
		$this->sessionId = $sessionId;
		$this->seq = $change->getStart();
		$this->length = $change->getLength();
		$this->authorId = $authorId;
		$this->payload = self::encodePayload( $change );
		$this->created = time();
	}

	/**
	 * @param Change $change
	 * @return string
	 */
	public static function encodePayload( Change $change ): string {
		$serialized = $change->serialize();
		// Selections are transient; the start is stored in its own column
		unset( $serialized['start'], $serialized['selections'] );
		return JsonCodec::encode( $serialized );
	}

	/**
	 * @param int $seq
	 * @param string $payload
	 * @return Change
	 */
	public static function decodePayload( int $seq, string $payload ): Change {
		$data = JsonCodec::decode( $payload );
		$data['start'] = $seq;
		return Change::deserialize( $data );
	}
}
