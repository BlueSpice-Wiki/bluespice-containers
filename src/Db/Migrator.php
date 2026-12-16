<?php

namespace MediaWiki\Extension\CollabPads\Backend\Db;

use PDO;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Applies the versioned schema files in sql/<type>/NNN_*.sql that are not
 * applied yet. Safe to run concurrently from several nodes (DB lock).
 */
class Migrator {

	/** @var PDO */
	private PDO $pdo;

	/** @var DbConfig */
	private DbConfig $config;

	/** @var LoggerInterface */
	private LoggerInterface $logger;

	/** @var string */
	private string $sqlDir;

	/**
	 * @param PDO $pdo
	 * @param DbConfig $config
	 * @param LoggerInterface $logger
	 * @param string|null $sqlDir
	 */
	public function __construct( PDO $pdo, DbConfig $config, LoggerInterface $logger, ?string $sqlDir = null ) {
		$this->pdo = $pdo;
		$this->config = $config;
		$this->logger = $logger;
		$this->sqlDir = $sqlDir ?? dirname( __DIR__, 2 ) . '/sql';
	}

	/**
	 * @return int[] Versions applied by this call
	 */
	public function migrate(): array {
		$lockName = $this->config->table( 'collabpadsbackend_migrate' );
		$this->lock( $lockName );
		try {
			$schemaTable = $this->config->table( 'collabpadsbackend_schema' );
			$this->pdo->exec(
				"CREATE TABLE IF NOT EXISTS $schemaTable (version INT NOT NULL PRIMARY KEY, applied BIGINT NOT NULL)"
			);
			$applied = array_map( 'intval', $this->pdo->query( "SELECT version FROM $schemaTable" )
				->fetchAll( PDO::FETCH_COLUMN ) );
			$done = [];
			foreach ( $this->getMigrationFiles() as $version => $file ) {
				if ( in_array( $version, $applied, true ) ) {
					continue;
				}
				$this->logger->info( 'Applying database migration {file}', [ 'file' => basename( $file ) ] );
				foreach ( $this->getStatements( $file ) as $statement ) {
					$this->pdo->exec( $statement );
				}
				$insert = $this->pdo->prepare( "INSERT INTO $schemaTable (version, applied) VALUES (?, ?)" );
				$insert->execute( [ $version, time() ] );
				$done[] = $version;
			}
			return $done;
		} finally {
			$this->unlock( $lockName );
		}
	}

	/**
	 * @return string[] version => file
	 */
	private function getMigrationFiles(): array {
		$files = [];
		foreach ( glob( "{$this->sqlDir}/{$this->config->type}/*.sql" ) as $file ) {
			if ( preg_match( '/^(\d+)_/', basename( $file ), $m ) ) {
				$files[(int)$m[1]] = $file;
			}
		}
		ksort( $files );
		return $files;
	}

	/**
	 * @param string $file
	 * @return string[]
	 */
	private function getStatements( string $file ): array {
		$sql = file_get_contents( $file );
		$sql = preg_replace( '/^--.*$/m', '', $sql );
		$sql = str_replace(
			[ '/*_*/', '/*$wgDBTableOptions*/' ],
			[ $this->config->prefix, $this->config->tableOptions ],
			$sql
		);
		return array_filter( array_map( 'trim', preg_split( '/;\s*$/m', $sql ) ) );
	}

	/**
	 * @param string $name
	 */
	private function lock( string $name ): void {
		if ( $this->config->type === DbConfig::TYPE_MYSQL ) {
			$stmt = $this->pdo->prepare( 'SELECT GET_LOCK(?, 60)' );
			$stmt->execute( [ $name ] );
			if ( (int)$stmt->fetchColumn() !== 1 ) {
				throw new RuntimeException( 'Could not get migration lock' );
			}
		} else {
			$stmt = $this->pdo->prepare( 'SELECT pg_advisory_lock(hashtext(?))' );
			$stmt->execute( [ $name ] );
		}
	}

	/**
	 * @param string $name
	 */
	private function unlock( string $name ): void {
		if ( $this->config->type === DbConfig::TYPE_MYSQL ) {
			$this->pdo->prepare( 'SELECT RELEASE_LOCK(?)' )->execute( [ $name ] );
		} else {
			$this->pdo->prepare( 'SELECT pg_advisory_unlock(hashtext(?))' )->execute( [ $name ] );
		}
	}
}
