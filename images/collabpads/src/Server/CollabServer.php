<?php

namespace MediaWiki\Extension\CollabPads\Backend\Server;

use Exception;
use MediaWiki\Extension\CollabPads\Backend\Acl\AclResult;
use MediaWiki\Extension\CollabPads\Backend\Acl\HttpAclClient;
use MediaWiki\Extension\CollabPads\Backend\Acl\IAclClient;
use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Rebaser;
use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;
use MediaWiki\Extension\CollabPads\Backend\Session\HistoryUnavailableException;
use MediaWiki\Extension\CollabPads\Backend\Session\SessionManager;
use MediaWiki\Extension\CollabPads\Backend\Session\SessionState;
use MediaWiki\Extension\CollabPads\Backend\Session\SessionUnavailableException;
use Psr\Log\LoggerInterface;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;
use Throwable;

/**
 * The WebSocket application: speaks the socket.io v2 protocol that
 * ve.dm.SurfaceSynchronizer uses and serves sessions from memory.
 *
 * Client → server events: changeAuthor, submitChange, saveRevision,
 * deleteSession, logEvent. Server → client events: registered, initDoc,
 * newChange, authorChange, authorDisconnect, alreadyLoggedIn, saveRevision,
 * deleteSession.
 */
class CollabServer implements MessageComponentInterface {

	/** @var SessionManager */
	private SessionManager $sessions;

	/** @var IAclClient */
	private IAclClient $acl;

	/** @var Rebaser */
	private Rebaser $rebaser;

	/** @var LoggerInterface */
	private LoggerInterface $logger;

	/** @var string */
	private string $serverId;

	/** @var int ms */
	private int $pingInterval;

	/** @var int ms */
	private int $pingTimeout;

	/** @var callable */
	private $clock;

	/** @var ConnectionContext[] connection id => context */
	private array $connections = [];

	/** @var ConnectionContext[][] session id => connection id => context, joined connections only */
	private array $bySession = [];

	/** @var int */
	private int $nextConnectionId = 1;

	/** @var bool */
	private bool $shuttingDown = false;

	/** @var array */
	private array $stats = [
		'connectionsOpened' => 0,
		'connectionsRejected' => 0,
		'connectionsTimedOut' => 0,
		'changesSubmitted' => 0,
		'changesAccepted' => 0,
		'changesRejected' => 0,
		'changeErrors' => 0,
		'messagesSent' => 0,
		'bytesSent' => 0,
		'messagesReceived' => 0,
		'bytesReceived' => 0,
		'rebaseMsTotal' => 0.0,
		'rebaseMsMax' => 0.0,
		'joinMsTotal' => 0.0,
		'joinMsMax' => 0.0,
		'joins' => 0,
		'loopLagMsMax' => 0.0,
		'loopLagOver50Ms' => 0,
		'loopLagOver250Ms' => 0,
	];

	/**
	 * @param SessionManager $sessions
	 * @param IAclClient $acl
	 * @param Rebaser $rebaser
	 * @param LoggerInterface $logger
	 * @param array $options serverId, pingInterval, pingTimeout (ms), clock
	 */
	public function __construct(
		SessionManager $sessions, IAclClient $acl, Rebaser $rebaser, LoggerInterface $logger, array $options = []
	) {
		$this->sessions = $sessions;
		$this->acl = $acl;
		$this->rebaser = $rebaser;
		$this->logger = $logger;
		$this->serverId = (string)( $options['serverId'] ?? 'mediawiki-collabpads-backend' );
		$this->pingInterval = (int)( $options['pingInterval'] ?? 25000 );
		$this->pingTimeout = (int)( $options['pingTimeout'] ?? 5000 );
		$this->clock = $options['clock'] ?? static fn () => microtime( true );

		$this->sessions->addLostListener( function ( SessionState $state ) {
			// Another node serves this session now, or its changes could not be written.
			// Clients reconnect and get routed to the owner or resynchronised.
			foreach ( $this->getSessionConnections( $state->id ) as $ctx ) {
				$this->closeConnection( $ctx );
			}
		} );
	}

