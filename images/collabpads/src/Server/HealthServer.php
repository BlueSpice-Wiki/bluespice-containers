<?php

namespace MediaWiki\Extension\CollabPads\Backend\Server;

use MediaWiki\Extension\CollabPads\Backend\Session\SessionManager;
use MediaWiki\Extension\CollabPads\Backend\Storage\ChangeWriter;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;

/**
 * Request handler for the internal HTTP endpoint (separate port):
 *
 * - GET /health  JSON status; HTTP 503 while shutting down or when writes fail
 * - GET /metrics Prometheus text format
 */
class HealthServer {

	/** @var CollabServer */
	private CollabServer $server;

	/** @var SessionManager */
	private SessionManager $sessions;

	/** @var ChangeWriter */
	private ChangeWriter $writer;

	/** @var float */
	private float $started;

	/** @var bool */
	private bool $shuttingDown = false;

	/** @var int Queue length above which the node reports itself unhealthy */
	private int $maxQueue;

	/**
	 * @param CollabServer $server
	 * @param SessionManager $sessions
	 * @param ChangeWriter $writer
	 * @param int $maxQueue
	 */
	public function __construct(
		CollabServer $server, SessionManager $sessions, ChangeWriter $writer, int $maxQueue = 10000
	) {
		$this->server = $server;
		$this->sessions = $sessions;
		$this->writer = $writer;
		$this->started = microtime( true );
		$this->maxQueue = $maxQueue;
	}

	public function setShuttingDown(): void {
		$this->shuttingDown = true;
	}

	/**
	 * @param ServerRequestInterface $request
	 * @return Response
	 */
	public function __invoke( ServerRequestInterface $request ): Response {
		$path = $request->getUri()->getPath();
		if ( $request->getMethod() !== 'GET' ) {
			return new Response( 405, [ 'Content-Type' => 'text/plain' ], "Method not allowed\n" );
		}
		if ( $path === '/health' ) {
			return $this->health();
		}
		if ( $path === '/metrics' ) {
			return new Response( 200, [ 'Content-Type' => 'text/plain; version=0.0.4' ], $this->metrics() );
		}
		return new Response( 404, [ 'Content-Type' => 'text/plain' ], "Not found\n" );
	}

	/**
	 * @return array
	 */
	public function getStatus(): array {
		$writer = $this->writer->getStats();
		$status = 'ok';
		if ( $this->shuttingDown ) {
			$status = 'shutting-down';
		} elseif ( $writer['queued'] > $this->maxQueue ) {
			$status = 'degraded';
		}
		return [
			'status' => $status,
			'node' => $this->sessions->getNodeId(),
			'uptime' => round( microtime( true ) - $this->started ),
			'memory' => memory_get_usage( true ),
			'memoryPeak' => memory_get_peak_usage( true ),
			'server' => $this->server->getStats(),
			'sessions' => $this->sessions->getStats(),
			'writer' => $writer,
		];
	}

	/**
	 * @return Response
	 */
	private function health(): Response {
		$status = $this->getStatus();
		return new Response(
			$status['status'] === 'ok' ? 200 : 503,
			[ 'Content-Type' => 'application/json' ],
			json_encode( $status, JSON_PRETTY_PRINT ) . "\n"
		);
	}

	/**
	 * @return string
	 */
	public function metrics(): string {
		$status = $this->getStatus();
		$lines = [];
		$add = static function ( string $name, $value, string $type = 'gauge' ) use ( &$lines ) {
			if ( !is_int( $value ) && !is_float( $value ) ) {
				return;
			}
			$lines[] = "# TYPE collabpads_$name $type";
			$lines[] = "collabpads_$name $value";
		};
		$add( 'up', $status['status'] === 'ok' ? 1 : 0 );
		$add( 'uptime_seconds', $status['uptime'] );
		$add( 'memory_bytes', $status['memory'] );
		$add( 'memory_peak_bytes', $status['memoryPeak'] );
		foreach ( [ 'server', 'sessions', 'writer' ] as $group ) {
			foreach ( $status[$group] as $key => $value ) {
				$name = $group . '_' . strtolower( preg_replace( '/[A-Z]/', '_$0', $key ) );
				$isCounter = !in_array( $key, [
					'connections', 'sessions', 'activeAuthors', 'transactionsInMemory', 'historyBytes', 'queued',
					'queuedAuthorUpdates', 'lastFlushMs', 'maxFlushMs', 'rebaseMsMax', 'joinMsMax', 'loopLagMsMax'
				], true );
				$add( $name . ( $isCounter ? '_total' : '' ), $value, $isCounter ? 'counter' : 'gauge' );
			}
		}
		return implode( "\n", $lines ) . "\n";
	}
}
