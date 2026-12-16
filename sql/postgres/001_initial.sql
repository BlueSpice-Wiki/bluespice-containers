-- CollabPads backend schema, owned by the backend (not by MediaWiki's update.php).
-- /*_*/ is replaced with the configured table prefix.

CREATE TABLE IF NOT EXISTS /*_*/collabpadsbackend_session (
	cps_id BIGSERIAL NOT NULL,
	cps_wiki TEXT NOT NULL,
	cps_page_namespace INT NOT NULL,
	cps_page_title TEXT NOT NULL,
	cps_token TEXT NOT NULL,
	cps_owner INT NOT NULL,
	cps_node TEXT DEFAULT NULL,
	cps_lease_until BIGINT NOT NULL DEFAULT 0,
	cps_created BIGINT NOT NULL,
	cps_touched BIGINT NOT NULL,
	PRIMARY KEY (cps_id)
);
CREATE UNIQUE INDEX IF NOT EXISTS /*_*/cps_page ON /*_*/collabpadsbackend_session (cps_wiki, cps_page_namespace, cps_page_title);
CREATE INDEX IF NOT EXISTS /*_*/cps_touched ON /*_*/collabpadsbackend_session (cps_touched);

CREATE TABLE IF NOT EXISTS /*_*/collabpadsbackend_author (
	cpa_session BIGINT NOT NULL,
	cpa_id INT NOT NULL,
	cpa_name TEXT NOT NULL,
	cpa_real_name TEXT NOT NULL DEFAULT '',
	cpa_color TEXT NOT NULL,
	cpa_created BIGINT NOT NULL,
	PRIMARY KEY (cpa_session, cpa_id)
);
CREATE UNIQUE INDEX IF NOT EXISTS /*_*/cpa_name ON /*_*/collabpadsbackend_author (cpa_session, cpa_name);

-- Append-only change log: one row per accepted (rebased) change.
-- cpc_seq is the history position of the first transaction of the change.
CREATE TABLE IF NOT EXISTS /*_*/collabpadsbackend_change (
	cpc_session BIGINT NOT NULL,
	cpc_seq BIGINT NOT NULL,
	cpc_length INT NOT NULL,
	cpc_author INT NOT NULL,
	cpc_payload TEXT NOT NULL,
	cpc_created BIGINT NOT NULL,
	PRIMARY KEY (cpc_session, cpc_seq)
);
