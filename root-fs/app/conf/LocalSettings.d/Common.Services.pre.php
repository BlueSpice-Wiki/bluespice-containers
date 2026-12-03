<?php
// Connections to the services of the stack

if ( getenv( 'AV_HOST' ) !== '-' ) {
	$GLOBALS['wgAntivirusSetup'] = [
		'clamav' => [
			'command' => 'clamdscan --no-summary',
			'codemap' => [
				"0" => AV_NO_VIRUS,
				"1" => AV_VIRUS_FOUND,
				"52" => AV_SCAN_ABORTED,
				"*" => AV_SCAN_FAILED,
			],
			'messagepattern' => '/.*?:(.*)/sim',
		],
	];
	$GLOBALS['wgAntivirus'] = 'clamav';
	$GLOBALS['wgAntivirusRequired'] = true;
}

$GLOBALS['wgOAuth2PrivateKey'] = trim( getenv( 'WIKI_OAUTH2_PRIVATE_KEY_FILE' ) );
$GLOBALS['wgOAuth2PublicKey'] = trim( getenv( 'WIKI_OAUTH2_PUBLIC_KEY_FILE' ) );

$GLOBALS['mwsgJWTPrivateKeyFile'] = trim( getenv( 'WIKI_JWT_PRIVATE_KEY_FILE' ) ?: '' );

$GLOBALS['bsgESBackendHost'] = trim( getenv( 'SEARCH_HOST' ) );
$GLOBALS['bsgESBackendPort'] = trim( getenv( 'SEARCH_PORT' ) );
$GLOBALS['bsgESBackendTransport'] = trim( getenv( 'SEARCH_PROTOCOL' ) );
$GLOBALS['bsgESBackendUsername'] = trim( getenv( 'SEARCH_USER' ) );
$GLOBALS['bsgESBackendPassword'] = trim( getenv( 'SEARCH_PASS' ) );

$GLOBALS['wgPDFCreatorOpenHtml2PdfServiceUrl'] = bsAssembleURL( 'PDF_PROTOCOL', 'PDF_HOST', 'PDF_PORT' );
$GLOBALS['wgPDFCreatorOpenHtml2PdfServiceUrl'] .= '/Html2PDF/v1';

if ( bsInfrastructureConfig( 'INTERNAL_EDITION' ) !== 'free' ) {
	// FREE edition uses public diagrams.net service
	$GLOBALS['wgDrawioEditorBackendUrl'] = bsAssembleURL( 'DIAGRAM_PROTOCOL', 'DIAGRAM_HOST', 'DIAGRAM_PORT', 'DIAGRAM_PATH' );
}

$GLOBALS['wgMathValidModes'] = [ 'native' ];
$GLOBALS['wgDefaultUserOptions']['math'] = 'native';
$GLOBALS['wgDefaultUserOptions']['math-popups'] = '1';
$GLOBALS['wgMaxShellMemory'] = 1228800;
$GLOBALS['wgHiddenPrefs'][] = 'math';

$GLOBALS['wgNeoWikiNeo4jInternalWriteUrl'] = $GLOBALS['wgNeoWikiNeo4jInternalReadUrl']
	= bsAssembleURL(
		'METADATASTORE_PROTOCOL', 'METADATASTORE_HOST', 'METADATASTORE_PORT', '',
		[ 'METADATASTORE_USER', 'neo4j' ], [ 'METADATASTORE_PASS', '' ]
	);

$GLOBALS['bsgInstanceStatusCheckAllowedIP'] = trim( getenv( 'WIKI_STATUSCHECK_ALLOWED' ) );

$GLOBALS['wgSimpleSAMLphp_SAMLClient'] = 'http-client';
$GLOBALS['wgSimpleSAMLphp_HTTPClientConfig'] = [
	'baseUrl' => 'http://localhost:9090/_sp/',
	// Keep aligned with `root-fs/app/simplesamlphp/config/config.php`
	'sessionIdCookieName' => getenv('DB_NAME') . ( getenv('DB_PREFIX') ) . 'SAMLSessionID',
	'authTokenCookieName' => getenv('DB_NAME') . ( getenv('DB_PREFIX') ) . 'SAMLAuthToken',
	'sessionAPItoken' => getenv( 'INTERNAL_SIMPLESAMLPHP_SESSION_API_TOKEN' ) ?: ''
];

