-- 1.37.0: fixed To and BCC addresses on email templates, To or BCC per recipient question (plan Phase 12, N38)

ALTER TABLE `#__regforms_email_templates` ADD COLUMN `fixed_to` TEXT NULL COMMENT 'Fixed To addresses, comma-separated (AddressList); NULL = none' AFTER `recipient_fields`;
ALTER TABLE `#__regforms_email_templates` ADD COLUMN `fixed_bcc` TEXT NULL COMMENT 'Fixed BCC addresses, comma-separated (AddressList); NULL = none' AFTER `fixed_to`;
ALTER TABLE `#__regforms_email_log_recipients` ADD COLUMN `bcc` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = sent as BCC' AFTER `kind`;
UPDATE `#__regforms_email_log_recipients` SET `kind` = 'tournament', `bcc` = 1 WHERE `kind` = 'bcc';
