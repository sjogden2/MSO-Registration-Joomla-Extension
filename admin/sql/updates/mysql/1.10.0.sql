--
-- 1.10.0: `hidden` tournament status (finished tournaments, 404 on the public site for everyone).
--
ALTER TABLE `#__regforms_tournaments`
    MODIFY `status` ENUM('draft', 'open', 'closed', 'hidden') NOT NULL DEFAULT 'draft';

--
-- 1.10.0: test entries (made by managers in a draft tournament, or under such an entry).
--
ALTER TABLE `#__regforms_submissions`
    ADD COLUMN `is_test` TINYINT(1) NOT NULL DEFAULT 0
        COMMENT 'Made in a draft tournament (manager test), or under such an entry'
        AFTER `submitted_by_email`,
    ADD KEY `idx_tournament_test` (`tournament_id`, `is_test`);
