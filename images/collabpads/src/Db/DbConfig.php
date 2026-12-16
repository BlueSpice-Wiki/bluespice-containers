<?php

namespace MediaWiki\Extension\CollabPads\Backend\Db;

use InvalidArgumentException;

/**
 * Database settings of the backend. The backend uses its own connection, but
 * normally the same database (and table prefix) as the wiki.
 */
class DbConfig {

	public const TYPE_MYSQL = 'mysql';
	public const TYPE_POSTGRES = 'postgres';

	/** @var string */
	public string $type;

	/** @var string */
	public string $host;

	/** @var int */
	public int $port;

	/** @var string */
	public string $name;

	/** @var string */
	public string $user;

	/** @var string */
	public string $password;

	/** @var string */
	public string $prefix;

	/** @var string PostgreSQL schema of the tables (required for PostgreSQL, unused for MySQL) */
	public string $schema = '';

	/** @var string MySQL table options */
	public string $tableOptions;

	/**
	 * @param array $config Backend configuration ('db-*' keys)
	 * @return self
	 * @throws InvalidArgumentException
	 */
	public static function fromArray( array $config ): self {
		$instance = new self();
		$type = strtolower( (string)( $config['db-type'] ?? self::TYPE_MYSQL ) );
		if ( $type === 'mariadb' ) {
			$type = self::TYPE_MYSQL;
		}
		if ( $type === 'pgsql' || $type === 'postgresql' ) {
			$type = self::TYPE_POSTGRES;
		}
		if ( !in_array( $type, [ self::TYPE_MYSQL, self::TYPE_POSTGRES ], true ) ) {
			throw new InvalidArgumentException( "Unsupported database type '$type' (use mysql or postgres)" );
		}
		$instance->type = $type;
		$instance->host = (string)( $config['db-host'] ?? '' );
		if ( $instance->host === '' ) {
			throw new InvalidArgumentException( 'Config "db-host" is not set' );
		}
		$defaultPort = $type === self::TYPE_MYSQL ? 3306 : 5432;
		$instance->port = (int)( $config['db-port'] ?? 0 ) ?: $defaultPort;
		$instance->name = (string)( $config['db-name'] ?? '' );
		if ( $instance->name === '' ) {
			throw new InvalidArgumentException( 'Config "db-name" is not set' );
		}
		$instance->user = (string)( $config['db-user'] ?? '' );
		$instance->password = (string)( $config['db-password'] ?? '' );
		$instance->prefix = (string)( $config['db-prefix'] ?? '' );
		if ( !preg_match( '/^[A-Za-z0-9_]*$/', $instance->prefix ) ) {
			throw new InvalidArgumentException( 'Config "db-prefix" may only contain A-Z, a-z, 0-9 and _' );
		}
		if ( $type === self::TYPE_POSTGRES ) {
			$instance->schema = (string)( $config['db-schema'] ?? '' );
			if ( $instance->schema === '' ) {
				throw new InvalidArgumentException(
					'Config "db-schema" is required for PostgreSQL (usually the wiki\'s $wgDBmwschema)'
				);
			}
			if ( !preg_match( '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $instance->schema ) ) {
				throw new InvalidArgumentException(
					'Config "db-schema" must start with A-Z, a-z or _ and may only contain A-Z, a-z, 0-9 and _'
				);
			}
		}
		$instance->tableOptions = (string)( $config['db-table-options'] ?? 'ENGINE=InnoDB, DEFAULT CHARSET=binary' );
		return $instance;
	}

	/**
	 * @param string $table Unprefixed table name, e.g. "collabpadsbackend_change"
	 * @return string
	 */
	public function table( string $table ): string {
		return $this->prefix . $table;
	}
}
