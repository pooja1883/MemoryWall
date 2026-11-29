# MemoryWall — Phase 4 Manual Test Plan & Verification Status

This document covers the Phase 4 foundation, database, QR/visitor entry, upload, consent, and idempotency flows on Windows XAMPP (PHP 8.2+, MariaDB/MySQL, PDO).

## Running Automated Test Scripts Safely
All test scripts in `tests/` include `includes/test_guard.php` and `tests/.htaccess`, which block direct HTTP access (`403 Forbidden`) in production and unconfigured environments. Run automated test scripts via the CLI:
```bash
php tests/db_connection_test.php
php tests/security_helpers_test.php
php tests/storage_foundation_test.php
php tests/album_relationship_test.php
php tests/phase4_verification_test.php
php tests/upload_consent_idempotency_test.php
```
*(In local XAMPP only, if browser access from `127.0.0.1`/`::1` is intentionally needed, `includes/test_guard.php` requires adjusting `tests/.htaccess` and explicitly setting `'enable_web_tests' => true` in `config/app.local.php` — never enable this in production.)*

---

## Automated Checks (Executed 2026-11-29 on Local XAMPP)

1. **`tests/db_connection_test.php` — PASSED**
   - Connected to `memorywall_db` with session timezone `+00:00` and `utf8mb4`.
   - Verified 13 tables present: all **11 core tables** (`visitors`, `admins`, `events`, `albums`, `photos`, `event_photo_associations`, `upload_requests`, `upload_request_items`, `slideshow_settings`, `slideshow_displays`, `photo_action_logs`) plus `_archived_action_logs` and `_migration_invalid_album_associations` from `database/migrations/001_add_albums_and_photo_action_logs.sql`.
2. **`tests/album_relationship_test.php` — PASSED**
   - Verified same-event album association, server-side and DB-level composite FK (`fk_epa_event_album`) rejection of cross-event `album_id`, and transactional `mw_delete_album_safely()` setting `album_id = NULL` while preserving `event_id` and photo associations.
3. **`tests/security_helpers_test.php` — PASSED**
   - Verified session initialization, CSRF token generation/verification, HTML escaping, display name/username/status validation, and SHA-256 helpers.
4. **`tests/storage_foundation_test.php` — PASSED**
   - Verified private storage outside web root (`C:\xampp\storage_private\MemoryWall\photos`, `temp`, `quarantine`), rejection of relative/web-root/traversal/disallowed paths, and write-and-delete probe cleanup.
5. **`tests/phase4_verification_test.php` — PASSED (with skipped QR decode noted)**
   - **PASSED:** Canonical base URL validation (including whitespace and null-byte rejection), strict UTC datetime parsing, SHA-256 token hashing, production web-test guard checks, and Endroid QR Code `SvgWriter` SVG + base64 data URI generation.
   - **SKIPPED:** Actual QR image decoding was **not executed** because no SVG rasterizer and QR decoder library is installed in this runtime.
6. **`tests/upload_consent_idempotency_test.php` — PASSED**
   - **DB checks (rolled back):** Verified per-event consent isolation (withdrawing Event A consent clears `eligible_at` while Event B remains independent), `uq_epa_event_photo`, `uq_upload_req_visitor_client`, and `uq_upload_item_req_client`.
   - **Live HTTP checks against `visitor/upload.php`:** Verified direct `visitor/upload.php?event_id=...` access without QR verification is blocked, missing `event_consent` is rejected, invalid non-image `.jpg` is rejected, valid PNG with consent is stored privately outside web root, idempotent retry of a finalized `client_request_id` does not duplicate `photos` rows, cross-event `client_request_id` reuse is rejected, `paused` events block upload, and QR rotation invalidates prior session upload authorization.
7. **HTTP `/tests/` Production Guard Check — PASSED**
   - Verified all 6 scripts in `tests/` return **HTTP `403`** over Apache (`http://localhost/MemoryWall/tests/...`).

---

## Remaining Manual Checks & Implementation Notes

1. **Physical Phone QR Scan (Manual Check Required)**
   - **Steps:** Copy `config/app.example.php` to `config/app.local.php`, set `'base_url'` to your PC's LAN IP (e.g. `http://192.168.x.x/MemoryWall`), allow Apache port `80` on your local network, create or regenerate an event QR in `admin/create_event.php` or `admin/events.php`, and scan the QR code using a phone camera on the same Wi-Fi.
   - **Expected Result:** Phone opens `visitor/dashboard.php?qr_token=...`, prompts visitor login/registration if signed out, and automatically verifies the active event.
   - **Status:** Not yet executed with a physical mobile device.
2. **Browser UI Walkthroughs (Manual Check Recommended)**
   - **Admin flow:** Test `admin/login.php`, `admin/create_event.php` (Copy Link button, SVG download, schedule UTC validation), `admin/edit_event.php`, and `admin/events.php` (status switching and **Regenerate Link & QR** confirmation dialog + old-token invalidation) interactively in a desktop/mobile browser.
   - **Visitor upload UI:** Test `visitor/upload.php` interactively in a browser with multi-file selection, oversized (>10 MB) file rejection, missing consent checkbox validation, and clicking **Start a new upload batch**.
3. **Scope Note on Consent Withdrawal & Photo Reuse UIs**
   - The database schema (`event_photo_associations`) and DB tests verify per-event consent isolation, consent withdrawal (`withdrawn_at`, `eligible_at = NULL`), and multi-event reuse of a `photos` record. However, visitor-facing UI screens for viewing previously uploaded photos, withdrawing consent, or reusing an existing photo across events — along with controlled private media delivery (`readfile` endpoint) and live slideshow playback — are not yet exposed as separate visitor/slideshow UI pages in Phase 4 (`slideshow/` and `event/` remain placeholders for Phase 5).
