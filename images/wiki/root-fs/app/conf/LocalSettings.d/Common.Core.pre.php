<?php
// Basic settings, required by every codebase

$GLOBALS['wgServer'] = bsAssembleURL( 'WIKI_PROTOCOL', 'WIKI_HOST', 'WIKI_PORT' );
$GLOBALS['wgSitename'] = trim(  getenv( 'WIKI_NAME' ) );
$GLOBALS['wgScriptPath'] = ( trim(  getenv( 'WIKI_BASE_PATH' ) ) ) .'w';

$GLOBALS['wgResourceBasePath'] = $GLOBALS['wgScriptPath'];
$GLOBALS['wgLogos'] = [
	'1x' => $GLOBALS['wgResourceBasePath'] . '/resources/assets/change-your-logo.svg',
	'icon' => $GLOBALS['wgResourceBasePath']. '/resources/assets/change-your-logo-icon.svg',
];
$GLOBALS['wgEmergencyContact'] = trim( getenv( 'WIKI_EMERGENCYCONTACT' ) );
$GLOBALS['wgPasswordSender'] = trim( getenv( 'WIKI_PASSWORDSENDER' ) );
$GLOBALS['wgDBtype'] = trim( getenv( 'DB_TYPE' ) );
$GLOBALS['wgDBserver'] = trim( getenv( 'DB_HOST' ) );
if ( getenv( 'DB_PRIMARY_HOST' ) ) {
	$GLOBALS['wgDBserver'] = null;
	$GLOBALS['wgDBservers'] = [
		[
			'host' => trim( getenv( 'DB_PRIMARY_HOST' ) ),
			'dbname' => trim( getenv( 'DB_NAME' ) ),
			'user' => trim( getenv( 'DB_USER' ) ),
			'password' => trim( getenv( 'DB_PASS' ) ),
			'type' => $GLOBALS['wgDBtype'],
			'flags' => DBO_DEFAULT,
			'load' => 0,
		],
	];
	$replicaHosts = trim( getenv( 'DB_REPLICA_HOSTS' ) );
	$replicaHosts = array_filter( array_map( 'trim', explode( ',', $replicaHosts ) ) );
	foreach ( $replicaHosts as $replicaHost ) {
		$GLOBALS['wgDBservers'][] = [
			'host' => $replicaHost,
			'dbname' => trim( getenv( 'DB_NAME' ) ),
			'user' => trim( getenv( 'DB_USER' ) ),
			'password' => trim( getenv( 'DB_PASS' ) ),
			'type' => $GLOBALS['wgDBtype'],
			'flags' => DBO_DEFAULT,
			'load' => 1,
		];
	}
	unset( $replicaHosts );
}
$GLOBALS['wgDBname'] = trim( getenv( 'DB_NAME' ) );
$GLOBALS['wgDBuser'] = trim( getenv( 'DB_USER' ) );
$GLOBALS['wgDBpassword'] = trim(  getenv( 'DB_PASS' ) );
$GLOBALS['wgDBprefix'] = trim(  getenv( 'DB_PREFIX' ) );
$GLOBALS['wgDBssl'] = getenv( 'DB_SSL' ) ? true : false;
if ( $GLOBALS['wgDBtype'] === 'postgres' ) {
	// Keep in sync with `--dbschema` of `run-installation.d/020-install-database`
	$GLOBALS['wgDBmwschema'] = trim( getenv( 'DB_SCHEMA' ) ) ?: 'mediawiki';
	$GLOBALS['wgDBport'] = trim( getenv( 'DB_PORT' ) ) ?: '5432';
}
$GLOBALS['wgDBTableOptions'] = "ENGINE=InnoDB, DEFAULT CHARSET=binary";
$GLOBALS['wgMessageCacheType'] = CACHE_ACCEL;
// Compression is done by nginx (`gzip` in `/etc/nginx/nginx.conf`), not by `MediaWiki\Output\OutputHandler`.
// Uncompressed output also allows MediaWiki to send a correct `Content-Length` to nginx
$GLOBALS['wgDisableOutputCompression'] = true;
$GLOBALS['wgLocalisationCacheConf']['store'] = 'files';
$GLOBALS['wgLocalisationCacheConf']['storeDirectory'] = "/tmp/cache/l10n";
$GLOBALS['wgEnableUploads'] = true;
$GLOBALS['wgUploadPath'] = $GLOBALS['wgScriptPath'] . '/img_auth.php';
// WebDAV: Token-less endpoint is "<WIKI_BASE_PATH>_webdav/", MS Office links use
// "<WIKI_BASE_PATH>_webdav-<TOKEN>/" (see nginx_bluespice). Farm instances: `Farm.Base.post.php`
$GLOBALS['wgWebDAVBaseUri'] = trim( getenv( 'WIKI_BASE_PATH' ) ) . '_webdav/';
$GLOBALS['wgWebDAVAuthType'] = 'token';
$GLOBALS['wgNativeImageLazyLoading'] = true;
$GLOBALS['wgUseImageMagick'] = true;
$GLOBALS['wgImageMagickConvertCommand'] = "/usr/bin/magick";
$GLOBALS['wgLanguageCode'] = trim( getenv( 'WIKI_LANG' ) );
$GLOBALS['wgLocaltimezone'] = null;
$GLOBALS['wgSecretKey'] = trim( getenv( 'INTERNAL_WIKI_SECRETKEY' ) );
$GLOBALS['wgAuthenticationTokenVersion'] = "1";
$GLOBALS['wgUpgradeKey'] = trim( getenv( 'INTERNAL_WIKI_UPGRADEKEY' ) );
$GLOBALS['wgRightsPage'] = "";
$GLOBALS['wgRightsUrl'] = "";
$GLOBALS['wgRightsText'] = "";
$GLOBALS['wgRightsIcon'] = "";
$GLOBALS['wgMetaNamespace'] = "Site";
$GLOBALS['wgPhpCli'] = '/bin/php';
$GLOBALS['wgSMTP'] = [
	'host' => trim( getenv( 'SMTP_HOST' ) ),
	'IDHost' => trim( getenv( 'SMTP_IDHOST' ) ),
	'port' => trim( getenv( 'SMTP_PORT' ) ),
	'auth' => getenv( 'SMTP_USER' ) ? true : false,
	'username' => trim( getenv( 'SMTP_USER' ) ),
	'password' => trim( getenv( 'SMTP_PASS' ) ),
];

