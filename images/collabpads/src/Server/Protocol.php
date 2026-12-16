<?php

namespace MediaWiki\Extension\CollabPads\Backend\Server;

use JsonException;
use MediaWiki\Extension\CollabPads\Backend\JsonCodec;

/**
 * The subset of engine.io v3 / socket.io v2 framing that socket.io-client 2.x
 * uses over a plain WebSocket transport (default namespace, no acks, no binary)
 */
class Protocol {

	/** engine.io packet types */
	public const EIO_OPEN = '0';
	public const EIO_CLOSE = '1';
	public const EIO_PING = '2';
	public const EIO_PONG = '3';
	public const EIO_MESSAGE = '4';

	/** socket.io packet types, sent inside an engine.io message */
	public const SIO_CONNECT = '0';
	public const SIO_DISCONNECT = '1';
	public const SIO_EVENT = '2';

	/**
	 * @param string $sid
	 * @param int $pingInterval ms
	 * @param int $pingTimeout ms
	 * @return string
	 */
	public static function open( string $sid, int $pingInterval, int $pingTimeout ): string {
		return self::EIO_OPEN . json_encode( [
			'sid' => $sid,
			'upgrades' => [],
			'pingInterval' => $pingInterval,
			'pingTimeout' => $pingTimeout,
		] );
	}

	/**
	 * @return string
	 */
	public static function connect(): string {
		return self::EIO_MESSAGE . self::SIO_CONNECT;
	}

	/**
	 * @return string
	 */
	public static function disconnect(): string {
		return self::EIO_MESSAGE . self::SIO_DISCONNECT;
	}

	/**
	 * Encode an event. $json is the already encoded argument (or null for none).
	 *
	 * @param string $name
	 * @param string|null $json
	 * @return string
	 */
	public static function event( string $name, ?string $json = null ): string {
		return self::EIO_MESSAGE . self::SIO_EVENT . '[' . json_encode( $name ) .
			( $json === null ? '' : ',' . $json ) . ']';
	}

	/**
	 * @param string $name
	 * @param mixed $data Encoded with JsonCodec (lossless for UTF-16 code units)
	 * @return string
	 */
	public static function eventData( string $name, $data ): string {
		return self::event( $name, JsonCodec::encode( $data ) );
	}

	/**
	 * Parse an incoming frame
	 *
	 * @param string $frame
	 * @return array [ 'type' => ping|connect|disconnect|event|close|unknown, 'name' => ?string, 'data' => mixed ]
	 */
	public static function parse( string $frame ): array {
		$result = [ 'type' => 'unknown', 'name' => null, 'data' => null ];
		if ( $frame === '' ) {
			return $result;
		}
		switch ( $frame[0] ) {
			case self::EIO_PING:
				$result['type'] = 'ping';
				$result['data'] = substr( $frame, 1 );
				return $result;
			case self::EIO_CLOSE:
				$result['type'] = 'close';
				return $result;
			case self::EIO_MESSAGE:
				break;
			default:
				return $result;
		}
		$sioType = $frame[1] ?? '';
		if ( $sioType === self::SIO_CONNECT ) {
			$result['type'] = 'connect';
			return $result;
		}
		if ( $sioType === self::SIO_DISCONNECT ) {
			$result['type'] = 'disconnect';
			return $result;
		}
		if ( $sioType !== self::SIO_EVENT ) {
			return $result;
		}
		// Optional namespace ("/nsp,") and ack id are not used by the client
		$payload = substr( $frame, 2 );
		$payload = ltrim( $payload, '0123456789' );
		try {
			$args = JsonCodec::decode( $payload );
		} catch ( JsonException $e ) {
			return $result;
		}
		if ( !is_array( $args ) || !array_is_list( $args ) || !is_string( $args[0] ?? null ) ) {
			return $result;
		}
		$result['type'] = 'event';
		$result['name'] = $args[0];
		$result['data'] = $args[1] ?? null;
		return $result;
	}
}
