# MemoryWall — Automated Verification & Manual Test Plan

This document covers the automated verification status and remaining manual browser/device checks for **MemoryWall** (Phase 4, Phase 5, QR Persistence, and the Complete UI Redesign) on Windows XAMPP (PHP 8.2+, MariaDB/MySQL, PDO).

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

## Automated Checks (Re-verified After UI Redesign on Local XAMPP)

1. **PHP Syntax Check (`php -l`) — PASSED**
   - Checked all `.php` files across the workspace (excluding `vendor/`), including redesigned Visitor, Admin, Slideshow, and shared `includes/ui_layout.php` templates.
2. **`tests/db_connection_test.php` — PASSED**
   - Connected to `memorywall_db` with session timezone `+00:00` and `utf8mb4`.
   - Verified 13 tables present: all **11 core tables** (`visitors`, `admins`, `events`, `albums`, `photos`, `event_photo_associations`, `upload_requests`, `upload_request_items`, `slideshow_settings`, `slideshow_displays`, `photo_action_logs`) plus `_archived_action_logs` and `_migration_invalid_album_associations`.
3. **`tests/album_relationship_test.php` — PASSED**
   - Verified same-event album association, server-side and DB-level composite FK (`fk_epa_event_album`) rejection of cross-event `album_id`, and transactional `mw_delete_album_safely()` setting `album_id = NULL` while preserving `event_id` and photo associations.
4. **`tests/security_helpers_test.php` — PASSED**
   - Verified session initialization, CSRF token generation/verification, HTML escaping, display name/username/status validation, and SHA-256 helpers.
5. **`tests/storage_foundation_test.php` — PASSED**
   - Verified private storage outside web root (`C:\xampp\storage_private\MemoryWall\photos`, `temp`, `quarantine`), rejection of relative/web-root/traversal/disallowed paths, and write-and-delete probe cleanup.
6. **`tests/phase4_verification_test.php` — PASSED (with skipped checks noted)**
   - **PASSED:** Canonical base URL validation (including whitespace & null-byte rejection), strict UTC datetime parsing, SHA-256 token hashing, production web-test guard checks, and Endroid QR Code `SvgWriter` SVG + base64 data URI generation.
   - **SKIPPED:** Actual QR image decoding was **not executed** because no SVG rasterizer and QR decoder library is installed in this runtime.
   - **SKIPPED (delegated):** Upload, consent, idempotency, and album DB checks run separately in `tests/upload_consent_idempotency_test.php` and `tests/album_relationship_test.php`.
7. **`tests/upload_consent_idempotency_test.php` — PASSED**
   - **DB checks (rolled back):** Verified per-event consent isolation (withdrawing Event A consent clears `eligible_at` while Event B remains independent), `uq_epa_event_photo`, `uq_upload_req_visitor_client`, and `uq_upload_item_req_client`.
   - **Live HTTP checks against `visitor/upload.php`:** Verified direct `visitor/upload.php?event_id=...` access without QR verification is blocked, missing `event_consent` is rejected, invalid non-image `.jpg` is rejected, valid PNG with consent is stored privately outside web root, idempotent retry of a finalized `client_request_id` does not duplicate `photos` rows, cross-event `client_request_id` reuse is rejected, `paused` events block upload, and QR rotation invalidates prior session upload authorization.
8. **`tests/phase5_verification_test.php` — PASSED**
   - **Unit/DB checks:** Verified queue ordering (`eligible_at DESC, association_id DESC`), strict multi-event queue isolation, AJAX poll diff calculation (`newly_eligible`, `newly_ineligible_ids`), admin moderation (`remove` / `restore`) with `photo_action_logs` entries and withdrawn-consent protection, global deletion-request pending hiding across all events, deletion rejection preserving prior consent/moderation states, and deletion approval checking active upload leases, preserving association history + audit logs, tombstoning `upload_request_items`, and deleting the physical file safely.
   - **Live HTTP E2E checks:** Verified visitor media ownership isolation (`visitor/media.php`), visitor reuse (`visitor/my_photos.php`, including `'Deletion Pending'` badge), admin photo moderation & slide duration settings (`admin/event_photos.php`), admin deletion-request approval + physical file removal (`admin/deletion_requests.php`, `admin/media.php` returning `404`), slideshow display token validation (`slideshow/index.php`), controlled slideshow streaming (`slideshow/media.php` rejecting other-event associations), AJAX polling (`slideshow/poll.php`), and immediate `403 REVOKED` on slideshow token regeneration (`admin/events.php`).
9. **`tests/qr_persistence_test.php` — PASSED**
   - **Unit checks:** Verified AES-256-GCM encryption/decryption of event QR tokens, plain-text exclusion from ciphertext, wrong-key rejection, AAD/`qr_token_hash` mismatch rejection, tampered ciphertext rejection, and outside-DB/outside-repo 32-byte key resolution.
   - **Live HTTP/MySQL checks:** Verified newly created event visitor links & QR codes persist after logout/re-login and reopening `admin/edit_event.php`, saving event edits preserves the link/QR, legacy events (`qr_token_encrypted IS NULL`) continue working without silent regeneration, explicit regeneration replaces and persists the new link/QR while invalidating the old token, and existing events remain intact.
