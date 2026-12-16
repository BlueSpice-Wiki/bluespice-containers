<?php

namespace MediaWiki\Extension\CollabPads\Backend\Model;

/**
 * Port of ve.dm.HashValueStore. Values are opaque.
 */
class Store {

	/** @var string[] */
	private array $hashes;

	/** @var array hash => value */
	private array $hashStore;

	/**
	 * @param string[] $hashes
	 * @param array $hashStore
	 */
	public function __construct( array $hashes = [], array $hashStore = [] ) {
		$this->hashes = array_values( $hashes );
		$this->hashStore = $hashStore;
	}

	/**
	 * @param array|\stdClass|null $data Serialized store
	 * @return self
	 */
	public static function deserialize( $data ): self {
		if ( !$data ) {
			return new self();
		}
		$data = (array)$data;
		return new self( $data['hashes'] ?? [], (array)( $data['hashStore'] ?? [] ) );
	}

	/**
	 * @return array|null Null for an empty store, as in VisualEditor
	 */
	public function serialize(): ?array {
		if ( !$this->hashes ) {
			return null;
		}
		$hashStore = [];
		foreach ( $this->hashes as $hash ) {
			$hashStore[$hash] = $this->hashStore[$hash];
		}
		return [
			'hashes' => $this->hashes,
			// Force a JSON object, even for hashes that look numeric
			'hashStore' => (object)$hashStore
		];
	}

	/**
	 * @return string[]
	 */
	public function getHashes(): array {
		return $this->hashes;
	}

	/**
	 * @return int
	 */
	public function getLength(): int {
		return count( $this->hashes );
	}

	/**
	 * @param Store $other
	 */
	public function merge( Store $other ): void {
		if ( $other === $this ) {
			return;
		}
		foreach ( $other->hashes as $hash ) {
			if ( !array_key_exists( $hash, $this->hashStore ) ) {
				$this->hashStore[$hash] = $other->hashStore[$hash];
				$this->hashes[] = $hash;
			}
		}
	}

	/**
	 * @param int $start
	 * @param int|null $end
	 * @return Store
	 */
	public function slice( int $start, ?int $end = null ): Store {
		$hashes = array_slice( $this->hashes, $start, $end === null ? null : max( 0, $end - $start ) );
		$hashStore = [];
		foreach ( $hashes as $hash ) {
			$hashStore[$hash] = $this->hashStore[$hash];
		}
		return new self( $hashes, $hashStore );
	}

	/**
	 * @param Store $omit
	 * @return Store
	 */
	public function difference( Store $omit ): Store {
		$hashes = [];
		$hashStore = [];
		foreach ( $this->hashes as $hash ) {
			if ( !array_key_exists( $hash, $omit->hashStore ) ) {
				$hashes[] = $hash;
				$hashStore[$hash] = $this->hashStore[$hash];
			}
		}
		return new self( $hashes, $hashStore );
	}
}
