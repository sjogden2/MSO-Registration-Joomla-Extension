-- P10: the tournament's description was admin-only; it is the tournament's Notes now (text kept).
-- "CHANGE old new TYPE" without the word COLUMN: Joomla's schema checker reads the new name as the 6th word
ALTER TABLE `#__regforms_tournaments` CHANGE `description` `notes` TEXT COMMENT 'Notes for administrators; never shown on the site';
