<?php

use MediaWiki\Extension\CollabPads\Backend\Db\ConnectionFactory;
use MediaWiki\Extension\CollabPads\Backend\Db\DbConfig;

require_once __DIR__ . '/../vendor/autoload.php';

$config = require __DIR__ . '/../config.php';
$dbConfig = DbConfig::fromArray( $config );

echo "Connecting to {$dbConfig->type} database '{$dbConfig->name}' on {$dbConfig->host} as '{$dbConfig->user}'\n";
try {
	$pdo = ConnectionFactory::create( $dbConfig );
	$version = $pdo->query( 'SELECT VERSION()' )->fetchColumn();
	echo "Connected successfully, server version $version\n";
} catch ( PDOException | RuntimeException $e ) {
	echo 'Failed to connect: ' . $e->getMessage() . "\n";
	exit( 1 );
}
