<?php

namespace MediaWiki\Extension\CollabPads\Backend\Storage;

use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;

/**
 * Durable storage of the backend: sessions, authors and the append-only
 * change log. Live state (connections, rebase state) is kept in memory.
 */
interface ISessionStore {

	/**
	 * @param string $wikiId
	 * @param int $namespace
	 * @param string $title
	 * @return array|null Row with keys id, token, owner, node, leaseUntil, touched
	 */
	public function findSession( string $wikiId, int $namespace, string $title ): ?array;

	/**
	 * Create a session; if it was created concurrently, return the existing one
	 *
	 * @param string $wikiId
	 * @param int $namespace
	 * @param string $title
	 * @param string $token
	 * @param int $ownerId
	 * @return array Row as findSession() returns it
	 */
	public function createSession( string $wikiId, int $namespace, string $title, string $token, int $ownerId ): array;

	/**
	 * Delete a session with its authors and changes
	 *
	 * @param int $sessionId
	 */
	public function deleteSession( int $sessionId ): void;

	/**
	 * @param int $sessionId
	 * @return AuthorState[] authorId => author
	 */
	public function loadAuthors( int $sessionId ): array;

	/**
	 * @param int $sessionId
	 * @param AuthorState $author
	 * @return bool False if an author with that ID or name exists already
	 */
	public function insertAuthor( int $sessionId, AuthorState $author ): bool;

	/**
	 * @param int $sessionId
	 * @param AuthorState $author
	 * @throws PermanentWriteException If retrying can not succeed (invalid data)
	 */
	public function updateAuthor( int $sessionId, AuthorState $author ): void;

	/**
	 * Load confirmed history
	 *
	 * @param int $sessionId
	 * @param int $from First history position to load (must be the start of a stored change)
	 * @param int|null $until Load changes starting before this position only
	 * @return Change Starting at $from
	 */
	public function loadHistory( int $sessionId, int $from = 0, ?int $until = null ): Change;

	/**
	 * @param int $sessionId
	 * @return int Total length of the stored history
	 */
	public function getHistoryLength( int $sessionId ): int;

	/**
	 * @param int $sessionId
	 * @return int[] IDs of the authors who have stored changes in the session
	 */
	public function loadContributorIds( int $sessionId ): array;

	/**
	 * Find the start of the stored change that contains history position $position
	 *
	 * @param int $sessionId
	 * @param int $position
	 * @return int
	 */
	public function getChangeStartAtOrBefore( int $sessionId, int $position ): int;

	/**
	 * Append changes to the log in one transaction
	 *
	 * @param PendingChange[] $changes
	 * @param string|null $nodeId If given, write only if this node holds all sessions (fencing)
	 * @throws PermanentWriteException If retrying can not succeed (conflicting or invalid
	 *  data, session owned by another node)
	 */
	public function appendChanges( array $changes, ?string $nodeId = null ): void;

	/**
	 * Take or renew ownership of a session for this node
	 *
	 * @param int $sessionId
	 * @param string $nodeId
	 * @param int $leaseSeconds
	 * @return bool False if another node holds an unexpired lease
	 */
	public function claimSession( int $sessionId, string $nodeId, int $leaseSeconds ): bool;

	/**
	 * Renew the leases of all given sessions of this node and update their
	 * "touched" time
	 *
	 * @param string $nodeId
	 * @param int[] $sessionIds
	 * @param int $leaseSeconds
	 * @return int[] Session IDs this node does not own any more
	 */
	public function renewLeases( string $nodeId, array $sessionIds, int $leaseSeconds ): array;

	/**
	 * @param string $nodeId
	 * @param int[] $sessionIds Empty for all sessions of the node
	 */
	public function releaseSessions( string $nodeId, array $sessionIds = [] ): void;

	/**
	 * Delete sessions that were not touched for $maxAgeSeconds and are not owned
	 *
	 * @param int $maxAgeSeconds
	 * @param int $limit
	 * @return int Number of deleted sessions
	 */
	public function purgeAbandonedSessions( int $maxAgeSeconds, int $limit = 100 ): int;
}
