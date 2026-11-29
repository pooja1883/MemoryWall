-- Migration: Align v12/v13/v14/v15 databases with the approved 11-table MemoryWall schema
-- Idempotent and safe to rerun:
--   1. Ensures `albums` exists with `UNIQUE KEY uq_albums_event_id (event_id, id)`.
--   2. Drops any legacy/incorrect `fk_epa_event_album`, `fk_epa_album`, or `uq_albums_id_event`.
--   3. Logs and detaches (`album_id = NULL`) any invalid cross-event `album_id` references before adding the composite FK,
--      reporting affected rows without deleting photos or event_photo_associations.
--   4. Adds `CONSTRAINT fk_epa_event_album FOREIGN KEY (event_id, album_id) REFERENCES albums (event_id, id) ON DELETE RESTRICT ON UPDATE CASCADE`.
--   5. Ensures `photo_action_logs` exists and archives legacy `action_logs` to `_archived_action_logs` without losing data.

USE `memorywall_db`;

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- 1. Ensure `albums` table exists
CREATE TABLE IF NOT EXISTS `albums` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` BIGINT UNSIGNED NOT NULL,
  `title` VARCHAR(150) NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_albums_event_id` (`event_id`, `id`),
  CONSTRAINT `fk_albums_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Drop existing `fk_epa_event_album` and `fk_epa_album` on `event_photo_associations` if present (so v14/v15 constraints can be replaced cleanly)
SET @drop_fk_ea_exists := (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'event_photo_associations'
    AND CONSTRAINT_NAME = 'fk_epa_event_album'
    AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_drop_fk_ea := IF(
  @drop_fk_ea_exists > 0,
  'ALTER TABLE `event_photo_associations` DROP FOREIGN KEY `fk_epa_event_album`',
  'SELECT 1'
);
PREPARE stmt_drop_fk_ea FROM @sql_drop_fk_ea;
EXECUTE stmt_drop_fk_ea;
DEALLOCATE PREPARE stmt_drop_fk_ea;

SET @drop_fk_alb_exists := (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'event_photo_associations'
    AND CONSTRAINT_NAME = 'fk_epa_album'
    AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_drop_fk_alb := IF(
  @drop_fk_alb_exists > 0,
  'ALTER TABLE `event_photo_associations` DROP FOREIGN KEY `fk_epa_album`',
  'SELECT 1'
);
PREPARE stmt_drop_fk_alb FROM @sql_drop_fk_alb;
EXECUTE stmt_drop_fk_alb;
DEALLOCATE PREPARE stmt_drop_fk_alb;

-- 3. Ensure `UNIQUE KEY uq_albums_event_id (event_id, id)` exists on `albums` and remove reversed `uq_albums_id_event` if present
SET @uk_new_exists := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'albums'
    AND INDEX_NAME = 'uq_albums_event_id'
);
SET @sql_add_uk_new := IF(
  @uk_new_exists = 0,
  'ALTER TABLE `albums` ADD UNIQUE KEY `uq_albums_event_id` (`event_id`, `id`)',
  'SELECT 1'
);
PREPARE stmt_add_uk_new FROM @sql_add_uk_new;
EXECUTE stmt_add_uk_new;
DEALLOCATE PREPARE stmt_add_uk_new;

SET @uk_old_exists := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'albums'
    AND INDEX_NAME = 'uq_albums_id_event'
);
SET @sql_drop_uk_old := IF(
  @uk_old_exists > 0,
  'ALTER TABLE `albums` DROP INDEX `uq_albums_id_event`',
  'SELECT 1'
);
PREPARE stmt_drop_uk_old FROM @sql_drop_uk_old;
EXECUTE stmt_drop_uk_old;
DEALLOCATE PREPARE stmt_drop_uk_old;

-- 4. Ensure `album_id` column and supporting indexes exist on `event_photo_associations`
SET @col_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'event_photo_associations'
    AND COLUMN_NAME = 'album_id'
);
SET @sql_add_col := IF(
  @col_exists = 0,
  'ALTER TABLE `event_photo_associations` ADD COLUMN `album_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `photo_id`',
  'SELECT 1'
);
PREPARE stmt_add_col FROM @sql_add_col;
EXECUTE stmt_add_col;
DEALLOCATE PREPARE stmt_add_col;

