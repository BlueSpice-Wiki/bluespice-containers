<?php

namespace MediaWiki\Extension\CollabPads\Backend\Acl;

use React\Promise\PromiseInterface;

/**
 * Asks the wiki whether a one-time access token grants edit access to a page
 */
interface IAclClient {

	/**
	 * @param string $scriptPath Validated script path of the wiki, e.g. "/w"
	 * @param string $accessToken
	 * @param string $pageName Prefixed page name
	 * @return PromiseInterface Resolves with AclResult; never rejects
	 */
	public function check( string $scriptPath, string $accessToken, string $pageName ): PromiseInterface;
}