$GLOBALS['mwsgTokenAuthenticatorSalt'] = getenv( 'INTERNAL_WIKI_TOKEN_AUTH_SALT' );

// Static service tokens (`Authorization: ApiKey <token>`), one per service, each limited to the APIs that service
// uses and running as its own service account (created on first use). A token is only registered if set, as an
// empty token would match an empty `ApiKey` header.
// `bluespice/mcp` has no static token, it calls the wiki with the OAuth2 tokens of the users
// NOTE: mwstake/mediawiki-component-token-authenticator 2.0.0 reads the account of a token from `context-user`
// (documented as `user-context`)
$GLOBALS['mwsgTokenAuthenticatorServiceTokens'] = [];
// Account of the AppTokens (`/mws/v1/app-token/generate`, full access) and of tokens without `context-user`.
// Currently not used by any service
$GLOBALS['mwsgTokenAuthenticatorServiceUser'] = 'Service-Account-AppToken';
// `bluespice/chat` (Extension:ChatBot, Extension:ChatIntegration)
$GLOBALS['wgReservedUsernames'][] = 'Service-Account-Chat';
if ( getenv( 'INTERNAL_CHAT_WIKI_API_KEY' ) ) {
	$GLOBALS['mwsgTokenAuthenticatorServiceTokens'][] = [
		'token' => getenv( 'INTERNAL_CHAT_WIKI_API_KEY' ),
		'context-user' => 'Service-Account-Chat',
		'api-modules' => [
			ApiOpenSearch::class
		],
		'rest-paths' => [
			'/chatintegration',
			'/mws/v1/user-token/verify',
		],
	];
}

# By default limit to same subnet as the host (container)
$GLOBALS['mwsgTokenAuthenticatorServiceCIDR'] =
	trim( getenv( 'WIKI_SERVICE_TOKEN_AUTH_ALLOWED' ) )
	?: Wikimedia\IPUtils::sanitizeRange( gethostbyname( gethostname() ?? '' ) . '/24' );

// `bluespice/wire` service configuration
$GLOBALS['mwsgWireServiceApiKey'] = getenv( 'INTERNAL_WIRE_API_KEY' );
$GLOBALS['mwsgWireServiceUrl'] = bsAssembleURL( 'WIRE_PROTOCOL', 'WIRE_HOST', 'WIRE_PORT' );
$GLOBALS['mwsgWireServiceWebsocketUrl'] = $GLOBALS[ 'wgServer' ] . ( trim( getenv( 'WIKI_BASE_PATH' ) ?: '/' ) ) . '_wire';

// `bluespice/statisticsdashboard` service configuration
// For reading the metrics
$GLOBALS['bsgStatisticsApiKey'] = trim( getenv( 'INTERNAL_STATISTICS_API_KEY' ) ?: '' );
$GLOBALS['bsgStatisticsGrafanaDashboardBaseUrl'] = $GLOBALS['wgServer'] . ( trim( getenv( 'WIKI_BASE_PATH' ) ?: '/' ) )
	. '_statisticsdashboard/d-solo/BlueSpice/bluespice?orgId=1';

// Extension:WikiRAG configuration
$GLOBALS['wgWikiRAGTarget'] = [
	'type' => 'local-directory',
	'configuration' => [
		'path' => '/data/bluespice/rag'
	]
];
$GLOBALS['wgWikiRAGPipeline'] = [ 'content.wikitext', 'repofile', 'meta.json', 'acl.json' ];

// We allow explictly disabling Chat extensions
if ( getenv( 'CHAT_HOST' ) !== '-' ) {
	// Extension:ChatIntegration configuration
	$GLOBALS['wgChatIntegrationBridge'] = [
		'url' => bsAssembleURL( 'CHAT_PROTOCOL', 'CHAT_HOST', 'CHAT_PORT' ),
		'token' => getenv( 'INTERNAL_CHAT_TOKEN' )
	];

	// Extension:ChatBot configuration
	$GLOBALS['wgChatBotService'] = [
		'url' => $GLOBALS[ 'wgServer' ] . '/_chat'
	];
}
