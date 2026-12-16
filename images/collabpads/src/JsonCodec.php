<?php

namespace MediaWiki\Extension\CollabPads\Backend;

use JsonException;
use stdClass;

/**
 * JSON codec that is lossless for VisualEditor's linear data
 *
 * VisualEditor's linear model counts UTF-16 code units: a character outside the
 * Basic Multilingual Plane (e.g. an emoji) is two items, and those items can be
 * separated (e.g. when annotated), which produces JSON with lone surrogate
 * escapes like "\ud83d". PHP's json_decode() rejects lone surrogates and would
 * merge valid pairs into one character, changing lengths and offsets.
 *
 * Internally, every UTF-16 surrogate code unit is therefore represented by one
 * character of the Supplementary Private Use Area-A:
 *   U+F0000 + ( codeUnit - 0xD800 )
 * so that one PHP multibyte character always equals one UTF-16 code unit.
 * encode() turns these characters back into "\uXXXX" escapes.
 *
 * JSON objects are decoded to PHP arrays, except empty objects and objects whose
 * keys look like a list ("0", "1", ...). Those stay stdClass, so that encode()
 * reproduces "{}" instead of "[]".
 *
 * Limitation: genuine characters U+F0000..U+F07FF (private use) inside element
 * attributes would be turned into surrogate escapes on output.
 */
class JsonCodec {

	private const PUA_BASE = 0xF0000;

	/**
	 * @param string $json
	 * @return mixed
	 * @throws JsonException
	 */
	public static function decode( string $json ) {
		$json = preg_replace_callback(
			// A \u escape of a surrogate, not preceded by an odd number of backslashes
			'/(?<!\\\\)((?:\\\\\\\\)*)\\\\u([dD][89a-fA-F][0-9a-fA-F]{2})/',
			static function ( array $m ) {
				return $m[1] . mb_chr( self::PUA_BASE + hexdec( $m[2] ) - 0xD800, 'UTF-8' );
			},
			$json
		);
		if ( $json === null ) {
			throw new JsonException( 'Invalid UTF-8 in JSON input' );
		}
		$value = json_decode( $json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
		return self::toArrays( $value );
	}

	/**
	 * @param mixed $value
	 * @return string
	 * @throws JsonException
	 */
	public static function encode( $value ): string {
		$json = json_encode(
			$value,
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
		);
		return preg_replace_callback(
			'/[\x{F0000}-\x{F07FF}]/u',
			static function ( array $m ) {
				return sprintf( '\\u%04x', mb_ord( $m[0], 'UTF-8' ) - self::PUA_BASE + 0xD800 );
			},
			$json
		);
	}

	/**
	 * Split a string into UTF-16 code units, each represented by one PHP
	 * multibyte character (see class description)
	 *
	 * @param string $text
	 * @return string[]
	 */
	public static function splitCodeUnits( string $text ): array {
		$units = [];
		foreach ( mb_str_split( $text, 1, 'UTF-8' ) as $char ) {
			$cp = mb_ord( $char, 'UTF-8' );
			if ( $cp >= 0x10000 && !( $cp >= self::PUA_BASE && $cp < self::PUA_BASE + 0x800 ) ) {
				$cp -= 0x10000;
				// High surrogate 0xD800 + ( cp >> 10 ), low surrogate 0xDC00 + ( cp & 0x3FF )
				$units[] = mb_chr( self::PUA_BASE + ( $cp >> 10 ), 'UTF-8' );
				$units[] = mb_chr( self::PUA_BASE + 0x400 + ( $cp & 0x3FF ), 'UTF-8' );
			} else {
				$units[] = $char;
			}
		}
		return $units;
	}

	/**
	 * @param mixed $value
	 * @return bool Whether $value is a single UTF-16 code unit
	 */
	public static function isSingleCodeUnit( $value ): bool {
		if ( !is_string( $value ) || mb_strlen( $value, 'UTF-8' ) !== 1 ) {
			return false;
		}
		$cp = mb_ord( $value, 'UTF-8' );
		return $cp < 0x10000 || ( $cp >= self::PUA_BASE && $cp < self::PUA_BASE + 0x800 );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function toArrays( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[$key] = self::toArrays( $item );
			}
			return $value;
		}
		if ( $value instanceof stdClass ) {
			$array = get_object_vars( $value );
			if ( !$array || array_is_list( $array ) ) {
				// Keep as object, so it is encoded as {} / {"0":...} again
				foreach ( $array as $key => $item ) {
					$value->$key = self::toArrays( $item );
				}
				return $value;
			}
			foreach ( $array as $key => $item ) {
				$array[$key] = self::toArrays( $item );
			}
			return $array;
		}
		return $value;
	}
}
