<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Storage;

use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Model\Transaction;
use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;
use MediaWiki\Extension\CollabPads\Backend\Storage\ChangeWriter;
use MediaWiki\Extension\CollabPads\Backend\Storage\InMemorySessionStore;
use MediaWiki\Extension\CollabPads\Backend\Storage\PendingChange;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\Extension\CollabPads\Backend\Storage\ChangeWriter
 * @covers \MediaWiki\Extension\CollabPads\Backend\Storage\PendingChange
 * @covers \MediaWiki\Extension\CollabPads\Backend\Storage\InMemorySessionStore
 */
class ChangeWriterTest extends TestCase {

	/**
	 * @param int $sessionId
	 * @param int $seq
	 * @return PendingChange
	 */
	private function change( int $sessionId, int $seq ): PendingChange {
		$tx = new Transaction( [ [ 'type' => 'replace', 'remove' => [], 'insert' => [ 'x' ] ] ], 1 );
		return new PendingChange( $sessionId, 1, new Change( $seq, [ $tx ] ) );
	}

	public function testBatchesAndReportsPersistedLength() {
		$store = new InMemorySessionStore();
		$writer = new ChangeWriter( $store, new NullLogger() );
		$persisted = [];
		$writer->addPersistedListener( static function ( $sessionId, $length ) use ( &$persisted ) {
			$persisted[$sessionId] = $length;
		} );
		$this->assertTrue( $writer->flush() );
		$this->assertSame( 0, $store->appendCalls );

		$writer->enqueue( $this->change( 1, 0 ) );
		$writer->enqueue( $this->change( 1, 1 ) );
		$writer->enqueue( $this->change( 2, 0 ) );
		$this->assertTrue( $writer->hasPending( 1 ) );
		$this->assertTrue( $writer->flush() );
		$this->assertSame( 1, $store->appendCalls );
		$this->assertSame( [ 1 => 2, 2 => 1 ], $persisted );
		$this->assertSame( 0, $writer->getQueueLength() );
		$this->assertSame( 3, $writer->getStats()['changesWritten'] );
	}

	public function testFailedWritesAreRetried() {
		$store = new InMemorySessionStore();
		$writer = new ChangeWriter( $store, new NullLogger() );
		$writer->enqueue( $this->change( 1, 0 ) );
		$store->failWrites = true;
		$this->assertFalse( $writer->flush() );
		$this->assertSame( 1, $writer->getQueueLength() );
		$writer->enqueue( $this->change( 1, 1 ) );
		$store->failWrites = false;
		$this->assertTrue( $writer->flush() );
		$this->assertSame( [ 0, 1 ], array_keys( $store->changes[1] ) );
		$this->assertSame( 1, $writer->getStats()['failedFlushes'] );
	}

	public function testUnwritableSessionIsDroppedWithoutBlockingOthers() {
		$store = new InMemorySessionStore();
		$writer = new ChangeWriter( $store, new NullLogger() );
		$failed = [];
		$writer->addFailedListener( static function ( $sessionId, $count, $error ) use ( &$failed ) {
			$failed[$sessionId] = $count;
		} );
		// Session 1 already has seq 0: duplicate key, retrying can not help
		$store->changes[1][0] = [ 1, 1, '{}' ];
		$writer->enqueue( $this->change( 1, 0 ) );
		$writer->enqueue( $this->change( 2, 0 ) );
		$writer->enqueue( $this->change( 1, 1 ) );
		$this->assertFalse( $writer->flush() );
		$this->assertArrayHasKey( 0, $store->changes[2] );
		$this->assertArrayNotHasKey( 1, $store->changes[1] );
		$this->assertSame( 0, $writer->getQueueLength() );
		$this->assertSame( [ 1 => 2 ], $failed );
		$this->assertSame( 2, $writer->getStats()['changesDropped'] );
		// Not retried
		$calls = $store->appendCalls;
		$this->assertTrue( $writer->flush() );
		$this->assertSame( $calls, $store->appendCalls );
	}

	public function testWritesAreFencedByLease() {
		$store = new InMemorySessionStore();
		$store->createSession( '/w', 0, 'A', 't', 1 );
		$store->createSession( '/w', 0, 'B', 't', 1 );
		$store->claimSession( 1, 'node1', 30 );
		$store->claimSession( 2, 'node2', 30 );
		$writer = new ChangeWriter( $store, new NullLogger(), 'node1' );
		$failed = [];
		$writer->addFailedListener( static function ( $sessionId, $count ) use ( &$failed ) {
			$failed[$sessionId] = $count;
		} );
		$writer->enqueue( $this->change( 1, 0 ) );
		$writer->enqueue( $this->change( 2, 0 ) );
		$this->assertFalse( $writer->flush() );
		$this->assertArrayHasKey( 0, $store->changes[1] );
		$this->assertSame( [], $store->changes[2] );
		$this->assertSame( [ 2 => 1 ], $failed );
	}

	public function testAuthorUpdatesAreWrittenBehind() {
		$store = new InMemorySessionStore();
		$writer = new ChangeWriter( $store, new NullLogger() );
		$author = new AuthorState( 1, 'User1', '', 'FF0000' );
		$store->insertAuthor( 5, $author );
		$writer->enqueueAuthorUpdate( 5, $author );
		$author->color = '00FF00';
		$writer->enqueueAuthorUpdate( 5, $author );
		$this->assertSame( 0, $store->updateAuthorCalls );
		$this->assertTrue( $writer->hasPending( 5 ) );

		$store->failAuthorWrites = true;
		$this->assertFalse( $writer->flush() );
		$this->assertTrue( $writer->hasPending( 5 ) );
		$store->failAuthorWrites = false;
		$this->assertTrue( $writer->flush() );
		$this->assertFalse( $writer->hasPending( 5 ) );
		$this->assertSame( 2, $store->updateAuthorCalls );
		$this->assertSame( '00FF00', $store->authors[5][1][2] );

		$writer->enqueueAuthorUpdate( 5, $author );
		$writer->discard( 5 );
		$this->assertFalse( $writer->hasPending( 5 ) );
	}

	public function testDiscard() {
		$store = new InMemorySessionStore();
		$writer = new ChangeWriter( $store, new NullLogger() );
		$writer->enqueue( $this->change( 1, 0 ) );
		$writer->enqueue( $this->change( 2, 0 ) );
		$writer->discard( 1 );
		$this->assertFalse( $writer->hasPending( 1 ) );
		$this->assertTrue( $writer->hasPending( 2 ) );
	}

	public function testPayloadRoundTrip() {
		$tx = new Transaction( [
			[ 'type' => 'retain', 'length' => 3 ],
			[ 'type' => 'replace', 'remove' => [], 'insert' => [ "\u{F0000}", 'b' ] ],
		], 4 );
		$change = new Change( 7, [ $tx ] );
		$pending = new PendingChange( 1, 4, $change );
		$this->assertSame( 7, $pending->seq );
		$this->assertSame( 1, $pending->length );
		$this->assertStringNotContainsString( 'start', $pending->payload );
		$decoded = PendingChange::decodePayload( 7, $pending->payload );
		$this->assertEquals( $change->serialize(), $decoded->serialize() );
	}
}
