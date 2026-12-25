-- 1.48.0: a form's Display Name, shown to families instead of its Name when set (plan Phase 11, N35)

ALTER TABLE `#__regforms_form_definitions` ADD COLUMN `display_title` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Shown to families instead of title when set (N35)' AFTER `title`;
