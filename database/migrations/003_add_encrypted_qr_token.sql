-- Migration 003: Add nullable `qr_token_encrypted` column on `events`
-- Stores authenticated-encrypted (AES-256-GCM) event QR access token so admins
-- can reopen an event and view its original visitor link & QR code without storing
-- plain-text raw tokens in the database or regenerating tokens on page load.
-- Existing events preserve their `qr_token_hash` (`qr_token_encrypted` stays NULL)
-- and continue working without disruption.
-- Idempotent and safe to rerun.

USE `memorywall_db`;

SET NAMES utf8mb4;
SET time_zone = '+00:00';

SET @col_qr_enc := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'events'
    AND COLUMN_NAME = 'qr_token_encrypted'
);
SET @sql_add_qr_enc := IF(
  @col_qr_enc = 0,
  'ALTER TABLE `events` ADD COLUMN `qr_token_encrypted` TEXT NULL DEFAULT NULL AFTER `qr_token_hash`',
  'SELECT 1'
);
PREPARE stmt_add_qr_enc FROM @sql_add_qr_enc;
EXECUTE stmt_add_qr_enc;
DEALLOCATE PREPARE stmt_add_qr_enc;
