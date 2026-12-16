<?php

namespace MediaWiki\Extension\CollabPads\Backend\Db;

use PDO;
use RuntimeException;

class ConnectionFactory {

	/**
	 * @param DbConfig $config
	 * @return PDO
	 * @throws RuntimeException If the configured PostgreSQL schema does not exist
	 */
	public static function create( DbConfig $config ): PDO {
		$options = [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			PDO::ATTR_EMULATE_PREPARES => false,
			PDO::ATTR_STRINGIFY_FETCHES => false,
			PDO::ATTR_TIMEOUT => 5,
		];
		if ( $config->type === DbConfig::TYPE_MYSQL ) {
			$dsn = sprintf(
				'mysql:host=%s;port=%d;dbname=%s;charset=binary', $config->host, $config->port, $config->name
			);
			// rowCount() of UPDATE returns matched instead of changed rows (needed for leases)
			// Pdo\Mysql exists since PHP 8.4; the PDO constant is deprecated since 8.5
			$foundRows = defined( 'Pdo\Mysql::ATTR_FOUND_ROWS' )
				? constant( 'Pdo\Mysql::ATTR_FOUND_ROWS' )
				: PDO::MYSQL_ATTR_FOUND_ROWS;
			$options[$foundRows] = true;
			$pdo = new PDO( $dsn, $config->user, $config->password, $options );
			// Strict mode, so that truncation fails instead of silently corrupting data
			$pdo->exec( "SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'" );
		} else {
			$dsn = sprintf( 'pgsql:host=%s;port=%d;dbname=%s', $config->host, $config->port, $config->name );
			$pdo = new PDO( $dsn, $config->user, $config->password, $options );
			$pdo->exec( "SET client_encoding TO 'UTF8'" );
			// The schema belongs to the wiki; it is not created here
			$stmt = $pdo->prepare( 'SELECT 1 FROM pg_namespace WHERE nspname = ?' );
			$stmt->execute( [ $config->schema ] );
			if ( !$stmt->fetchColumn() ) {
				throw new RuntimeException( "PostgreSQL schema \"{$config->schema}\" does not exist" );
			}
			// Unqualified table names (queries, migrations) resolve to this schema only
			$pdo->exec( 'SET search_path TO "' . $config->schema . '"' );
		}
		return $pdo;
	}
}
