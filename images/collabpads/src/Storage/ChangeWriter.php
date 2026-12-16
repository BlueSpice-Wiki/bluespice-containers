<?php

namespace MediaWiki\Extension\CollabPads\Backend\Storage;

use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Write-behind buffer for the change log.
 *
 * Accepted changes are broadcast from memory immediately and queued here;
 * flush() writes all queued changes in one transaction. It is called by a
 * periodic timer (default every 100 ms), so the event loop blocks on the
 * database at most once per interval, independent of the number of changes.
 *
 * If a flush fails, the changes stay queued and are retried with the next
 * flush. A crash loses at most the changes of one interval (plus the retry
 * backlog); clients that are ahead of the stored history are resynchronised
 * on reconnect (see ADR 002).
 *
 * If the changes of a session can never be written (PermanentWriteException,
 * e.g. conflicting rows, invalid data or the session's lease is held by
 * another node), they are dropped and failure listeners are told, so that the
 * session can be unloaded and its clients resynchronised.
 *
 * Author updates (colour, real name) are written behind as well, so that
 * no database access happens while handling a client message.
 */
class ChangeWriter {

	/** @var ISessionStore */
	private ISessionStore $store;

	/** @var LoggerInterface */
	private LoggerInterface $logger;

	/** @var string|null Node whose lease writes are fenced with, null for no fencing */
	private ?string $nodeId;

	/** @var PendingChange[] */
	private array $queue = [];

	/** @var array "sessionId:authorId" => [ int $sessionId, AuthorState $author ] */
	private array $authorUpdates = [];

	/** @var array Statistics for the health endpoint */
	private array $stats = [
		'flushes' => 0,
		'failedFlushes' => 0,
		'changesWritten' => 0,
		'changesDropped' => 0,
		'authorUpdatesWritten' => 0,
		'authorUpdatesDropped' => 0,
		'bytesWritten' => 0,
		'lastFlushMs' => 0.0,
		'maxFlushMs' => 0.0,
		'totalFlushMs' => 0.0,
	];

	/** @var callable[] Called with ( int $sessionId, int $persistedLength ) after a successful flush */
	private array $onPersisted = [];

	/**
	 * @var callable[] Called with ( int $sessionId, int $droppedChanges, Throwable $error ) after
	 *  changes of a session were dropped because they can not be written
	 */
	private array $onFailed = [];

	/**
	 * @param ISessionStore $store
	 * @param LoggerInterface $logger
	 * @param string|null $nodeId Only write changes of sessions this node holds the lease for
	 */
	public function __construct( ISessionStore $store, LoggerInterface $logger, ?string $nodeId = null ) {
		$this->store = $store;
		$this->logger = $logger;
		$this->nodeId = $nodeId;
	}

	/**
	 * @param callable $callback
	 */
	public function addPersistedListener( callable $callback ): void {
		$this->onPersisted[] = $callback;
	}

	/**
	 * @param callable $callback
	 */
	public function addFailedListener( callable $callback ): void {
		$this->onFailed[] = $callback;
	}

	/**
	 * @param PendingChange $change
	 */
	public function enqueue( PendingChange $change ): void {
		$this->queue[] = $change;
	}

	/**
	 * Queue writing the current data of an author. Repeated updates of the
	 * same author before a flush are written once.
	 *
	 * @param int $sessionId
	 * @param AuthorState $author
	 */
	public function enqueueAuthorUpdate( int $sessionId, AuthorState $author ): void {
		$this->authorUpdates["$sessionId:{$author->id}"] = [ $sessionId, $author ];
	}

	/**
	 * @return int
	 */
	public function getQueueLength(): int {
		return count( $this->queue );
	}