	/**
	 * @return float
	 */
	private function now(): float {
		return ( $this->clock )();
	}

	/**
	 * @param ConnectionInterface $conn
	 * @return ConnectionContext|null
	 */
	private function getContext( ConnectionInterface $conn ): ?ConnectionContext {
		$id = $conn->collabConnectionId ?? null;
		return $id === null ? null : ( $this->connections[$id] ?? null );
	}

	/**
	 * @inheritDoc
	 */
	public function onOpen( ConnectionInterface $conn ) {
		$id = $this->nextConnectionId++;
		$conn->collabConnectionId = $id;
		$ctx = new ConnectionContext( $conn, $id, $this->now() );
		$this->connections[$id] = $ctx;
		$this->stats['connectionsOpened']++;

		if ( $this->shuttingDown ) {
			$this->closeConnection( $ctx );
			return;
		}

		$query = [];
		$request = $conn->httpRequest ?? null;
		if ( $request ) {
			parse_str( $request->getUri()->getQuery(), $query );
		}
		$ctx->query = $query;
		// engine.io handshake right away, so that heartbeats work while the ACL check runs
		$this->send( $ctx, Protocol::open( bin2hex( random_bytes( 10 ) ), $this->pingInterval, $this->pingTimeout ) );

		$docName = is_string( $query['docName'] ?? null ) ? $query['docName'] : '';
		$parts = explode( '|', $docName, 3 );
		if ( count( $parts ) !== 3 ) {
			$this->reject( $ctx, 'Malformed document name' );
			return;
		}
		[ $scriptPath, $accessToken, $pageName ] = $parts;
		if ( !HttpAclClient::isValidScriptPath( $scriptPath ) ) {
			$this->reject( $ctx, 'Invalid script path in document name' );
			return;
		}
		if ( $accessToken === '' || strlen( $accessToken ) > 128 || !ctype_xdigit( $accessToken ) ) {
			$this->reject( $ctx, 'Invalid access token in document name' );
			return;
		}
		if ( $pageName === '' || strlen( $pageName ) > 1024 ) {
			$this->reject( $ctx, 'Invalid page name in document name' );
			return;
		}

		$this->acl->check( $scriptPath, $accessToken, $pageName )->then(
			function ( AclResult $result ) use ( $ctx, $scriptPath ) {
				if ( $ctx->state !== ConnectionContext::STATE_AUTHENTICATING ) {
					// Closed meanwhile
					return;
				}
				if ( !$result->access ) {
					$this->reject( $ctx, 'Access denied: ' . $result->reason );
					return;
				}
				try {
					$this->join( $ctx, $scriptPath, $result );
				} catch ( SessionUnavailableException $e ) {
					$this->reject( $ctx, $e->getMessage() );
				} catch ( Throwable $e ) {
					$this->logger->error(
						'Join failed: {message}', [ 'message' => $e->getMessage(), 'exception' => $e ]
					);
					$this->reject( $ctx, 'Internal error' );
				}
			}
		);
	}

	/**
	 * @param ConnectionContext $ctx
	 * @param string $reason
	 */
	private function reject( ConnectionContext $ctx, string $reason ): void {
		$this->stats['connectionsRejected']++;
		$this->logger->warning( 'Connection {id} rejected: {reason}', [ 'id' => $ctx->id, 'reason' => $reason ] );
		$this->closeConnection( $ctx );
	}

