-- 1.37.0: fixed To addresses on email templates (plan Phase 12, N38)

ALTER TABLE `#__regforms_email_templates` ADD COLUMN `recipient_addresses` TEXT NULL COMMENT 'Fixed To addresses, comma-separated (AddressList); NULL = none' AFTER `recipient_fields`;
