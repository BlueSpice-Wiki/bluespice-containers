<?php

include (__DIR__ . '/config.php.dist');

$serverUrl = bsAssembleURL( 'WIKI_PROTOCOL', 'WIKI_HOST', 'WIKI_PORT' );
$baseUrl = $GLOBALS['wgServer'] = $serverUrl . rtrim(getenv('WIKI_BASE_PATH') ?: '', '/');

$loglevel = strtolower( trim( getenv( 'SAML_LOG_LEVEL' ) ) ?: 'error' );
switch ( $loglevel ) {
	case 'debug':
		$loglevel = SimpleSAML\Logger::DEBUG;
		break;
	case 'info':
		$loglevel = SimpleSAML\Logger::INFO;
		break;
	case 'notice':
		$loglevel = SimpleSAML\Logger::NOTICE;
		break;
	case 'warning':
		$loglevel = SimpleSAML\Logger::WARNING;
		break;
	case 'error':
	default:
		// Yes, it's `ERR`, not `ERROR`
		$loglevel = SimpleSAML\Logger::ERR;
}

$customConfig = [
    'baseurlpath' => $baseUrl . '/_sp/',
	'application' => [
		'baseURL' => $serverUrl
	],
	'module.enable' => [
		'exampleauth' => false,
		'core' => true,
		'admin' => true,
		'saml' => true
	],

	'auth.adminpassword' => ( new Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher(
		4, // time cost
		65536, // memory cost
		null, // cost
		PASSWORD_ARGON2ID,
	) )->hash( getenv('INTERNAL_SIMPLESAMLPHP_ADMIN_PASS') ),
	'admin.protectindexpage' => true,
	'admin.protectmetadata' => false,
	'admin.checkforupdates' => false,
	'session.cookie.secure' => true,
	'session.cookie.name' =>
		getenv('DB_NAME') .
		( getenv('DB_PREFIX') ) .
		'SAMLSessionID',
	'session.authtoken.cookiename' =>
		getenv('DB_NAME') .
		( getenv('DB_PREFIX') ) .
		'SAMLAuthToken',
	'enable.http_post' => true,
	'secretsalt' => getenv('INTERNAL_SIMPLESAMLPHP_SECRET_SALT'),

	'logging.handler' => 'errorlog', //  write to stdout
	'logging.level' => $loglevel,
	'debug' => [
		'saml' => getenv( 'DEV_WIKI_DEBUG' ) ?: false,
		'backtraces' => getenv( 'DEV_WIKI_DEBUG' ) ?: false,
		'validatexml' => getenv( 'DEV_WIKI_DEBUG' ) ?: false,
	],

	// `SAML_DATA_DIR`: Writable, not necessarily persistent (sessions etc. are stored in the database)
	'cachedir' => rtrim( getenv( 'SAML_DATA_DIR' ) ?: '/data/simplesamlphp', '/' ) . '/cache/',
	'loggingdir' => rtrim( getenv( 'SAML_DATA_DIR' ) ?: '/data/simplesamlphp', '/' ) . '/logs/',
	'datadir' => rtrim( getenv( 'SAML_DATA_DIR' ) ?: '/data/simplesamlphp', '/' ) . '/data/',

	'showerrors' => getenv( 'DEV_WIKI_DEBUG' ) ?: false,
	'errorreporting' => true,

	'technicalcontact_name' => getenv('WIKI_NAME'),
	'technicalcontact_email' => getenv('WIKI_EMERGENCYCONTACT'),
	'mail.transport.method' => 'smtp',
	'mail.transport.options' => [
		'host' => getenv( 'SMTP_HOST' ),
		'port' => getenv( 'SMTP_PORT' ),
		'username' => getenv( 'SMTP_USER' ),
		'password' => getenv( 'SMTP_PASS' ),
		'security' => 'tls'
	],
	'sendmail_from' => getenv('WIKI_EMERGENCYCONTACT'),

	'store.type' => 'sql',
	'store.sql.dsn' => 'mysql:dbname=' . ( getenv('DB_NAME') ) . ';host=' . ( getenv('DB_PRIMARY_HOST') ?: getenv('DB_HOST') ),
	'store.sql.username' => getenv('DB_USER'),
	'store.sql.password' => getenv('DB_PASS'),
	'store.sql.prefix' => ( getenv('DB_PREFIX') ) . 'SimpleSAMLphp_',

	'mediawiki.sessionapi.token' => getenv( 'INTERNAL_SIMPLESAMLPHP_SESSION_API_TOKEN' ) ?: '',
	'mediawiki.sessionapi.allowedcallers' => getenv( 'SAML_SESSION_API_ALLOWED' ) ?: '',
];

$config = $customConfig + $config;

unset($customConfig);
unset($baseUrl);
