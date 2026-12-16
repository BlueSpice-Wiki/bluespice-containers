<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests;

use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use MediaWiki\Extension\CollabPads\Backend\Model\Change;
use MediaWiki\Extension\CollabPads\Backend\Rebaser;
use MediaWiki\Extension\CollabPads\Backend\Session\AuthorState;
use MediaWiki\Extension\CollabPads\Backend\Session\SessionState;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Replays randomised editing sessions recorded from VisualEditor's own
 * JavaScript rebase server (see tests/parity/README.md) through the PHP port
 * and expects identical results for every applyChange() call.
 *
 * @covers \MediaWiki\Extension\CollabPads\Backend\Rebaser
 * @covers \MediaWiki\Extension\CollabPads\Backend\Model\Change
 * @covers \MediaWiki\Extension\CollabPads\Backend\Model\Transaction
 * @covers \MediaWiki\Extension\CollabPads\Backend\Model\Store
 * @covers \MediaWiki\Extension\CollabPads\Backend\JsonCodec
 */
class RebaserParityTest extends TestCase {

	/**
	 * @return array
	 */
	public static function provideScenarios(): array {
		$cases = [];
		foreach ( glob( __DIR__ . '/fixtures/rebase/*.json' ) as $file ) {
			$cases[basename( $file, '.json' )] = [ $file ];
		}
		return $cases;
	}

	/**
	 * @dataProvider provideScenarios
	 * @param string $file
	 */
	public function testScenario( string $file ): void {
		$scenario = JsonCodec::decode( file_get_contents( $file ) );
		$state = new SessionState( 1, '/w', 0, 'Test', 'token', 1 );
		$rebaser = new Rebaser();

		foreach ( $scenario['log'] as $i => $entry ) {
			$authorId = $entry['authorId'];
			if ( !$state->getAuthor( $authorId ) ) {
				$state->authors[$authorId] = new AuthorState( $authorId, "User$authorId", '', '000000' );
			}
			// Data arrives as JSON text over the wire
			$change = Change::deserialize( JsonCodec::decode( JsonCodec::encode( $entry['change'] ) ) );
			$error = null;
			$applied = null;
			try {
				$applied = $rebaser->applyChange( $state, $authorId, $entry['backtrack'], $change );
			} catch ( Throwable $e ) {
				$error = $e->getMessage();
			}
			$context = basename( $file ) . " entry $i";
			$this->assertSame( $entry['error'] !== null, $error !== null, "$context: error ($error)" );
			if ( $entry['error'] === null ) {
				$this->assertSame(
					$this->normalize( $entry['applied'] ),
					JsonCodec::encode( $applied->serialize() ),
					"$context: applied change"
				);
			}
		}
		$this->assertSame(
			$this->normalize( $scenario['finalHistory'] ),
			JsonCodec::encode( $state->history->toChange()->serialize() ),
			'final history'
		);
	}

	/**
	 * Bring a change serialized by VisualEditor into the canonical form produced
	 * by the PHP port (no abbreviated transactions, author on every transaction)
	 *
	 * @param array $serialized
	 * @return string
	 */
	private function normalize( array $serialized ): string {
		return JsonCodec::encode( Change::deserialize( $serialized )->serialize() );
	}
}
