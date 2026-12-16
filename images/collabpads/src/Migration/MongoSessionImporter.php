<?php

namespace MediaWiki\Extension\CollabPads\Backend\Migration;

use MediaWiki\Extension\CollabPads\Backend\Acl\HttpAclClient;
use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;
use MediaWiki\Extension\CollabPads\Backend\Storage\ISessionStore;
use MediaWiki\Extension\CollabPads\Backend\Storage\PendingChange;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use stdClass;
use Throwable;
use UnexpectedValueException;

/**
 * Imports sessions of the former MongoDB backend (collection "sessions")
 *
 * A MongoDB session document holds the whole history of the session (all
 * transactions since the empty document, with their stores) and its authors.
 * Selections and connections are transient and not imported.
 *
 * - Author IDs are kept, so the author IDs inside the transactions stay valid.
 * - The history is split into rows of consecutive transactions of one author.
 * - Pages that already have a session in the new store are skipped, never
 *   overwritten. While a session is imported, the importer holds its lease, so
 *   that a running backend does not load it half-written.
 * - A history is only imported if every transaction fits the document length
 *   that the transactions before it produce (starting with the page content that
 *   clients load from the wiki).
 */
class MongoSessionImporter {

	public const STATUS_IMPORTED = 'imported';
	public const STATUS_VALID = 'valid';
	public const STATUS_SKIPPED = 'skipped';
	public const STATUS_FAILED = 'failed';

	/** Maximum transactions per stored change row */
	private const MAX_TRANSACTIONS_PER_ROW = 100;

	/** Lease held on a session while importing it */
	private const LEASE_SECONDS = 300;

	/** @var ISessionStore */
	private ISessionStore $store;

	/** @var string|null */
	private ?string $defaultScriptPath;

	/** @var bool */
	private bool $dryRun;

	/** @var LoggerInterface */
	private LoggerInterface $logger;

	/**
	 * @param ISessionStore $store
	 * @param string|null $defaultScriptPath For sessions of old versions that did not store the
	 *  script path of their wiki
	 * @param bool $dryRun Validate only, write nothing
	 * @param LoggerInterface|null $logger
	 */
	public function __construct(
		ISessionStore $store, ?string $defaultScriptPath = null, bool $dryRun = false,
		?LoggerInterface $logger = null
	) {
		if ( $defaultScriptPath !== null && !HttpAclClient::isValidScriptPath( $defaultScriptPath ) ) {
			throw new UnexpectedValueException( "Invalid script path '$defaultScriptPath'" );
		}
		$this->store = $store;
		$this->defaultScriptPath = $defaultScriptPath;
		$this->dryRun = $dryRun;
		$this->logger = $logger ?? new NullLogger();
	}

	/**
	 * @param array $doc Session document, with Extended JSON wrappers removed
	 * @return array Result with keys status, message, wiki, namespace, title, transactions,
	 *  authors, created (Unix time of the MongoDB document or null)
	 */
	public function importDocument( array $doc ): array {
		$result = [
			'status' => self::STATUS_FAILED,
			'message' => '',
			'wiki' => null,
			'namespace' => isset( $doc['s_page_namespace'] ) ? (int)$doc['s_page_namespace'] : null,
			'title' => isset( $doc['s_page_title'] ) ? (string)$doc['s_page_title'] : null,
			'transactions' => 0,
			'authors' => 0,
			'created' => MongoExportReader::objectIdTime( $doc['_id'] ?? null ),
		];
		try {
			$this->doImport( $doc, $result );
		} catch ( Throwable $e ) {
			$result['status'] = self::STATUS_FAILED;
			$result['message'] = $e->getMessage();
		}
		return $result;
	}

