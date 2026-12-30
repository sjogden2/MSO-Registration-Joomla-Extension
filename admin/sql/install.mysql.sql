--
-- Table: Tournaments
--
CREATE TABLE IF NOT EXISTS `#__regforms_tournaments` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(255) NOT NULL DEFAULT '',
    `slug` VARCHAR(255) NOT NULL DEFAULT '',
    `notes` TEXT COMMENT 'Notes for administrators; never shown on the site',
    `status` ENUM('draft', 'open', 'closed', 'hidden') NOT NULL DEFAULT 'draft',
    `bcc_emails` TEXT COMMENT 'Comma-separated BCC addresses',
    `email_from` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'From address of this tournament''s emails; empty = the site''s',
    `email_from_name` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Sender name; empty = the site''s',
    `email_reply_to` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Reply-To address; empty = the site''s',
    `track_history` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Record changes of stored answers in #__regforms_value_history',
    `setup_check` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Show the setup check in the tournament editor (N51)',
    `setup_ignored` TEXT COMMENT 'Setup check warnings ignored: JSON list of warning keys',
    `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `created_by` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Table: Form Definitions
-- Each tournament has a tree of forms linked by parent_form_id.
--
CREATE TABLE IF NOT EXISTS `#__regforms_form_definitions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tournament_id` INT UNSIGNED NOT NULL,
    `parent_form_id` INT UNSIGNED DEFAULT NULL COMMENT 'FK to parent form definition (NULL for divisions)',
    `relationship_type` ENUM('division', 'sub_form', 'linked') NOT NULL DEFAULT 'division',
    `title` VARCHAR(255) NOT NULL DEFAULT '',
    `display_title` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Shown to families instead of title when set (N35)',
    `code` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'URL-safe identifier for email placeholders',
    `description` TEXT COMMENT 'Shown to families at the top of a division or linked form',
    `notes` TEXT COMMENT 'Notes for administrators; never shown on the site',
    `sort_order` INT NOT NULL DEFAULT 0,
    `max_instances` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Max entries (e.g. 15 students per team)',
    `schedule_config` JSON DEFAULT NULL COMMENT 'Schedule configuration for self-schedule linked forms',
    `team_field_id` INT UNSIGNED DEFAULT NULL COMMENT 'Divisions: the question whose options are the expected teams',
    `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_tournament` (`tournament_id`),
    KEY `idx_tournament_parent` (`tournament_id`, `parent_form_id`),
    CONSTRAINT `fk_formdef_tournament` FOREIGN KEY (`tournament_id`)
        REFERENCES `#__regforms_tournaments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_formdef_parent` FOREIGN KEY (`parent_form_id`)
        REFERENCES `#__regforms_form_definitions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Table: Form Fields
-- Individual fields belonging to a form definition.
--
CREATE TABLE IF NOT EXISTS `#__regforms_form_fields` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `form_definition_id` INT UNSIGNED NOT NULL,
    `field_type` VARCHAR(30) NOT NULL COMMENT 'TEXT, EMAIL, MULTIPLE_CHOICE, CHECKBOX, etc.',
    `label` VARCHAR(255) NOT NULL DEFAULT '',
    `name` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Sanitized column name',
    `help_text` TEXT,
    `required` TINYINT(1) NOT NULL DEFAULT 0,
    `options` JSON DEFAULT NULL COMMENT 'Array of options for choice fields',
    `validation_rules` JSON DEFAULT NULL COMMENT 'Custom validation config',
    `field_config` JSON DEFAULT NULL COMMENT 'Type-specific config: columns, rows, min, max, scale labels, media URL',
    `sort_order` INT NOT NULL DEFAULT 0,
    `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_form_definition` (`form_definition_id`),
    KEY `idx_sort` (`form_definition_id`, `sort_order`),
    CONSTRAINT `fk_field_formdef` FOREIGN KEY (`form_definition_id`)
        REFERENCES `#__regforms_form_definitions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Table: Email Templates
-- Configurable email templates per form definition.
--
CREATE TABLE IF NOT EXISTS `#__regforms_email_templates` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `form_definition_id` INT UNSIGNED NOT NULL,
    `event` ENUM('on_submit', 'on_edit') NOT NULL DEFAULT 'on_submit',
    `subject` VARCHAR(255) NOT NULL DEFAULT '',
    `body` TEXT NOT NULL COMMENT 'HTML body with [[placeholder]] tokens',
    `recipient_fields` JSON DEFAULT NULL COMMENT 'Array of {field_id} (an EMAIL field of the form or an ancestor) for To addresses',
    `fixed_to` TEXT NULL COMMENT 'Fixed To addresses, comma-separated (AddressList); NULL = none',
    `fixed_bcc` TEXT NULL COMMENT 'Fixed BCC addresses, comma-separated (AddressList); NULL = none',
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `failure_enabled` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Failures and bounces section: send a notice',
    `failure_subject` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'The notice subject',
    `failure_body` TEXT NULL COMMENT 'The notice body (HTML, [[placeholders]])',
    `failure_recipient_fields` TEXT NULL COMMENT 'Notice recipients: as recipient_fields',
    `failure_fixed_to` TEXT NULL COMMENT 'Notice fixed To addresses (AddressList)',
    `failure_fixed_bcc` TEXT NULL COMMENT 'Notice fixed BCC addresses (AddressList)',
    `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_formdef_event` (`form_definition_id`, `event`),
    CONSTRAINT `fk_email_formdef` FOREIGN KEY (`form_definition_id`)
        REFERENCES `#__regforms_form_definitions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Table: Submissions (EAV header)
-- One row per form submission.
--
CREATE TABLE IF NOT EXISTS `#__regforms_submissions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uuid` CHAR(36) NOT NULL,
    `tournament_id` INT UNSIGNED NOT NULL,
    `form_definition_id` INT UNSIGNED NOT NULL,
    `parent_submission_id` INT UNSIGNED DEFAULT NULL COMMENT 'FK to parent submission (student->team, parent->student)',
    `status` ENUM('draft', 'submitted', 'edited') NOT NULL DEFAULT 'submitted',
    `submitted_by_email` VARCHAR(255) DEFAULT NULL,
    `is_test` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Made in a draft tournament (manager test), or under such an entry',
    `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `modified` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_uuid` (`uuid`),
    KEY `idx_tournament` (`tournament_id`),
    KEY `idx_tournament_test` (`tournament_id`, `is_test`),
    KEY `idx_formdef` (`form_definition_id`),
    KEY `idx_parent` (`parent_submission_id`),
    CONSTRAINT `fk_sub_tournament` FOREIGN KEY (`tournament_id`)
        REFERENCES `#__regforms_tournaments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_sub_formdef` FOREIGN KEY (`form_definition_id`)
        REFERENCES `#__regforms_form_definitions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_sub_parent` FOREIGN KEY (`parent_submission_id`)
        REFERENCES `#__regforms_submissions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Table: Submission Values (EAV body)
-- One row per field answer per submission.
--
CREATE TABLE IF NOT EXISTS `#__regforms_submission_values` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `submission_id` INT UNSIGNED NOT NULL,
    `field_id` INT UNSIGNED NOT NULL,
    `value` TEXT,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_submission_field` (`submission_id`, `field_id`),
    KEY `idx_field` (`field_id`),
    CONSTRAINT `fk_val_submission` FOREIGN KEY (`submission_id`)
        REFERENCES `#__regforms_submissions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_val_field` FOREIGN KEY (`field_id`)
        REFERENCES `#__regforms_form_fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Table: Value History
-- Changes of stored answers (#81); written only by ValueWriter.
--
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

--
-- Table: Email Log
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
    `message_id` VARCHAR(255) NULL COMMENT 'The Message-ID header without <>; NULL when none was made',
    `notice` VARCHAR(12) NULL COMMENT 'status failed: what became of its notice (FailureNotice)',
    `notice_for` INT UNSIGNED NULL COMMENT 'source notice: the send it is about',
    PRIMARY KEY (`id`),
    KEY `idx_submission` (`submission_id`, `id`),
    KEY `idx_sent_at` (`sent_at`, `status`),
    KEY `idx_tournament` (`tournament_id`),
    KEY `idx_message_id` (`message_id`),
    CONSTRAINT `fk_emaillog_submission` FOREIGN KEY (`submission_id`)
        REFERENCES `#__regforms_submissions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_emaillog_template` FOREIGN KEY (`template_id`)
        REFERENCES `#__regforms_email_templates` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_emaillog_notice_for` FOREIGN KEY (`notice_for`)
        REFERENCES `#__regforms_email_log` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Table: Email Log Recipients
