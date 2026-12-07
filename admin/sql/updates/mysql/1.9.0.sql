--
-- Table: Throttle
-- Fixed-window request counters for public endpoints (rate limiting by IP / submission).
--
CREATE TABLE IF NOT EXISTS `#__regforms_throttle` (
    `bucket` VARCHAR(32) NOT NULL,
    `ident` CHAR(64) NOT NULL COMMENT 'SHA-256 of the limited key (IP address or submission UUID)',
    `hits` INT UNSIGNED NOT NULL DEFAULT 0,
    `window_start` DATETIME NOT NULL,
    PRIMARY KEY (`bucket`, `ident`),
    KEY `idx_window_start` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Removed: the unused form_templates table (never read or written by the component).
--
DROP TABLE IF EXISTS `#__regforms_form_templates`;