	/**
	 * @param array $doc
	 * @param array &$result
	 */
	private function doImport( array $doc, array &$result ): void {
		$wiki = (string)( $doc['s_wiki_script_path'] ?? '' );
		if ( $wiki === '' ) {
			if ( $this->defaultScriptPath === null ) {
				throw new UnexpectedValueException(
					'Session has no wiki script path; pass the script path of its wiki as default'
				);
			}
			$wiki = $this->defaultScriptPath;
		} elseif ( !HttpAclClient::isValidScriptPath( $wiki ) ) {
			throw new UnexpectedValueException( "Invalid wiki script path '$wiki'" );
		}
		$result['wiki'] = $wiki;
		if ( $result['namespace'] === null || $result['title'] === null || $result['title'] === '' ) {
			throw new UnexpectedValueException( 'Session has no page' );
		}

		$history = $this->buildHistory( $doc );
		$result['transactions'] = $history->getLength();
		if ( $history->isEmpty() ) {
			// The first client never sent the document; nothing to keep
			$result['status'] = self::STATUS_SKIPPED;
			$result['message'] = 'Empty history';
			return;
		}
		$this->validateLengths( $history );

		$authors = $this->buildAuthors( $doc, $history );
		$result['authors'] = count( $authors );

		if ( $this->store->findSession( $wiki, $result['namespace'], $result['title'] ) ) {
			$result['status'] = self::STATUS_SKIPPED;
			$result['message'] = 'A session for this page exists already';
			return;
		}
		if ( $this->dryRun ) {
			$result['status'] = self::STATUS_VALID;
			return;
		}

		$owner = (int)( $doc['s_owner']['authorId'] ?? 0 );
		if ( !isset( $authors[$owner] ) ) {
			$owner = (int)array_key_first( $authors );
		}
		$token = bin2hex( random_bytes( 16 ) );
		$session = $this->store->createSession( $wiki, $result['namespace'], $result['title'], $token, $owner );
		if ( $session['token'] !== $token ) {
			// Created concurrently, e.g. by a running backend
			$result['status'] = self::STATUS_SKIPPED;
			$result['message'] = 'A session for this page exists already';
			return;
		}
		$sessionId = (int)$session['id'];
		$nodeId = 'mongo-import-' . bin2hex( random_bytes( 4 ) );
		if ( !$this->store->claimSession( $sessionId, $nodeId, self::LEASE_SECONDS ) ) {
			// A backend loaded the new, empty session already and users may be editing it
			$result['status'] = self::STATUS_SKIPPED;
			$result['message'] = 'A session for this page exists already';
			return;
		}
		try {
			foreach ( $authors as $author ) {
				if ( !$this->store->insertAuthor( $sessionId, $author ) ) {
					throw new UnexpectedValueException( "Author {$author->id} could not be stored" );
				}
			}
			$this->store->appendChanges( $this->splitIntoRows( $sessionId, $history ), $nodeId );
			$stored = $this->store->getHistoryLength( $sessionId );
			if ( $stored !== $history->getLength() ) {
				throw new UnexpectedValueException(
					"Stored history has $stored transactions instead of {$history->getLength()}"
				);
			}
		} catch ( Throwable $e ) {
			// Remove the partial import, so that it can be repeated
			$this->store->deleteSession( $sessionId );
			throw $e;
		}
		$this->store->releaseSessions( $nodeId, [ $sessionId ] );
		$result['status'] = self::STATUS_IMPORTED;
	}

	/**
	 * @param array $doc
	 * @return Change
	 */
	private function buildHistory( array $doc ): Change {
		$transactions = $doc['s_history'] ?? [];
		if ( !is_array( $transactions ) ) {
			throw new UnexpectedValueException( 's_history is not a list' );
		}
		$fixed = 0;
		foreach ( $transactions as $i => $transaction ) {
			if ( is_array( $transaction ) ) {
				$transactions[$i] = $this->repairTransaction( $transaction, $fixed );
			}
		}
		if ( $fixed ) {
			$this->logger->info( "Restored $fixed characters outside the BMP to UTF-16 code units" );
		}
		$stores = $doc['s_stores'] ?? [];
		return Change::deserialize( [
			'start' => 0,
			'transactions' => array_values( $transactions ),
			'stores' => is_array( $stores ) ? array_values( $stores ) : [],
		] );
	}

