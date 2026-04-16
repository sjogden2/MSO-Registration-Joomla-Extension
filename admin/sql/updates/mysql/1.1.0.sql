ALTER TABLE `#__regforms_form_definitions`
  ADD COLUMN `schedule_config` JSON DEFAULT NULL
  COMMENT 'Schedule configuration for self-schedule linked forms'
  AFTER `max_instances`;
