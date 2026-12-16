<?php

/**
 * Benchmark of the change-log write path (SqlSessionStore::appendChanges)
 * and of session loading, against a real database.
 *
 * Simulates the write-behind flushes of one backend node: every flush writes
 * the changes of all active sessions accumulated during one interval.
 *
 * Configured with COLLABPADS_TEST_DB_* environment variables like the
 * integration tests. Usage (see tests/run-bench.sh):
 *   php tests/bench/dbbench.php [flushes per batch size] [payload bytes]
 */

use MediaWiki\Extension\CollabPads\Backend\Db\ConnectionFactory;
use MediaWiki\Extension\CollabPads\Backend\Db\DbConfig;
use MediaWiki\Extension\CollabPads\Backend\Db\Migrator;
use MediaWiki\Extension\CollabPads\Backend\Storage\PendingChange;
use MediaWiki\Extension\CollabPads\Backend\Storage\SqlSessionStore;
use Psr\Log\NullLogger;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$flushes = (int)( $argv[1] ?? 200 );
$payloadBytes = (int)( $argv[2] ?? 120 );

$config = DbConfig::fromArray( [
	'db-type' => getenv( 'COLLABPADS_TEST_DB_TYPE' ),
	'db-host' => getenv( 'COLLABPADS_TEST_DB_HOST' ),
	'db-port' => (int)getenv( 'COLLABPADS_TEST_DB_PORT' ),
	'db-name' => getenv( 'COLLABPADS_TEST_DB_NAME' ),
	'db-user' => getenv( 'COLLABPADS_TEST_DB_USER' ),
	'db-password' => getenv( 'COLLABPADS_TEST_DB_PASSWORD' ),
	'db-prefix' => 'bench_',
	'db-schema' => 'public',
] );
$pdo = ConnectionFactory::create( $config );
foreach ( [ 'session', 'author', 'change', 'schema' ] as $table ) {
	$pdo->exec( 'DROP TABLE IF EXISTS ' . $config->table( "collabpadsbackend_$table" ) );
}
( new Migrator( $pdo, $config, new NullLogger() ) )->migrate();
$store = new SqlSessionStore( $config, $pdo, new NullLogger() );

/**
 * @param array $values
 * @param float $p
 * @return float
 */
function wfBenchPercentile( array $values, float $p ): float {
	sort( $values );
	return round( $values[min( count( $values ) - 1, (int)floor( $p / 100 * count( $values ) ) )], 2 );
}

/**
 * A pending change with a payload of about $bytes bytes, like a typical
 * typing transaction: {"transactions":[{"o":[123,["","abc"],456],"a":7}]}
 *
 * @param int $sessionId
 * @param int $seq
 * @param int $bytes
 * @return PendingChange
 */
function wfBenchMakeChange( int $sessionId, int $seq, int $bytes ): PendingChange {
	$change = ( new ReflectionClass( PendingChange::class ) )->newInstanceWithoutConstructor();
	$change->sessionId = $sessionId;
	$change->seq = $seq;
	$change->length = 1;
	$change->authorId = 1 + $seq % 5;
	$filler = str_repeat( 'x', max( 1, $bytes - 50 ) );
	$change->payload = '{"transactions":[{"o":[' . $seq . ',["","' . $filler . '"],100],"a":1}]}';
	$change->created = time();
	return $change;
}

echo "Database: {$config->type}, flushes per batch size: $flushes, payload ~$payloadBytes bytes\n\n";
printf( "%-14s %-10s %10s %10s %10s %12s\n", 'changes/flush', 'sessions', 'avg ms', 'p95 ms', 'max ms', 'changes/s' );

$sessionIds = [];
$seqs = [];
foreach ( [ 1, 10, 50, 100, 250, 500, 1000, 2500 ] as $batchSize ) {
	$sessions = max( 1, intdiv( $batchSize, 2 ) );
	while ( count( $sessionIds ) < $sessions ) {
		$row = $store->createSession( '/w', 0, 'Bench ' . count( $sessionIds ), 'x', 1 );
		$sessionIds[] = (int)$row['id'];
		$seqs[] = 0;
	}
	$times = [];
	for ( $f = 0; $f < $flushes; $f++ ) {
		$batch = [];
		for ( $i = 0; $i < $batchSize; $i++ ) {
			$s = $i % $sessions;
			$batch[] = wfBenchMakeChange( $sessionIds[$s], $seqs[$s]++, $payloadBytes );
		}
		$started = hrtime( true );
		$store->appendChanges( $batch );
		$times[] = ( hrtime( true ) - $started ) / 1e6;
	}
	$avg = array_sum( $times ) / count( $times );
	printf( "%-14d %-10d %10.2f %10.2f %10.2f %12d\n", $batchSize, $sessions, $avg, wfBenchPercentile( $times, 95 ),
		max( $times ), $batchSize / ( $avg / 1000 ) );
}

// Loading a session (join of the first author): history of N changes
echo "\nLoading history (first join of a session):\n";
printf( "%-14s %10s %10s\n", 'changes', 'avg ms', 'max ms' );
foreach ( [ 100, 1000, 5000, 20000 ] as $length ) {
	$row = $store->createSession( '/w', 0, "Load $length", 'x', 1 );
	$id = (int)$row['id'];
	$batch = [];
	for ( $seq = 0; $seq < $length; $seq++ ) {
		$batch[] = wfBenchMakeChange( $id, $seq, $payloadBytes );
	}
	foreach ( array_chunk( $batch, 1000 ) as $chunk ) {
		$store->appendChanges( $chunk );
	}
	$times = [];
	for ( $i = 0; $i < 5; $i++ ) {
		$started = hrtime( true );
		$store->loadHistory( $id );
		$times[] = ( hrtime( true ) - $started ) / 1e6;
	}
	printf( "%-14d %10.1f %10.1f\n", $length, array_sum( $times ) / count( $times ), max( $times ) );
}

// Lease renewal of all sessions of a node
$store->releaseSessions( 'bench' );
foreach ( $sessionIds as $id ) {
	$store->claimSession( $id, 'bench', 30 );
}
$started = hrtime( true );
$store->renewLeases( 'bench', $sessionIds, 30 );
printf( "\nLease renewal for %d sessions: %.1f ms\n", count( $sessionIds ), ( hrtime( true ) - $started ) / 1e6 );

foreach ( [ 'session', 'author', 'change', 'schema' ] as $table ) {
	$pdo->exec( 'DROP TABLE IF EXISTS ' . $config->table( "collabpadsbackend_$table" ) );
}
