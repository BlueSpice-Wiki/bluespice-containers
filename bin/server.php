<?php

use MediaWiki\Extension\CollabPads\Backend\Acl\HttpAclClient;
use MediaWiki\Extension\CollabPads\Backend\Db\ConnectionFactory;
use MediaWiki\Extension\CollabPads\Backend\Db\DbConfig;
use MediaWiki\Extension\CollabPads\Backend\Db\Migrator;
use MediaWiki\Extension\CollabPads\Backend\Rebaser;
use MediaWiki\Extension\CollabPads\Backend\Server\CollabServer;
use MediaWiki\Extension\CollabPads\Backend\Server\HealthServer;
use MediaWiki\Extension\CollabPads\Backend\Session\SessionManager;
use MediaWiki\Extension\CollabPads\Backend\Storage\ChangeWriter;
use MediaWiki\Extension\CollabPads\Backend\Storage\SqlSessionStore;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Ratchet\Http\HttpServer;
use Ratchet\Server\IoServer;
use Ratchet\WebSocket\WsServer;
use React\EventLoop\Loop;
use React\Http\Browser;
use React\Http\HttpServer as ReactHttpServer;
use React\Socket\Connector;
use React\Socket\SocketServer;

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
$config = require dirname( __DIR__ ) . '/config.php';

$logger = new Logger( 'collabpads-backend' );
$logLevel = strtolower( (string)( $config['log-level'] ?? 'info' ) );
$logLevel = [ 'warn' => 'warning' ][$logLevel] ?? $logLevel;
$logger->setHandlers( [ new StreamHandler( 'php://stdout', Logger::toMonologLevel( $logLevel ) ) ] );
$logger->pushProcessor( new PsrLogMessageProcessor( null, true ) );

$nodeId = (string)( $config['node-id'] ?? '' );
if ( $nodeId === '' ) {
	$nodeId = gethostname();
	$logger->warning( 'No node ID configured, using the host name {nodeId}. Set a stable node ID, so that ' .
		'sessions leased before a crash can be taken over at once after a restart.', [ 'nodeId' => $nodeId ] );
}
$port = (int)( $config['port'] ?? 8081 );
$healthPort = (int)( $config['health-port'] ?? 0 );
$flushIntervalMs = max( 10, (int)( $config['flush-interval-ms'] ?? 100 ) );
$leaseSeconds = max( 10, (int)( $config['lease-seconds'] ?? 30 ) );
$purgeAfterDays = (int)( $config['purge-after-days'] ?? 0 );

// Database: connect (with retries while the database starts) and migrate the schema
$dbConfig = DbConfig::fromArray( $config );
for ( $attempt = 1; ; $attempt++ ) {
	try {
		$logger->info( 'Connecting to {type} database {name} on {host}', [
			'type' => $dbConfig->type, 'name' => $dbConfig->name, 'host' => $dbConfig->host
		] );
		$pdo = ConnectionFactory::create( $dbConfig );
		break;
	} catch ( PDOException $e ) {
		$logger->error( 'Database not available: {message}', [ 'message' => $e->getMessage() ] );
		if ( $attempt >= 10 ) {
			exit( 1 );
		}
		sleep( 5 );
	} catch ( RuntimeException $e ) {
		// Configuration error, e.g. missing PostgreSQL schema: retrying does not help
		$logger->error( 'Database not usable: {message}', [ 'message' => $e->getMessage() ] );
		exit( 1 );
	}
}
if ( $config['migrate-on-start'] ?? true ) {
	$applied = ( new Migrator( $pdo, $dbConfig, $logger ) )->migrate();
	$logger->info( 'Schema up to date; applied now: {applied}', [ 'applied' => implode( ', ', $applied ) ?: 'none' ] );
}
$store = new SqlSessionStore( $dbConfig, $pdo, $logger );

$writer = new ChangeWriter( $store, $logger, $nodeId );
$sessions = new SessionManager( $store, $writer, $logger, [
	'nodeId' => $nodeId,
	'leaseSeconds' => $leaseSeconds,
	'historyMemoryLimit' => (int)( $config['history-memory-limit'] ?? 5000 ),
	'idleSeconds' => (int)( $config['idle-seconds'] ?? 60 ),
] );
$sessions->releaseStaleLeases();

