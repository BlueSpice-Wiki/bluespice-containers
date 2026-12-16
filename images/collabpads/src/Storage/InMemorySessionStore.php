<?php

namespace MediaWiki\Extension\CollabPads\Backend\Storage;

use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;
use RuntimeException;

/**
 * ISessionStore in memory, for unit tests and local experiments
 */
class InMemorySessionStore implements ISessionStore {

	/** @var array[] id => session row */
	public array $sessions = [];

	/** @var array[] sessionId => [ authorId => [ name, realName, color ] ] */
	public array $authors = [];

	/** @var array[] sessionId => [ seq => [ length, author, payload ] ] */
	public array $changes = [];

	/** @var int */
	private int $nextId = 1;

	/** @var int|null Fixed time for tests */
	public ?int $now = null;

	/** @var bool Make appendChanges() fail, for tests */
	public bool $failWrites = false;

	/** @var bool Make deleteSession() fail, for tests */
	public bool $failDeletes = false;

	/** @var bool Make updateAuthor() fail, for tests */
	public bool $failAuthorWrites = false;

	/** @var int Number of updateAuthor() calls */
	public int $updateAuthorCalls = 0;

	/** @var int Number of appendChanges() calls */
	public int $appendCalls = 0;

	/**
	 * @return int
	 */
	private function now(): int {
		return $this->now ?? time();
	}

	/**
	 * @inheritDoc
	 */
	public function findSession( string $wikiId, int $namespace, string $title ): ?array {
		foreach ( $this->sessions as $session ) {
			if ( $session['wiki'] === $wikiId && $session['ns'] === $namespace && $session['title'] === $title ) {
				return $this->publicRow( $session );
			}
		}
		return null;
	}

	/**
	 * @param array $session
	 * @return array
	 */
	private function publicRow( array $session ): array {
		return array_intersect_key(
			$session, array_flip( [ 'id', 'token', 'owner', 'node', 'leaseUntil', 'touched' ] )
		);
	}

	/**
	 * @inheritDoc
	 */
	public function createSession( string $wikiId, int $namespace, string $title, string $token, int $ownerId ): array {
		$existing = $this->findSession( $wikiId, $namespace, $title );
		if ( $existing ) {
			return $existing;
		}
		$id = $this->nextId++;
		$this->sessions[$id] = [
			'id' => $id, 'wiki' => $wikiId, 'ns' => $namespace, 'title' => $title, 'token' => $token,
			'owner' => $ownerId, 'node' => null, 'leaseUntil' => 0, 'touched' => $this->now()
		];
		$this->authors[$id] = [];
		$this->changes[$id] = [];
		return $this->publicRow( $this->sessions[$id] );
	}

	/**
	 * @inheritDoc
	 */
	public function deleteSession( int $sessionId ): void {
		if ( $this->failDeletes ) {
			throw new RuntimeException( 'Simulated delete failure' );
		}
		unset( $this->sessions[$sessionId], $this->authors[$sessionId], $this->changes[$sessionId] );
	}

	/**
	 * @inheritDoc
	 */
	public function loadAuthors( int $sessionId ): array {
		$authors = [];
		foreach ( $this->authors[$sessionId] ?? [] as $id => $a ) {
			$authors[$id] = new AuthorState( $id, $a[0], $a[1], $a[2] );
		}
		ksort( $authors );
		return $authors;
	}

