<?php

namespace MediaWiki\Extension\CollabPads\Backend\Tests\Server;

use MediaWiki\Extension\CollabPads\Backend\Acl\AclResult;
use MediaWiki\Extension\CollabPads\Backend\Acl\IAclClient;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

/**
 * Tokens "a<n>" grant access to user "User<n>"; everything else is denied.
 * With $defer, answers are held back until resolveAll().
 */
class FakeAclClient implements IAclClient {

	/** @var bool */
	public bool $defer = false;

	/** @var array[] */
	private array $pending = [];

	/** @var array[] */
	public array $calls = [];

	/**
	 * @inheritDoc
	 */
	public function check( string $scriptPath, string $accessToken, string $pageName ): PromiseInterface {
		$this->calls[] = [ $scriptPath, $accessToken, $pageName ];
		if ( preg_match( '/^a(\d+)$/', $accessToken, $m ) ) {
			$result = new AclResult( true, "User{$m[1]}", "Real Name {$m[1]}", 0, str_replace( ' ', '_', $pageName ) );
		} else {
			$result = AclResult::denied( 'test' );
		}
		$deferred = new Deferred();
		if ( $this->defer ) {
			$this->pending[] = [ $deferred, $result ];
		} else {
			$deferred->resolve( $result );
		}
		return $deferred->promise();
	}

	public function resolveAll(): void {
		$pending = $this->pending;
		$this->pending = [];
		foreach ( $pending as [ $deferred, $result ] ) {
			$deferred->resolve( $result );
		}
	}
}
