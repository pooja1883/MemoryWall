# MemoryWall — Phase 4 & Phase 5 Manual Test Plan & Verification Status

This document covers the Phase 4 (foundation, database, QR/visitor entry, upload, consent, idempotency) and Phase 5 (admin photo moderation, deletion requests, live slideshow, queue ordering, repeat cycles, AJAX polling, and controlled media delivery) test plan on Windows XAMPP (PHP 8.2+, MariaDB/MySQL, PDO).

## Running Automated Test Scripts Safely
All test scripts in `tests/` include `includes/test_guard.php` and `tests/.htaccess`, which block direct HTTP access (`403 Forbidden`) in production and unconfigured environments. Run automated test scripts via the CLI:
```bash
php tests/db_connection_test.php
php tests/security_helpers_test.php
php tests/storage_foundation_test.php
php tests/album_relationship_test.php
php tests/phase4_verification_test.php
php tests/upload_consent_idempotency_test.php
php tests/phase5_verification_test.php
php tests/qr_persistence_test.php
```
*(In local XAMPP only, if browser access from `127.0.0.1`/`::1` is intentionally needed, `includes/test_guard.php` requires adjusting `tests/.htaccess` and explicitly setting `'enable_web_tests' => true` in `config/app.local.php` — never enable this in production.)*

---

## Automated Checks (Executed 2026-11-29 on Local XAMPP)

1. **`tests/db_connection_test.php` — PASSED**
   - Connected to `memorywall_db` with session timezone `+00:00` and `utf8mb4`.
   - Verified 13 tables present: all **11 core tables** (`visitors`, `admins`, `events`, `albums`, `photos`, `event_photo_associations`, `upload_requests`, `upload_request_items`, `slideshow_settings`, `slideshow_displays`, `photo_action_logs`) plus `_archived_action_logs` and `_migration_invalid_album_associations`.
2. **`tests/album_relationship_test.php` — PASSED**
   - Verified same-event album association, server-side and DB-level composite FK (`fk_epa_event_album`) rejection of cross-event `album_id`, and transactional `mw_delete_album_safely()` setting `album_id = NULL` while preserving `event_id` and photo associations.
3. **`tests/security_helpers_test.php` — PASSED**
   - Verified session initialization, CSRF token generation/verification, HTML escaping, display name/username/status validation, and SHA-256 helpers.
4. **`tests/storage_foundation_test.php` — PASSED**
   - Verified private storage outside web root (`C:\xampp\storage_private\MemoryWall\photos`, `temp`, `quarantine`), rejection of relative/web-root/traversal/disallowed paths, and write-and-delete probe cleanup.
5. **`tests/phase4_verification_test.php` — PASSED (with skipped QR decode noted)**
   - **PASSED:** Canonical base URL validation (including whitespace & null-byte rejection), strict UTC datetime parsing, SHA-256 token hashing, production web-test guard checks, and Endroid QR Code `SvgWriter` SVG + base64 data URI generation.
   - **SKIPPED:** Actual QR image decoding was **not executed** because no SVG rasterizer and QR decoder library is installed in this runtime.
6. **`tests/upload_consent_idempotency_test.php` — PASSED**
   - **DB checks (rolled back):** Verified per-event consent isolation (withdrawing Event A consent clears `eligible_at` while Event B remains independent), `uq_epa_event_photo`, `uq_upload_req_visitor_client`, and `uq_upload_item_req_client`.
   - **Live HTTP checks against `visitor/upload.php`:** Verified direct `visitor/upload.php?event_id=...` access without QR verification is blocked, missing `event_consent` is rejected, invalid non-image `.jpg` is rejected, valid PNG with consent is stored privately outside web root, idempotent retry of a finalized `client_request_id` does not duplicate `photos` rows, cross-event `client_request_id` reuse is rejected, `paused` events block upload, and QR rotation invalidates prior session upload authorization.
