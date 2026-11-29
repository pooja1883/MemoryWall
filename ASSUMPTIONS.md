# MemoryWall — Assumptions, Scope Boundaries & Design Decisions

This document records the project assumptions, scope boundaries, and key technical decisions used to build and verify **MemoryWall**.

---

## 1. Environment & Infrastructure Assumptions

1. **XAMPP / LAMP Runtime:** The target environment runs Apache 2.4+ (`AllowOverride All` enabled so `.htaccess` protections in `config/`, `includes/`, `database/`, `bin/`, `tests/`, and root apply), PHP 8.1+ (with `pdo_mysql`, `fileinfo`, `openssl`, `mbstring`, and `curl` for CLI HTTP tests), and MySQL 8+ or MariaDB 10+ using InnoDB (`utf8mb4`).
2. **Private Filesystem Outside Web Root:** An absolute writable path outside Apache `DOCUMENT_ROOT` (`C:/xampp/storage_private/MemoryWall` on Windows XAMPP, `/var/lib/storage_private/MemoryWall` on Linux, or `MEMORYWALL_PRIVATE_STORAGE_PATH`) is available to store private media (`photos/`), temporary staging (`temp/`), quarantine (`quarantine/`), and the symmetric encryption key (`keys/token_encryption.key`).
3. **UTC Clock Consistency:** All database sessions (`SET time_zone = '+00:00'`), PHP default timezone (`date_default_timezone_set('UTC')`), and `DATETIME(6)` timestamps use **UTC** so slideshow ordering (`eligible_at DESC, association_id DESC`) and leases (`lease_expires_at > UTC_TIMESTAMP(6)`) remain immune to local daylight saving or timezone offsets.
4. **HTTPS in Internet Deployments:** Local XAMPP testing uses HTTP `localhost`, where session cookies set `secure = false`. Any public/LAN HTTPS deployment must run behind TLS so session cookies automatically upgrade to `secure = true`.
5. **Local Network Configuration for Mobile QR Testing:** Because `localhost` points back to a phone's own loopback interface, scanning an event QR code with a physical phone requires configuring `base_url` (or `MEMORYWALL_APP_BASE_URL`) to the host machine's reachable LAN IP or domain.

---

## 2. Explicit Scope Boundaries

The following capabilities are **intentionally out of scope** to keep the architecture focused, testable, and compliant with approved requirements:

- **No Frontend/Backend Frameworks or Build Pipelines:** Built strictly with Core PHP, PDO, HTML5, CSS3, and vanilla JS without Laravel, Symfony, React, Vue, Tailwind, or Node build bundlers.
- **No Social Interactions Between Visitors:** Visitors cannot browse other visitors' private photo libraries, comment, like, tag, or see other visitors' login `username`s (only public `display_name` values appear on slideshows).
- **No Self-Registration for Administrators:** Admins are provisioned strictly on the CLI via `bin/provision_admin.php` with hidden password input.
- **No Multi-Server Distributed Object Storage (e.g., S3):** Media files reside in single-host private local storage streamed through controlled PHP scripts (`visitor/media.php`, `admin/media.php`, `slideshow/media.php`).
- **No External Push/WebSocket Server:** Live slideshow updates use stateful session-bound HTTP AJAX polling (`slideshow/poll.php` every 3 seconds).
- **No Automatic Batch Photo Deletion Without Admin Review:** Visitors request global deletion (`deletion_status = 'pending'`), which hides photos immediately across all events; an administrator reviews and approves physical file removal.
- **No Public Event Discovery Directory:** Visitors enter events only through a verified event QR URL or 64-character access token.

---

## 3. Important Technical & Design Decisions

1. **Per-Event Consent Isolation (`event_photo_associations`):**
   - Uploaded originals belong to a visitor (`photos` table) and are linked to events through `event_photo_associations` with a `UNIQUE KEY (event_id, photo_id)`.
   - `consent_status`, `moderation_status`, `consented_at`, `withdrawn_at`, and `eligible_at` are tracked **per event**. Granting consent in Event A never authorizes Event B, and reusing a photo in Event B requires active QR verification for Event B plus fresh explicit consent.
2. **Album Integrity via Composite Foreign Key (`fk_epa_event_album`):**
   - `albums` defines `UNIQUE KEY (event_id, id)` and `event_photo_associations` constrains `(event_id, album_id)` to the same `event_id` with `ON DELETE RESTRICT`.
   - Deleting an album clears `album_id = NULL` inside a transaction (`mw_delete_album_safely()`) rather than cascading-deleting the photo association or nullifying `NOT NULL event_id`.
3. **Database-Derived Slideshow Queue (No Separate Queue Table):**
   - Instead of duplicating state into a separate queue table that could drift out of sync, `mw_get_eligible_slideshow_items()` queries eligible rows directly from `event_photo_associations` + `photos` + `visitors` ordered by `eligible_at DESC, association_id DESC`.
   - `slideshow_displays` tracks active display sessions and poll heartbeats (`last_seen_at`), while repeat cycles and uninterrupted current-slide playback are managed cleanly on the display client (`assets/js/slideshow.js`) backed by `slideshow/poll.php` diffs.
4. **Recoverable QR Links Without Plain-Text Token Storage:**
   - Events validate visitor QR access and slideshow access by SHA-256 hashing (`qr_token_hash`, `slideshow_token_hash`).
   - To allow admins to reopen an event and view the previously generated visitor QR code/link without storing raw tokens in plain text, `events.qr_token_encrypted` stores an AES-256-GCM ciphertext authenticated with the event's `qr_token_hash` as AAD, using a 32-byte key stored outside the database and Git repository (`includes/token_crypto.php`). Legacy pre-migration events (`qr_token_encrypted IS NULL`) continue authenticating normally without silent token replacement.
5. **Upload Idempotency & Concurrency Leases:**
   - Batch requests key uniquely on `(visitor_id, client_request_id)` (`upload_requests`) and items key uniquely on `(upload_request_id, client_item_id)` (`upload_request_items`).
   - Finalized batch statuses (`completed`, `partial_failed`, `failed`) are immutable snapshots. Active in-flight items hold SHA-256 `content_hash` + timed leases (`lease_token_hash`, `lease_expires_at`), preventing concurrent requests from duplicating files or overwriting active work.
6. **Global Pending Deletion Hiding & Safe Physical Removal:**
   - Submitting a deletion request immediately marks `photos.deletion_status = 'pending'`, hiding the photo from all slideshows globally while preserving `event_photo_associations` consent/moderation history.
   - Rejecting a deletion request restores `deletion_status = 'none'` **without** re-granting withdrawn consent or clearing `moderation_status = 'removed'`.
   - Approving deletion checks that no unexpired `upload_request_items` lease exists, marks `photos.deletion_status = 'deleted'` + `upload_request_items.state = 'deleted'`, preserves `photo_action_logs`, commits the DB transaction first, and deletes the physical file only if zero active `photos` rows still reference `storage_key`.
7. **Manual Event Status Over Schedule Automation:**
   - Event `starts_at` and `ends_at` timestamps are validated as UTC metadata (`mw_parse_strict_utc_datetime()`), while event accessibility is governed explicitly by the admin-controlled `status` (`draft`, `active`, `paused`, `ended`).
8. **Built-in Web Test Blocking (`tests/`):**
   - CLI execution (`php tests/...`) works locally, while direct HTTP execution is blocked by both `tests/.htaccess` (`403`) and `includes/test_guard.php` (`mw_require_test_environment()`), which fails closed unless explicit loopback opt-in conditions are met in a non-production setup.
