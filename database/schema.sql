-- MemoryWall Database Schema (Phase 3)
-- Target: MySQL (XAMPP), InnoDB, utf8mb4, UTC timestamps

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
  `slideshow_token_hash` CHAR(64) NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_events_qr_token_hash` (`qr_token_hash`),
  UNIQUE KEY `uq_events_slideshow_token_hash` (`slideshow_token_hash`),
  KEY `idx_events_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Original visitor-owned photos: private storage key outside web root, reusable across events
CREATE TABLE IF NOT EXISTS `photos` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `visitor_id` BIGINT UNSIGNED NOT NULL,
  `storage_key` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(100) NOT NULL,
  `file_size_bytes` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_photos_storage_key` (`storage_key`),
  KEY `idx_photos_visitor_id` (`visitor_id`),
  CONSTRAINT `fk_photos_visitor`
    FOREIGN KEY (`visitor_id`) REFERENCES `visitors` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Event-photo associations: per-event consent, moderation status, and queue timestamps
CREATE TABLE IF NOT EXISTS `event_photo_associations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` BIGINT UNSIGNED NOT NULL,
  `photo_id` BIGINT UNSIGNED NOT NULL,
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
  CONSTRAINT `fk_epa_event`
    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_epa_photo`
    FOREIGN KEY (`photo_id`) REFERENCES `photos` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Upload batch requests: idempotency tracking per visitor and event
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

-- 7. Upload batch items: item idempotency, content hash check, worker lease, and deletion tombstone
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

-- 8. Per-event slideshow settings: default 10-second slide duration created with each event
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

-- 9. Slideshow display session records: non-secret session and polling heartbeat tracking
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

-- 10. Minimal operational action logs: non-identifying audit trail without photo/event/visitor/association IDs
CREATE TABLE IF NOT EXISTS `action_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_type` ENUM('visitor', 'admin', 'system') NOT NULL,
  `action_type` VARCHAR(64) NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  KEY `idx_action_logs_action_created` (`action_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
