<?php

namespace MediaWiki\Extension\CollabPads\Backend\Model;

/**
 * Port of ve.Range
 */
class Range implements \JsonSerializable {

	/** @var int */
	private int $from;

	/** @var int */
	private int $to;

	/**
	 * @param int $from
	 * @param int $to
	 */
	public function __construct( int $from, int $to ) {
		$this->from = $from;
		$this->to = $to;
	}

	/**
	 * @param array $hash
	 * @return self
	 */
	public static function newFromHash( array $hash ): self {
		return new self( (int)$hash['from'], (int)$hash['to'] );
	}

	/**
	 * @return int
	 */
	public function getFrom(): int {
		return $this->from;
	}

	/**
	 * @return int
	 */
	public function getTo(): int {
		return $this->to;
	}

	/**
	 * @return int
	 */
	public function getStart(): int {
		return min( $this->from, $this->to );
	}

	/**
	 * @return int
	 */
	public function getEnd(): int {
		return max( $this->from, $this->to );
	}

	/**
	 * @return bool
	 */
	public function isBackwards(): bool {
		return $this->from > $this->to;
	}

	/**
	 * @return bool
	 */
	public function isCollapsed(): bool {
		return $this->from === $this->to;
	}

	/**
	 * @return array
	 */
	public function jsonSerialize(): array {
		return [
			'type' => 'range',
			'from' => $this->from,
			'to' => $this->to
		];
	}
}