	/**
	 * @inheritDoc
	 */
	public function insertAuthor( int $sessionId, AuthorState $author ): bool {
		foreach ( $this->authors[$sessionId] ?? [] as $id => $a ) {
			if ( $id === $author->id || $a[0] === $author->name ) {
				return false;
			}
		}
		$this->authors[$sessionId][$author->id] = [ $author->name, $author->realName, $author->color ];
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function updateAuthor( int $sessionId, AuthorState $author ): void {
		$this->updateAuthorCalls++;
		if ( $this->failAuthorWrites ) {
			throw new RuntimeException( 'Simulated write failure' );
		}
		if ( isset( $this->authors[$sessionId][$author->id] ) ) {
			$this->authors[$sessionId][$author->id] = [ $author->name, $author->realName, $author->color ];
		}
	}

	/**
	 * @inheritDoc
	 */
	public function loadHistory( int $sessionId, int $from = 0, ?int $until = null ): Change {
		$changes = $this->changes[$sessionId] ?? [];
		ksort( $changes );
		$history = new Change( $from );
		foreach ( $changes as $seq => $row ) {
			if ( $seq < $from || ( $until !== null && $seq >= $until ) ) {
				continue;
			}
			if ( $seq !== $history->getStart() + $history->getLength() ) {
				throw new RuntimeException( "Gap in change log at $seq" );
			}
			$history->push( PendingChange::decodePayload( $seq, $row[2] ) );
		}
		return $history;
	}

	/**
	 * @inheritDoc
	 */
	public function getHistoryLength( int $sessionId ): int {
		$length = 0;
		foreach ( $this->changes[$sessionId] ?? [] as $seq => $row ) {
			$length = max( $length, $seq + $row[0] );
		}
		return $length;
	}

	/**
	 * @inheritDoc
	 */
	public function loadContributorIds( int $sessionId ): array {
		return array_values( array_unique( array_column( $this->changes[$sessionId] ?? [], 1 ) ) );
	}

	/**
	 * @inheritDoc
	 */
	public function getChangeStartAtOrBefore( int $sessionId, int $position ): int {
		$start = 0;
		foreach ( array_keys( $this->changes[$sessionId] ?? [] ) as $seq ) {
			if ( $seq <= $position ) {
				$start = max( $start, $seq );
			}
		}
		return $start;
	}

	/**
	 * @inheritDoc
	 */
	public function appendChanges( array $changes, ?string $nodeId = null ): void {
		$this->appendCalls++;
		if ( $this->failWrites ) {
			throw new RuntimeException( 'Simulated write failure' );
		}
		if ( $nodeId !== null ) {
			$notOwned = [];
			foreach ( $changes as $change ) {
				if ( ( $this->sessions[$change->sessionId]['node'] ?? null ) !== $nodeId ) {
					$notOwned[$change->sessionId] = $change->sessionId;
				}
			}
			if ( $notOwned ) {
				throw new PermanentWriteException( 'Sessions not owned by this node', array_values( $notOwned ) );
			}
		}
		foreach ( $changes as $change ) {
			if ( isset( $this->changes[$change->sessionId][$change->seq] ) ) {
				throw new PermanentWriteException( 'Duplicate key' );
			}
		}
		foreach ( $changes as $change ) {
			$this->changes[$change->sessionId][$change->seq] = [ $change->length, $change->authorId, $change->payload ];
		}
	}

	/**
	 * @inheritDoc
	 */
	public function claimSession( int $sessionId, string $nodeId, int $leaseSeconds ): bool {
		if ( !isset( $this->sessions[$sessionId] ) ) {
			return false;
		}
		$s = &$this->sessions[$sessionId];
		if ( $s['node'] !== null && $s['node'] !== $nodeId && $s['leaseUntil'] >= $this->now() ) {
			return false;
		}
		$s['node'] = $nodeId;
		$s['leaseUntil'] = $this->now() + $leaseSeconds;
		$s['touched'] = $this->now();
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function renewLeases( string $nodeId, array $sessionIds, int $leaseSeconds ): array {
		$lost = [];
		foreach ( $sessionIds as $id ) {
			if ( ( $this->sessions[$id]['node'] ?? null ) !== $nodeId ) {
				$lost[] = $id;
				continue;
			}
			$this->sessions[$id]['leaseUntil'] = $this->now() + $leaseSeconds;
			$this->sessions[$id]['touched'] = $this->now();
		}
		return $lost;
	}

	/**
	 * @inheritDoc
	 */
	public function releaseSessions( string $nodeId, array $sessionIds = [] ): void {
		foreach ( $this->sessions as $id => $s ) {
			if ( $s['node'] === $nodeId && ( !$sessionIds || in_array( $id, $sessionIds, true ) ) ) {
				$this->sessions[$id]['node'] = null;
				$this->sessions[$id]['leaseUntil'] = 0;
			}
		}
	}

	/**
	 * @inheritDoc
	 */
	public function purgeAbandonedSessions( int $maxAgeSeconds, int $limit = 100 ): int {
		$count = 0;
		foreach ( $this->sessions as $id => $s ) {
			if ( $count < $limit && $s['touched'] < $this->now() - $maxAgeSeconds &&
				( $s['node'] === null || $s['leaseUntil'] < $this->now() )
			) {
				$this->deleteSession( $id );
				$count++;
			}
		}
		return $count;
	}
}