	/**
	 * @param int $sessionId
	 * @return bool Whether changes or author updates of the session are not written yet
	 */
	public function hasPending( int $sessionId ): bool {
		foreach ( $this->queue as $change ) {
			if ( $change->sessionId === $sessionId ) {
				return true;
			}
		}
		foreach ( $this->authorUpdates as [ $id ] ) {
			if ( $id === $sessionId ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Drop queued changes and author updates of a session
	 *
	 * @param int $sessionId
	 * @return int Number of dropped changes
	 */
	public function discard( int $sessionId ): int {
		$count = count( $this->queue );
		$this->queue = array_values( array_filter(
			$this->queue,
			static fn ( PendingChange $c ) => $c->sessionId !== $sessionId
		) );
		$this->authorUpdates = array_filter(
			$this->authorUpdates,
			static fn ( array $update ) => $update[0] !== $sessionId
		);
		return $count - count( $this->queue );
	}

	/**
	 * Write all queued changes, then queued author updates
	 *
	 * All changes are written in one transaction. If that fails and changes of
	 * several sessions are queued, each session is written on its own, so that
	 * one bad session does not hold back the others. Changes that fail with a
	 * PermanentWriteException are dropped; others stay queued.
	 *
	 * @return bool False if some changes or author updates could not be written
	 */
	public function flush(): bool {
		$failures = [];
		$ok = $this->flushChanges( $failures );
		$ok = $this->flushAuthorUpdates() && $ok;
		// Listeners are called when the queue is consistent again
		foreach ( $failures as $sessionId => [ $count, $error ] ) {
			foreach ( $this->onFailed as $callback ) {
				$callback( $sessionId, $count, $error );
			}
		}
		return $ok && !$failures;
	}

	/**
	 * @param array &$failures Receives sessionId => [ int $droppedChanges, Throwable $error ]
	 * @return bool
	 */
	private function flushChanges( array &$failures ): bool {
		if ( !$this->queue ) {
			return true;
		}
		$batch = $this->queue;
		$this->queue = [];
		$error = $this->write( $batch );
		if ( !$error ) {
			return true;
		}
		$bySession = [];
		foreach ( $batch as $change ) {
			$bySession[$change->sessionId][] = $change;
		}
		$errors = [];
		if ( count( $bySession ) > 1 ) {
			foreach ( $bySession as $sessionId => $changes ) {
				$errors[$sessionId] = $this->write( $changes );
			}
		} else {
			$errors[array_key_first( $bySession )] = $error;
		}
		$failed = [];
		foreach ( $errors as $sessionId => $sessionError ) {
			if ( !$sessionError ) {
				continue;
			}
			if ( $sessionError instanceof PermanentWriteException ) {
				$count = count( $bySession[$sessionId] );
				$this->stats['changesDropped'] += $count;
				$this->logger->error(
					'Dropping {count} changes of session {sessionId} that can not be written: {message}',
					[ 'count' => $count, 'sessionId' => $sessionId, 'message' => $sessionError->getMessage() ]
				);
				$failures[$sessionId] = [ $count, $sessionError ];
			} else {
				array_push( $failed, ...$bySession[$sessionId] );
			}
		}
		// Keep the order: failed changes first, then whatever was queued meanwhile
		$this->queue = array_merge( $failed, $this->queue );
		foreach ( array_keys( $failures ) as $sessionId ) {
			// Later changes of the session would leave a gap in the log
			$failures[$sessionId][0] += $this->discard( $sessionId );
		}
		return !$failed;
	}

	/**
	 * @return bool
	 */
	private function flushAuthorUpdates(): bool {
		foreach ( $this->authorUpdates as $key => [ $sessionId, $author ] ) {
			try {
				$this->store->updateAuthor( $sessionId, $author );
				$this->stats['authorUpdatesWritten']++;
			} catch ( PermanentWriteException $e ) {
				$this->stats['authorUpdatesDropped']++;
				$this->logger->error( 'Dropping update of author {authorId} in session {sessionId}: {message}', [
					'authorId' => $author->id, 'sessionId' => $sessionId, 'message' => $e->getMessage()
				] );
			} catch ( Throwable $e ) {
				$this->logger->error( 'Writing author updates failed, will retry: {message}', [
					'message' => $e->getMessage()
				] );
				return false;
			}
			unset( $this->authorUpdates[$key] );
		}
		return true;
	}

	/**
	 * @param PendingChange[] $batch
	 * @return Throwable|null Null on success
	 */
	private function write( array $batch ): ?Throwable {
		$started = hrtime( true );
		try {
			$this->store->appendChanges( $batch, $this->nodeId );
		} catch ( Throwable $e ) {
			$this->stats['failedFlushes']++;
			if ( !$e instanceof PermanentWriteException ) {
				$this->logger->error( 'Writing {count} changes failed, will retry: {message}', [
					'count' => count( $batch ),
					'message' => $e->getMessage()
				] );
			}
			return $e;
		}
		$ms = ( hrtime( true ) - $started ) / 1e6;
		$this->stats['flushes']++;
		$this->stats['changesWritten'] += count( $batch );
		$this->stats['lastFlushMs'] = round( $ms, 3 );
		$this->stats['maxFlushMs'] = round( max( $this->stats['maxFlushMs'], $ms ), 3 );
		$this->stats['totalFlushMs'] += $ms;
		$persisted = [];
		foreach ( $batch as $change ) {
			$this->stats['bytesWritten'] += strlen( $change->payload );
			$persisted[$change->sessionId] = max( $persisted[$change->sessionId] ?? 0, $change->seq + $change->length );
		}
		foreach ( $persisted as $sessionId => $length ) {
			foreach ( $this->onPersisted as $callback ) {
				$callback( $sessionId, $length );
			}
		}
		return null;
	}

	/**
	 * @return array
	 */
	public function getStats(): array {
		return $this->stats + [
			'queued' => count( $this->queue ),
			'queuedAuthorUpdates' => count( $this->authorUpdates ),
		];
	}
}