7. **`tests/phase5_verification_test.php` — PASSED**
   - **Unit/DB checks:** Verified queue ordering (`eligible_at DESC, association_id DESC`), strict multi-event queue isolation, AJAX poll diff calculation (`newly_eligible`, `newly_ineligible_ids`), admin moderation (`remove` / `restore`) with `photo_action_logs` entries and withdrawn-consent protection, global deletion-request pending hiding across all events, deletion rejection preserving prior consent/moderation states, and deletion approval checking active upload leases, preserving association history + audit logs, tombstoning `upload_request_items`, and deleting the physical file safely.
   - **Live HTTP E2E checks:** Verified visitor media ownership isolation (`visitor/media.php`), visitor reuse (`visitor/my_photos.php`), admin photo moderation & slide duration settings (`admin/event_photos.php`), admin deletion-request approval + physical file removal (`admin/deletion_requests.php`, `admin/media.php` returning `404`), slideshow display token validation (`slideshow/index.php`), controlled slideshow streaming (`slideshow/media.php` rejecting other-event associations), AJAX polling (`slideshow/poll.php`), and immediate `403 REVOKED` on slideshow token regeneration (`admin/events.php`).
8. **`tests/qr_persistence_test.php` — PASSED**
   - **Unit checks:** Verified AES-256-GCM encryption/decryption of event QR tokens, plain-text exclusion from ciphertext, wrong-key rejection, AAD/`qr_token_hash` mismatch rejection, tampered ciphertext rejection, and outside-DB/outside-repo 32-byte key resolution.
   - **Live HTTP/MySQL checks:** Verified newly created event visitor links & QR codes persist after logout/re-login and reopening `admin/edit_event.php`, saving event edits preserves the link/QR, legacy events (`qr_token_encrypted IS NULL`) continue working without silent regeneration, explicit regeneration replaces and persists the new link/QR while invalidating the old token, and existing events remain intact.
9. **HTTP `/tests/` Production Guard Check — PASSED**
   - Verified all 8 scripts in `tests/` return **HTTP `403`** over Apache (`http://localhost/MemoryWall/tests/...`).

---

## Remaining Manual Checks (Require Physical Device or Browser Interaction)

1. **Physical Phone QR Scan (Manual Check Required)**
   - **Steps:** Copy `config/app.example.php` to `config/app.local.php`, set `'base_url'` to your PC's LAN IP (e.g. `http://192.168.x.x/MemoryWall`), allow Apache port `80` on your local network, create or regenerate an event QR in `admin/create_event.php` or `admin/events.php`, and scan the QR code using a phone camera on the same Wi-Fi.
   - **Expected Result:** Phone opens `visitor/dashboard.php?qr_token=...`, prompts visitor login/registration if signed out, and automatically verifies the active event.
   - **Status:** Not yet executed with a physical mobile device.
2. **Browser UI Walkthrough for Persistent QR Viewing (Manual Check Recommended)**
   - **Steps:** Create a new event in `admin/create_event.php`, leave the page, log out and log back in as admin, open `admin/events.php` -> **View Link & QR** (or **Edit Details**), and confirm the exact same visitor link and QR code appear automatically without clicking Regenerate. Also test **Regenerate Visitor Link & QR** on `admin/edit_event.php` and confirm the old link stops working while the new one persists on reload.
3. **Live Slideshow Browser / Smart TV Playback & No-Interruption Check (Manual Check Required)**
   - **Steps:**
     1. Open an active event's slideshow URL (`slideshow/index.php?token=...`) in a desktop or Smart TV browser (test Fullscreen and 1080p/720p/mobile viewports).
     2. Confirm each photo displays for the configured duration (default `10` seconds) with the visitor's `display_name`.
     3. While a photo is actively displayed, upload a new photo (or re-grant consent in `visitor/my_photos.php`). Confirm the currently displayed photo finishes its full timer before the new arrival plays next.
     4. While a photo is actively displayed, remove it in `admin/event_photos.php`, withdraw consent in `visitor/my_photos.php`, or submit a global deletion request. Confirm the slideshow immediately stops displaying that photo on the next poll (~3s).
     5. Allow all photos in the queue to finish playing and confirm the repeat cycle starts only after all pending photos have been shown.
     6. Open two separate events' slideshows simultaneously and confirm neither event ever displays the other's photos.
   - **Status:** Backend queue ordering, event isolation, and AJAX poll diff endpoints were verified via PHP & HTTP tests; client-side browser timer/DOM behavior requires interactive browser/TV testing.
