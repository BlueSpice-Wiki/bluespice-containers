<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Migration;

use MediaWiki\Extension\CollabPads\Backend\Migration\MongoExportReader;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * @covers \MediaWiki\Extension\CollabPads\Backend\Migration\MongoExportReader
 */
class MongoExportReaderTest extends TestCase {

	private const FIXTURES = __DIR__ . '/../fixtures/mongo';

	/**
	 * @param string $content
	 * @return array
	 */
	private function read( string $content ): array {
		$stream = fopen( 'php://memory', 'w+b' );
		fwrite( $stream, $content );
		rewind( $stream );
		return iterator_to_array( ( new MongoExportReader( $stream ) )->documents() );
	}

	public function testRelaxedAndCanonicalExportsGiveTheSameDocuments() {
		$relaxed = $this->read( file_get_contents( self::FIXTURES . '/sessions.relaxed.ndjson' ) );
		$canonical = $this->read( file_get_contents( self::FIXTURES . '/sessions.canonical.ndjson' ) );

		$this->assertCount( 2, $relaxed );
		$this->assertEquals( $relaxed, $canonical );
		$doc = $relaxed[1];
		$this->assertSame( '6b2127318d80e63f150415f5', $doc['_id'] );
		$this->assertSame( '/w', $doc['s_wiki_script_path'] );
		$this->assertSame( 'Mongo_Fixture_A', $doc['s_page_title'] );
		$this->assertSame( 0, $doc['s_page_namespace'] );
		$this->assertSame( 1, $doc['s_owner']['authorId'] );
		$this->assertSame( [ 'o' => [ 1, [ '', 'F' ], 3 ], 'a' => 1 ], $doc['s_history'][0] );
	}

	public function testJsonArray() {
		$docs = $this->read( " [\n{\"a\": {\"\$numberLong\": \"5\"}},\n{\"a\": 6}\n]\n" );
		$this->assertSame( [ 1 => [ 'a' => 5 ], 2 => [ 'a' => 6 ] ], $docs );
	}

	public function testBlankLinesAreSkippedAndKeysAreLineNumbers() {
		$docs = $this->read( "{\"a\": 1}\n\n{\"a\": 2}\n" );
		$this->assertSame( [ 1 => [ 'a' => 1 ], 3 => [ 'a' => 2 ] ], $docs );
	}

	public function testInvalidJsonNamesTheLine() {
		$this->expectException( UnexpectedValueException::class );
		$this->expectExceptionMessage( 'line 2' );
		$this->read( "{\"a\": 1}\n{\"a\": \n" );
	}

	public function testNonDocument() {
		$this->expectException( UnexpectedValueException::class );
		$this->read( "42\n" );
	}

	public static function provideUnwrap(): array {
		return [
			'int' => [ [ '$numberInt' => '7' ], 7 ],
			'long' => [ [ '$numberLong' => '9007199254740993' ], 9007199254740993 ],
			'double' => [ [ '$numberDouble' => '0.5' ], 0.5 ],
			'infinity' => [ [ '$numberDouble' => '-Infinity' ], -INF ],
			'decimal' => [ [ '$numberDecimal' => '1.25' ], 1.25 ],
			'oid' => [ [ '$oid' => '6b2127318d80e63f150415f5' ], '6b2127318d80e63f150415f5' ],
			'relaxed date' => [ [ '$date' => '2026-12-15T11:00:00Z' ], '2026-12-15T11:00:00Z' ],
			'canonical date' => [ [ '$date' => [ '$numberLong' => '1797332400000' ] ], 1797332400000 ],
			'nested' => [ [ 'x' => [ [ '$numberInt' => '1' ], 'y' ] ], [ 'x' => [ 1, 'y' ] ] ],
			'wrapper key with other keys' => [ [ '$oid' => 'a', 'b' => 1 ], [ '$oid' => 'a', 'b' => 1 ] ],
		];
	}

	/**
	 * @dataProvider provideUnwrap
	 * @param mixed $value
	 * @param mixed $expected
	 */
	public function testUnwrap( $value, $expected ) {
		$this->assertSame( $expected, MongoExportReader::unwrap( $value ) );
	}

	public function testObjectIdTime() {
		$this->assertSame( 0x6b212731, MongoExportReader::objectIdTime( '6b2127318d80e63f150415f5' ) );
		$this->assertNull( MongoExportReader::objectIdTime( 'nope' ) );
		$this->assertNull( MongoExportReader::objectIdTime( null ) );
	}
}
