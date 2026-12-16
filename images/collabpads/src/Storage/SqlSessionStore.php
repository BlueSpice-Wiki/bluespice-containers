<?php

namespace MediaWiki\Extension\CollabPads\Backend\Storage;

use MediaWiki\Extension\CollabPads\Backend\Db\ConnectionFactory;
use MediaWiki\Extension\CollabPads\Backend\Db\DbConfig;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;
use PDO;
use PDOException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * ISessionStore for MySQL/MariaDB and PostgreSQL (PDO)
 */
class SqlSessionStore implements ISessionStore {

	/** Maximum payload bytes per multi-row INSERT (keep well below max_allowed_packet) */
	private const MAX_BATCH_BYTES = 4 * 1024 * 1024;

	/** @var DbConfig */
	private DbConfig $config;

	/** @var PDO|null */
	private ?PDO $pdo;

	/** @var LoggerInterface */
	private LoggerInterface $logger;

	/** @var callable|null */
	private $clock;

	/**
	 * @param DbConfig $config
	 * @param PDO|null $pdo Existing connection, or null to connect lazily
	 * @param LoggerInterface|null $logger
	 * @param callable|null $clock Returns the current Unix time (for tests)
	 */
	public function __construct(
		DbConfig $config, ?PDO $pdo = null, ?LoggerInterface $logger = null, ?callable $clock = null
	) {
		$this->config = $config;
		$this->pdo = $pdo;
		$this->logger = $logger ?? new NullLogger();
		$this->clock = $clock;
	}

	/**
	 * @return int
	 */
	private function now(): int {
		return $this->clock ? (int)( $this->clock )() : time();
	}

	/**
	 * @param string $table
	 * @return string
	 */
	private function t( string $table ): string {
		return $this->config->table( 'collabpadsbackend_' . $table );
	}

	/**
	 * Run a database operation; reconnect and retry once if the connection was
	 * lost. Operations must be safe to repeat (transactions are rolled back).
	 *
	 * @param callable $operation Receives the PDO connection
	 * @return mixed
	 */
	private function run( callable $operation ) {
		if ( !$this->pdo ) {
			$this->pdo = ConnectionFactory::create( $this->config );
		}
		try {
			return $operation( $this->pdo );
		} catch ( PDOException $e ) {
			if ( !$this->isConnectionError( $e ) ) {
				throw $e;
			}
			$this->logger->warning( 'Database connection lost, reconnecting: {message}', [
				'message' => $e->getMessage()
			] );
			$this->pdo = null;
			$this->pdo = ConnectionFactory::create( $this->config );
			return $operation( $this->pdo );
		}
	}

	/**
	 * Run $operation in a transaction
	 *
	 * @param PDO $pdo
	 * @param callable $operation
	 * @return mixed
	 */
	private function transaction( PDO $pdo, callable $operation ) {
		$pdo->beginTransaction();
		try {
			$result = $operation( $pdo );
			$pdo->commit();
			return $result;
		} catch ( Throwable $e ) {
			try {
				if ( $pdo->inTransaction() ) {
					$pdo->rollBack();
				}
			} catch ( PDOException $rollbackError ) {
				// Connection is gone; the server rolls back
			}
			throw $e;
		}
	}

	/**
	 * @param PDOException $e
	 * @return bool
	 */
	private function isConnectionError( PDOException $e ): bool {
		$driverCode = (int)( $e->errorInfo[1] ?? 0 );
		$sqlState = (string)( $e->errorInfo[0] ?? $e->getCode() );
		// MySQL: 2006 server has gone away, 2013 lost connection; SQLSTATE class 08: connection exception
		return in_array( $driverCode, [ 2006, 2013 ], true ) || str_starts_with( $sqlState, '08' ) ||
			str_contains( $e->getMessage(), 'server closed the connection' );
	}

	/**
	 * @param array $row
	 * @return array
	 */
	private function sessionFromRow( array $row ): array {
		return [
			'id' => (int)$row['cps_id'],
			'token' => (string)$row['cps_token'],
			'owner' => (int)$row['cps_owner'],
			'node' => $row['cps_node'] === null ? null : (string)$row['cps_node'],
			'leaseUntil' => (int)$row['cps_lease_until'],
			'touched' => (int)$row['cps_touched'],
		];
	}

