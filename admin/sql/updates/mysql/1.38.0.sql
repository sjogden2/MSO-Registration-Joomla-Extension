-- 1.38.0: bounces read from the bounce mailbox, and where the reading got to (plan Phase 12, step 4a)

CREATE TABLE IF NOT EXISTS `#__regforms_email_bounces` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `log_id` INT UNSIGNED NOT NULL COMMENT 'The send the report is about; removed with it (and so with the entry)',
    `recipient_id` INT UNSIGNED NULL COMMENT 'The address of that send the report names; NULL = none of its recipients (listed, not dropped)',
    `address` VARCHAR(254) NOT NULL DEFAULT '' COMMENT 'The failed address as the report gives it; empty for an unreadable report',
    `kind` VARCHAR(12) NOT NULL COMMENT 'failure, unreadable',
    `status` VARCHAR(12) NULL COMMENT 'Enhanced status code (e.g. 5.1.1) when the report gives one',
    `reason` VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'One line from the report',
    `report_key` CHAR(64) NOT NULL COMMENT 'sha256 of the report Message-ID (else of the report): each report is stored once',
    `arrived_at` DATETIME NULL COMMENT 'UTC: when the mailbox received the report (IMAP INTERNALDATE); NULL when the server gave none (never notified)',
    `created` DATETIME NOT NULL COMMENT 'UTC: when it was read',
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_report` (`report_key`, `address`),
    KEY `idx_log` (`log_id`),
    KEY `idx_recipient` (`recipient_id`),
    CONSTRAINT `fk_bounce_log` FOREIGN KEY (`log_id`)
        REFERENCES `#__regforms_email_log` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_bounce_recipient` FOREIGN KEY (`recipient_id`)
        REFERENCES `#__regforms_email_log_recipients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `#__regforms_bounce_mailbox` (
    `id` TINYINT UNSIGNED NOT NULL COMMENT 'Always 1: one bounce mailbox per site',
    `mailbox` VARCHAR(400) NOT NULL DEFAULT '' COMMENT 'user@host:port/folder the position belongs to',
    `uid_validity` BIGINT UNSIGNED NULL COMMENT 'The folder UIDVALIDITY the position belongs to',
    `last_uid` BIGINT UNSIGNED NULL COMMENT 'Every message up to this UID has been handled',
    `last_run` DATETIME NULL COMMENT 'UTC',
    `last_ok` DATETIME NULL COMMENT 'UTC: the last run that read the mailbox',
    `last_result` TEXT NULL COMMENT 'JSON: what the last run found',
    `last_error` VARCHAR(500) NULL COMMENT 'Why the last run failed; NULL when it did not',
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
