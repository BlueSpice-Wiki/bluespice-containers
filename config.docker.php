<?php

/**
 * Configuration of the container image: every setting comes from an
 * environment variable (see sample.env)
 */

$env = static function ( string $name, $default = null ) {
	$value = getenv( 'COLLABPADS_BACKEND_' . $name );
	return $value === false || $value === '' ? $default : $value;
};

$httpClientOptions = json_decode( (string)$env( 'HTTP_CLIENT_OPTIONS', '{}' ), true );

return [
	'server-id' => $env( 'SERVER_ID', 'mediawiki-collabpads-backend' ),
	// Falls back to the host name, which changes when the container is recreated
	'node-id' => $env( 'NODE_ID' ),
	'ping-interval' => (int)$env( 'PING_INTERVAL', 25000 ),
	'ping-timeout' => (int)$env( 'PING_TIMEOUT', 5000 ),
	'port' => (int)$env( 'PORT', 80 ),
	'health-port' => (int)$env( 'HEALTH_PORT', 8090 ),
	'request-ip' => '0.0.0.0',
	'baseurl' => $env( 'WIKI_BASEURL' ),
	'http-client-options' => is_array( $httpClientOptions ) ? $httpClientOptions : [],
	'log-level' => $env( 'LOG_LEVEL', 'info' ),

	'db-type' => $env( 'DB_TYPE', 'mysql' ),
	'db-host' => $env( 'DB_HOST', 'database' ),
	'db-port' => (int)$env( 'DB_PORT', 0 ),
	'db-name' => $env( 'DB_NAME', 'collabpads' ),
	'db-user' => $env( 'DB_USER', '' ),
	'db-password' => $env( 'DB_PASSWORD', '' ),
	'db-prefix' => $env( 'DB_PREFIX', '' ),
	'db-schema' => $env( 'DB_SCHEMA', '' ),

	'flush-interval-ms' => (int)$env( 'FLUSH_INTERVAL_MS', 100 ),
	'lease-seconds' => (int)$env( 'LEASE_SECONDS', 30 ),
	'history-memory-limit' => (int)$env( 'HISTORY_MEMORY_LIMIT', 5000 ),
	'idle-seconds' => (int)$env( 'IDLE_SECONDS', 60 ),
	'purge-after-days' => (int)$env( 'PURGE_AFTER_DAYS', 0 ),
	'migrate-on-start' => filter_var( $env( 'MIGRATE_ON_START', '1' ), FILTER_VALIDATE_BOOLEAN ),
];
