<?php
/**
 * State of the update routine of the `bluespice/wiki` container (`run-updates`, `run-logged-update-scripts`), e.g.
 * the version of the last successful update and the one-off `preupdate.d`/`postupdate.d` scripts that already ran.
 *
 * Stored in the `updatelog` table of the (root) wiki database, so no shared filesystem is needed, e.g. for
 * multiple containers without a shared `/data` volume.
 *
 * Usage (see `/app/bin/update-state`):
 *   update-state get <key>          Prints the value, or nothing if it is not set
 *   update-state set <key> <value>
 */

use MediaWiki\Maintenance\Maintenance;

class BlueSpiceWikiContainerUpdateState extends Maintenance {

	/** Prefix of `ul_key`, to avoid conflicts with the keys of MediaWiki and extensions */
	private const KEY_PREFIX = 'bluespice-wiki-container:';

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Get or set the state of the update routine of the `bluespice/wiki` container' );
		$this->addArg( 'action', '`get` or `set`' );
		$this->addArg( 'key', 'e.g. `baseversion` or `postupdate:<script>`' );
		$this->addArg( 'value', 'Value to set (`set` only)', false );
	}

	public function execute() {
		$action = $this->getArg( 0 );
		$key = self::KEY_PREFIX . $this->getArg( 1 );
		// `ul_key` is VARCHAR(255)
		if ( strlen( $key ) > 255 ) {
			$this->fatalError( "Key too long: $key" );
		}
		// Always use the primary database, the value may have been set right before
		$dbw = $this->getPrimaryDB();

		if ( $action === 'get' ) {
			$value = $dbw->newSelectQueryBuilder()
				->select( 'ul_value' )
				->from( 'updatelog' )
				->where( [ 'ul_key' => $key ] )
				->caller( __METHOD__ )
				->fetchField();
			// Raw output without newline, so it can be used in shell scripts: `$(update-state get <key>)`
			fwrite( STDOUT, is_string( $value ) ? $value : '' );
			return true;
		}

		if ( $action === 'set' ) {
			if ( !$this->hasArg( 2 ) ) {
				$this->fatalError( 'Missing value' );
			}
			$dbw->newReplaceQueryBuilder()
				->replaceInto( 'updatelog' )
				->uniqueIndexFields( 'ul_key' )
				->row( [ 'ul_key' => $key, 'ul_value' => $this->getArg( 2 ) ] )
				->caller( __METHOD__ )
				->execute();
			return true;
		}

		$this->fatalError( "Unknown action '$action', use `get` or `set`" );
	}
}

$maintClass = BlueSpiceWikiContainerUpdateState::class;
