<?php

namespace MediaWiki\Extension\CollabPads\Backend\Acl;

use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use Throwable;

/**
 * Calls GET {baseUrl}{scriptPath}/rest.php/collabpads/acl/{page}/{token}
 * without blocking the event loop. The URL contains the one-time token and
 * is never logged.
 */
class HttpAclClient implements IAclClient {

	/** @var Browser */
	private Browser $browser;

	/** @var string */
	private string $baseUrl;

	/** @var LoggerInterface */
	private LoggerInterface $logger;

	/**
	 * @param Browser $browser
	 * @param string $baseUrl Internal URL of the wiki, e.g. http://wiki-web:9090
	 * @param LoggerInterface $logger
	 */
	public function __construct( Browser $browser, string $baseUrl, LoggerInterface $logger ) {
		$this->browser = $browser->withRejectErrorResponse( false );
		$this->baseUrl = rtrim( $baseUrl, '/' );
		$this->logger = $logger;
	}

	/**
	 * @inheritDoc
	 */
	public function check( string $scriptPath, string $accessToken, string $pageName ): PromiseInterface {
		$url = $this->baseUrl . $scriptPath . '/rest.php/collabpads/acl/' .
			rawurlencode( str_replace( '/', '|', $pageName ) ) . '/' . rawurlencode( $accessToken );
		if ( !self::isSameOrigin( $this->baseUrl, $url ) ) {
			return \React\Promise\resolve( AclResult::denied( 'ACL URL does not point to the configured wiki' ) );
		}
		$started = hrtime( true );
		return $this->browser->get( $url, [ 'Accept' => 'application/json' ] )->then(
			function ( ResponseInterface $response ) use ( $started, $pageName ) {
				$this->logger->debug( 'ACL check for {page}: HTTP {status} in {ms} ms', [
					'page' => $pageName,
					'status' => $response->getStatusCode(),
					'ms' => round( ( hrtime( true ) - $started ) / 1e6, 1 ),
				] );
				if ( $response->getStatusCode() !== 200 ) {
					return AclResult::denied( 'HTTP ' . $response->getStatusCode() );
				}
				return AclResult::fromResponse( json_decode( (string)$response->getBody(), true ) );
			},
			function ( Throwable $e ) use ( $pageName ) {
				// Do not log $e->getMessage() verbatim: it may contain the URL
				$this->logger->error( 'ACL request for {page} failed: {class}', [
					'page' => $pageName,
					'class' => get_class( $e ),
				] );
				return AclResult::denied( 'Request failed' );
			}
		);
	}

	/**
	 * The script path is sent by the client and is appended to the configured
	 * base URL. Only allow a plain absolute path (or an empty string), so that
	 * the resulting URL can not be redirected to another host, e.g. by values
	 * like "@evil.example", ".evil.example", ":1234" or "//evil.example".
	 *
	 * @param string $scriptPath
	 * @return bool
	 */
	public static function isValidScriptPath( string $scriptPath ): bool {
		if ( $scriptPath === '' ) {
			return true;
		}
		if ( !preg_match( '#^(/[A-Za-z0-9._~-]+)+$#', $scriptPath ) ) {
			return false;
		}
		foreach ( explode( '/', substr( $scriptPath, 1 ) ) as $segment ) {
			if ( $segment === '.' || $segment === '..' ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Defense in depth: make sure the final URL still targets the configured wiki
	 *
	 * @param string $baseUrl
	 * @param string $url
	 * @return bool
	 */
	public static function isSameOrigin( string $baseUrl, string $url ): bool {
		$base = parse_url( $baseUrl );
		$target = parse_url( $url );
		if ( !is_array( $base ) || !is_array( $target ) ) {
			return false;
		}
		foreach ( [ 'scheme', 'host', 'port', 'user', 'pass' ] as $part ) {
			if ( ( $base[$part] ?? null ) !== ( $target[$part] ?? null ) ) {
				return false;
			}
		}
		$basePath = $base['path'] ?? '';
		$targetPath = $target['path'] ?? '';
		return $basePath === '' || str_starts_with( $targetPath, $basePath . '/' );
	}
}
