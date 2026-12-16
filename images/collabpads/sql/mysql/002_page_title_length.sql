-- Page titles are stored as returned by Title::getPartialURL(), which
-- percent-encodes non-ASCII bytes: up to 3 * 255 characters.
-- The unique key cps_page stays below InnoDB's 3072 byte limit.

ALTER TABLE /*_*/collabpadsbackend_session MODIFY cps_page_title VARBINARY(768) NOT NULL;
