<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Server;

use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Rebaser;
use MediaWiki\Extension\CollabPads\Backend\Server\CollabServer;
use MediaWiki\Extension\CollabPads\Backend\Session\SessionManager;
use MediaWiki\Extension\CollabPads\Backend\Storage\ChangeWriter;
use MediaWiki\Extension\CollabPads\Backend\Storage\InMemorySessionStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\Extension\CollabPads\Backend\Server\CollabServer
 * @covers \MediaWiki\Extension\CollabPads\Backend\Server\Protocol
 * @covers \MediaWiki\Extension\CollabPads\Backend\Session\SessionManager
 * @covers \MediaWiki\Extension\CollabPads\Backend\Storage\ChangeWriter
 */
class CollabServerTest extends TestCase {

	/** @var InMemorySessionStore */
	private InMemorySessionStore $store;

	/** @var ChangeWriter */
	private ChangeWriter $writer;

	/** @var SessionManager */
	private SessionManager $sessions;

	/** @var FakeAclClient */
	private FakeAclClient $acl;

	/** @var CollabServer */
	private CollabServer $server;

	/** @var float */
	private float $now = 1000000.0;

	/**
	 * @param int $historyMemoryLimit
	 */
	private function setUpServer( int $historyMemoryLimit = 5000 ): void {
		$clock = fn () => $this->now;
		$this->store = new InMemorySessionStore();
		$this->store->now = (int)$this->now;
		$this->writer = new ChangeWriter( $this->store, new NullLogger(), 'node1' );
		$this->sessions = new SessionManager( $this->store, $this->writer, new NullLogger(), [
			'nodeId' => 'node1', 'historyMemoryLimit' => $historyMemoryLimit, 'clock' => $clock,
		] );
		$this->acl = new FakeAclClient();
		$this->server = new CollabServer( $this->sessions, $this->acl, new Rebaser(), new NullLogger(), [
			'clock' => $clock, 'serverId' => 'test-server',
		] );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->setUpServer();
	}

	/**
	 * @param int $user
	 * @param array $extraQuery
	 * @param string $page
	 * @return FakeConnection
	 */
	private function connect( int $user, array $extraQuery = [], string $page = 'Test page' ): FakeConnection {
		$conn = new FakeConnection( [ 'docName' => "/w|a$user|$page", 'EIO' => 3, 'transport' => 'websocket' ]
			+ $extraQuery );
		$this->server->onOpen( $conn );
		return $conn;
	}

	/**
	 * @param FakeConnection $conn
	 * @param string $name
	 * @param mixed $data
	 */
	private function emit( FakeConnection $conn, string $name, $data = null ): void {
		$args = $data === null ? [ $name ] : [ $name, $data ];
		$this->server->onMessage( $conn, '42' . JsonCodec::encode( $args ) );
	}

	/**
	 * @param int $start
	 * @param int $authorId
	 * @param string $text
	 * @param int $offset
	 * @param int $docLength
	 * @return array Serialized change inserting $text
	 */
	private function insertion( int $start, int $authorId, string $text, int $offset, int $docLength ): array {
		$ops = [];
		if ( $offset ) {
			$ops[] = $offset;
		}
		$ops[] = [ [], JsonCodec::splitCodeUnits( $text ) ];
		if ( $docLength - $offset ) {
			$ops[] = $docLength - $offset;
		}
		return [ 'start' => $start, 'transactions' => [ [ 'o' => $ops, 'a' => $authorId ] ] ];
	}

