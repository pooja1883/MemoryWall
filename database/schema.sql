-- MemoryWall Database Schema
-- Target: MySQL (XAMPP), InnoDB, utf8mb4, UTC timestamps
-- Approved 11 core tables:
--   1. visitors
--   2. admins
--   3. events
--   4. albums
--   5. photos
--   6. event_photo_associations
--   7. upload_requests
--   8. upload_request_items
--   9. slideshow_settings
--  10. slideshow_displays
--  11. photo_action_logs

CREATE DATABASE IF NOT EXISTS `memorywall_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `memorywall_db`;

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- 1. Visitor accounts: unique login username, public display_name, and password hash
CREATE TABLE IF NOT EXISTS `visitors` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(64) NOT NULL,
  `display_name` VARCHAR(40) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_visitors_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Administrator accounts: separate authentication from visitors
CREATE TABLE IF NOT EXISTS `admins` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(64) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admins_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Independent events: manual lifecycle status, informational dates, and hashed QR/slideshow tokens
CREATE TABLE IF NOT EXISTS `events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(150) NOT NULL,
  `status` ENUM('draft', 'active', 'paused', 'ended') NOT NULL DEFAULT 'draft',
  `starts_at` DATETIME(6) NULL DEFAULT NULL,
  `ends_at` DATETIME(6) NULL DEFAULT NULL,
  `qr_token_hash` CHAR(64) NOT NULL,
  `qr_token_encrypted` TEXT NULL DEFAULT NULL,
  `slideshow_token_hash` CHAR(64) NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_events_qr_token_hash` (`qr_token_hash`),
  UNIQUE KEY `uq_events_slideshow_token_hash` (`slideshow_token_hash`),
  KEY `idx_events_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Event albums: scoped to an event; UNIQUE KEY (event_id, id) matches composite FK column order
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

-- 5. Original visitor-owned photos: private storage key outside web root, reusable across events
CREATE TABLE IF NOT EXISTS `photos` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `visitor_id` BIGINT UNSIGNED NOT NULL,
  `storage_key` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(100) NOT NULL,
  `file_size_bytes` BIGINT UNSIGNED NOT NULL,
  `deletion_status` ENUM('none', 'pending', 'deleted') NOT NULL DEFAULT 'none',
  `deletion_requested_at` DATETIME(6) NULL DEFAULT NULL,
  `deleted_at` DATETIME(6) NULL DEFAULT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_photos_storage_key` (`storage_key`),
  KEY `idx_photos_visitor_id` (`visitor_id`),
  KEY `idx_photos_deletion_status` (`deletion_status`),
  CONSTRAINT `fk_photos_visitor`
    FOREIGN KEY (`visitor_id`) REFERENCES `visitors` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Event-photo associations:
-- Composite FK (event_id, album_id) -> albums (event_id, id) ON DELETE RESTRICT ON UPDATE CASCADE
-- prevents cross-event album references without attempting to null NOT NULL event_id on delete.
-- Album deletion must clear album_id = NULL inside a transaction before deleting the album row.
CREATE TABLE IF NOT EXISTS `event_photo_associations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` BIGINT UNSIGNED NOT NULL,
  `photo_id` BIGINT UNSIGNED NOT NULL,
  `album_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `consent_status` ENUM('granted', 'withdrawn') NOT NULL,
  `moderation_status` ENUM('active', 'removed') NOT NULL DEFAULT 'active',
  `consented_at` DATETIME(6) NULL DEFAULT NULL,
  `withdrawn_at` DATETIME(6) NULL DEFAULT NULL,
  `eligible_at` DATETIME(6) NULL DEFAULT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_epa_event_photo` (`event_id`, `photo_id`),
  KEY `idx_epa_queue` (`event_id`, `consent_status`, `moderation_status`, `eligible_at`, `id`),
  KEY `idx_epa_photo_id` (`photo_id`),
  KEY `idx_epa_album_id` (`album_id`),
  KEY `idx_epa_event_album` (`event_id`, `album_id`),
  CONSTRAINT `fk_epa_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_epa_photo`
    FOREIGN KEY (`photo_id`) REFERENCES `photos` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_epa_event_album`
    FOREIGN KEY (`event_id`, `album_id`) REFERENCES `albums` (`event_id`, `id`)
    ON DELETE RESTRICT
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Upload batch requests: idempotency tracking per visitor and event
CREATE TABLE IF NOT EXISTS `upload_requests` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `visitor_id` BIGINT UNSIGNED NOT NULL,
  `event_id` BIGINT UNSIGNED NOT NULL,
  `client_request_id` VARCHAR(128) NOT NULL,
  `status` ENUM('in_progress', 'completed', 'partial_failed', 'failed') NOT NULL DEFAULT 'in_progress',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_upload_req_visitor_client` (`visitor_id`, `client_request_id`),
  KEY `idx_upload_req_event_id` (`event_id`),
  CONSTRAINT `fk_upload_req_visitor`
    FOREIGN KEY (`visitor_id`) REFERENCES `visitors` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_upload_req_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Upload batch items: item idempotency, content hash check, worker lease, and deletion tombstone
CREATE TABLE IF NOT EXISTS `upload_request_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `upload_request_id` BIGINT UNSIGNED NOT NULL,
  `client_item_id` VARCHAR(128) NOT NULL,
  `photo_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `content_hash` CHAR(64) NULL DEFAULT NULL,
  `state` ENUM('in_progress', 'succeeded', 'failed', 'deleted') NOT NULL DEFAULT 'in_progress',
  `error_code` VARCHAR(64) NULL DEFAULT NULL,
  `lease_token_hash` CHAR(64) NULL DEFAULT NULL,
  `lease_expires_at` DATETIME(6) NULL DEFAULT NULL,
  `lease_heartbeat_at` DATETIME(6) NULL DEFAULT NULL,
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_upload_item_req_client` (`upload_request_id`, `client_item_id`),
  KEY `idx_upload_item_photo_id` (`photo_id`),
  KEY `idx_upload_item_lease` (`state`, `lease_expires_at`),
  CONSTRAINT `fk_upload_item_request`
    FOREIGN KEY (`upload_request_id`) REFERENCES `upload_requests` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_upload_item_photo`
    FOREIGN KEY (`photo_id`) REFERENCES `photos` (`id`)
    ON DELETE SET NULL
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Per-event slideshow settings: default 10-second slide duration created with each event
CREATE TABLE IF NOT EXISTS `slideshow_settings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` BIGINT UNSIGNED NOT NULL,
  `slide_duration_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_slideshow_settings_event` (`event_id`),
  CONSTRAINT `fk_slideshow_settings_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Slideshow display session records: non-secret session and polling heartbeat tracking
CREATE TABLE IF NOT EXISTS `slideshow_displays` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` BIGINT UNSIGNED NOT NULL,
  `started_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `last_seen_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  KEY `idx_slideshow_displays_event_seen` (`event_id`, `last_seen_at`),
  CONSTRAINT `fk_slideshow_displays_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Photo moderation / lifecycle action history per event-photo association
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
