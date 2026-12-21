-- 1.39.0: the email template's Failures and bounces section and its notices (plan Phase 12, step 4b)

ALTER TABLE `#__regforms_email_templates` ADD COLUMN `failure_enabled` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Failures and bounces section: send a notice' AFTER `enabled`;
ALTER TABLE `#__regforms_email_templates` ADD COLUMN `failure_subject` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'The notice subject' AFTER `failure_enabled`;
ALTER TABLE `#__regforms_email_templates` ADD COLUMN `failure_body` TEXT NULL COMMENT 'The notice body (HTML, [[placeholders]])' AFTER `failure_subject`;
ALTER TABLE `#__regforms_email_templates` ADD COLUMN `failure_recipient_fields` TEXT NULL COMMENT 'Notice recipients: as recipient_fields' AFTER `failure_body`;
ALTER TABLE `#__regforms_email_templates` ADD COLUMN `failure_fixed_to` TEXT NULL COMMENT 'Notice fixed To addresses (AddressList)' AFTER `failure_recipient_fields`;
ALTER TABLE `#__regforms_email_templates` ADD COLUMN `failure_fixed_bcc` TEXT NULL COMMENT 'Notice fixed BCC addresses (AddressList)' AFTER `failure_fixed_to`;
ALTER TABLE `#__regforms_email_log` ADD COLUMN `notice` VARCHAR(12) NULL COMMENT 'status failed: what became of its notice (FailureNotice)' AFTER `message_id`;
ALTER TABLE `#__regforms_email_log` ADD COLUMN `notice_for` INT UNSIGNED NULL COMMENT 'source notice: the send it is about' AFTER `notice`;
ALTER TABLE `#__regforms_email_log` ADD CONSTRAINT `fk_emaillog_notice_for` FOREIGN KEY (`notice_for`) REFERENCES `#__regforms_email_log` (`id`) ON DELETE CASCADE;
ALTER TABLE `#__regforms_email_bounces` ADD COLUMN `notice` VARCHAR(12) NULL COMMENT 'What became of its notice (FailureNotice); NULL: not one to notify' AFTER `reason`;
