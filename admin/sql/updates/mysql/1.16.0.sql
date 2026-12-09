--
-- 1.16.0: email recipients are stored by field id ({"field_id": 12}), not by field code. The rows are
-- converted by script.php (RecipientFields::migrateDatabase) after this file runs; only the comment changes here.
--
ALTER TABLE `#__regforms_email_templates`
    MODIFY `recipient_fields` JSON DEFAULT NULL COMMENT 'Array of {field_id} (an EMAIL field of the form or an ancestor) for To addresses';