	/**
	 * Undo data changes of the former backend in the linear data of a serialized transaction
	 *
	 * @param array $transaction
	 * @param int &$fixed Counter of restored characters
	 * @return array
	 */
	private function repairTransaction( array $transaction, int &$fixed ): array {
		// Without author, a transaction is serialized as the list of its operations
		$ops = array_is_list( $transaction ) ? $transaction : ( $transaction['o'] ?? null );
		if ( !is_array( $ops ) ) {
			return $transaction;
		}
		foreach ( $ops as $i => $op ) {
			if ( is_array( $op ) && array_is_list( $op ) && count( $op ) === 2 ) {
				// Minified replacement [ remove, insert ]
				$ops[$i] = [ $this->repairLinearData( $op[0], $fixed ), $this->repairLinearData( $op[1], $fixed ) ];
			} elseif ( is_array( $op ) && ( $op['type'] ?? null ) === 'replace' ) {
				$op['remove'] = $this->repairLinearData( $op['remove'] ?? [], $fixed );
				$op['insert'] = $this->repairLinearData( $op['insert'] ?? [], $fixed );
				$ops[$i] = $op;
			}
		}
		if ( array_is_list( $transaction ) ) {
			return $ops;
		}
		$transaction['o'] = $ops;
		return $transaction;
	}

	/**
	 * Undo two ways in which the former backend stored a character outside the BMP
	 * (e.g. an emoji, two UTF-16 code units in VisualEditor) as one item, keeping
	 * the item count but changing the content:
	 * - items "" and the character (merged surrogate escapes of explicit items)
	 * - items character and " " (padding added when splitting abbreviated text)
	 * Both are turned back into the two code units. Annotated items keep their
	 * annotations.
	 *
	 * Also, MongoDB stored empty JSON objects as lists; template parameters must
	 * be an object for Parsoid (as the former backend fixed on output).
	 *
	 * @param mixed $data
	 * @param int &$fixed
	 * @return mixed
	 */
	private function repairLinearData( $data, int &$fixed ) {
		if ( !is_array( $data ) ) {
			return $data;
		}
		$data = array_values( $data );
		$count = count( $data );
		for ( $i = 0; $i < $count; $i++ ) {
			$item = $data[$i];
			if ( is_array( $item ) && str_starts_with( (string)( $item['type'] ?? '' ), 'mwTransclusion' ) ) {
				$data[$i] = $this->repairTransclusion( $item );
				continue;
			}
			if ( $i + 1 >= $count ) {
				continue;
			}
			[ $char, $annotations ] = self::splitItem( $item );
			[ $nextChar, $nextAnnotations ] = self::splitItem( $data[$i + 1] );
			if ( $char === null || $nextChar === null ) {
				continue;
			}
			$units = null;
			if ( $char === '' ) {
				$units = JsonCodec::splitCodeUnits( $nextChar );
				$annotations = $nextAnnotations;
			} elseif ( $nextChar === ' ' && $annotations === $nextAnnotations && mb_strlen( $char, 'UTF-8' ) === 1 ) {
				$units = JsonCodec::splitCodeUnits( $char );
			}
			if ( $units !== null && count( $units ) === 2 ) {
				$data[$i] = $annotations === null ? $units[0] : [ $units[0], $annotations ];
				$data[$i + 1] = $annotations === null ? $units[1] : [ $units[1], $annotations ];
				$fixed++;
				$i++;
			}
		}
		return $data;
	}

	/**
	 * @param mixed $item Linear data item
	 * @return array [ character or null if no character item, annotations or null ]
	 */
	private static function splitItem( $item ): array {
		if ( is_string( $item ) ) {
			return [ $item, null ];
		}
		if ( is_array( $item ) && array_is_list( $item ) && count( $item ) === 2 && is_string( $item[0] ) ) {
			return [ $item[0], $item[1] ];
		}
		return [ null, null ];
	}

