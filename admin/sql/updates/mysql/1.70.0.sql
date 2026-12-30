-- N51: the tournament editor's setup check (on/off) and the warnings an admin ignored
ALTER TABLE `#__regforms_tournaments` ADD COLUMN `setup_check` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Show the setup check in the tournament editor (N51)' AFTER `track_history`;
ALTER TABLE `#__regforms_tournaments` ADD COLUMN `setup_ignored` TEXT COMMENT 'Setup check warnings ignored: JSON list of warning keys' AFTER `setup_check`;
