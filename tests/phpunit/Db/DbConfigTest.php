<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Db;

use InvalidArgumentException;
use MediaWiki\Extension\CollabPads\Backend\Db\DbConfig;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MediaWiki\Extension\CollabPads\Backend\Db\DbConfig
 */
class DbConfigTest extends TestCase {

	private const BASE = [ 'db-host' => 'db', 'db-name' => 'wiki' ];

	public function testPostgresRequiresSchema() {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'db-schema' );
		DbConfig::fromArray( self::BASE + [ 'db-type' => 'postgres' ] );
	}

	/**
	 * @dataProvider provideInvalidSchemas
	 */
	public function testPostgresRejectsInvalidSchema( string $schema ) {
		$this->expectException( InvalidArgumentException::class );
		DbConfig::fromArray( self::BASE + [ 'db-type' => 'postgres', 'db-schema' => $schema ] );
	}

	public static function provideInvalidSchemas() {
		return [
			'quote' => [ 'a"b' ],
			'leading digit' => [ '1wiki' ],
			'dot' => [ 'public.x' ],
			'too long' => [ str_repeat( 'a', 64 ) ],
		];
	}

	public function testPostgresSchema() {
		$config = DbConfig::fromArray( self::BASE + [ 'db-type' => 'pgsql', 'db-schema' => 'mediawiki' ] );
		$this->assertSame( 'mediawiki', $config->schema );
	}

	public function testMysqlIgnoresSchema() {
		$config = DbConfig::fromArray( self::BASE + [ 'db-type' => 'mysql', 'db-schema' => 'a"b' ] );
		$this->assertSame( '', $config->schema );
	}
}
