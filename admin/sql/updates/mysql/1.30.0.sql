-- Expected teams on the Submissions page (plan Phase 7, U3/U6): a root form's team field
ALTER TABLE `#__regforms_form_definitions`
    ADD COLUMN `team_field_id` INT UNSIGNED DEFAULT NULL COMMENT 'Root forms: the question whose options are the expected teams' AFTER `schedule_config`;
