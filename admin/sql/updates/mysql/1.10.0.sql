--
-- 1.10.0: `hidden` tournament status (finished tournaments, 404 on the public site for everyone).
--
ALTER TABLE `#__regforms_tournaments`
    MODIFY `status` ENUM('draft', 'open', 'closed', 'hidden') NOT NULL DEFAULT 'draft';
