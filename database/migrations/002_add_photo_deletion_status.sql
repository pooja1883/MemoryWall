-- Migration 002: Add global deletion-request status tracking on `photos`
-- Keeps the approved 11 core tables intact and preserves all existing records and consent/moderation history.
-- Idempotent and safe to rerun.

USE `memorywall_db`;

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- 1. Add `deletion_status` column on `photos` if missing
SET @col_del_status := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'photos'
    AND COLUMN_NAME = 'deletion_status'
);
SET @sql_add_del_status := IF(
  @col_del_status = 0,
  "ALTER TABLE `photos` ADD COLUMN `deletion_status` ENUM('none', 'pending', 'deleted') NOT NULL DEFAULT 'none' AFTER `file_size_bytes`",
  'SELECT 1'
);
PREPARE stmt_add_del_status FROM @sql_add_del_status;
EXECUTE stmt_add_del_status;
DEALLOCATE PREPARE stmt_add_del_status;

-- 2. Add `deletion_requested_at` column on `photos` if missing
SET @col_del_req_at := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'photos'
    AND COLUMN_NAME = 'deletion_requested_at'
);
SET @sql_add_del_req_at := IF(
  @col_del_req_at = 0,
  'ALTER TABLE `photos` ADD COLUMN `deletion_requested_at` DATETIME(6) NULL DEFAULT NULL AFTER `deletion_status`',
  'SELECT 1'
);
PREPARE stmt_add_del_req_at FROM @sql_add_del_req_at;
EXECUTE stmt_add_del_req_at;
DEALLOCATE PREPARE stmt_add_del_req_at;

-- 3. Add `deleted_at` column on `photos` if missing
SET @col_deleted_at := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'photos'
    AND COLUMN_NAME = 'deleted_at'
);
SET @sql_add_deleted_at := IF(
  @col_deleted_at = 0,
  'ALTER TABLE `photos` ADD COLUMN `deleted_at` DATETIME(6) NULL DEFAULT NULL AFTER `deletion_requested_at`',
  'SELECT 1'
);
PREPARE stmt_add_deleted_at FROM @sql_add_deleted_at;
EXECUTE stmt_add_deleted_at;
DEALLOCATE PREPARE stmt_add_deleted_at;

-- 4. Add supporting index `idx_photos_deletion_status` if missing
SET @idx_del_status := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'photos'
    AND INDEX_NAME = 'idx_photos_deletion_status'
);
SET @sql_add_idx_del_status := IF(
  @idx_del_status = 0,
  'ALTER TABLE `photos` ADD KEY `idx_photos_deletion_status` (`deletion_status`)',
  'SELECT 1'
);
PREPARE stmt_add_idx_del_status FROM @sql_add_idx_del_status;
EXECUTE stmt_add_idx_del_status;
DEALLOCATE PREPARE stmt_add_idx_del_status;
