-- 1.36.0: bounce matching, step 1 (plan Phase 12): each email's Message-ID and one row per recipient address

ALTER TABLE `#__regforms_email_log` ADD COLUMN `message_id` VARCHAR(255) NULL COMMENT 'The Message-ID header without <>; NULL when none was made';
ALTER TABLE `#__regforms_email_log` ADD INDEX `idx_message_id` (`message_id`);

--
-- Table: Email Log Recipients
-- One row per address an email went to (plan Phase 12): To addresses from recipient questions, fixed addresses, the
-- tournament BCC. Bounces are matched on the log row's Message-ID and this address. Removed with the log row.
--
CREATE TABLE IF NOT EXISTS `#__regforms_email_log_recipients` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `log_id` INT UNSIGNED NOT NULL,
    `address` VARCHAR(254) NOT NULL,
    `kind` VARCHAR(10) NOT NULL COMMENT 'field, fixed, bcc',
    `field_id` INT UNSIGNED NULL COMMENT 'kind field: the recipient question; NULL once it is deleted',
    PRIMARY KEY (`id`),
    KEY `idx_log` (`log_id`),
    KEY `idx_address` (`address`),
    CONSTRAINT `fk_emailrcpt_log` FOREIGN KEY (`log_id`)
        REFERENCES `#__regforms_email_log` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_emailrcpt_field` FOREIGN KEY (`field_id`)
        REFERENCES `#__regforms_form_fields` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
