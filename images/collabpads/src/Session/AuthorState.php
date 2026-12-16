<?php

namespace MediaWiki\Extension\CollabPads\Backend\Session;

use MediaWiki\Extension\CollabPads\Backend\Model\Change;

/**
 * An author of a session. ID is unique within the session and part of the
 * rebase order (ve.dm.Change: lower author IDs win ties).
 */
class AuthorState {

	/** @var int */
	public int $id;

	/** @var string Wiki user name */
	public string $name;

	/** @var string */
	public string $realName;

	/** @var string Hex colour without '#' */
	public string $color;

	/** @var int Number of open connections on this node */
	public int $connections = 0;

	/** @var Change|null Rebase state: history transposed over the author's last submission */
	public ?Change $continueBase = null;

	/** @var int Rebase state: number of unacknowledged rejected transactions */
	public int $rejections = 0;

	/**
	 * Secret sent to this author's clients in "registered". A client that
	 * reconnects with it may take over a connection the server still thinks
	 * is alive. Kept in memory only.
	 *
	 * @var string
	 */
	public string $reconnectToken;

	/**
	 * @param int $id
	 * @param string $name
	 * @param string $realName
	 * @param string $color
	 */
	public function __construct( int $id, string $name, string $realName, string $color ) {
		$this->id = $id;
		$this->name = $name;
		$this->realName = $realName;
		$this->color = $color;
		$this->reconnectToken = bin2hex( random_bytes( 16 ) );
	}

	/**
	 * @return bool
	 */
	public function isActive(): bool {
		return $this->connections > 0;
	}

	/**
	 * Forget the rebase state, e.g. when the author (re)connects
	 */
	public function clearRebaseState(): void {
		$this->continueBase = null;
		$this->rejections = 0;
	}

	/**
	 * @return array As sent to clients in initDoc/authorChange
	 */
	public function getPublicData(): array {
		return [
			'name' => $this->name,
			'realName' => $this->realName,
			'color' => $this->color
		];
	}
}