	/**
	 * @param ConnectionContext $ctx
	 * @param string $wikiId
	 * @param AclResult $acl
	 */
	private function join( ConnectionContext $ctx, string $wikiId, AclResult $acl ): void {
		$started = hrtime( true );
		$state = $this->sessions->openSession( $wikiId, $acl->pageNamespace, $acl->pageTitle );
		$author = $this->sessions->joinAuthor( $state, $acl->userName, $acl->realName );

		if ( $author->isActive() ) {
			$requestedAuthor = (int)( $ctx->query['authorId'] ?? 0 );
			$token = is_string( $ctx->query['token'] ?? null ) ? $ctx->query['token'] : '';
			if ( $requestedAuthor === $author->id && $token !== '' &&
				hash_equals( $author->reconnectToken, $token )
			) {
				// Same client reconnecting while its old connection is not closed yet
				$this->logger->info( 'Author {authorId} in session {sessionId} takes over its connection', [
					'authorId' => $author->id, 'sessionId' => $state->id
				] );
				foreach ( $this->getSessionConnections( $state->id ) as $old ) {
					if ( $old->authorId === $author->id ) {
						$this->detach( $old, false );
						$this->closeConnection( $old );
					}
				}
			}
		}

		if ( $author->isActive() ) {
			// The user has this session open in another tab or browser. One author can only
			// have one rebase state, so this connection is refused; the client tells the user.
			$ctx->state = ConnectionContext::STATE_REFUSED;
			$this->send( $ctx, Protocol::connect() );
			$this->send( $ctx, Protocol::event( 'alreadyLoggedIn' ) );
			$this->logger->info( 'Author {authorId} is already connected to session {sessionId}', [
				'authorId' => $author->id, 'sessionId' => $state->id
			] );
			return;
		}
		// The author's previous rebase state belongs to a client that is gone
		$author->clearRebaseState();
		$author->connections++;
		$ctx->state = ConnectionContext::STATE_JOINED;
		$ctx->sessionId = $state->id;
		$ctx->authorId = $author->id;
		$this->bySession[$state->id][$ctx->id] = $ctx;

		$this->send( $ctx, Protocol::connect() );
		$this->send( $ctx, Protocol::eventData( 'registered', [
			'serverId' => $this->serverId,
			'authorId' => $author->id,
			'token' => $author->reconnectToken,
		] ) );
		$this->send( $ctx, $this->buildInitDoc( $state ) );

		$ms = ( hrtime( true ) - $started ) / 1e6;
		$this->stats['joins']++;
		$this->stats['joinMsTotal'] += $ms;
		$this->stats['joinMsMax'] = max( $this->stats['joinMsMax'], $ms );
		$this->logger->info( 'Author {authorId} joined session {sessionId} on connection {id} ({ms} ms)', [
			'authorId' => $author->id, 'sessionId' => $state->id, 'id' => $ctx->id, 'ms' => round( $ms, 1 )
		] );
	}

	/**
	 * @param SessionState $state
	 * @return string
	 */
	private function buildInitDoc( SessionState $state ): string {
		$authors = [];
		foreach ( $state->authors as $id => $author ) {
			$authors[$id] = $author->getPublicData();
		}
		// Names of everyone who changed the document, including authors who left;
		// credited as revision participants on save
		$contributors = [];
		foreach ( array_keys( $state->contributorIds ) as $id ) {
			if ( isset( $state->authors[$id] ) ) {
				$contributors[] = $state->authors[$id]->name;
			}
		}
		// The history is assembled from JSON strings, without deserializing it
		return Protocol::event( 'initDoc', '{"history":' . $this->sessions->getFullHistoryJson( $state ) .
			',"authors":' . JsonCodec::encode( $authors ?: (object)[] ) .
			',"contributors":' . JsonCodec::encode( $contributors ) . '}' );
	}

