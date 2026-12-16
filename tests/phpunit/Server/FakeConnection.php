<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Server;

use GuzzleHttp\Psr7\Request;
use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use Ratchet\ConnectionInterface;

class FakeConnection implements ConnectionInterface {

	/** @var Request */
	public $httpRequest;

	/** @var int|null */
	public $collabConnectionId;

	/** @var string[] */
	public array $sent = [];

	/** @var bool */
	public bool $closed = false;

	/**
	 * @param array $query
	 */
	public function __construct( array $query ) {
		$this->httpRequest = new Request( 'GET', '/socket.io/?' . http_build_query( $query ) );
	}

	/**
	 * @inheritDoc
	 */
	public function send( $data ) {
		$this->sent[] = $data;
		return $this;
	}

	/**
	 * @inheritDoc
	 */
	public function close() {
		$this->closed = true;
	}

	/**
	 * @return array[] [ name, data ] of all received socket.io events
	 */
	public function events(): array {
		$events = [];
		foreach ( $this->sent as $frame ) {
			if ( str_starts_with( $frame, '42' ) ) {
				$args = JsonCodec::decode( substr( $frame, 2 ) );
				$events[] = [ $args[0], $args[1] ?? null ];
			}
		}
		return $events;
	}

	/**
	 * @param string $name
	 * @return array List of data of the events with that name
	 */
	public function eventData( string $name ): array {
		$result = [];
		foreach ( $this->events() as [ $eventName, $data ] ) {
			if ( $eventName === $name ) {
				$result[] = $data;
			}
		}
		return $result;
	}

	/**
	 * @return string[]
	 */
	public function eventNames(): array {
		return array_map( static fn ( $e ) => $e[0], $this->events() );
	}

	public function clear(): void {
		$this->sent = [];
	}
}
