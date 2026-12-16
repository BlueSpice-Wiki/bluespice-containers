<?php

namespace MediaWiki\Extension\CollabPads\Backend\Migration;

use Generator;
use JsonException;
use MediaWiki\Extension\CollabPads\Backend\JsonCodec;
use UnexpectedValueException;

/**
 * Reads the documents of a `mongoexport` output
 *
 * Supports one JSON document per line (the default) and `--jsonArray`, and both
 * Extended JSON formats (`--jsonFormat relaxed`, the default, and `canonical`).
 * Type wrappers such as {"$numberLong": "5"} or {"$oid": "..."} are turned into
 * plain values. Strings are decoded with JsonCodec, so that UTF-16 code units of
 * VisualEditor's linear data survive.
 */
class MongoExportReader {

	/** @var resource */
	private $stream;

	/**
	 * @param resource $stream
	 */
	public function __construct( $stream ) {
		$this->stream = $stream;
	}

	/**
	 * @return Generator<int, array> Line or array index => document
	 * @throws UnexpectedValueException
	 */
	public function documents(): Generator {
		$lineNo = 0;
		$first = true;
		while ( true ) {
			$line = fgets( $this->stream );
			if ( $line === false ) {
				break;
			}
			$lineNo++;
			if ( trim( $line ) === '' ) {
				continue;
			}
			if ( $first && ltrim( $line )[0] === '[' ) {
				// --jsonArray: the whole input is one array
				yield from $this->arrayDocuments( $line . stream_get_contents( $this->stream ) );
				return;
			}
			$first = false;
			yield $lineNo => $this->toDocument( $this->decode( $line, "line $lineNo" ), "line $lineNo" );
		}
	}

	/**
	 * @param string $json
	 * @return Generator<int, array>
	 */
	private function arrayDocuments( string $json ): Generator {
		$list = $this->decode( $json, 'JSON array' );
		if ( !is_array( $list ) ) {
			throw new UnexpectedValueException( 'Input is not a JSON array' );
		}
		foreach ( array_values( $list ) as $i => $item ) {
			yield $i + 1 => $this->toDocument( $item, 'array item ' . ( $i + 1 ) );
		}
	}

	/**
	 * @param string $json
	 * @param string $where
	 * @return mixed
	 */
	private function decode( string $json, string $where ) {
		try {
			return self::unwrap( JsonCodec::decode( $json ) );
		} catch ( JsonException $e ) {
			throw new UnexpectedValueException( "Invalid JSON in $where: " . $e->getMessage() );
		}
	}

	/**
	 * @param mixed $value
	 * @param string $where
	 * @return array
	 */
	private function toDocument( $value, string $where ): array {
		if ( !is_array( $value ) ) {
			throw new UnexpectedValueException( "No document in $where" );
		}
		return $value;
	}

	/**
	 * Replace Extended JSON type wrappers by plain values
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function unwrap( $value ) {
		if ( !is_array( $value ) ) {
			return $value;
		}
		if ( count( $value ) === 1 ) {
			$key = array_key_first( $value );
			$inner = $value[$key];
			switch ( $key ) {
				case '$oid':
				case '$symbol':
					return (string)$inner;
				case '$numberInt':
				case '$numberLong':
					return (int)$inner;
				case '$numberDouble':
				case '$numberDecimal':
					return self::toFloat( (string)$inner );
				case '$date':
					// Relaxed: ISO-8601 string; canonical: {"$numberLong": "<ms>"}
					$inner = self::unwrap( $inner );
					return is_string( $inner ) ? $inner : (int)$inner;
			}
		}
		foreach ( $value as $k => $item ) {
			$value[$k] = self::unwrap( $item );
		}
		return $value;
	}

	/**
	 * @param string $number
	 * @return float
	 */
	private static function toFloat( string $number ): float {
		switch ( $number ) {
			case 'Infinity':
				return INF;
			case '-Infinity':
				return -INF;
			case 'NaN':
				return NAN;
		}
		return (float)$number;
	}

	/**
	 * Creation time of a document from its ObjectId
	 *
	 * @param mixed $objectId
	 * @return int|null Unix timestamp
	 */
	public static function objectIdTime( $objectId ): ?int {
		if ( !is_string( $objectId ) || !preg_match( '/^[0-9a-f]{24}$/i', $objectId ) ) {
			return null;
		}
		return (int)hexdec( substr( $objectId, 0, 8 ) );
	}
}
