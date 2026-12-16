<?php

namespace MediaWiki\Extension\CollabPads\Backend\Session;

use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Storage\ChangeWriter;
use MediaWiki\Extension\CollabPads\Backend\Storage\ISessionStore;
use MediaWiki\Extension\CollabPads\Backend\Storage\PendingChange;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Keeps the sessions this node serves in memory.
 *
 * - A session is loaded from the store when the first author joins and the
 *   node takes a lease on it, so that only one node serves a session.
 * - Accepted changes are applied in memory and written behind (ChangeWriter).
 * - Memory per session is bounded: the persisted part of the history beyond
 *   "historyMemoryLimit" transactions is dropped and read back on demand.
 * - Sessions without connected authors are unloaded after a grace period.
 *
 * Periodic work (renewLeases, unloadIdleSessions, purge) is driven by timers
 * set up in bin/server.php, so this class does not depend on the event loop.
 */
class SessionManager {

	/** @var ISessionStore */
	private ISessionStore $store;

	/** @var ChangeWriter */
	private ChangeWriter $writer;

	/** @var LoggerInterface */
	private LoggerInterface $logger;

	/** @var string */
	private string $nodeId;

	/** @var int */
	private int $leaseSeconds;

	/** @var int Transactions to keep in memory per session (at least) */
	private int $historyMemoryLimit;

	/** @var int Seconds to keep a session without connections in memory */
	private int $idleSeconds;

	/** @var callable Returns the current time as float */
	private $clock;

	/** @var SessionState[] sessionId => state */
	private array $sessions = [];

	/**
	 * @var callable[] Called with ( SessionState $state ) when this node lost a session's lease
	 *  or could not write its changes
	 */
	private array $lostListeners = [];

	/** @var array */
	private array $stats = [
		'sessionsLoaded' => 0,
		'sessionsUnloaded' => 0,
		'sessionsLost' => 0,
		'sessionsFailed' => 0,
		'historyReloads' => 0,
		'initDocDbReads' => 0,
	];

	/**
	 * @param ISessionStore $store
	 * @param ChangeWriter $writer
	 * @param LoggerInterface $logger
	 * @param array $options nodeId, leaseSeconds, historyMemoryLimit, idleSeconds, clock
	 */
	public function __construct(
		ISessionStore $store, ChangeWriter $writer, LoggerInterface $logger, array $options = []
	) {
		$this->store = $store;
		$this->writer = $writer;
		$this->logger = $logger;
		$this->nodeId = (string)( $options['nodeId'] ?? gethostname() );
		$this->leaseSeconds = (int)( $options['leaseSeconds'] ?? 30 );
		$this->historyMemoryLimit = (int)( $options['historyMemoryLimit'] ?? 5000 );
		$this->idleSeconds = (int)( $options['idleSeconds'] ?? 60 );
		$this->clock = $options['clock'] ?? static fn () => microtime( true );

		$this->writer->addPersistedListener( function ( int $sessionId, int $length ) {
			$state = $this->sessions[$sessionId] ?? null;
			if ( $state ) {
				$state->persistedLength = max( $state->persistedLength, $length );
				$this->trimHistory( $state );
			}
		} );
		$this->writer->addFailedListener( function ( int $sessionId, int $dropped ) {
			$this->onWriteFailed( $sessionId, $dropped );
		} );
	}

	/**
	 * Changes of a session could not be written and were dropped: the in-memory
	 * state is ahead of the database. Unload the session, so that its clients
	 * reconnect and are resynchronised with the stored history.
	 *
	 * @param int $sessionId
	 * @param int $dropped
	 */
	private function onWriteFailed( int $sessionId, int $dropped ): void {
		$state = $this->sessions[$sessionId] ?? null;
		if ( !$state ) {
			return;
		}
		$this->logger->error( 'Unloading session {sessionId} after {count} changes could not be written', [
			'sessionId' => $sessionId, 'count' => $dropped
		] );
		unset( $this->sessions[$sessionId] );
		$this->stats['sessionsFailed']++;
		try {
			// Only releases the lease if this node still holds it
			$this->store->releaseSessions( $this->nodeId, [ $sessionId ] );
		} catch ( Throwable $e ) {
			$this->logger->warning( 'Could not release session: {message}', [ 'message' => $e->getMessage() ] );
		}
		foreach ( $this->lostListeners as $listener ) {
			$listener( $state );
		}
	}

