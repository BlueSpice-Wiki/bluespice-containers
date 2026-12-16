<?php

/**
 * Import the sessions of the former MongoDB backend from a `mongoexport` output
 *
 * Usage (see README, "Migrating from MongoDB"):
 *   mongoexport --db collabpads --collection sessions | php maintenance/importFromMongo.php [options]
 *
 * Options:
 *   --input=<file>                 Read the export from a file instead of stdin
 *   --default-script-path=<path>   Wiki script path (e.g. /w) for sessions of old versions
 *                                  that did not store it
 *   --dry-run                      Validate only, write nothing
 *   --help                         Show this help
 *
 * Exit code 0 if no session failed (skipped sessions are fine), 1 otherwise.
 */

use MediaWiki\Extension\CollabPads\Backend\Db\ConnectionFactory;
use MediaWiki\Extension\CollabPads\Backend\Db\DbConfig;
use MediaWiki\Extension\CollabPads\Backend\Db\Migrator;
use MediaWiki\Extension\CollabPads\Backend\Migration\MongoExportReader;
use MediaWiki\Extension\CollabPads\Backend\Migration\MongoSessionImporter;
use MediaWiki\Extension\CollabPads\Backend\Storage\SqlSessionStore;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;

require_once __DIR__ . '/../vendor/autoload.php';

$options = getopt( '', [ 'input:', 'default-script-path:', 'dry-run', 'help' ] );
if ( isset( $options['help'] ) ) {
	preg_match( '#/\*\*(.*?)\*/#s', file_get_contents( __FILE__ ), $m );
	echo preg_replace( '#^\s*\* ?#m', '', $m[1] ), "\n";
	exit( 0 );
}
$dryRun = isset( $options['dry-run'] );
$input = $options['input'] ?? '-';
$stream = $input === '-' ? STDIN : ( is_readable( $input ) ? fopen( $input, 'rb' ) : false );
if ( !$stream ) {
	fwrite( STDERR, "Cannot read $input\n" );
	exit( 1 );
}

$config = require __DIR__ . '/../config.php';
$logger = new Logger( 'collabpads-import' );
$logger->setHandlers( [ new StreamHandler( 'php://stderr', Logger::toMonologLevel(
	strtolower( (string)( $config['log-level'] ?? 'info' ) )
) ) ] );

$dbConfig = DbConfig::fromArray( $config );
$pdo = ConnectionFactory::create( $dbConfig );
if ( !$dryRun ) {
	( new Migrator( $pdo, $dbConfig, $logger ) )->migrate();
}
$importer = new MongoSessionImporter(
	new SqlSessionStore( $dbConfig, $pdo, $logger ),
	$options['default-script-path'] ?? null,
	$dryRun,
	$logger
);

$counts = array_fill_keys( [
	MongoSessionImporter::STATUS_IMPORTED, MongoSessionImporter::STATUS_VALID,
	MongoSessionImporter::STATUS_SKIPPED, MongoSessionImporter::STATUS_FAILED
], 0 );
try {
	foreach ( ( new MongoExportReader( $stream ) )->documents() as $where => $doc ) {
		$result = $importer->importDocument( $doc );
		$counts[$result['status']]++;
		printf(
			"%-8s %s %s:%s (%d transactions, %d authors%s)%s\n",
			$result['status'],
			$result['wiki'] ?? '?',
			$result['namespace'] ?? '?',
			$result['title'] ?? "<document $where>",
			$result['transactions'],
			$result['authors'],
			$result['created'] ? ', created ' . gmdate( 'Y-m-d', $result['created'] ) : '',
			$result['message'] !== '' ? ': ' . $result['message'] : ''
		);
	}
} catch ( UnexpectedValueException $e ) {
	fwrite( STDERR, 'Cannot read the export: ' . $e->getMessage() . "\n" );
	exit( 1 );
}

echo "\n", $dryRun ? 'Dry run: ' : '', implode( ', ', array_map(
	static fn ( $status, $count ) => "$count $status", array_keys( $counts ), $counts
) ), "\n";
exit( $counts[MongoSessionImporter::STATUS_FAILED] > 0 ? 1 : 0 );