	/**
	 * @param array $element
	 * @return array
	 */
	private function repairTransclusion( array $element ): array {
		$parts = $element['attributes']['mw']['parts'] ?? null;
		if ( !is_array( $parts ) ) {
			return $element;
		}
		foreach ( $parts as $i => $part ) {
			if ( is_array( $part ) && ( $part['template']['params'] ?? null ) === [] ) {
				$parts[$i]['template']['params'] = new stdClass();
			}
		}
		$element['attributes']['mw']['parts'] = $parts;
		return $element;
	}

	/**
	 * Every transaction must cover exactly the document that the previous ones produce
	 *
	 * The history applies to the page content that clients load from the wiki, so the
	 * length of the document before the first transaction is taken from that transaction.
	 *
	 * @param Change $history
	 */
	private function validateLengths( Change $history ): void {
		$length = null;
		foreach ( $history->getTransactions() as $i => $transaction ) {
			$covered = 0;
			foreach ( $transaction->getOperations() as $op ) {
				if ( $op['type'] === 'retain' ) {
					$covered += $op['length'];
				} elseif ( $op['type'] === 'replace' ) {
					$covered += count( $op['remove'] );
				}
			}
			$length ??= $covered;
			if ( $covered !== $length ) {
				throw new UnexpectedValueException(
					"Transaction $i covers $covered items, but the document has $length"
				);
			}
			$length += $transaction->getActiveRangeAndLengthDiff()['diff'];
		}
	}

	/**
	 * @param array $doc
	 * @param Change $history
	 * @return AuthorState[] id => author
	 */
	private function buildAuthors( array $doc, Change $history ): array {
		$authors = [];
		$names = [];
		foreach ( (array)( $doc['s_authors'] ?? [] ) as $data ) {
			if ( !is_array( $data ) || !isset( $data['authorId'] ) || (string)( $data['name'] ?? '' ) === '' ) {
				continue;
			}
			$id = (int)$data['authorId'];
			$name = (string)$data['name'];
			if ( $id <= 0 || isset( $authors[$id] ) || isset( $names[$name] ) ) {
				$this->logger->warning( "Skipping duplicate or invalid author $id ($name)" );
				continue;
			}
			$color = (string)( $data['color'] ?? '' );
			if ( !preg_match( '/^[0-9A-Fa-f]{6}$/', $color ) ) {
				$color = sprintf( '%06X', random_int( 0, 0xFFFFFF ) );
			}
			$authors[$id] = new AuthorState( $id, $name, (string)( $data['realName'] ?? '' ), strtoupper( $color ) );
			$names[$name] = true;
		}
		if ( !$authors ) {
			throw new UnexpectedValueException( 'Session has no authors' );
		}
		foreach ( $history->getTransactions() as $transaction ) {
			$id = $transaction->getAuthor();
			if ( $id !== null && !isset( $authors[$id] ) ) {
				throw new UnexpectedValueException( "History contains changes of unknown author $id" );
			}
		}
		return $authors;
	}

	/**
	 * @param int $sessionId
	 * @param Change $history
	 * @return PendingChange[]
	 */
	private function splitIntoRows( int $sessionId, Change $history ): array {
		$transactions = $history->getTransactions();
		$rows = [];
		$start = 0;
		$total = count( $transactions );
		while ( $start < $total ) {
			$author = $transactions[$start]->getAuthor();
			$end = $start + 1;
			while (
				$end < $total && $end - $start < self::MAX_TRANSACTIONS_PER_ROW &&
				$transactions[$end]->getAuthor() === $author
			) {
				$end++;
			}
			$change = $history->mostRecent( $start )->truncate( $end - $start );
			$rows[] = new PendingChange( $sessionId, $author ?? 0, $change );
			$start = $end;
		}
		return $rows;
	}
}
