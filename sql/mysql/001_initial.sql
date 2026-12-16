-- CollabPads backend schema, owned by the backend (not by MediaWiki's update.php).
-- /*_*/ is replaced with the configured table prefix.

CREATE TABLE IF NOT EXISTS /*_*/collabpadsbackend_session (
	cps_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	cps_wiki VARBINARY(255) NOT NULL,
	cps_page_namespace INT NOT NULL,
	cps_page_title VARBINARY(255) NOT NULL,
	cps_token VARBINARY(64) NOT NULL,
	cps_owner INT UNSIGNED NOT NULL,
	cps_node VARBINARY(64) DEFAULT NULL,
	cps_lease_until BIGINT NOT NULL DEFAULT 0,
	cps_created BIGINT NOT NULL,
	cps_touched BIGINT NOT NULL,
	PRIMARY KEY (cps_id),
	UNIQUE KEY cps_page (cps_wiki, cps_page_namespace, cps_page_title),
	KEY cps_touched (cps_touched)
) /*$wgDBTableOptions*/;

CREATE TABLE IF NOT EXISTS /*_*/collabpadsbackend_author (
	cpa_session BIGINT UNSIGNED NOT NULL,
	cpa_id INT UNSIGNED NOT NULL,
	cpa_name VARBINARY(255) NOT NULL,
	cpa_real_name VARBINARY(255) NOT NULL DEFAULT '',
	cpa_color VARBINARY(6) NOT NULL,
	cpa_created BIGINT NOT NULL,
	PRIMARY KEY (cpa_session, cpa_id),
	UNIQUE KEY cpa_name (cpa_session, cpa_name)
) /*$wgDBTableOptions*/;

-- Append-only change log: one row per accepted (rebased) change.
-- cpc_seq is the history position of the first transaction of the change.
CREATE TABLE IF NOT EXISTS /*_*/collabpadsbackend_change (
	cpc_session BIGINT UNSIGNED NOT NULL,
	cpc_seq BIGINT UNSIGNED NOT NULL,
	cpc_length INT UNSIGNED NOT NULL,
	cpc_author INT UNSIGNED NOT NULL,
	cpc_payload LONGBLOB NOT NULL,
	cpc_created BIGINT NOT NULL,
	PRIMARY KEY (cpc_session, cpc_seq)
) /*$wgDBTableOptions*/;
