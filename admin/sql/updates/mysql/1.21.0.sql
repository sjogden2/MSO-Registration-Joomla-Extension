-- Sender per tournament (#30): From address, sender name, Reply-To; empty = the site's mail settings
ALTER TABLE `#__regforms_tournaments`
    ADD COLUMN `email_from` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'From address of this tournament''s emails; empty = the site''s' AFTER `bcc_emails`,
    ADD COLUMN `email_from_name` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Sender name; empty = the site''s' AFTER `email_from`,
    ADD COLUMN `email_reply_to` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Reply-To address; empty = the site''s' AFTER `email_from_name`;
