-- N50: the top-level form is a "division" (stored value 'division', was 'root'); script.php's preflight has widened
-- the column to take both values
UPDATE `#__regforms_form_definitions` SET `relationship_type` = 'division' WHERE `relationship_type` = 'root';
ALTER TABLE `#__regforms_form_definitions` MODIFY `relationship_type` ENUM('division','sub_form','linked') NOT NULL DEFAULT 'division';
