-- Change history of stored answers (#81): on for every tournament, existing ones included
ALTER TABLE `#__regforms_tournaments`
    ADD COLUMN `track_history` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Record changes of stored answers in #__regforms_value_history' AFTER `email_reply_to`;

-- -----------------------------------------------------------
-- Change history of stored answers (#81); written only by ValueWriter
-- -----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `#__regforms_value_history` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `submission_id` INT UNSIGNED NOT NULL,
    `field_id` INT UNSIGNED NOT NULL,
    `old_value` TEXT NULL COMMENT 'NULL = no answer before',
    `new_value` TEXT NULL COMMENT 'NULL = answer removed',
    `changed_at` DATETIME NOT NULL COMMENT 'UTC',
    `source` VARCHAR(20) NOT NULL COMMENT 'edit, write_back, rule, solver, import',
    `via_submission_id` INT UNSIGNED NULL COMMENT 'write-back: the entry that made the change',
    `user_id` INT UNSIGNED NULL COMMENT 'Joomla user, when one was logged in',
    PRIMARY KEY (`id`),
    KEY `idx_submission_changed` (`submission_id`, `changed_at`),
    KEY `idx_field` (`field_id`),
    KEY `idx_via` (`via_submission_id`),
    CONSTRAINT `fk_hist_submission` FOREIGN KEY (`submission_id`)
        REFERENCES `#__regforms_submissions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_hist_field` FOREIGN KEY (`field_id`)
        REFERENCES `#__regforms_form_fields` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_hist_via` FOREIGN KEY (`via_submission_id`)
        REFERENCES `#__regforms_submissions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
