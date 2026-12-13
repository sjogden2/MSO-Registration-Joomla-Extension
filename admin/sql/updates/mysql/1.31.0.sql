-- 1.31.0: the email log (plan Phase 7, U8, reminders)
-- Every email send attempt (plan Phase 7, U8): public submit, edit and resend, and admin reminders; written only by
-- EmailService through EmailLog. Removed with the entry.
--
CREATE TABLE IF NOT EXISTS `#__regforms_email_log` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tournament_id` INT UNSIGNED NOT NULL,
    `submission_id` INT UNSIGNED NOT NULL COMMENT 'The entry the email was rendered for',
    `template_id` INT UNSIGNED NULL COMMENT 'NULL when the template was deleted since',
    `source` VARCHAR(20) NOT NULL COMMENT 'submit, edit, resend, reminder',
    `subject` VARCHAR(500) NOT NULL DEFAULT '',
    `recipients` TEXT NOT NULL COMMENT 'To addresses, comma-separated (the tournament BCC is not listed)',
    `status` VARCHAR(20) NOT NULL COMMENT 'sent, failed, no_recipient',
    `error` VARCHAR(500) NULL COMMENT 'failed: the message shown, with its error-log reference',
    `user_id` INT UNSIGNED NULL COMMENT 'Joomla user, when one was logged in',
    `sent_at` DATETIME NOT NULL COMMENT 'UTC',
    PRIMARY KEY (`id`),
    KEY `idx_submission` (`submission_id`, `id`),
    KEY `idx_sent_at` (`sent_at`, `status`),
    KEY `idx_tournament` (`tournament_id`),
    CONSTRAINT `fk_emaillog_submission` FOREIGN KEY (`submission_id`)
        REFERENCES `#__regforms_submissions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_emaillog_template` FOREIGN KEY (`template_id`)
        REFERENCES `#__regforms_email_templates` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