	/**
	 * @param callable $listener
	 */
	public function addLostListener( callable $listener ): void {
		$this->lostListeners[] = $listener;
	}

	/**
	 * @return string
	 */
	public function getNodeId(): string {
		return $this->nodeId;
	}

	/**
	 * @return float
	 */
	private function now(): float {
		return ( $this->clock )();
	}

	/**
	 * Get a session, loading or creating it
	 *
	 * @param string $wikiId
	 * @param int $namespace
	 * @param string $title
	 * @return SessionState
	 * @throws SessionUnavailableException
	 */
	public function openSession( string $wikiId, int $namespace, string $title ): SessionState {
		foreach ( $this->sessions as $state ) {
			if ( $state->wikiId === $wikiId && $state->pageNamespace === $namespace && $state->pageTitle === $title ) {
				$state->touched = $this->now();
				return $state;
			}
		}

		$row = $this->store->findSession( $wikiId, $namespace, $title );
		if ( !$row ) {
			// The first author of a session gets ID 1
			$row = $this->store->createSession( $wikiId, $namespace, $title, bin2hex( random_bytes( 16 ) ), 1 );
			$this->logger->info( 'Created session {sessionId}', [ 'sessionId' => $row['id'] ] );
		}
		$sessionId = (int)$row['id'];
		if ( isset( $this->sessions[$sessionId] ) ) {
			// Same page under another key: can not happen, but do not load twice
			return $this->sessions[$sessionId];
		}
		if ( $this->writer->hasPending( $sessionId ) ) {
			// Data of an earlier load of the session must be stored before it is read back
			$this->writer->flush();
			if ( $this->writer->hasPending( $sessionId ) ) {
				throw new SessionUnavailableException( "Session $sessionId has unwritten changes" );
			}
		}
		if ( !$this->store->claimSession( $sessionId, $this->nodeId, $this->leaseSeconds ) ) {
			throw new SessionUnavailableException( "Session $sessionId is served by another node" );
		}

		try {
			$length = $this->store->getHistoryLength( $sessionId );
			$from = 0;
			if ( $length > $this->historyMemoryLimit ) {
				$from = $this->store->getChangeStartAtOrBefore( $sessionId, $length - $this->historyMemoryLimit );
			}
			$history = History::fromChange( $this->store->loadHistory( $sessionId, $from ) );
			$state = new SessionState(
				$sessionId, $wikiId, $namespace, $title, (string)$row['token'], (int)$row['owner'], $history
			);
			$state->authors = $this->store->loadAuthors( $sessionId );
			$state->contributorIds = array_fill_keys( $this->store->loadContributorIds( $sessionId ), true );
		} catch ( Throwable $e ) {
			$this->store->releaseSessions( $this->nodeId, [ $sessionId ] );
			throw $e;
		}
		$state->touched = $this->now();
		$this->sessions[$sessionId] = $state;
		$this->stats['sessionsLoaded']++;
		$this->logger->info( 'Loaded session {sessionId} with {length} transactions ({inMemory} in memory)', [
			'sessionId' => $sessionId,
			'length' => $state->getHeadLength(),
			'inMemory' => $state->history->getLength(),
		] );
		return $state;
	}

	/**
	 * @param int $sessionId
	 * @return SessionState|null
	 */
	public function getSession( int $sessionId ): ?SessionState {
		return $this->sessions[$sessionId] ?? null;
	}

	/**
	 * @return SessionState[]
	 */
	public function getSessions(): array {
		return $this->sessions;
	}

