<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Migration;

use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use MediaWiki\Extension\CollabPads\Backend\Migration\MongoExportReader;
use MediaWiki\Extension\CollabPads\Backend\Migration\MongoSessionImporter;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Storage\InMemorySessionStore;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * @covers \MediaWiki\Extension\CollabPads\Backend\Migration\MongoSessionImporter
 * @covers \MediaWiki\Extension\CollabPads\Backend\Migration\MongoExportReader
 */
class MongoSessionImporterTest extends TestCase {

	private const FIXTURE = __DIR__ . '/../fixtures/mongo/sessions.relaxed.ndjson';

	/**
	 * A session document like the former backend stored it. The page content that
	 * clients load is an empty paragraph and the internal list (4 items).
	 *
	 * @param array $history Serialized transactions
	 * @param array $overrides
	 * @return array
	 */
	private function makeDoc( array $history, array $overrides = [] ): array {
		return $overrides + [
			'_id' => '6b2127318d80e63f150415f5',
			's_id' => 123,
			's_token' => 0.05,
			's_wiki_script_path' => '/w',
			's_page_title' => 'Some_page',
			's_page_namespace' => 0,
			's_owner' => [ 'authorId' => 7 ],
			's_authors' => [
				null,
				[ 'authorId' => 7, 'name' => 'Alice', 'realName' => 'Alice Example', 'color' => 'ff0000',
					'active' => false, 'connection' => [] ],
				[ 'authorId' => 9, 'name' => 'Bob', 'realName' => '', 'color' => '00FF00',
					'active' => true, 'connection' => [ 5 ] ],
			],
			's_active_connections' => [],
			's_history' => $history,
			's_stores' => [],
			's_selections' => [ '7' => [ 'type' => 'linear', 'range' => [ 'from' => 2, 'to' => 2 ] ] ],
		];
	}

	/**
	 * Typing "a", "b", ... into the empty paragraph
	 *
	 * @param string[] $authors One author ID per transaction, as string of digits
	 * @return array
	 */
	private function typing( array $authors ): array {
		$history = [];
		foreach ( $authors as $i => $author ) {
			$history[] = [ 'o' => [ 1 + $i, [ '', chr( 97 + $i % 26 ) ], 3 ], 'a' => (int)$author ];
		}
		return $history;
	}

	/**
	 * @param InMemorySessionStore $store
	 * @param string $title
	 * @return Change
	 */
	private function loadHistory( InMemorySessionStore $store, string $title = 'Some_page' ): Change {
		$session = $store->findSession( '/w', 0, $title );
		$this->assertNotNull( $session, 'session stored' );
		return $store->loadHistory( (int)$session['id'] );
	}

	/**
	 * @param Change $history
	 * @return string Inserted characters in history order, "|" for elements
	 */
	private function insertedText( Change $history ): string {
		$text = '';
		foreach ( $history->getTransactions() as $transaction ) {
			foreach ( $transaction->getOperations() as $op ) {
				foreach ( $op['type'] === 'replace' ? $op['insert'] : [] as $item ) {
					$char = is_array( $item ) && isset( $item[0] ) && is_string( $item[0] ) ? $item[0] : $item;
					$text .= is_string( $char ) ? $char : '|';
				}
			}
		}
		return $text;
	}

	public function testImportsExportOfFormerBackend() {
		$store = new InMemorySessionStore();
		$importer = new MongoSessionImporter( $store );
		$results = [];
		foreach ( ( new MongoExportReader( fopen( self::FIXTURE, 'rb' ) ) )->documents() as $doc ) {
			$results[] = $importer->importDocument( $doc );
		}

		$this->assertSame( [ 'imported', 'imported' ], array_column( $results, 'status' ) );
		$this->assertSame( [ 73, 31 ], array_column( $results, 'transactions' ) );
		$this->assertSame( [ 2, 1 ], array_column( $results, 'authors' ) );
		$this->assertSame( 0x6b212731, $results[0]['created'] );

		$history = $this->loadHistory( $store, 'Mongo_Fixture_A' );
		$this->assertSame( 73, $history->getLength() );
		// Both emoji are two UTF-16 code units again, without the padding space of the former backend
		$this->assertSame(
			'"First line of A||Second line with bold text \ud83d\ude00 Grüße end A äöü from B \ud83d\udc4d end"',
			JsonCodec::encode( $this->insertedText( $history ) )
		);
		$sessionId = (int)$store->findSession( '/w', 0, 'Mongo_Fixture_A' )['id'];
		$this->assertSame( [
			1 => [ 'Alice', 'Alice Example', '1999F0' ],
			2 => [ 'Bob', 'Bob Example', 'A3C278' ],
		], $store->authors[$sessionId] );
		$this->assertSame( 1, $store->findSession( '/w', 0, 'Mongo_Fixture_A' )['owner'] );

		// Rows hold consecutive transactions of one author
		$rows = $store->changes[$sessionId];
		$this->assertGreaterThan( 1, count( $rows ) );
		foreach ( $rows as $seq => [ $length, $author ] ) {
			foreach ( $history->mostRecent( $seq )->truncate( $length )->getTransactions() as $transaction ) {
				$this->assertSame( $author, $transaction->getAuthor() );
			}
		}
		$this->assertSame( 73, array_sum( array_column( $rows, 0 ) ) );

		// The bold annotation is in the store
		$stores = json_encode( $history->serialize()['stores'], JSON_UNESCAPED_SLASHES );
		$this->assertStringContainsString( 'textStyle/bold', $stores );
	}