	/**
	 * @inheritDoc
	 */
	public function findSession( string $wikiId, int $namespace, string $title ): ?array {
		return $this->run( function ( PDO $pdo ) use ( $wikiId, $namespace, $title ) {
			$stmt = $pdo->prepare(
				'SELECT cps_id, cps_token, cps_owner, cps_node, cps_lease_until, cps_touched FROM ' .
				$this->t( 'session' ) . ' WHERE cps_wiki = ? AND cps_page_namespace = ? AND cps_page_title = ?'
			);
			$stmt->execute( [ $wikiId, $namespace, $title ] );
			$row = $stmt->fetch();
			return $row ? $this->sessionFromRow( $row ) : null;
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function createSession(
		string $wikiId, int $namespace, string $title, string $token, int $ownerId
	): array {
		try {
			$this->run( function ( PDO $pdo ) use ( $wikiId, $namespace, $title, $token, $ownerId ) {
				$now = $this->now();
				$pdo->prepare(
					'INSERT INTO ' . $this->t( 'session' ) . ' (cps_wiki, cps_page_namespace, cps_page_title, ' .
					'cps_token, cps_owner, cps_lease_until, cps_created, cps_touched) VALUES (?, ?, ?, ?, ?, 0, ?, ?)'
				)->execute( [ $wikiId, $namespace, $title, $token, $ownerId, $now, $now ] );
			} );
		} catch ( PDOException $e ) {
			// Unique key violation: created concurrently, e.g. by another node
			if ( !$this->isDuplicateKey( $e ) ) {
				throw $e;
			}
		}
		$session = $this->findSession( $wikiId, $namespace, $title );
		if ( !$session ) {
			throw new RuntimeException( 'Session could not be created' );
		}
		return $session;
	}

	/**
	 * @param PDOException $e
	 * @return bool
	 */
	private function isDuplicateKey( PDOException $e ): bool {
		$sqlState = (string)( $e->errorInfo[0] ?? $e->getCode() );
		return $sqlState === '23000' || $sqlState === '23505';
	}

	/**
	 * Whether repeating the statement will fail the same way: SQLSTATE class 22
	 * (data exception, e.g. value too long) or 23 (integrity constraint violation)
	 *
	 * @param PDOException $e
	 * @return bool
	 */
	private function isPermanentError( PDOException $e ): bool {
		$sqlState = (string)( $e->errorInfo[0] ?? $e->getCode() );
		return str_starts_with( $sqlState, '22' ) || str_starts_with( $sqlState, '23' );
	}

	/**
	 * @inheritDoc
	 */
	public function deleteSession( int $sessionId ): void {
		$this->run( function ( PDO $pdo ) use ( $sessionId ) {
			$this->transaction( $pdo, function ( PDO $pdo ) use ( $sessionId ) {
				$keys = [ 'change' => 'cpc_session', 'author' => 'cpa_session', 'session' => 'cps_id' ];
				foreach ( $keys as $table => $field ) {
					$pdo->prepare( 'DELETE FROM ' . $this->t( $table ) . " WHERE $field = ?" )
						->execute( [ $sessionId ] );
				}
			} );
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function loadAuthors( int $sessionId ): array {
		return $this->run( function ( PDO $pdo ) use ( $sessionId ) {
			$stmt = $pdo->prepare(
				'SELECT cpa_id, cpa_name, cpa_real_name, cpa_color FROM ' . $this->t( 'author' ) .
				' WHERE cpa_session = ? ORDER BY cpa_id'
			);
			$stmt->execute( [ $sessionId ] );
			$authors = [];
			foreach ( $stmt->fetchAll() as $row ) {
				$id = (int)$row['cpa_id'];
				$authors[$id] = new AuthorState(
					$id, (string)$row['cpa_name'], (string)$row['cpa_real_name'], (string)$row['cpa_color']
				);
			}
			return $authors;
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function insertAuthor( int $sessionId, AuthorState $author ): bool {
		try {
			$this->run( function ( PDO $pdo ) use ( $sessionId, $author ) {
				$pdo->prepare(
					'INSERT INTO ' . $this->t( 'author' ) .
					' (cpa_session, cpa_id, cpa_name, cpa_real_name, cpa_color, cpa_created) VALUES (?, ?, ?, ?, ?, ?)'
				)->execute( [
					$sessionId, $author->id, $author->name, $author->realName, $author->color, $this->now()
				] );
			} );
			return true;
		} catch ( PDOException $e ) {
			if ( $this->isDuplicateKey( $e ) ) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * @inheritDoc
	 */
	public function updateAuthor( int $sessionId, AuthorState $author ): void {
		try {
			$this->run( function ( PDO $pdo ) use ( $sessionId, $author ) {
				$pdo->prepare(
					'UPDATE ' . $this->t( 'author' ) .
						' SET cpa_real_name = ?, cpa_color = ? WHERE cpa_session = ? AND cpa_id = ?'
				)->execute( [ $author->realName, $author->color, $sessionId, $author->id ] );
			} );
		} catch ( PDOException $e ) {
			if ( $this->isPermanentError( $e ) ) {
				throw new PermanentWriteException( $e->getMessage(), [ $sessionId ], $e );
			}
			throw $e;
		}
	}

	/**
	 * @inheritDoc
	 */
	public function loadHistory( int $sessionId, int $from = 0, ?int $until = null ): Change {
		return $this->run( function ( PDO $pdo ) use ( $sessionId, $from, $until ) {
			$sql = 'SELECT cpc_seq, cpc_payload FROM ' . $this->t( 'change' ) .
				' WHERE cpc_session = ? AND cpc_seq >= ?';
			$params = [ $sessionId, $from ];
			if ( $until !== null ) {
				$sql .= ' AND cpc_seq < ?';
				$params[] = $until;
			}
			$stmt = $pdo->prepare( $sql . ' ORDER BY cpc_seq' );
			$stmt->execute( $params );
			$history = new Change( $from );
			foreach ( $stmt as $row ) {
				$seq = (int)$row['cpc_seq'];
				// PostgreSQL returns bytea columns as streams
				// phpcs:ignore MediaWiki.Usage.ForbiddenFunctions.is_resource
				$payload = is_resource( $row['cpc_payload'] ) ?
					stream_get_contents( $row['cpc_payload'] ) : (string)$row['cpc_payload'];
				if ( $seq !== $history->getStart() + $history->getLength() ) {
					throw new RuntimeException(
						"Gap in change log of session $sessionId: expected " .
						( $history->getStart() + $history->getLength() ) . ", found $seq"
					);
				}
				$history->push( PendingChange::decodePayload( $seq, $payload ) );
			}
			return $history;
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function getHistoryLength( int $sessionId ): int {
		return $this->run( function ( PDO $pdo ) use ( $sessionId ) {
			$stmt = $pdo->prepare(
				'SELECT MAX(cpc_seq + cpc_length) FROM ' . $this->t( 'change' ) . ' WHERE cpc_session = ?'
			);
			$stmt->execute( [ $sessionId ] );
			return (int)$stmt->fetchColumn();
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function loadContributorIds( int $sessionId ): array {
		return $this->run( function ( PDO $pdo ) use ( $sessionId ) {
			// Every change row holds the transactions of one author
			$stmt = $pdo->prepare(
				'SELECT DISTINCT cpc_author FROM ' . $this->t( 'change' ) . ' WHERE cpc_session = ?'
			);
			$stmt->execute( [ $sessionId ] );
			return array_map( 'intval', $stmt->fetchAll( PDO::FETCH_COLUMN ) );
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function getChangeStartAtOrBefore( int $sessionId, int $position ): int {
		return $this->run( function ( PDO $pdo ) use ( $sessionId, $position ) {
			$stmt = $pdo->prepare(
				'SELECT MAX(cpc_seq) FROM ' . $this->t( 'change' ) . ' WHERE cpc_session = ? AND cpc_seq <= ?'
			);
			$stmt->execute( [ $sessionId, $position ] );
			return (int)$stmt->fetchColumn();
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function appendChanges( array $changes, ?string $nodeId = null ): void {
		if ( !$changes ) {
			return;
		}
		// Split into statements of bounded size
		$batches = [];
		$batch = [];
		$bytes = 0;
		foreach ( $changes as $change ) {
			if ( $batch && $bytes + strlen( $change->payload ) > self::MAX_BATCH_BYTES ) {
				$batches[] = $batch;
				$batch = [];
				$bytes = 0;
			}
			$batch[] = $change;
			$bytes += strlen( $change->payload );
		}
		$batches[] = $batch;

		try {
			$this->run( function ( PDO $pdo ) use ( $batches, $changes, $nodeId ) {
				$this->transaction( $pdo, function ( PDO $pdo ) use ( $batches, $changes, $nodeId ) {
					if ( $nodeId !== null ) {
						$this->assertOwned( $pdo, $changes, $nodeId );
					}
					foreach ( $batches as $batch ) {
						$this->insertChanges( $pdo, $batch );
					}
				} );
			} );
		} catch ( PDOException $e ) {
			// A retry after a lost connection may find the batch committed already
			if ( $this->isDuplicateKey( $e ) && $this->changesExist( $changes ) ) {
				$this->logger->warning( 'Change batch was already written' );
				return;
			}
			if ( $this->isPermanentError( $e ) ) {
				throw new PermanentWriteException( $e->getMessage(), [], $e );
			}
			throw $e;
		}
	}

	/**
	 * Lock the session rows and make sure this node holds them, so that a node
	 * that lost a lease can not write into a session another node serves now.
	 * The lock keeps other nodes from claiming the sessions until commit.
	 *
	 * @param PDO $pdo
	 * @param PendingChange[] $changes
	 * @param string $nodeId
	 * @throws PermanentWriteException
	 */
	private function assertOwned( PDO $pdo, array $changes, string $nodeId ): void {
		$sessionIds = [];
		foreach ( $changes as $change ) {
			$sessionIds[$change->sessionId] = $change->sessionId;
		}
		$sessionIds = array_values( $sessionIds );
		$in = implode( ', ', array_fill( 0, count( $sessionIds ), '?' ) );
		$stmt = $pdo->prepare(
			'SELECT cps_id FROM ' . $this->t( 'session' ) . " WHERE cps_node = ? AND cps_id IN ($in) FOR UPDATE"
		);
		$stmt->execute( array_merge( [ $nodeId ], $sessionIds ) );
		$owned = array_map( 'intval', $stmt->fetchAll( PDO::FETCH_COLUMN ) );
		$notOwned = array_values( array_diff( $sessionIds, $owned ) );
		if ( $notOwned ) {
			throw new PermanentWriteException(
				'Sessions ' . implode( ', ', $notOwned ) . " are not held by node $nodeId", $notOwned
			);
		}
	}

	/**
	 * @param PDO $pdo
	 * @param PendingChange[] $batch
	 */
	private function insertChanges( PDO $pdo, array $batch ): void {
		$placeholders = implode( ', ', array_fill( 0, count( $batch ), '(?, ?, ?, ?, ?, ?)' ) );
		$stmt = $pdo->prepare(
			'INSERT INTO ' . $this->t( 'change' ) .
			' (cpc_session, cpc_seq, cpc_length, cpc_author, cpc_payload, cpc_created) VALUES ' . $placeholders
		);
		$i = 1;
		foreach ( $batch as $change ) {
			$stmt->bindValue( $i++, $change->sessionId, PDO::PARAM_INT );
			$stmt->bindValue( $i++, $change->seq, PDO::PARAM_INT );
			$stmt->bindValue( $i++, $change->length, PDO::PARAM_INT );
			$stmt->bindValue( $i++, $change->authorId, PDO::PARAM_INT );
			$stmt->bindValue( $i++, $change->payload, PDO::PARAM_STR );
			$stmt->bindValue( $i++, $change->created, PDO::PARAM_INT );
		}
		$stmt->execute();
	}

	/**
	 * @param PendingChange[] $changes
	 * @return bool Whether all changes are stored with the same author and length
	 */
	private function changesExist( array $changes ): bool {
		return $this->run( function ( PDO $pdo ) use ( $changes ) {
			$stmt = $pdo->prepare(
				'SELECT cpc_length, cpc_author FROM ' . $this->t( 'change' ) . ' WHERE cpc_session = ? AND cpc_seq = ?'
			);
			foreach ( $changes as $change ) {
				$stmt->execute( [ $change->sessionId, $change->seq ] );
				$row = $stmt->fetch();
				$stmt->closeCursor();
				if (
					!$row ||
					(int)$row['cpc_length'] !== $change->length ||
					(int)$row['cpc_author'] !== $change->authorId
				) {
					return false;
				}
			}
			return true;
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function claimSession( int $sessionId, string $nodeId, int $leaseSeconds ): bool {
		return $this->run( function ( PDO $pdo ) use ( $sessionId, $nodeId, $leaseSeconds ) {
			$now = $this->now();
			$stmt = $pdo->prepare(
				'UPDATE ' . $this->t( 'session' ) . ' SET cps_node = ?, cps_lease_until = ?, cps_touched = ?' .
				' WHERE cps_id = ? AND (cps_node IS NULL OR cps_node = ? OR cps_lease_until < ?)'
			);
			$stmt->execute( [ $nodeId, $now + $leaseSeconds, $now, $sessionId, $nodeId, $now ] );
			return $stmt->rowCount() === 1;
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function renewLeases( string $nodeId, array $sessionIds, int $leaseSeconds ): array {
		if ( !$sessionIds ) {
			return [];
		}
		$sessionIds = array_values( array_map( 'intval', $sessionIds ) );
		return $this->run( function ( PDO $pdo ) use ( $nodeId, $sessionIds, $leaseSeconds ) {
			$now = $this->now();
			$in = implode( ', ', array_fill( 0, count( $sessionIds ), '?' ) );
			$stmt = $pdo->prepare(
				'UPDATE ' . $this->t( 'session' ) . ' SET cps_lease_until = ?, cps_touched = ?' .
				" WHERE cps_node = ? AND cps_id IN ($in)"
			);
			$stmt->execute( array_merge( [ $now + $leaseSeconds, $now, $nodeId ], $sessionIds ) );
			if ( $stmt->rowCount() === count( $sessionIds ) ) {
				return [];
			}
			$stmt = $pdo->prepare(
				'SELECT cps_id FROM ' . $this->t( 'session' ) . " WHERE cps_node = ? AND cps_id IN ($in)"
			);
			$stmt->execute( array_merge( [ $nodeId ], $sessionIds ) );
			$owned = array_map( 'intval', $stmt->fetchAll( PDO::FETCH_COLUMN ) );
			return array_values( array_diff( $sessionIds, $owned ) );
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function releaseSessions( string $nodeId, array $sessionIds = [] ): void {
		$this->run( function ( PDO $pdo ) use ( $nodeId, $sessionIds ) {
			$sql = 'UPDATE ' . $this->t( 'session' ) . ' SET cps_node = NULL, cps_lease_until = 0 WHERE cps_node = ?';
			$params = [ $nodeId ];
			if ( $sessionIds ) {
				$sql .= ' AND cps_id IN (' . implode( ', ', array_fill( 0, count( $sessionIds ), '?' ) ) . ')';
				$params = array_merge( $params, array_values( array_map( 'intval', $sessionIds ) ) );
			}
			$pdo->prepare( $sql )->execute( $params );
		} );
	}

	/**
	 * @inheritDoc
	 */
	public function purgeAbandonedSessions( int $maxAgeSeconds, int $limit = 100 ): int {
		$ids = $this->run( function ( PDO $pdo ) use ( $maxAgeSeconds, $limit ) {
			$now = $this->now();
			$stmt = $pdo->prepare(
				'SELECT cps_id FROM ' . $this->t( 'session' ) .
				' WHERE cps_touched < ? AND (cps_node IS NULL OR cps_lease_until < ?) ORDER BY cps_touched LIMIT ' .
				(int)$limit
			);
			$stmt->execute( [ $now - $maxAgeSeconds, $now ] );
			return array_map( 'intval', $stmt->fetchAll( PDO::FETCH_COLUMN ) );
		} );
		foreach ( $ids as $id ) {
			$this->deleteSession( $id );
		}
		return count( $ids );
	}
}