	/**
	 * @inheritDoc
	 */
	public function onMessage( ConnectionInterface $from, $msg ) {
		$ctx = $this->getContext( $from );
		if ( !$ctx || $ctx->state === ConnectionContext::STATE_CLOSED ) {
			return;
		}
		$msg = (string)$msg;
		$ctx->lastSeen = $this->now();
		$this->stats['messagesReceived']++;
		$this->stats['bytesReceived'] += strlen( $msg );

		$packet = Protocol::parse( $msg );
		switch ( $packet['type'] ) {
			case 'ping':
				$this->send( $ctx, Protocol::EIO_PONG . $packet['data'] );
				return;
			case 'close':
			case 'disconnect':
				$this->closeConnection( $ctx );
				return;
			case 'connect':
				return;
			case 'event':
				break;
			default:
				$this->logger->debug( 'Unknown frame on connection {id}', [ 'id' => $ctx->id ] );
				return;
		}
		if ( $ctx->state !== ConnectionContext::STATE_JOINED ) {
			// socket.io-client buffers events until "40", so this should not happen
			return;
		}
		$state = $this->sessions->getSession( (int)$ctx->sessionId );
		$author = $state ? $state->getAuthor( (int)$ctx->authorId ) : null;
		if ( !$state || !$author ) {
			// Session was deleted or moved to another node
			$this->closeConnection( $ctx );
			return;
		}

		try {
			switch ( $packet['name'] ) {
				case 'submitChange':
					$this->onSubmitChange( $ctx, $state, $author, $packet['data'] );
					break;
				case 'changeAuthor':
					$this->onChangeAuthor( $state, $author, $packet['data'] );
					break;
				case 'saveRevision':
					$this->broadcast( $state->id, Protocol::event( 'saveRevision', (string)$author->id ), $ctx );
					$this->logger->info( 'Author {authorId} saved session {sessionId}', [
						'authorId' => $author->id, 'sessionId' => $state->id
					] );
					break;
				case 'deleteSession':
					$this->onDeleteSession( $state, $author );
					break;
				case 'logEvent':
					break;
				default:
					$this->logger->debug( 'Unknown event {name}', [ 'name' => $packet['name'] ] );
			}
		} catch ( Throwable $e ) {
			$this->logger->error( 'Error handling {name} in session {sessionId}: {message}', [
				'name' => $packet['name'], 'sessionId' => $state->id, 'message' => $e->getMessage(), 'exception' => $e
			] );
		}
	}

	/**
	 * @param ConnectionContext $ctx
	 * @param SessionState $state
	 * @param AuthorState $author
	 * @param mixed $data
	 */
	private function onSubmitChange( ConnectionContext $ctx, SessionState $state, AuthorState $author, $data ): void {
		$this->stats['changesSubmitted']++;
		if ( !is_array( $data ) || !is_array( $data['change'] ?? null ) ) {
			$this->stats['changeErrors']++;
			$this->logger->warning( 'Malformed submitChange from author {authorId}', [ 'authorId' => $author->id ] );
			return;
		}
		$backtrack = (int)( $data['backtrack'] ?? 0 );
		$started = hrtime( true );
		try {
			$change = Change::deserialize( $data['change'] );
			$change->forceAuthor( $author->id );
			try {
				$applied = $this->rebaser->applyChange( $state, $author->id, $backtrack, $change );
			} catch ( HistoryUnavailableException $e ) {
				$this->sessions->ensureHistoryFrom( $state, $e->getNeededStart() );
				$applied = $this->rebaser->applyChange( $state, $author->id, $backtrack, $change );
			}
		} catch ( Throwable $e ) {
			// The client is out of sync with the server. Upstream VE drops the
			// submission; the client notices when its change is not confirmed.
			$this->stats['changeErrors']++;
			$this->logger->warning( 'Change of author {authorId} in session {sessionId} failed: {message}', [
				'authorId' => $author->id, 'sessionId' => $state->id, 'message' => $e->getMessage()
			] );
			return;
		}
		$ms = ( hrtime( true ) - $started ) / 1e6;
		$this->stats['rebaseMsTotal'] += $ms;
		$this->stats['rebaseMsMax'] = max( $this->stats['rebaseMsMax'], $ms );

		if ( $applied->isEmpty() ) {
			$this->stats['changesRejected']++;
			return;
		}
		$this->stats['changesAccepted']++;
		$this->sessions->recordChange( $state, $author->id, $applied );
		$this->broadcast( $state->id, Protocol::eventData( 'newChange', $applied->serialize() ) );
	}

