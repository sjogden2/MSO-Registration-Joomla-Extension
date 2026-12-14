-- 1.34.0: Schedule Solver pins and the record of each Apply (plan Phase 7, U11)

--
-- Table: Solver Pins
-- Times the admin fixed in the Schedule Solver's proposal (plan Phase 7, U11): kept until Apply or Clear pins; the
-- solver places everything else around them. Removed with the form, the team entry or the question.
--
CREATE TABLE IF NOT EXISTS `#__regforms_solver_pins` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `form_id` INT UNSIGNED NOT NULL COMMENT 'The self-schedule form',
    `submission_id` INT UNSIGNED NOT NULL COMMENT 'The team (root) entry',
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
