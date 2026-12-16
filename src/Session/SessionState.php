<?php

namespace MediaWiki\Extension\CollabPads\Backend\Session;

/**
 * In-memory state of one collaboration session ("pad"). Owned by exactly one
 * backend node; the database holds the durable change log.
 */
class SessionState {

	/** @var int */
	public int $id;

	/** @var string Script path of the wiki, e.g. "/w" */
	public string $wikiId;

	/** @var int */
	public int $pageNamespace;

	/** @var string */
	public string $pageTitle;

	/** @var string Secret token sent to clients in "registered" */
	public string $token;

	/** @var int Author ID of the session owner */
	public int $ownerId;

	/**
	 * Confirmed history. May start after 0 when older transactions were
	 * dropped from memory; they are still in the database.
	 *
	 * @var History
	 */
	public History $history;

	/** @var AuthorState[] authorId => author */
	public array $authors = [];

	/** @var true[] authorId => true for every author who changed the document */
	public array $contributorIds = [];

	/** @var int Number of transactions already written to the database */
	public int $persistedLength = 0;

	/** @var float Unix time of the last change or connection */
	public float $touched;

	/**
	 * @param int $id
	 * @param string $wikiId
	 * @param int $pageNamespace
	 * @param string $pageTitle
	 * @param string $token
	 * @param int $ownerId
	 * @param History|null $history
	 */
	public function __construct(
		int $id, string $wikiId, int $pageNamespace, string $pageTitle, string $token, int $ownerId,
		?History $history = null
	) {
		$this->id = $id;
		$this->wikiId = $wikiId;
		$this->pageNamespace = $pageNamespace;
		$this->pageTitle = $pageTitle;
		$this->token = $token;
		$this->ownerId = $ownerId;
		$this->history = $history ?? new History();
		$this->persistedLength = $this->getHeadLength();
		$this->touched = microtime( true );
	}

	/**
	 * @return int Total number of confirmed transactions
	 */
	public function getHeadLength(): int {
		return $this->history->getHeadLength();
	}

	/**
	 * @param int $authorId
	 * @return AuthorState|null
	 */
	public function getAuthor( int $authorId ): ?AuthorState {
		return $this->authors[$authorId] ?? null;
	}

	/**
	 * @param string $name
	 * @return AuthorState|null
	 */
	public function getAuthorByName( string $name ): ?AuthorState {
		foreach ( $this->authors as $author ) {
			if ( $author->name === $name ) {
				return $author;
			}
		}
		return null;
	}

	/**
	 * @return int
	 */
	public function getNextAuthorId(): int {
		return $this->authors ? max( array_keys( $this->authors ) ) + 1 : 1;
	}

	/**
	 * @return AuthorState[]
	 */
	public function getActiveAuthors(): array {
		return array_filter( $this->authors, static fn ( AuthorState $a ) => $a->isActive() );
	}
}
