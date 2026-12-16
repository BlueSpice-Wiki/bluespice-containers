<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Integration;

use MediaWiki\Extension\CollabPads\Backend\Db\ConnectionFactory;
use MediaWiki\Extension\CollabPads\Backend\Db\DbConfig;
use MediaWiki\Extension\CollabPads\Backend\Db\Migrator;
use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use MediaWiki\Extension\CollabPads\Backend\Migration\MongoExportReader;
use MediaWiki\Extension\CollabPads\Backend\Migration\MongoSessionImporter;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Model\Store;
use MediaWiki\Extension\CollabPads\Backend\Model\Transaction;
use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;
use MediaWiki\Extension\CollabPads\Backend\Storage\InMemorySessionStore;
use MediaWiki\Extension\CollabPads\Backend\Storage\PendingChange;
use MediaWiki\Extension\CollabPads\Backend\Storage\PermanentWriteException;
use MediaWiki\Extension\CollabPads\Backend\Storage\SqlSessionStore;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Runs against a real MySQL/MariaDB or PostgreSQL server, configured with
 * COLLABPADS_TEST_DB_* environment variables (see tests/run-integration.sh)
 *
 * @covers \MediaWiki\Extension\CollabPads\Backend\Storage\SqlSessionStore
 * @covers \MediaWiki\Extension\CollabPads\Backend\Db\Migrator
 * @covers \MediaWiki\Extension\CollabPads\Backend\Db\ConnectionFactory
 * @covers \MediaWiki\Extension\CollabPads\Backend\Migration\MongoSessionImporter
 * @covers \MediaWiki\Extension\CollabPads\Backend\Db\DbConfig
 */
class SqlSessionStoreTest extends TestCase {

	/** @var DbConfig */
	private DbConfig $config;

	/** @var PDO */
	private PDO $pdo;

	/** @var SqlSessionStore */
	private SqlSessionStore $store;

	/** @var int */
	private int $now = 1700000000;

	/** PostgreSQL: tables go into this schema, not the default "public" */
	private const PG_SCHEMA = 'collabpads_test';

	protected function setUp(): void {
		parent::setUp();
		$type = getenv( 'COLLABPADS_TEST_DB_TYPE' );
		if ( !$type ) {
			$this->markTestSkipped( 'COLLABPADS_TEST_DB_TYPE not set' );
		}
		if ( $type === DbConfig::TYPE_POSTGRES ) {
			// The schema belongs to the wiki; the backend does not create it
			$this->rawPdo()->exec( 'CREATE SCHEMA IF NOT EXISTS ' . self::PG_SCHEMA );
		}
		$this->config = DbConfig::fromArray( [
			'db-schema' => self::PG_SCHEMA,
			'db-type' => $type,
			'db-host' => getenv( 'COLLABPADS_TEST_DB_HOST' ),
			'db-port' => (int)getenv( 'COLLABPADS_TEST_DB_PORT' ),
			'db-name' => getenv( 'COLLABPADS_TEST_DB_NAME' ),
			'db-user' => getenv( 'COLLABPADS_TEST_DB_USER' ),
			'db-password' => getenv( 'COLLABPADS_TEST_DB_PASSWORD' ),
			'db-prefix' => 'test_' . substr( md5( static::class . $this->getName() ), 0, 6 ) . '_',
		] );
		$this->pdo = ConnectionFactory::create( $this->config );
		$this->dropTables();
		( new Migrator( $this->pdo, $this->config, new NullLogger() ) )->migrate();
		$this->store = new SqlSessionStore( $this->config, $this->pdo, new NullLogger(), fn () => $this->now );
	}

	protected function tearDown(): void {
		if ( isset( $this->pdo ) ) {
			// The test may have killed the connection
			$this->pdo = ConnectionFactory::create( $this->config );
			$this->dropTables();
		}
		parent::tearDown();
	}