	/**
	 * @param SessionState $state
	 * @param AuthorState $author
	 * @param mixed $data
	 */
	private function onChangeAuthor( SessionState $state, AuthorState $author, $data ): void {
		if ( !is_array( $data ) ) {
			return;
		}
		$changed = false;
		// The name is the wiki user name and can not be changed
		if ( is_string( $data['color'] ?? null ) && preg_match( '/^[0-9A-Fa-f]{6}$/', $data['color'] ) &&
			$data['color'] !== $author->color
		) {
			$author->color = $data['color'];
			$changed = true;
		}
		if ( is_string( $data['realName'] ?? null ) && $data['realName'] !== $author->realName ) {
			$author->realName = mb_substr( $data['realName'], 0, 255 );
			$changed = true;
		}
		if ( $changed ) {
			$this->sessions->updateAuthor( $state, $author );
		}
		// Always broadcast: this is how other clients learn that the author joined
		$this->broadcast( $state->id, Protocol::eventData( 'authorChange', [
			'authorId' => $author->id,
			'authorData' => $author->getPublicData(),
		] ) );
	}

	/**
	 * @param SessionState $state
	 * @param AuthorState $author
	 */
	private function onDeleteSession( SessionState $state, AuthorState $author ): void {
		// Delete first: if that fails, the session goes on and clients are not told
		$this->sessions->deleteSession( $state );
		$recipients = $this->getSessionConnections( $state->id );
		$this->broadcast( $state->id, Protocol::event( 'deleteSession', (string)$author->id ) );
		unset( $this->bySession[$state->id] );
		foreach ( $recipients as $ctx ) {
			// Clients disconnect themselves; the session is gone already
			$ctx->sessionId = null;
		}
	}

	/**
	 * @inheritDoc
	 */
	public function onClose( ConnectionInterface $conn ) {
		$ctx = $this->getContext( $conn );
		if ( !$ctx ) {
			return;
		}
		$this->detach( $ctx, true );
		$ctx->state = ConnectionContext::STATE_CLOSED;
		unset( $this->connections[$ctx->id] );
	}

	/**
	 * @inheritDoc
	 */
	public function onError( ConnectionInterface $conn, Exception $e ) {
		$ctx = $this->getContext( $conn );
		$this->logger->warning( 'Error on connection {id}: {message}', [
			'id' => $ctx->id ?? 0, 'message' => $e->getMessage()
		] );
		$conn->close();
	}

	/**
	 * Remove the connection from its author
	 *
	 * @param ConnectionContext $ctx
	 * @param bool $notify Tell other clients if the author left
	 */
	private function detach( ConnectionContext $ctx, bool $notify ): void {
		if ( $ctx->state !== ConnectionContext::STATE_JOINED ) {
			return;
		}
		$ctx->state = ConnectionContext::STATE_CLOSED;
		if ( $ctx->sessionId !== null ) {
			unset( $this->bySession[$ctx->sessionId][$ctx->id] );
			if ( !$this->bySession[$ctx->sessionId] ) {
				unset( $this->bySession[$ctx->sessionId] );
			}
		}
		$state = $ctx->sessionId === null ? null : $this->sessions->getSession( $ctx->sessionId );
		$author = $state ? $state->getAuthor( (int)$ctx->authorId ) : null;
		if ( !$state || !$author ) {
			return;
		}
		$author->connections = max( 0, $author->connections - 1 );
		$state->touched = $this->now();
		if ( $author->connections === 0 ) {
			$author->clearRebaseState();
			if ( $notify ) {
				$this->broadcast( $state->id, Protocol::event( 'authorDisconnect', (string)$author->id ), $ctx );
			}
			$this->logger->info( 'Author {authorId} left session {sessionId}', [
				'authorId' => $author->id, 'sessionId' => $state->id
			] );
		}
	}