$GLOBALS['wgCdnServersNoPurge'] = [ Wikimedia\IPUtils::sanitizeRange( gethostbyname( gethostname() ?? '' ) . '/24' ) ];
if ( getenv('WIKI_PROXY') ) {
	$GLOBALS['wgCdnServersNoPurge'] = explode( ',', trim( getenv( 'WIKI_PROXY' ) ) );
	array_walk( $GLOBALS['wgCdnServersNoPurge'], function ( &$value ) {
		$value = trim( $value );
	} );
}
if ( getenv( 'WIKI_SUBSCRIPTION_KEY' ) ) {
	$GLOBALS['bsgOverrideSubscriptionKey'] = trim( getenv( 'WIKI_SUBSCRIPTION_KEY' ) ) ;
}

$GLOBALS['wgPdfProcessor'] = '/usr/bin/gs';
$GLOBALS['wgPdfPostProcessor'] = $GLOBALS['wgImageMagickConvertCommand'];
$GLOBALS['wgPdfInfo'] = '/usr/bin/pdfinfo';
$GLOBALS['wgPdftoText'] = '/usr/bin/pdftotext';

if ( getenv( 'DEV_WIKI_DEBUG' ) ) {
	$GLOBALS['wgShowExceptionDetails'] = true;
	$GLOBALS['wgDevelopmentWarnings'] = true;
	$GLOBALS['wgDebugDumpSql'] = true;
}

if ( getenv( 'DEV_WIKI_DEBUG_LOGCHANNELS' ) ) {
	$logChannels = explode( ',', trim( getenv( 'DEV_WIKI_DEBUG_LOGCHANNELS' ) ) );
	$logChannels = array_map( 'trim', $logChannels );
	foreach ( $logChannels as $channel ) {
		$GLOBALS['bsgDebugLogGroups'][$channel] = true;
	}
}

// Taken from `extensions/BlueSpiceWikiFarm/src/Dispatcher.php`
// Not all of this may be required
$GLOBALS['wgUploadDirectory'] = bsDataDir( 'images' );
$GLOBALS['wgReadOnlyFile'] = "{$GLOBALS['wgUploadDirectory']}/lock_yBgMBwiR";
$GLOBALS['wgFileCacheDirectory'] = "{$GLOBALS['wgUploadDirectory']}/cache";
$GLOBALS['wgDeletedDirectory'] = "{$GLOBALS['wgUploadDirectory']}/deleted";
$GLOBALS['wgCacheDirectory'] = bsDataDir( 'cache' );
define( 'BSROOTDIR', bsDataDir( 'extensions/BlueSpiceFoundation' ) );