SET @idx_alb_exists := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'event_photo_associations'
    AND INDEX_NAME = 'idx_epa_album_id'
);
SET @sql_add_idx_alb := IF(
  @idx_alb_exists = 0,
  'ALTER TABLE `event_photo_associations` ADD KEY `idx_epa_album_id` (`album_id`)',
  'SELECT 1'
);
PREPARE stmt_add_idx_alb FROM @sql_add_idx_alb;
EXECUTE stmt_add_idx_alb;
DEALLOCATE PREPARE stmt_add_idx_alb;

SET @idx_ea_exists := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'event_photo_associations'
    AND INDEX_NAME = 'idx_epa_event_album'
);
SET @sql_add_idx_ea := IF(
  @idx_ea_exists = 0,
  'ALTER TABLE `event_photo_associations` ADD KEY `idx_epa_event_album` (`event_id`, `album_id`)',
  'SELECT 1'
);
PREPARE stmt_add_idx_ea FROM @sql_add_idx_ea;
EXECUTE stmt_add_idx_ea;
DEALLOCATE PREPARE stmt_add_idx_ea;

-- 5. Detect, record, and safely detach any existing invalid cross-event album associations
CREATE TABLE IF NOT EXISTS `_migration_invalid_album_associations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `association_id` BIGINT UNSIGNED NOT NULL,
  `association_event_id` BIGINT UNSIGNED NOT NULL,
  `invalid_album_id` BIGINT UNSIGNED NOT NULL,
  `album_actual_event_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `detected_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_miaa_assoc_album` (`association_id`, `invalid_album_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `_migration_invalid_album_associations`
  (`association_id`, `association_event_id`, `invalid_album_id`, `album_actual_event_id`)
SELECT
  epa.`id`,
  epa.`event_id`,
  epa.`album_id`,
  a.`event_id`
FROM `event_photo_associations` epa
LEFT JOIN `albums` a
  ON a.`id` = epa.`album_id`
WHERE epa.`album_id` IS NOT NULL
  AND (a.`id` IS NULL OR a.`event_id` <> epa.`event_id`);

SET @invalid_cross_event_count := (
  SELECT COUNT(*)
  FROM `event_photo_associations` epa
  LEFT JOIN `albums` a
    ON a.`id` = epa.`album_id`
  WHERE epa.`album_id` IS NOT NULL
    AND (a.`id` IS NULL OR a.`event_id` <> epa.`event_id`)
);

UPDATE `event_photo_associations` epa
LEFT JOIN `albums` a
  ON a.`id` = epa.`album_id`
SET epa.`album_id` = NULL
WHERE epa.`album_id` IS NOT NULL
  AND (a.`id` IS NULL OR a.`event_id` <> epa.`event_id`);

SELECT
  @invalid_cross_event_count AS detached_invalid_cross_event_associations,
  'Inspect _migration_invalid_album_associations if count > 0' AS migration_note;

-- 6. Add corrected composite foreign key:
--    FOREIGN KEY (event_id, album_id) REFERENCES albums (event_id, id) ON DELETE RESTRICT ON UPDATE CASCADE
ALTER TABLE `event_photo_associations`
  ADD CONSTRAINT `fk_epa_event_album`
  FOREIGN KEY (`event_id`, `album_id`) REFERENCES `albums` (`event_id`, `id`)
  ON DELETE RESTRICT
  ON UPDATE CASCADE;

-- 7. Ensure `photo_action_logs` table exists
CREATE TABLE IF NOT EXISTS `photo_action_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_photo_association_id` BIGINT UNSIGNED NOT NULL,
  `actor_type` ENUM('visitor', 'admin', 'system') NOT NULL,
  `action_type` VARCHAR(64) NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  KEY `idx_pal_epa_created` (`event_photo_association_id`, `created_at`),
  CONSTRAINT `fk_pal_epa`
    FOREIGN KEY (`event_photo_association_id`) REFERENCES `event_photo_associations` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Preserve legacy `action_logs` data in `_archived_action_logs` if present (never silently drop/discard)
SET @old_al_exists := (
  SELECT COUNT(*)
  FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'action_logs'
);
SET @arch_al_exists := (
  SELECT COUNT(*)
  FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = '_archived_action_logs'
);
SET @sql_archive_al := IF(
  @old_al_exists > 0 AND @arch_al_exists = 0,
  'RENAME TABLE `action_logs` TO `_archived_action_logs`',
  'SELECT 1'
);
PREPARE stmt_archive_al FROM @sql_archive_al;
EXECUTE stmt_archive_al;
DEALLOCATE PREPARE stmt_archive_al;