	public function testJoinHandshake() {
		$conn = $this->connect( 1 );
		$this->assertFalse( $conn->closed );
		$this->assertStringStartsWith( '0{', $conn->sent[0] );
		$open = json_decode( substr( $conn->sent[0], 1 ), true );
		$this->assertSame( 25000, $open['pingInterval'] );
		$this->assertSame( '40', $conn->sent[1] );
		$this->assertSame( [ 'registered', 'initDoc' ], $conn->eventNames() );

		$registered = $conn->eventData( 'registered' )[0];
		$this->assertSame( 'test-server', $registered['serverId'] );
		$this->assertSame( 1, $registered['authorId'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $registered['token'] );

		$initDoc = $conn->eventData( 'initDoc' )[0];
		$this->assertSame( 0, $initDoc['history']['start'] );
		$this->assertSame( [], $initDoc['history']['transactions'] );
		$this->assertSame( 'User1', $initDoc['authors'][1]['name'] );
		$this->assertSame( 'Real Name 1', $initDoc['authors'][1]['realName'] );
		// Empty authors must be a JSON object
		$this->assertStringNotContainsString( '"authors":[]', $conn->sent[3] );

		$this->assertSame( [ [ '/w', 'a1', 'Test page' ] ], $this->acl->calls );
	}

	public static function provideInvalidDocNames(): array {
		return [
			'no separators' => [ 'Test' ],
			'bad script path' => [ '@evil.example|a1|Test' ],
			'traversal' => [ '/w/..|a1|Test' ],
			'non-hex token' => [ '/w|zz|Test' ],
			'empty token' => [ '/w||Test' ],
			'empty page' => [ '/w|a1|' ],
		];
	}

	/**
	 * @dataProvider provideInvalidDocNames
	 * @param string $docName
	 */
	public function testInvalidDocNameIsRejected( string $docName ) {
		$conn = new FakeConnection( [ 'docName' => $docName ] );
		$this->server->onOpen( $conn );
		$this->assertTrue( $conn->closed );
		$this->assertSame( [], $this->acl->calls );
	}

	public function testAccessDenied() {
		$conn = new FakeConnection( [ 'docName' => '/w|abcdef|Test' ] );
		$this->server->onOpen( $conn );
		$this->assertTrue( $conn->closed );
		$this->assertSame( [], $conn->events() );
		$this->assertSame( [], $this->store->sessions );
	}

	public function testPingIsAnsweredWhileAclCheckIsPending() {
		$this->acl->defer = true;
		$conn = $this->connect( 1 );
		$this->server->onMessage( $conn, '2' );
		$this->assertSame( '3', end( $conn->sent ) );
		$this->assertSame( [], $conn->events() );
		$this->acl->resolveAll();
		$this->assertSame( [ 'registered', 'initDoc' ], $conn->eventNames() );
	}

	public function testClosedBeforeAclAnswer() {
		$this->acl->defer = true;
		$conn = $this->connect( 1 );
		$this->server->onClose( $conn );
		$this->acl->resolveAll();
		$this->assertSame( [], $conn->events() );
		$this->assertSame( [], $this->sessions->getSessions() );
	}

	public function testChangeIsBroadcastPersistedAndSentToLaterJoiners() {
		$a = $this->connect( 1 );
		$b = $this->connect( 2 );
		$this->assertSame( 2, $b->eventData( 'registered' )[0]['authorId'] );

		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 0, 1, 'Hi 😀', 0, 0 ) ] );
		$changeA = $a->eventData( 'newChange' );
		$changeB = $b->eventData( 'newChange' );
		$this->assertCount( 1, $changeA );
		$this->assertEquals( $changeA, $changeB );
		$this->assertSame( 0, $changeA[0]['start'] );

		$this->assertTrue( $this->writer->flush() );
		$this->assertCount( 1, $this->store->changes[1] );

		$c = $this->connect( 3 );
		$initDoc = $c->eventData( 'initDoc' )[0];
		$this->assertCount( 1, $initDoc['history']['transactions'] );
		// The emoji is sent as two UTF-16 code units
		$this->assertStringContainsString( '\ud83d', $c->sent[3] );
		$this->assertCount( 3, $initDoc['authors'] );
	}

	public function testConcurrentChangesAreRebased() {
		$a = $this->connect( 1 );
		$b = $this->connect( 2 );
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 0, 1, 'abc', 0, 0 ) ] );
		// Both insert at the end of "abc", based on history length 1
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 1, 1, 'X', 3, 3 ) ] );
		$this->emit( $b, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 1, 2, 'Y', 3, 3 ) ] );
		$changes = $b->eventData( 'newChange' );
		$this->assertCount( 3, $changes );
		$this->assertSame( 2, $changes[2]['start'] );
		$state = $this->sessions->getSession( 1 );
		$this->assertSame( 3, $state->getHeadLength() );
	}

	public function testForgedAuthorIsReplaced() {
		$a = $this->connect( 1 );
		$this->connect( 2 );
		$change = $this->insertion( 0, 2, 'abc', 0, 0 );
		$change['selections'] = [ 2 => [ 'type' => 'null' ] ];
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $change ] );
		$newChange = $a->eventData( 'newChange' )[0];
		$this->assertSame( 1, $newChange['transactions'][0]['a'] );
		$this->assertArrayNotHasKey( 2, (array)( $newChange['selections'] ?? [] ) );
	}

	public function testMalformedChangeIsIgnored() {
		$a = $this->connect( 1 );
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => [ 'transactions' => 'x' ] ] );
		$this->emit( $a, 'submitChange', 'garbage' );
		$this->server->onMessage( $a, '42["submitChange",{"change":' );
		$this->assertSame( [], $a->eventData( 'newChange' ) );
		$this->assertFalse( $a->closed );
	}

	public function testAuthorChangeAndDisconnect() {
		$a = $this->connect( 1 );
		$b = $this->connect( 2 );
		$this->emit( $b, 'changeAuthor', [ 'name' => 'Mallory', 'color' => 'ff0000', 'realName' => 'Bee' ] );
		$change = $a->eventData( 'authorChange' )[0];
		$this->assertSame( 2, $change['authorId'] );
		$this->assertSame( [ 'name' => 'User2', 'realName' => 'Bee', 'color' => 'ff0000' ], $change['authorData'] );
		// Written behind, not while handling the message
		$this->assertSame( 0, $this->store->updateAuthorCalls );
		$this->writer->flush();
		$this->assertSame( 'ff0000', $this->store->authors[1][2][2] );

		$this->emit( $b, 'changeAuthor', [ 'color' => 'url(javascript:alert(1))' ] );
		$this->assertSame( 'ff0000', $a->eventData( 'authorChange' )[1]['authorData']['color'] );

		$this->server->onMessage( $b, '41' );
		$this->assertTrue( $b->closed );
		$this->assertSame( [ 2 ], $a->eventData( 'authorDisconnect' ) );
	}

	public function testSaveRevisionGoesToOthers() {
		$a = $this->connect( 1 );
		$b = $this->connect( 2 );
		$this->emit( $a, 'saveRevision' );
		$this->assertSame( [], $a->eventData( 'saveRevision' ) );
		$this->assertSame( [ 1 ], $b->eventData( 'saveRevision' ) );
	}

	public function testSecondConnectionOfSameUserIsRefused() {
		$a = $this->connect( 1 );
		$a2 = $this->connect( 1 );
		$this->assertSame( [ 'alreadyLoggedIn' ], $a2->eventNames() );
		$this->assertFalse( $a->closed );
		// The refused connection does not count as the author's connection
		$this->server->onClose( $a2 );
		$b = $this->connect( 2 );
		$this->emit( $a, 'saveRevision' );
		$this->assertSame( [ 1 ], $b->eventData( 'saveRevision' ) );
	}

	public function testReconnectWithTokenTakesOverConnection() {
		$a = $this->connect( 1 );
		$b = $this->connect( 2 );
		$registered = $a->eventData( 'registered' )[0];
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 0, 1, 'abc', 0, 0 ) ] );

		$a2 = $this->connect( 1, [ 'authorId' => 1, 'token' => $registered['token'] ] );
		$this->assertTrue( $a->closed );
		$this->assertSame( [ 'registered', 'initDoc' ], $a2->eventNames() );
		$this->assertCount( 1, $a2->eventData( 'initDoc' )[0]['history']['transactions'] );
		// No "left" notification for a takeover
		$this->assertSame( [], $b->eventData( 'authorDisconnect' ) );

		$a3 = $this->connect( 1, [ 'authorId' => 1, 'token' => str_repeat( '0', 32 ) ] );
		$this->assertSame( [ 'alreadyLoggedIn' ], $a3->eventNames() );
	}

	public function testDeleteSession() {
		$a = $this->connect( 1 );
		$b = $this->connect( 2 );
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 0, 1, 'abc', 0, 0 ) ] );
		$this->emit( $a, 'deleteSession' );
		$this->assertSame( [ 1 ], $a->eventData( 'deleteSession' ) );
		$this->assertSame( [ 1 ], $b->eventData( 'deleteSession' ) );
		$this->assertSame( [], $this->store->sessions );
		$this->assertSame( 0, $this->writer->getQueueLength() );

		$c = $this->connect( 3 );
		$this->assertSame( [], $c->eventData( 'initDoc' )[0]['history']['transactions'] );
	}

	public function testFailedDeleteKeepsSession() {
		$a = $this->connect( 1 );
		$b = $this->connect( 2 );
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 0, 1, 'abc', 0, 0 ) ] );
		$this->store->failDeletes = true;
		$this->emit( $a, 'deleteSession' );
		$this->assertSame( [], $a->eventData( 'deleteSession' ) );
		$this->assertSame( [], $b->eventData( 'deleteSession' ) );
		$this->assertSame( 1, $this->writer->getQueueLength() );

		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 1, 1, 'd', 3, 3 ) ] );
		$this->assertCount( 2, $b->eventData( 'newChange' ) );
		$this->writer->flush();
		$this->assertSame( [ 0, 1 ], array_keys( $this->store->changes[1] ) );
	}

	public function testUnwritableChangesCloseSession() {
		$a = $this->connect( 1 );
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 0, 1, 'abc', 0, 0 ) ] );
		// Conflicting row, e.g. written by another node
		$this->store->changes[1][0] = [ 1, 1, '{}' ];
		$this->assertFalse( $this->writer->flush() );
		$this->assertTrue( $a->closed );
		$this->assertNull( $this->sessions->getSession( 1 ) );
		$this->assertNull( $this->store->sessions[1]['node'] );
		$this->assertSame( 1, $this->sessions->getStats()['sessionsFailed'] );
	}

	public function testStaleConnectionsAreClosed() {
		$a = $this->connect( 1 );
		$b = $this->connect( 2 );
		$this->now += 20;
		$this->server->onMessage( $b, '2' );
		$this->now += 20;
		$this->server->closeStaleConnections();
		$this->assertTrue( $a->closed );
		$this->assertFalse( $b->closed );
		$this->assertSame( [ 1 ], $b->eventData( 'authorDisconnect' ) );
	}

	public function testInitDocListsContributorsIncludingAuthorsWhoLeft() {
		$a = $this->connect( 1 );
		$this->assertSame( [], $a->eventData( 'initDoc' )[0]['contributors'] );
		$b = $this->connect( 2 );
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 0, 1, 'abc', 0, 0 ) ] );
		// A selection-only change does not count
		$selection = [ 'type' => 'linear', 'range' => [ 'type' => 'range', 'from' => 1, 'to' => 1 ] ];
		$this->emit( $b, 'submitChange', [ 'backtrack' => 0, 'change' => [
			'start' => 1, 'transactions' => [], 'selections' => [ 2 => $selection ]
		] ] );
		$this->server->onClose( $a );

		$c = $this->connect( 3 );
		$this->assertSame( [ 'User1' ], $c->eventData( 'initDoc' )[0]['contributors'] );

		// Also after reloading the session from the store
		$this->server->onClose( $b );
		$this->server->onClose( $c );
		$this->writer->flush();
		$this->now += 120;
		$this->assertSame( 1, $this->sessions->unloadIdleSessions() );
		$d = $this->connect( 4 );
		$this->assertSame( [ 'User1' ], $d->eventData( 'initDoc' )[0]['contributors'] );
	}

	public function testIdleSessionIsUnloadedAndReloaded() {
		$a = $this->connect( 1 );
		$this->emit( $a, 'submitChange', [ 'backtrack' => 0, 'change' => $this->insertion( 0, 1, 'abc', 0, 0 ) ] );
		$this->server->onClose( $a );
		$this->now += 120;
		// Not written yet: stays loaded
		$this->assertSame( 0, $this->sessions->unloadIdleSessions() );
		$this->writer->flush();
		$this->assertSame( 1, $this->sessions->unloadIdleSessions() );
		$this->assertNull( $this->store->sessions[1]['node'] );

		$b = $this->connect( 2 );
		$this->assertCount( 1, $b->eventData( 'initDoc' )[0]['history']['transactions'] );
	}

	public function testLostLeaseClosesConnections() {
		$a = $this->connect( 1 );
		$this->store->sessions[1]['node'] = 'node2';
		$this->sessions->renewLeases();
		$this->assertTrue( $a->closed );
		$this->assertNull( $this->sessions->getSession( 1 ) );
	}

	public function testSessionLeasedByOtherNodeIsRefused() {
		$this->store->createSession( '/w', 0, 'Test_page', 'x', 1 );
		$this->store->claimSession( 1, 'node2', 30 );
		$a = $this->connect( 1 );
		$this->assertTrue( $a->closed );
		$this->assertSame( [], $a->events() );
	}

	public function testShutdown() {
		$a = $this->connect( 1 );
		$this->server->shutdown();
		$this->assertTrue( $a->closed );
		$this->assertSame( '41', end( $a->sent ) );
		$b = $this->connect( 2 );
		$this->assertTrue( $b->closed );
	}

	public static function provideScenarios(): array {
		$cases = [];
		foreach ( [ 'scenario-003', 'scenario-017', 'scenario-042' ] as $name ) {
			$cases[$name] = [ __DIR__ . "/../fixtures/rebase/$name.json" ];
		}
		return $cases;
	}

	/**
	 * Replay recorded VE sessions through the whole server with a tiny
	 * in-memory history limit, so that trimming and reloading from the store
	 * happen all the time
	 *
	 * @dataProvider provideScenarios
	 * @param string $file
	 */
	public function testScenarioReplayWithTrimmedHistory( string $file ) {
		$this->setUpServer( 3 );
		$scenario = JsonCodec::decode( file_get_contents( $file ) );
		$conns = [];
		for ( $i = 1; $i <= $scenario['clientCount']; $i++ ) {
			$conns[$i] = $this->connect( $i );
			$this->assertSame( $i, $conns[$i]->eventData( 'registered' )[0]['authorId'] );
		}
		$observer = $conns[1];
		$expected = [];
		foreach ( $scenario['log'] as $entry ) {
			$this->emit( $conns[$entry['authorId']], 'submitChange', [
				'backtrack' => $entry['backtrack'], 'change' => $entry['change']
			] );
			$this->writer->flush();
			$applied = Change::deserialize( $entry['applied'] );
			if ( !$applied->isEmpty() ) {
				// Includes selection-only changes, as upstream VE broadcasts them too
				$expected[] = $applied->serialize();
			}
		}
		$actual = array_map(
			static fn ( $data ) => Change::deserialize( $data )->serialize(),
			$observer->eventData( 'newChange' )
		);
		$this->assertEquals( JsonCodec::encode( $expected ), JsonCodec::encode( $actual ) );

		$final = Change::deserialize( $scenario['finalHistory'] );
		$fromStore = $this->store->loadHistory( 1 );
		$this->assertSame(
			JsonCodec::encode( $final->getTransactions() ), JsonCodec::encode( $fromStore->getTransactions() )
		);
		$late = $this->connect( 99 );
		$initDoc = Change::deserialize( $late->eventData( 'initDoc' )[0]['history'] );
		$this->assertSame(
			JsonCodec::encode( $final->getTransactions() ), JsonCodec::encode( $initDoc->getTransactions() )
		);
		$this->assertLessThan( $final->getLength(), $this->sessions->getSession( 1 )->history->getLength() );
		// Trimming and reloading did happen
		$this->assertGreaterThanOrEqual( 1, $this->sessions->getStats()['historyReloads'] );
		$this->assertSame( 1, $this->sessions->getStats()['initDocDbReads'] );
	}
}
