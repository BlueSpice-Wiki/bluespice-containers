<?php

namespace MediaWiki\Extension\CollabPads\Backend\Acl;

/**
 * Answer of the wiki's ACL endpoint
 */
class AclResult {

	/** @var bool */
	public bool $access;

	/** @var string */
	public string $userName;

	/** @var string */
	public string $realName;

	/** @var int */
	public int $pageNamespace;

	/** @var string Page title as the wiki returns it (partial URL) */
	public string $pageTitle;

	/** @var string Why access was denied, for the log */
	public string $reason;

	/**
	 * @param bool $access
	 * @param string $userName
	 * @param string $realName
	 * @param int $pageNamespace
	 * @param string $pageTitle
	 * @param string $reason
	 */
	public function __construct(
		bool $access, string $userName = '', string $realName = '', int $pageNamespace = 0,
		string $pageTitle = '', string $reason = ''
	) {
		$this->access = $access;
		$this->userName = $userName;
		$this->realName = $realName;
		$this->pageNamespace = $pageNamespace;
		$this->pageTitle = $pageTitle;
		$this->reason = $reason;
	}

	/**
	 * @param string $reason
	 * @return self
	 */
	public static function denied( string $reason ): self {
		return new self( false, '', '', 0, '', $reason );
	}

	/**
	 * @param mixed $response Decoded JSON response of the ACL endpoint
	 * @return self
	 */
	public static function fromResponse( $response ): self {
		if ( !is_array( $response ) ) {
			return self::denied( 'Invalid response' );
		}
		if ( ( $response['access'] ?? false ) !== true ) {
			return self::denied( 'Access denied by wiki' );
		}
		$user = $response['user'] ?? [];
		if ( !is_array( $user ) || !is_string( $user['userName'] ?? null ) || $user['userName'] === '' ||
			!is_string( $response['pageTitle'] ?? null ) || !is_numeric( $response['pageNamespace'] ?? null )
		) {
			return self::denied( 'Incomplete response' );
		}
		return new self(
			true,
			$user['userName'],
			is_string( $user['realName'] ?? null ) ? $user['realName'] : '',
			(int)$response['pageNamespace'],
			$response['pageTitle']
		);
	}
}