10. **HTTP Route Smoke & `/tests/` Guard Check — PASSED**
    - Verified Apache returns `200` on `/`, `visitor/login.php`, `visitor/register.php`, `admin/login.php`, and `slideshow/index.php`.
    - Verified `tests/db_connection_test.php` and `tests/phase5_verification_test.php` return **HTTP `403`** over Apache (`http://localhost/MemoryWall/tests/...`).
11. **Headless Chrome CDP Responsive Layout Audit — PASSED**
    - Audited public & authenticated Visitor (`index.php`, `visitor/login.php`, `visitor/register.php`, `visitor/dashboard.php`, `visitor/upload.php`, `visitor/my_photos.php`), Admin (`admin/login.php`, `admin/events.php`, `admin/event_photos.php`, `admin/edit_event.php`, `admin/deletion_requests.php`, `admin/action_log.php`), and Slideshow (`slideshow/index.php`, `slideshow/index.php?token=...`) screens across **390px**, **768px**, **1280px**, **1366px**, and **1920px** viewports.
    - Verified `documentElement.scrollWidth === window.innerWidth` (no page-wide horizontal overflow), responsive container expansion (`362px -> 720px -> 1120px -> 1240px`), persistent desktop Admin sidebar at `1024px+`, collapsible drawer below `1024px`, and 16:9 TV layout at `1280x720` / `1920x1080`.

---

## Remaining Manual Checks (Require Browser Visual Inspection or Physical Device)

1. **Physical Phone QR Scan (Manual Check Required)**
   - **Steps:** Ensure `config/app.local.php` sets `'base_url'` to your PC's LAN IP (e.g. `http://192.168.x.x/MemoryWall`), allow Apache port `80` on your local network, view the event QR in `admin/events.php` or `admin/event_photos.php` (or the TV slideshow corner card), and scan the QR code using a phone camera on the same Wi-Fi.
   - **Expected Result:** Phone opens `visitor/dashboard.php?qr_token=...`, shows the event name on the Visitor Login / Register screen when signed out, and automatically verifies the active event once signed in.
   - **Status:** Not yet executed with a physical mobile device.
2. **Mobile UI (~390px) Interactive Walkthrough (Manual Check Required)**
   - **Screens to inspect:** `visitor/login.php`, `visitor/register.php`, `visitor/dashboard.php`, `visitor/upload.php`, `visitor/my_photos.php`.
   - **Checks:**
     1. Confirm `"You are at [Event title]"` banner, `Choose photo -> Consent -> Done` 3-step indicator, dashed photo picker previews, invalid-file client hints, and dynamic event-specific consent checkbox.
     2. Verify `"Upload and share"` stays disabled until files + consent are both checked, and disables/shows uploading state on submit.
     3. Verify success state (`"Done"`), duplicate/retry notice, inactive/invalid QR banner, and session-expired message (`visitor/login.php?expired=1`).
     4. Open `"My photos"` (`visitor/my_photos.php`), tap tiles in the 2-column grid to confirm `"Selected"` highlight + bottom panel (`"Consent given at another event does not carry over"`, `"Share to this event"`, `"Withdraw consent"`), and inspect `44px+` touch targets without horizontal overflow.
3. **Desktop Admin UI (~1280px) Walkthrough (Manual Check Required)**
   - **Screens to inspect:** `admin/login.php`, `admin/events.php`, `admin/create_event.php`, `admin/edit_event.php`, `admin/event_photos.php`, `admin/deletion_requests.php`, `admin/action_log.php`.
   - **Checks:**
     1. Verify dark navy `#1B1A2E` sidebar navigation (`Events`, `Photos`, `Deletion requests`, `Action log`), warm paper `#FBF8F3` content area, and white cards.
     2. Confirm `admin/event_photos.php` displays `Open slideshow`, `Download QR`, 3 summary stats (`Eligible on slideshow`, `Consent withdrawn`, `Deletion requests pending`), QR + duration card, and photo table (`Thumbnail | Visitor | Eligible since (UTC) | Status | Actions`).
     3. Click **View** on a photo row to verify the detail/action-log modal opens and closes cleanly via Escape / Close button.
     4. Create an event, log out, log back in, and reopen `admin/edit_event.php` to visually confirm the saved visitor link and QR SVG persist without clicking Regenerate.
4. **Live Slideshow 16:9 TV Playback (1280x720 & 1920x1080) & Visual Check (Manual Check Required)**
   - **Steps:**
     1. Open an active event's slideshow URL (`slideshow/index.php?token=...`) on a desktop or Smart TV browser at both `1280x720` and `1920x1080` and test Fullscreen.
     2. Confirm no admin controls are visible, empty queue shows `"Waiting for the first photo"`, and the right-side `"Scan to add your photos"` QR card renders cleanly.
     3. When photos are eligible, confirm full-screen image framing (`object-fit: contain`), bottom gradient overlay with event title + `"Shared by ..."`, animated slide duration progress bar, and `"Up next"` strip sorted newest-first.
     4. Upload/re-consent a new photo while a slide is active and verify it does **not** interrupt the current slide; remove/withdraw/request deletion on the active slide and verify it disappears immediately on the next `poll.php` (~3s) response.
     5. Open an invalid/replaced token in `slideshow/index.php?token=...` and verify the styled unavailable card appears.