	/**
	 * Find or create the author for a wiki user
	 *
	 * @param SessionState $state
	 * @param string $userName
	 * @param string $realName
	 * @return AuthorState
	 */
	public function joinAuthor( SessionState $state, string $userName, string $realName ): AuthorState {
		$author = $state->getAuthorByName( $userName );
		if ( !$author ) {
			for ( $attempt = 0; $attempt < 3 && !$author; $attempt++ ) {
				$candidate = new AuthorState(
					$state->getNextAuthorId(), $userName, $realName, sprintf( '%06X', random_int( 0, 0xFFFFFF ) )
				);
				if ( $this->store->insertAuthor( $state->id, $candidate ) ) {
					$state->authors[$candidate->id] = $candidate;
					$author = $candidate;
				} else {
					// Should only happen if another node wrote to this session; resync
					$state->authors = $this->store->loadAuthors( $state->id ) + $state->authors;
					$author = $state->getAuthorByName( $userName );
				}
			}
			if ( !$author ) {
				throw new SessionUnavailableException( "Could not create author in session {$state->id}" );
			}
		} elseif ( $realName !== '' && $author->realName !== $realName ) {
			$author->realName = $realName;
			$this->writer->enqueueAuthorUpdate( $state->id, $author );
		}
		$state->touched = $this->now();
		return $author;
	}

	/**
	 * Queue writing changed author data (written with the next flush)
	 *
	 * @param SessionState $state
	 * @param AuthorState $author
	 */
	public function updateAuthor( SessionState $state, AuthorState $author ): void {
		$this->writer->enqueueAuthorUpdate( $state->id, $author );
	}

	/**
	 * Record an accepted (rebased) change: queue it for writing and bound memory
	 *
	 * @param SessionState $state
	 * @param int $authorId
	 * @param Change $change As returned by Rebaser::applyChange, already in $state->history
	 */
	public function recordChange( SessionState $state, int $authorId, Change $change ): void {
		$state->touched = $this->now();
		if ( $change->getLength() === 0 ) {
			// Selection-only changes are broadcast but not stored
			return;
		}
		$state->contributorIds[$authorId] = true;
		$this->writer->enqueue( new PendingChange( $state->id, $authorId, $change ) );
	}

	/**
	 * Drop persisted history from memory beyond the configured limit, keeping
	 * what connected authors may still rebase from
	 *
	 * @param SessionState $state
	 */
	private function trimHistory( SessionState $state ): void {
		$history = $state->history;
		if ( $history->getLength() <= $this->historyMemoryLimit * 1.5 ) {
			return;
		}
		// Authors that rebase from further back get the history from the database
		$target = min( $state->getHeadLength() - $this->historyMemoryLimit, $state->persistedLength );
		if ( $target > $history->getStart() ) {
			$history->dropBefore( $target );
		}
	}

	/**
	 * Make sure history from $position on is in memory
	 *
	 * @param SessionState $state
	 * @param int $position
	 */
	public function ensureHistoryFrom( SessionState $state, int $position ): void {
		$start = $state->history->getStart();
		if ( $position >= $start ) {
			return;
		}
		// Everything before $start is persisted (only persisted history is dropped)
		$from = $this->store->getChangeStartAtOrBefore( $state->id, $position );
		$state->history->prepend( $this->store->loadHistory( $state->id, $from, $start )->truncate( $start - $from ) );
		$this->stats['historyReloads']++;
	}

	/**
	 * Full history from position 0, serialized, for initDoc
	 *
	 * @param SessionState $state
	 * @return string JSON
	 */
	public function getFullHistoryJson( SessionState $state ): string {
		$start = $state->history->getStart();
		if ( $start === 0 ) {
			return $state->history->serializeJson();
		}
		$this->stats['initDocDbReads']++;
		$full = new History( 0, 1 );
		// Read in chunks, so that only the compact form is held for all of it
		$chunk = max( 1000, $this->historyMemoryLimit );
		for ( $from = 0; $from < $start; $from = $full->getHeadLength() ) {
			$until = min( $start, $from + $chunk );
			$part = $this->store->loadHistory( $state->id, $from, $until );
			$full->push( $part->truncate( min( $part->getLength(), $start - $from ) ) );
		}
		$full->push( $state->history->toChange() );
		return $full->serializeJson();
	}