	/**
	 * @return PDO Connection without the backend's session setup
	 */
	private function rawPdo(): PDO {
		$dsn = sprintf( 'pgsql:host=%s;port=%d;dbname=%s', getenv( 'COLLABPADS_TEST_DB_HOST' ),
			(int)getenv( 'COLLABPADS_TEST_DB_PORT' ) ?: 5432, getenv( 'COLLABPADS_TEST_DB_NAME' ) );
		return new PDO( $dsn, getenv( 'COLLABPADS_TEST_DB_USER' ), getenv( 'COLLABPADS_TEST_DB_PASSWORD' ),
			[ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
	}

	private function dropTables(): void {
		foreach ( [ 'session', 'author', 'change', 'schema' ] as $table ) {
			$this->pdo->exec( 'DROP TABLE IF EXISTS ' . $this->config->table( "collabpadsbackend_$table" ) );
		}
	}

	/**
	 * @param int $sessionId
	 * @param int $seq
	 * @param int $length
	 * @param string $text
	 * @return PendingChange
	 */
	private function pending( int $sessionId, int $seq, int $length = 1, string $text = 'x' ): PendingChange {
		$transactions = [];
		$stores = [];
		for ( $i = 0; $i < $length; $i++ ) {
			$transactions[] = new Transaction( [
				[ 'type' => 'retain', 'length' => $seq + $i ],
				[ 'type' => 'replace', 'remove' => [], 'insert' => [ $text ] ],
			], 1 );
			$stores[] = new Store();
		}
		return new PendingChange( $sessionId, 1, new Change( $seq, $transactions, $stores ) );
	}

	public function testMigrationIsIdempotentAndUsesPrefix() {
		$migrator = new Migrator( $this->pdo, $this->config, new NullLogger() );
		$this->assertSame( [], $migrator->migrate() );
		$versions = $this->pdo->query(
			'SELECT version FROM ' . $this->config->table( 'collabpadsbackend_schema' )
		)->fetchAll( PDO::FETCH_COLUMN );
		$expected = $this->config->type === DbConfig::TYPE_MYSQL ? [ 1, 2 ] : [ 1 ];
		$this->assertSame( $expected, array_map( 'intval', $versions ) );
	}

	public function testPostgresTablesAreInConfiguredSchema() {
		if ( $this->config->type !== DbConfig::TYPE_POSTGRES ) {
			$this->markTestSkipped( 'PostgreSQL only' );
		}
		$stmt = $this->rawPdo()->prepare(
			'SELECT table_schema FROM information_schema.tables WHERE table_name = ?'
		);
		$stmt->execute( [ $this->config->table( 'collabpadsbackend_change' ) ] );
		$this->assertSame( [ self::PG_SCHEMA ], $stmt->fetchAll( PDO::FETCH_COLUMN ) );

		$missing = DbConfig::fromArray( [
			'db-type' => 'postgres',
			'db-host' => $this->config->host,
			'db-port' => $this->config->port,
			'db-name' => $this->config->name,
			'db-user' => $this->config->user,
			'db-password' => $this->config->password,
			'db-schema' => 'no_such_schema',
		] );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'no_such_schema' );
		ConnectionFactory::create( $missing );
	}

	public function testSessionLifecycle() {
		$this->assertNull( $this->store->findSession( '/w', 0, 'Main_Page' ) );
		$created = $this->store->createSession( '/w', 0, 'Main_Page', 'tok', 1 );
		$this->assertSame( 'tok', $created['token'] );
		$found = $this->store->findSession( '/w', 0, 'Main_Page' );
		$this->assertSame( $created['id'], $found['id'] );
		$this->assertNull( $found['node'] );
		// Concurrent creation returns the existing row
		$again = $this->store->createSession( '/w', 0, 'Main_Page', 'other', 2 );
		$this->assertSame( $created['id'], $again['id'] );
		$this->assertSame( 'tok', $again['token'] );
		// Different wiki, namespace or title: different session; titles are case-sensitive
		$this->assertNotSame( $created['id'], $this->store->createSession( '/x', 0, 'Main_Page', 't', 1 )['id'] );
		$this->assertNotSame( $created['id'], $this->store->createSession( '/w', 1, 'Main_Page', 't', 1 )['id'] );
		$this->assertNotSame( $created['id'], $this->store->createSession( '/w', 0, 'Main_page', 't', 1 )['id'] );
		// Long, non-ASCII titles (wiki titles are up to 255 bytes)
		$title = str_repeat( 'Ä', 127 );
		$this->assertSame( $title, $this->store->findSession( '/w', 0, $title ) === null ?
			$title : 'exists' );
		$long = $this->store->createSession( '/w', 0, $title, 't', 1 );
		$this->assertSame( $long['id'], $this->store->findSession( '/w', 0, $title )['id'] );

		$id = (int)$created['id'];
		$this->store->insertAuthor( $id, new AuthorState( 1, 'Alice', 'Alice A.', 'ff0000' ) );
		$this->store->appendChanges( [ $this->pending( $id, 0 ) ] );
		$this->store->deleteSession( $id );
		$this->assertNull( $this->store->findSession( '/w', 0, 'Main_Page' ) );
		$this->assertSame( [], $this->store->loadAuthors( $id ) );
		$this->assertSame( 0, $this->store->getHistoryLength( $id ) );
	}

	public function testAuthors() {
		$id = (int)$this->store->createSession( '/w', 0, 'P', 't', 1 )['id'];
		$this->assertTrue( $this->store->insertAuthor( $id, new AuthorState( 1, 'Alice', 'Alice Ä.', 'ff0000' ) ) );
		$this->assertTrue( $this->store->insertAuthor( $id, new AuthorState( 2, 'Bob', '', '00ff00' ) ) );
		$this->assertFalse( $this->store->insertAuthor( $id, new AuthorState( 2, 'Carol', '', '0000ff' ) ) );
		$this->assertFalse( $this->store->insertAuthor( $id, new AuthorState( 3, 'Alice', '', '0000ff' ) ) );

		$bob = new AuthorState( 2, 'Bob', 'Bob B.', 'abcdef' );
		$this->store->updateAuthor( $id, $bob );
		$authors = $this->store->loadAuthors( $id );
		$this->assertSame( [ 1, 2 ], array_keys( $authors ) );
		$this->assertSame( 'Alice Ä.', $authors[1]->realName );
		$this->assertSame( 'Bob B.', $authors[2]->realName );
		$this->assertSame( 'abcdef', $authors[2]->color );
	}

	public function testChangeLog() {
		$id = (int)$this->store->createSession( '/w', 0, 'P', 't', 1 )['id'];
		$other = (int)$this->store->createSession( '/w', 0, 'Q', 't', 1 )['id'];
		// Emoji as two UTF-16 code units, and a lone surrogate
		$this->store->appendChanges( [
			$this->pending( $id, 0, 2, "\u{F003D}" ),
			$this->pending( $other, 0 ),
			$this->pending( $id, 2, 1, 'ä' ),
		] );
		$this->store->appendChanges( [ $this->pending( $id, 3, 3 ) ] );

		$this->assertSame( 6, $this->store->getHistoryLength( $id ) );
		$this->assertSame( 1, $this->store->getHistoryLength( $other ) );
		$this->assertSame( 0, $this->store->getChangeStartAtOrBefore( $id, 1 ) );
		$this->assertSame( 2, $this->store->getChangeStartAtOrBefore( $id, 2 ) );
		$this->assertSame( 3, $this->store->getChangeStartAtOrBefore( $id, 5 ) );

		$history = $this->store->loadHistory( $id );
		$this->assertSame( 0, $history->getStart() );
		$this->assertSame( 6, $history->getLength() );
		$expected = $this->pending( $id, 0, 2, "\u{F003D}" );
		$this->assertSame(
			$expected->payload,
			PendingChange::encodePayload( $history->truncate( 2 ) )
		);
		$tail = $this->store->loadHistory( $id, 2 );
		$this->assertSame( 2, $tail->getStart() );
		$this->assertSame( 4, $tail->getLength() );
		$middle = $this->store->loadHistory( $id, 2, 3 );
		$this->assertSame( 1, $middle->getLength() );
	}

	public function testDuplicateBatchIsAcceptedOnlyIfIdentical() {
		$id = (int)$this->store->createSession( '/w', 0, 'P', 't', 1 )['id'];
		$batch = [ $this->pending( $id, 0 ), $this->pending( $id, 1, 2 ) ];
		$this->store->appendChanges( $batch );
		// A retry of a batch that was committed (e.g. connection lost before the answer)
		$this->store->appendChanges( $batch );
		$this->assertSame( 3, $this->store->getHistoryLength( $id ) );

		$this->expectException( PermanentWriteException::class );
		$this->store->appendChanges( [ $this->pending( $id, 1, 1 ) ] );
	}

	public function testFailedBatchWritesNothing() {
		$id = (int)$this->store->createSession( '/w', 0, 'P', 't', 1 )['id'];
		$this->store->appendChanges( [ $this->pending( $id, 1 ) ] );
		try {
			$this->store->appendChanges( [ $this->pending( $id, 0 ), $this->pending( $id, 1, 2 ) ] );
			$this->fail( 'Expected duplicate key error' );
		} catch ( PermanentWriteException $e ) {
			$this->assertNotNull( $e );
		}
		// Nothing of the failed batch was written
		$this->assertSame( 2, $this->store->getHistoryLength( $id ) );
		$this->expectException( RuntimeException::class );
		// Gap at 0
		$this->store->loadHistory( $id );
	}

	public function testWritesAreFencedByLease() {
		$id = (int)$this->store->createSession( '/w', 0, 'P', 't', 1 )['id'];
		$this->store->claimSession( $id, 'node1', 30 );
		$this->store->appendChanges( [ $this->pending( $id, 0 ) ], 'node1' );
		$this->now += 31;
		$this->store->claimSession( $id, 'node2', 30 );
		try {
			$this->store->appendChanges( [ $this->pending( $id, 1 ) ], 'node1' );
			$this->fail( 'Expected fencing error' );
		} catch ( PermanentWriteException $e ) {
			$this->assertSame( [ $id ], $e->getSessionIds() );
		}
		$this->assertSame( 1, $this->store->getHistoryLength( $id ) );
	}

	public function testLongPageTitle() {
		// Percent-encoded multi-byte title, as returned by Title::getPartialURL()
		$title = str_repeat( '%D0%96', 127 );
		$id = (int)$this->store->createSession( '/w', 0, $title, 't', 1 )['id'];
		$this->assertSame( $id, $this->store->findSession( '/w', 0, $title )['id'] );
	}

	public function testLargeBatchIsSplit() {
		$id = (int)$this->store->createSession( '/w', 0, 'P', 't', 1 )['id'];
		$batch = [];
		$text = str_repeat( 'x', 1 );
		for ( $seq = 0; $seq < 3000; $seq++ ) {
			$batch[] = $this->pending( $id, $seq, 1, $text );
		}
		$this->store->appendChanges( $batch );
		$this->assertSame( 3000, $this->store->getHistoryLength( $id ) );
		$this->assertSame( 3000, $this->store->loadHistory( $id )->getLength() );
	}

	public function testLeases() {
		$id = (int)$this->store->createSession( '/w', 0, 'P', 't', 1 )['id'];
		$this->assertTrue( $this->store->claimSession( $id, 'node1', 30 ) );
		$this->assertTrue( $this->store->claimSession( $id, 'node1', 30 ) );
		$this->assertFalse( $this->store->claimSession( $id, 'node2', 30 ) );
		$this->assertSame( 'node1', $this->store->findSession( '/w', 0, 'P' )['node'] );

		$this->now += 20;
		$this->assertSame( [], $this->store->renewLeases( 'node1', [ $id ], 30 ) );
		$this->now += 20;
		$this->assertFalse( $this->store->claimSession( $id, 'node2', 30 ) );
		$this->now += 31;
		// Expired: another node may take over; the old owner notices on renewal
		$this->assertTrue( $this->store->claimSession( $id, 'node2', 30 ) );
		$this->assertSame( [ $id ], $this->store->renewLeases( 'node1', [ $id ], 30 ) );

		$this->store->releaseSessions( 'node2' );
		$this->assertNull( $this->store->findSession( '/w', 0, 'P' )['node'] );
		$this->assertTrue( $this->store->claimSession( $id, 'node1', 30 ) );
		$this->store->releaseSessions( 'node1', [ $id ] );
		$this->assertNull( $this->store->findSession( '/w', 0, 'P' )['node'] );
		$this->assertFalse( $this->store->claimSession( 999999, 'node1', 30 ) );
	}

	public function testPurge() {
		$old = (int)$this->store->createSession( '/w', 0, 'Old', 't', 1 )['id'];
		$this->store->appendChanges( [ $this->pending( $old, 0 ) ] );
		$leased = (int)$this->store->createSession( '/w', 0, 'Leased', 't', 1 )['id'];
		$this->store->claimSession( $leased, 'node1', 100000 );
		$this->now += 1000;
		$this->store->createSession( '/w', 0, 'New', 't', 1 );
		$this->now += 10;
		// "Leased" is old enough, but its lease has not expired
		$this->assertSame( 1, $this->store->purgeAbandonedSessions( 500 ) );
		$this->assertNull( $this->store->findSession( '/w', 0, 'Old' ) );
		$this->assertSame( 0, $this->store->getHistoryLength( $old ) );
		$this->assertNotNull( $this->store->findSession( '/w', 0, 'Leased' ) );
		$this->assertNotNull( $this->store->findSession( '/w', 0, 'New' ) );
	}

	public function testReconnectsAfterConnectionLoss() {
		$id = (int)$this->store->createSession( '/w', 0, 'P', 't', 1 )['id'];
		$killer = ConnectionFactory::create( $this->config );
		if ( $this->config->type === DbConfig::TYPE_MYSQL ) {
			$connId = $this->pdo->query( 'SELECT CONNECTION_ID()' )->fetchColumn();
			$killer->exec( "KILL $connId" );
		} else {
			$pid = $this->pdo->query( 'SELECT pg_backend_pid()' )->fetchColumn();
			$killer->query( "SELECT pg_terminate_backend($pid)" );
		}
		usleep( 100000 );
		$this->store->appendChanges( [ $this->pending( $id, 0 ) ] );
		$this->assertSame( 1, $this->store->getHistoryLength( $id ) );
	}

	public function testLoadContributorIds() {
		$id = (int)$this->store->createSession( '/w', 0, 'Contributors', 'abc', 1 )['id'];
		$this->assertSame( [], $this->store->loadContributorIds( $id ) );
		$rows = [ $this->pending( $id, 0 ), $this->pending( $id, 1 ), $this->pending( $id, 2 ) ];
		$rows[1]->authorId = 5;
		$this->store->appendChanges( $rows );
		$ids = $this->store->loadContributorIds( $id );
		sort( $ids );
		$this->assertSame( [ 1, 5 ], $ids );
	}

	public function testImportFromMongoExport() {
		$fixture = __DIR__ . '/../fixtures/mongo/sessions.canonical.ndjson';
		$memory = new InMemorySessionStore();
		$results = [];
		foreach ( [ $this->store, $memory ] as $store ) {
			$importer = new MongoSessionImporter( $store );
			foreach ( ( new MongoExportReader( fopen( $fixture, 'rb' ) ) )->documents() as $doc ) {
				$results[] = $importer->importDocument( $doc )['status'];
			}
		}
		$this->assertSame( array_fill( 0, 4, 'imported' ), $results );

		foreach ( [ 'Mongo_Fixture_A' => 73, 'Mongo_Fixture_B' => 31 ] as $title => $length ) {
			$sql = $this->store->findSession( '/w', 0, $title );
			$mem = $memory->findSession( '/w', 0, $title );
			$this->assertSame( $length, $this->store->getHistoryLength( (int)$sql['id'] ) );
			$this->assertSame(
				JsonCodec::encode( $memory->loadHistory( (int)$mem['id'] )->serialize() ),
				JsonCodec::encode( $this->store->loadHistory( (int)$sql['id'] )->serialize() ),
				$title
			);
			$this->assertEquals(
				array_keys( $memory->loadAuthors( (int)$mem['id'] ) ),
				array_keys( $this->store->loadAuthors( (int)$sql['id'] ) )
			);
		}

		// Importing again skips the sessions
		$importer = new MongoSessionImporter( $this->store );
		foreach ( ( new MongoExportReader( fopen( $fixture, 'rb' ) ) )->documents() as $doc ) {
			$this->assertSame( 'skipped', $importer->importDocument( $doc )['status'] );
		}
	}
}