-- One row per address an email went to (plan Phase 12): recipient questions, fixed addresses, the tournament BCC; To or
-- BCC. Bounces are matched on the log row's Message-ID and this address. Removed with the log row.
--
CREATE TABLE IF NOT EXISTS `#__regforms_email_log_recipients` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `log_id` INT UNSIGNED NOT NULL,
    `address` VARCHAR(254) NOT NULL,
    `kind` VARCHAR(10) NOT NULL COMMENT 'field, fixed, tournament (the tournament BCC)',
    `bcc` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = sent as BCC',
    `field_id` INT UNSIGNED NULL COMMENT 'kind field: the recipient question; NULL once it is deleted',
    PRIMARY KEY (`id`),
    KEY `idx_log` (`log_id`),
    KEY `idx_address` (`address`),
    CONSTRAINT `fk_emailrcpt_log` FOREIGN KEY (`log_id`)
        REFERENCES `#__regforms_email_log` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_emailrcpt_field` FOREIGN KEY (`field_id`)
        REFERENCES `#__regforms_form_fields` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Table: Solver Pins
-- Times the admin fixed in the Schedule Solver's proposal (plan Phase 7, U11): kept until Apply or Clear pins; the
-- solver places everything else around them. Removed with the form, the team entry or the question.
--
CREATE TABLE IF NOT EXISTS `#__regforms_email_bounces` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `log_id` INT UNSIGNED NOT NULL COMMENT 'The send the report is about; removed with it (and so with the entry)',
    `recipient_id` INT UNSIGNED NULL COMMENT 'The address of that send the report names; NULL = none of its recipients (listed, not dropped)',
    `address` VARCHAR(254) NOT NULL DEFAULT '' COMMENT 'The failed address as the report gives it; empty for an unreadable report',
    `kind` VARCHAR(12) NOT NULL COMMENT 'failure, unreadable',
    `status` VARCHAR(12) NULL COMMENT 'Enhanced status code (e.g. 5.1.1) when the report gives one',
    `reason` VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'One line from the report',
    `notice` VARCHAR(12) NULL COMMENT 'What became of its notice (FailureNotice); NULL: not one to notify',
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