	/**
	 * @param ConnectionContext $ctx
	 */
	private function closeConnection( ConnectionContext $ctx ): void {
		if ( $ctx->state === ConnectionContext::STATE_CLOSED && !isset( $this->connections[$ctx->id] ) ) {
			return;
		}
		$this->detach( $ctx, true );
		if ( $ctx->state !== ConnectionContext::STATE_CLOSED ) {
			$ctx->state = ConnectionContext::STATE_CLOSED;
		}
		unset( $this->connections[$ctx->id] );
		$ctx->conn->close();
	}

	/**
	 * @param int $sessionId
	 * @return ConnectionContext[]
	 */
	private function getSessionConnections( int $sessionId ): array {
		return $this->bySession[$sessionId] ?? [];
	}

	/**
	 * @param int $sessionId
	 * @param string $frame
	 * @param ConnectionContext|null $except
	 */
	private function broadcast( int $sessionId, string $frame, ?ConnectionContext $except = null ): void {
		foreach ( $this->getSessionConnections( $sessionId ) as $ctx ) {
			if ( $ctx !== $except ) {
				$this->send( $ctx, $frame );
			}
		}
	}

	/**
	 * @param ConnectionContext $ctx
	 * @param string $frame
	 */
	private function send( ConnectionContext $ctx, string $frame ): void {
		if ( $ctx->state === ConnectionContext::STATE_CLOSED ) {
			return;
		}
		$this->stats['messagesSent']++;
		$this->stats['bytesSent'] += strlen( $frame );
		$ctx->conn->send( $frame );
	}

	/**
	 * Close connections that did not send anything (not even a ping) for
	 * pingInterval + pingTimeout, and connections stuck in authentication.
	 * Called periodically.
	 */
	public function closeStaleConnections(): void {
		$now = $this->now();
		$limit = ( $this->pingInterval + $this->pingTimeout ) / 1000 + 5;
		foreach ( $this->connections as $ctx ) {
			if ( $now - $ctx->lastSeen > $limit ||
				( $ctx->state !== ConnectionContext::STATE_JOINED && $now - $ctx->opened > 30 )
			) {
				$this->stats['connectionsTimedOut']++;
				$this->logger->info( 'Closing stale connection {id}', [ 'id' => $ctx->id ] );
				$this->closeConnection( $ctx );
			}
		}
	}

	/**
	 * Record how late a periodic timer fired: how long the event loop was
	 * blocked, e.g. by database writes or rebasing
	 *
	 * @param float $ms
	 */
	public function recordLoopLag( float $ms ): void {
		$this->stats['loopLagMsMax'] = round( max( $this->stats['loopLagMsMax'], $ms ), 1 );
		if ( $ms > 50 ) {
			$this->stats['loopLagOver50Ms']++;
		}
		if ( $ms > 250 ) {
			$this->stats['loopLagOver250Ms']++;
		}
	}

	/**
	 * Stop accepting connections and close all open ones. Clients reconnect
	 * (to another node, or to this one after restart).
	 */
	public function shutdown(): void {
		$this->shuttingDown = true;
		foreach ( $this->connections as $ctx ) {
			$this->send( $ctx, Protocol::disconnect() );
			// Do not tell remaining clients that authors left: everyone is disconnected
			$ctx->state = ConnectionContext::STATE_CLOSED;
			$ctx->conn->close();
		}
		$this->connections = [];
		$this->bySession = [];
	}

	/**
	 * @return array
	 */
	public function getStats(): array {
		$byState = [];
		foreach ( $this->connections as $ctx ) {
			$byState[$ctx->state] = ( $byState[$ctx->state] ?? 0 ) + 1;
		}
		return $this->stats + [
			'connections' => count( $this->connections ),
			'connectionsByState' => (object)$byState,
		];
	}
}
