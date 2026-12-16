<?php

namespace MediaWiki\Extension\CollabPads\Backend\Server;

use Ratchet\ConnectionInterface;

/**
 * State of one WebSocket connection
 */
class ConnectionContext {

	public const STATE_AUTHENTICATING = 'authenticating';
	public const STATE_JOINED = 'joined';
	/** Refused with "alreadyLoggedIn"; the client disconnects itself */
	public const STATE_REFUSED = 'refused';
	public const STATE_CLOSED = 'closed';

	/** @var ConnectionInterface */
	public ConnectionInterface $conn;

	/** @var int */
	public int $id;

	/** @var string */
	public string $state = self::STATE_AUTHENTICATING;

	/** @var int|null */
	public ?int $sessionId = null;

	/** @var int|null */
	public ?int $authorId = null;

	/** @var float Time of the last frame received */
	public float $lastSeen;

	/** @var float */
	public float $opened;

	/** @var array Query parameters of the handshake */
	public array $query = [];

	/**
	 * @param ConnectionInterface $conn
	 * @param int $id
	 * @param float $now
	 */
	public function __construct( ConnectionInterface $conn, int $id, float $now ) {
		$this->conn = $conn;
		$this->id = $id;
		$this->lastSeen = $now;
		$this->opened = $now;
	}

	/**
	 * @param string $frame
	 */
	public function send( string $frame ): void {
		if ( $this->state !== self::STATE_CLOSED ) {
			$this->conn->send( $frame );
		}
	}
}
