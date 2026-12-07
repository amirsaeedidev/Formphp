-- Service time restrictions + flexible durations — schema version 16 -> 17
-- MySQL 8.0.16+ / MariaDB 10.6+. Additive only: no table, column or row is dropped.
--
-- Preferred way to apply (no phpMyAdmin needed, the app also does this on the
-- first request after the code update):
--     php scripts/upgrade-schema.php
--
-- Manual equivalent, if you must run it in phpMyAdmin / MySQL CLI:
--     ALTER TABLE `services` ADD COLUMN `allowed_time_ranges` LONGTEXT NULL;
--     INSERT INTO `schema_migrations`(`version`,`applied_at`) VALUES (17, NOW());
--
-- `allowed_time_ranges` holds a JSON list of daily windows, for example:
--     [{"start":"10:00","end":"14:00"},{"start":"16:00","end":"18:00"}]
-- NULL or an empty list means "no restriction": the service keeps using every
-- published working hour exactly like before this change.

ALTER TABLE `services`
    ADD COLUMN `allowed_time_ranges` LONGTEXT NULL;

INSERT INTO `schema_migrations` (`version`, `applied_at`)
SELECT 17, NOW()
WHERE NOT EXISTS (SELECT 1 FROM `schema_migrations` WHERE `version` = 17);
