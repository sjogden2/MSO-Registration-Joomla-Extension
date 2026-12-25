-- 1.47.0: "Show in results" removed; every question an entry shows is on the summary page and in the email blocks (plan Phase 11, N33)

ALTER TABLE `#__regforms_form_fields` DROP COLUMN `show_in_results`;