CREATE TABLE IF NOT EXISTS `#__regforms_solver_pins` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `form_id` INT UNSIGNED NOT NULL COMMENT 'The self-schedule form',
    `submission_id` INT UNSIGNED NOT NULL COMMENT 'The team (division) entry',
    `field_id` INT UNSIGNED NOT NULL COMMENT 'The SCHEDULE question',
    `start_time` VARCHAR(32) NOT NULL COMMENT 'A timeslot of the question, e.g. Sat 09:00',
    `user_id` INT UNSIGNED NULL COMMENT 'The admin who pinned it',
    `created` DATETIME NOT NULL COMMENT 'UTC',
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_cell` (`form_id`, `submission_id`, `field_id`),
    CONSTRAINT `fk_pin_form` FOREIGN KEY (`form_id`)
        REFERENCES `#__regforms_form_definitions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pin_submission` FOREIGN KEY (`submission_id`)
        REFERENCES `#__regforms_submissions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pin_field` FOREIGN KEY (`field_id`)
        REFERENCES `#__regforms_form_fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Table: Solver Applies
-- Each Apply of the Schedule Solver (plan Phase 7, U11): the self-schedule entries it wrote, for the Reminders page's
-- "changed by the last Apply" list. Removed with the form.
--
CREATE TABLE IF NOT EXISTS `#__regforms_solver_applies` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `form_id` INT UNSIGNED NOT NULL COMMENT 'The self-schedule form',
    `entries` MEDIUMTEXT NOT NULL COMMENT 'JSON: ids of the self-schedule entries written',
    `user_id` INT UNSIGNED NULL,
    `applied_at` DATETIME NOT NULL COMMENT 'UTC',
    PRIMARY KEY (`id`),
    KEY `idx_form` (`form_id`, `id`),
    CONSTRAINT `fk_apply_form` FOREIGN KEY (`form_id`)
        REFERENCES `#__regforms_form_definitions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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