// Non-blocking HTTP client for the wiki's ACL endpoint
$httpOptions = is_array( $config['http-client-options'] ?? null ) ? $config['http-client-options'] : [];
$connectorOptions = [ 'timeout' => (float)( $httpOptions['connect_timeout'] ?? 5 ) ];
if ( ( $httpOptions['verify'] ?? true ) === false ) {
	$connectorOptions['tls'] = [ 'verify_peer' => false, 'verify_peer_name' => false ];
}
$browser = ( new Browser( new Connector( $connectorOptions ) ) )
	->withTimeout( (float)( $httpOptions['timeout'] ?? 10 ) );
$acl = new HttpAclClient( $browser, (string)$config['baseurl'], $logger );

$rebaser = new Rebaser();
$rebaser->setLogger( $logger );
$app = new CollabServer( $sessions, $acl, $rebaser, $logger, [
	'serverId' => $config['server-id'] ?? 'mediawiki-collabpads-backend',
	'pingInterval' => (int)( $config['ping-interval'] ?? 25000 ),
	'pingTimeout' => (int)( $config['ping-timeout'] ?? 5000 ),
] );

$loop = Loop::get();
$socket = new SocketServer( ( $config['request-ip'] ?? '0.0.0.0' ) . ':' . $port, [], $loop );
new IoServer( new HttpServer( new WsServer( $app ) ), $socket, $loop );
$logger->info( 'Node {node} listening on port {port}', [ 'node' => $nodeId, 'port' => $port ] );

$health = new HealthServer( $app, $sessions, $writer );
if ( $healthPort > 0 ) {
	$healthSocket = new SocketServer( '0.0.0.0:' . $healthPort, [], $loop );
	( new ReactHttpServer( $health ) )->listen( $healthSocket );
	$logger->info( 'Health endpoint on port {port}', [ 'port' => $healthPort ] );
}

// Periodic work
$loop->addPeriodicTimer( $flushIntervalMs / 1000, static fn () => $writer->flush() );
$loop->addPeriodicTimer( $leaseSeconds / 3, static fn () => $sessions->renewLeases() );
$loop->addPeriodicTimer( 10, static fn () => $sessions->unloadIdleSessions() );
$loop->addPeriodicTimer( 5, static fn () => $app->closeStaleConnections() );
// Event loop lag: how much later than scheduled a 100 ms timer fires
$lastTick = hrtime( true );
$loop->addPeriodicTimer( 0.1, static function () use ( &$lastTick, $app ) {
	$now = hrtime( true );
	$app->recordLoopLag( max( 0, ( $now - $lastTick ) / 1e6 - 100 ) );
	$lastTick = $now;
} );
if ( $purgeAfterDays > 0 ) {
	$loop->addPeriodicTimer( 3600, static function () use ( $sessions, $purgeAfterDays, $logger ) {
		try {
			$sessions->purgeAbandonedSessions( $purgeAfterDays * 86400 );
		} catch ( Throwable $e ) {
			$logger->error( 'Purge failed: {message}', [ 'message' => $e->getMessage() ] );
		}
	} );
}

// Graceful shutdown: close connections, write pending changes, release leases
$shutdown = static function ( int $signal ) use ( $loop, $app, $sessions, $writer, $health, $socket, $logger ) {
	$logger->info( 'Received signal {signal}, shutting down', [ 'signal' => $signal ] );
	$health->setShuttingDown();
	$socket->close();
	$app->shutdown();
	for ( $i = 0; $i < 5 && !$writer->flush(); $i++ ) {
		usleep( 500000 );
	}
	if ( $writer->getQueueLength() ) {
		$logger->error( '{count} changes could not be written', [ 'count' => $writer->getQueueLength() ] );
	}
	$sessions->unloadIdleSessions( true );
	$loop->stop();
};
if ( function_exists( 'pcntl_signal' ) ) {
	$loop->addSignal( SIGTERM, $shutdown );
	$loop->addSignal( SIGINT, $shutdown );
} else {
	$logger->warning( 'ext-pcntl missing: no graceful shutdown on SIGTERM' );
}

$loop->run();
