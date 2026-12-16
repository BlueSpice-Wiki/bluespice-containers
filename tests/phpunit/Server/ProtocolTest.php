<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Server;

use MediaWiki\Extension\CollabPads\Backend\Server\Protocol;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MediaWiki\Extension\CollabPads\Backend\Server\Protocol
 */
class ProtocolTest extends TestCase {

	public static function provideFrames(): array {
		return [
			'ping' => [ '2', 'ping', null, '' ],
			'ping probe' => [ '2probe', 'ping', null, 'probe' ],
			'close' => [ '1', 'close', null, null ],
			'connect' => [ '40', 'connect', null, null ],
			'disconnect' => [ '41', 'disconnect', null, null ],
			'event without data' => [ '42["saveRevision"]', 'event', 'saveRevision', null ],
			'event with data' => [
				'42["changeAuthor",{"color":"ff0000"}]', 'event', 'changeAuthor', [ 'color' => 'ff0000' ]
			],
			'event with ack id' => [ '4212["logEvent",1]', 'event', 'logEvent', 1 ],
			'broken json' => [ '42["x",', 'unknown', null, null ],
			'not a list' => [ '42{"a":1}', 'unknown', null, null ],
			'binary event' => [ '45-["x"]', 'unknown', null, null ],
			'empty' => [ '', 'unknown', null, null ],
		];
	}

	/**
	 * @dataProvider provideFrames
	 * @param string $frame
	 * @param string $type
	 * @param string|null $name
	 * @param mixed $data
	 */
	public function testParse( string $frame, string $type, ?string $name, $data ) {
		$packet = Protocol::parse( $frame );
		$this->assertSame( $type, $packet['type'] );
		$this->assertSame( $name, $packet['name'] );
		$this->assertSame( $data, $packet['data'] );
	}

	public function testEncode() {
		$this->assertSame( '42["alreadyLoggedIn"]', Protocol::event( 'alreadyLoggedIn' ) );
		$this->assertSame( '42["saveRevision",3]', Protocol::event( 'saveRevision', '3' ) );
		$this->assertSame( '42["x",{"a":"\ud83d"}]', Protocol::eventData( 'x', [ 'a' => "\u{F003D}" ] ) );
		$open = Protocol::open( 'abc', 25000, 5000 );
		$this->assertSame( '0{"sid":"abc","upgrades":[],"pingInterval":25000,"pingTimeout":5000}', $open );
	}
}
