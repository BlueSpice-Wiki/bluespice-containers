<?php

/**
 * Copy to config.php for running the backend without the container image
 */

return [
	// Sent to clients in "registered"; clients refuse a server with another ID
	'server-id' => 'mediawiki-collabpads-backend',
	// Identifies this node in session leases; must be unique and stable per node (also across
	// restarts: after a crash, sessions leased under another name are blocked until the lease expires)
	'node-id' => 'collabpads-1',
	// engine.io heartbeat, in milliseconds
	'ping-interval' => 25000,
	'ping-timeout' => 5000,
	'port' => 8081,
	// Internal HTTP endpoint with /health and /metrics; 0 disables it
	'health-port' => 8090,
	'request-ip' => '0.0.0.0',
	// Internal URL of the wiki web server, used for ACL checks
	'baseurl' => 'http://wiki-web:9090',
	// 'verify' => false to accept self-signed certificates; 'timeout', 'connect_timeout' in seconds
	'http-client-options' => [],
	'log-level' => 'info',

	// Usually the wiki's database server and database, with the wiki's table prefix
	// 'mysql' (also MariaDB) or 'postgres'
	'db-type' => 'mysql',
	'db-host' => 'database',
	// 0: default port
	'db-port' => 0,
	'db-name' => 'wiki',
	'db-user' => 'wiki',
	'db-password' => '',
	'db-prefix' => '',
	// PostgreSQL only, required: schema of the tables, usually the wiki's $wgDBmwschema.
	// Must exist; case-sensitive.
	'db-schema' => '',

	// Write-behind interval for accepted changes
	'flush-interval-ms' => 100,
	// Session ownership lease; renewed every lease-seconds / 3
	'lease-seconds' => 30,
	// Transactions per session kept in memory (older ones are read from the database on demand)
	'history-memory-limit' => 5000,
	// Seconds a session without connected authors stays in memory
	'idle-seconds' => 60,
	// Delete sessions not used for this many days; 0 keeps them until they are deleted from the wiki
	'purge-after-days' => 0,
	// Create or update the backend's tables at startup
	'migrate-on-start' => true,
];