	public function testRowsAreLimitedInSize() {
		$store = new InMemorySessionStore();
		$result = ( new MongoSessionImporter( $store ) )->importDocument(
			$this->makeDoc( $this->typing( array_fill( 0, 250, '7' ) ) )
		);
		$this->assertSame( 'imported', $result['status'], $result['message'] );
		$sessionId = (int)$store->findSession( '/w', 0, 'Some_page' )['id'];
		$this->assertSame( [ 0, 100, 200 ], array_keys( $store->changes[$sessionId] ) );
		$this->assertSame( [ 100, 100, 50 ], array_column( $store->changes[$sessionId], 0 ) );
	}

	public function testDryRunWritesNothing() {
		$store = new InMemorySessionStore();
		$result = ( new MongoSessionImporter( $store, null, true ) )->importDocument(
			$this->makeDoc( $this->typing( [ 7, 9 ] ) )
		);
		$this->assertSame( 'valid', $result['status'] );
		$this->assertSame( [], $store->sessions );
		$this->assertSame( 0, $store->appendCalls );
	}

	public function testExistingSessionIsNotOverwritten() {
		$store = new InMemorySessionStore();
		$store->createSession( '/w', 0, 'Some_page', 'abc', 1 );
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $this->makeDoc( $this->typing( [ 7 ] ) ) );
		$this->assertSame( 'skipped', $result['status'] );
		$this->assertCount( 1, $store->sessions );
		$this->assertSame( 0, $store->appendCalls );
	}

	public function testSessionCreatedConcurrentlyIsNotOverwritten() {
		$store = new class extends InMemorySessionStore {
			public function createSession(
				string $wikiId, int $namespace, string $title, string $token, int $ownerId
			): array {
				// Another backend was faster
				return parent::createSession( $wikiId, $namespace, $title, 'other', 1 );
			}
		};
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $this->makeDoc( $this->typing( [ 7 ] ) ) );
		$this->assertSame( 'skipped', $result['status'] );
		$this->assertSame( 0, $store->appendCalls );
	}

	public function testSessionLoadedByBackendMeanwhileIsNotWritten() {
		$store = new class extends InMemorySessionStore {
			public function createSession(
				string $wikiId, int $namespace, string $title, string $token, int $ownerId
			): array {
				$session = parent::createSession( $wikiId, $namespace, $title, $token, $ownerId );
				// A backend opens the new session before the importer claims it
				$this->claimSession( (int)$session['id'], 'node1', 60 );
				return $session;
			}
		};
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $this->makeDoc( $this->typing( [ 7 ] ) ) );
		$this->assertSame( 'skipped', $result['status'] );
		$this->assertSame( 0, $store->appendCalls );
		$this->assertSame( 'node1', $store->sessions[1]['node'] );
	}

	public function testLeaseIsReleasedAfterImport() {
		$store = new InMemorySessionStore();
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $this->makeDoc( $this->typing( [ 7 ] ) ) );
		$this->assertSame( 'imported', $result['status'], $result['message'] );
		$this->assertNull( $store->sessions[1]['node'] );
	}

	public function testEmptyHistoryIsSkipped() {
		$store = new InMemorySessionStore();
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $this->makeDoc( [] ) );
		$this->assertSame( 'skipped', $result['status'] );
		$this->assertSame( [], $store->sessions );
	}

	public function testSessionWithoutScriptPathNeedsDefault() {
		$doc = $this->makeDoc( $this->typing( [ 7 ] ) );
		unset( $doc['s_wiki_script_path'] );

		$store = new InMemorySessionStore();
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $doc );
		$this->assertSame( 'failed', $result['status'] );
		$this->assertStringContainsString( 'script path', $result['message'] );

		$result = ( new MongoSessionImporter( $store, '/w' ) )->importDocument( $doc );
		$this->assertSame( 'imported', $result['status'], $result['message'] );
		$this->assertSame( '/w', $result['wiki'] );
	}

	public function testInvalidDefaultScriptPath() {
		$this->expectException( UnexpectedValueException::class );
		new MongoSessionImporter( new InMemorySessionStore(), 'w/../x' );
	}

	public static function provideInvalidDocuments(): array {
		return [
			'length mismatch' => [
				[ 's_history' => [
					[ 'o' => [ 1, [ '', 'a' ], 3 ], 'a' => 7 ],
					[ 'o' => [ 1, [ '', 'b' ], 3 ], 'a' => 7 ],
				] ],
				'covers 4 items, but the document has 5',
			],
			'unknown author' => [
				[ 's_history' => [ [ 'o' => [ 1, [ '', 'a' ], 3 ], 'a' => 8 ] ] ],
				'unknown author 8',
			],
			'no authors' => [ [ 's_authors' => [] ], 'no authors' ],
			'no page' => [ [ 's_page_title' => '' ], 'no page' ],
			'invalid script path' => [ [ 's_wiki_script_path' => 'http://evil' ], 'Invalid wiki script path' ],
			'invalid history' => [ [ 's_history' => [ 'not a transaction' ] ], 'predecessor' ],
		];
	}

	/**
	 * @dataProvider provideInvalidDocuments
	 * @param array $overrides
	 * @param string $message
	 */
	public function testInvalidDocumentFails( array $overrides, string $message ) {
		$store = new InMemorySessionStore();
		$doc = $this->makeDoc( $overrides['s_history'] ?? $this->typing( [ 7 ] ), $overrides );
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $doc );
		$this->assertSame( 'failed', $result['status'] );
		$this->assertStringContainsString( $message, $result['message'] );
		$this->assertSame( [], $store->sessions );
	}

	public function testFailedWriteRemovesPartialImport() {
		$store = new InMemorySessionStore();
		$store->failWrites = true;
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $this->makeDoc( $this->typing( [ 7 ] ) ) );
		$this->assertSame( 'failed', $result['status'] );
		$this->assertSame( [], $store->sessions );
		$this->assertSame( [], $store->authors[1] ?? [] );

		// It can be repeated
		$store->failWrites = false;
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $this->makeDoc( $this->typing( [ 7 ] ) ) );
		$this->assertSame( 'imported', $result['status'], $result['message'] );
	}

	public function testRestoresCharactersOutsideTheBmp() {
		$emoji = JsonCodec::splitCodeUnits( '😀' );
		$history = [
			// Explicit items: surrogates merged into "" + character
			[ 'o' => [ 1, [ '', [ '', '😀' ] ], 3 ], 'a' => 7 ],
			// Abbreviated text: character padded with " "
			[ 'o' => [ 3, [ '', [ '😀', ' ', 'x' ] ], 3 ], 'a' => 7 ],
			// Annotated and padded
			[ 'o' => [ 6, [ '', [ [ '😀', [ 'h1' ] ], [ ' ', [ 'h1' ] ] ] ], 3 ], 'a' => 9 ],
			// Removal of the first character, as stored by the former backend
			[ 'o' => [ 1, [ [ '', '😀' ], '' ], 8 ], 'a' => 9 ],
		];
		$doc = $this->makeDoc( $history, [ 's_stores' => [
			null, null, [ 'hashes' => [ 'h1' ], 'hashStore' => [ 'h1' => [ 'type' => 'textStyle/bold' ] ] ],
		] ] );
		$store = new InMemorySessionStore();
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $doc );
		$this->assertSame( 'imported', $result['status'], $result['message'] );

		$ops = array_map(
			static fn ( $t ) => $t->getOperations()[1],
			$this->loadHistory( $store )->getTransactions()
		);
		$this->assertSame( $emoji, $ops[0]['insert'] );
		$this->assertSame( [ $emoji[0], $emoji[1], 'x' ], $ops[1]['insert'] );
		$this->assertSame( [ [ $emoji[0], [ 'h1' ] ], [ $emoji[1], [ 'h1' ] ] ], $ops[2]['insert'] );
		$this->assertSame( $emoji, $ops[3]['remove'] );
	}

	public function testTemplateParametersBecomeAnObject() {
		$template = [
			'type' => 'mwTransclusionBlock',
			'attributes' => [ 'mw' => [ 'parts' => [ [ 'template' => [
				'target' => [ 'wt' => 'Foo' ], 'params' => [], 'i' => 0
			] ] ] ] ],
		];
		$doc = $this->makeDoc( [
			[ 'o' => [ 0, [ '', [ $template, [ 'type' => '/mwTransclusionBlock' ] ] ], 4 ], 'a' => 7 ],
		] );
		$store = new InMemorySessionStore();
		$result = ( new MongoSessionImporter( $store ) )->importDocument( $doc );
		$this->assertSame( 'imported', $result['status'], $result['message'] );
		$sessionId = (int)$store->findSession( '/w', 0, 'Some_page' )['id'];
		$this->assertStringContainsString( '"params":{}', $store->changes[$sessionId][0][2] );
	}
}