	/**
	 * Delete a session with all its data. If deleting fails, the session stays
	 * as it is (including unwritten changes).
	 *
	 * @param SessionState $state
	 * @throws Throwable If the session could not be deleted
	 */
	public function deleteSession( SessionState $state ): void {
		$this->store->deleteSession( $state->id );
		// Unwritten changes would recreate the deleted session's log
		$this->writer->discard( $state->id );
		unset( $this->sessions[$state->id] );
		$this->logger->info( 'Deleted session {sessionId}', [ 'sessionId' => $state->id ] );
	}

	/**
	 * Unload sessions without connected authors whose changes are written
	 *
	 * @param bool $all Unload all sessions (on shutdown); flushes first
	 * @return int Number of unloaded sessions
	 */
	public function unloadIdleSessions( bool $all = false ): int {
		if ( $all ) {
			$this->writer->flush();
		}
		$now = $this->now();
		$unload = [];
		foreach ( $this->sessions as $id => $state ) {
			if ( $this->writer->hasPending( $id ) ) {
				continue;
			}
			if ( $all || ( !$state->getActiveAuthors() && $now - $state->touched >= $this->idleSeconds ) ) {
				$unload[] = $id;
			}
		}
		if ( !$unload ) {
			return 0;
		}
		try {
			$this->store->releaseSessions( $this->nodeId, $unload );
		} catch ( Throwable $e ) {
			// Leases expire anyway
			$this->logger->warning( 'Could not release sessions: {message}', [ 'message' => $e->getMessage() ] );
		}
		foreach ( $unload as $id ) {
			unset( $this->sessions[$id] );
		}
		$this->stats['sessionsUnloaded'] += count( $unload );
		return count( $unload );
	}

	/**
	 * Renew the leases of all loaded sessions. Sessions whose lease was taken
	 * over by another node are dropped from memory and listeners are told, so
	 * that their connections can be closed.
	 */
	public function renewLeases(): void {
		if ( !$this->sessions ) {
			return;
		}
		try {
			$lost = $this->store->renewLeases( $this->nodeId, array_keys( $this->sessions ), $this->leaseSeconds );
		} catch ( Throwable $e ) {
			$this->logger->error( 'Could not renew leases: {message}', [ 'message' => $e->getMessage() ] );
			return;
		}
		foreach ( $lost as $id ) {
			$state = $this->sessions[$id] ?? null;
			if ( !$state ) {
				continue;
			}
			// Another node serves the session now; writes would be refused (fencing)
			$dropped = $this->writer->discard( $id );
			$log = $dropped ? 'error' : 'warning';
			$this->logger->$log( 'Lost lease on session {sessionId}, dropped {count} unwritten changes', [
				'sessionId' => $id, 'count' => $dropped
			] );
			unset( $this->sessions[$id] );
			$this->stats['sessionsLost']++;
			foreach ( $this->lostListeners as $listener ) {
				$listener( $state );
			}
		}
	}

	/**
	 * Release all leases this node may still hold from an earlier run
	 */
	public function releaseStaleLeases(): void {
		$this->store->releaseSessions( $this->nodeId );
	}

	/**
	 * @param int $maxAgeSeconds 0 disables purging
	 * @return int
	 */
	public function purgeAbandonedSessions( int $maxAgeSeconds ): int {
		if ( $maxAgeSeconds <= 0 ) {
			return 0;
		}
		$count = $this->store->purgeAbandonedSessions( $maxAgeSeconds );
		if ( $count ) {
			$this->logger->info( 'Purged {count} abandoned sessions', [ 'count' => $count ] );
		}
		return $count;
	}

	/**
	 * @return array
	 */
	public function getStats(): array {
		$transactions = 0;
		$bytes = 0;
		$authors = 0;
		foreach ( $this->sessions as $state ) {
			$transactions += $state->history->getLength();
			$bytes += $state->history->getBytes();
			$authors += count( $state->getActiveAuthors() );
		}
		return $this->stats + [
			'sessions' => count( $this->sessions ),
			'activeAuthors' => $authors,
			'transactionsInMemory' => $transactions,
			'historyBytes' => $bytes,
		];
	}
}
