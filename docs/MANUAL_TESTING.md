# MemoryWall — Verification Results & Manual Test Plan

## Execution Environment
- **OS / Stack:** Windows (`XAMPP`), Apache HTTP Server, PHP `8.2+` (`pdo_mysql`, `openssl`, `fileinfo`, `mbstring`, `curl`), MariaDB/MySQL (`memorywall_db`, InnoDB, `utf8mb4`, UTC `+00:00`).
- **Private Storage Root:** `C:\xampp\storage_private\MemoryWall` (`photos/`, `temp/`, `quarantine/`, `keys/`).
- **Note on Test Runner Security:** All scripts in `tests/` enforce CLI-only execution by default via `includes/test_guard.php` and `tests/.htaccess` (HTTP requests return `403 Forbidden`).

```bash
php tests/db_connection_test.php
php tests/security_helpers_test.php
php tests/storage_foundation_test.php
php tests/album_relationship_test.php
php tests/phase4_verification_test.php
php tests/upload_consent_idempotency_test.php
php tests/phase5_verification_test.php
php tests/qr_persistence_test.php
php tests/phase6_integration_security_test.php
```

---

## Automated Verification Results (Phase 6 Execution)

| ID | Category / Script | Test Case & Steps Covered | Expected Outcome | Actual Outcome (Observed) | Status |
| --- | --- | --- | --- | --- | --- |
| **AT-01** | Syntax (`php -l`) | Lint all `.php` files across repo excluding `vendor/` after final code edits. | Zero syntax/parse errors. | Returned `PHP_LINT_OK` (exit code `0`). | **PASS** |
| **AT-02** | DB (`tests/db_connection_test.php`) | Connect via PDO, verify session timezone `+00:00`, `utf8mb4`, and tables. | Connects in UTC with 11 core tables present. | Connected to `memorywall_db`; 13 tables listed including all 11 core tables. | **PASS** |
| **AT-03** | Security Helpers (`tests/security_helpers_test.php`) | Test session start, CSRF token verification, escaping, display/username regexes, SHA-256 helpers. | All assertions pass cleanly. | `All helper assertions succeeded.` | **PASS** |
| **AT-04** | Private Storage (`tests/storage_foundation_test.php`) | Verify `photos`, `temp`, `quarantine` paths outside web root; reject relative, traversal, and invalid subdirs. | Rejects unsafe paths; write probe cleans up. | `All storage path & probe assertions succeeded.` | **PASS** |
| **AT-05** | Albums (`tests/album_relationship_test.php`) | Create album in Event A, reject cross-event `album_id` via server check & `fk_epa_event_album`, test `mw_delete_album_safely()`. | Cross-event rejected; album delete sets `album_id = NULL`. | `MemoryWall Album & Composite FK Relationship Test: PASSED`. | **PASS** |
| **AT-06** | Phase 4 QR Unit (`tests/phase4_verification_test.php`) | Test canonical base URLs, strict UTC parsing, web-test guard logic, and Endroid QR SVG + data URI output. | Valid QR SVG generated; unsafe inputs rejected. | SVG & URL checks passed. **QR rasterize/decode & physical scan marked SKIPPED** (no rasterizer/QR decoder library installed). | **PASS** *(2 checks SKIPPED as noted)* |
| **AT-07** | Upload & Idempotency (`tests/upload_consent_idempotency_test.php`) | DB consent isolation & unique constraints + live HTTP `visitor/upload.php` (missing QR auth, consent required, bad file, valid PNG, replay, cross-event conflict, paused event, QR rotation). | Enforces QR authorization, private storage, consent, and single photo on replay. | Both DB and live HTTP `visitor/upload.php` checks passed. | **PASS** |
| **AT-08** | Moderation & Slideshow (`tests/phase5_verification_test.php`) | Queue order (`eligible_at DESC, association_id DESC`), event isolation, `photo_action_logs`, deletion approve/reject, `slideshow/index.php` / `poll.php` / `media.php`, slideshow token revocation. | Approved deletions remove file & return 404; regenerated slideshow token returns `403 REVOKED`. | All DB and live HTTP Phase 5 checks passed. | **PASS** |
| **AT-09** | QR Persistence (`tests/qr_persistence_test.php`) | AES-256-GCM encryption/decryption, tamper & AAD checks, key resolution, logout/reopen on `admin/edit_event.php`, legacy fallback, regeneration invalidation. | Saved QR persists across logout/reopen; old token invalidated only on explicit regenerate. | All crypto unit checks & live HTTP/MySQL checks passed. | **PASS** |
| **AT-10** | Phase 6 E2E & Security (`tests/phase6_integration_security_test.php`) | Visitor register/login + XSS `display_name` reject, separate admin login + role isolation, `draft`/`paused`/`ended`/invalid tokens, valid PNG/JPG + `0`-byte/spoofed/mismatch/`>10MB` rejection + zero `temp/` leaks, `curl_multi` concurrent duplicate upload race, cross-visitor media/mutation block, Event A/B consent isolation + hardened `grant_consent`, withdrawal/re-consent timestamps & priority reorder, deletion reject keeping `removed`, lease block on approve, pause/resume `poll.php`, CSRF on all forms, HTML XSS escaping across UI, SQLi filters, `nosniff`/`no-store` media headers, HTTP `403` on `/config/`, `/includes/`, `/database/`, `/bin/`, `/.env.example`, `/composer.json`, `/tests/`. | All 9 integration/security test groups pass without orphaned files or DB rows. | `MemoryWall Phase 6 Integration & Security Test: PASSED` (0 failures; all temp test rows/files cleaned up). | **PASS** |
| **AT-11** | Chrome Headless UI (`CDP` Responsive & Slideshow Behavior) | Measure `scrollWidth === innerWidth` across public & auth Visitor/Admin/Slideshow pages at `390x844`, `768x1024`, `1280x720`, `1366x768`, `1920x1080`; inject new arrival mid-12s slide and admin-remove active slide in live Chrome. | Zero page overflow; active slide uninterrupted by arrival (`Up Next` updated), then replaced on expiry; removed slide vanishes on next poll. | `overflow: false` on all viewports; `SLIDESHOW_BEHAVIOR_PASS` observed in Chrome before doc-only updates. | **PASS** *(Headless Chromium)* |

---

## Remaining Manual Checks (Not Automatically Executed)

| ID | Check Name | Manual Steps | Expected Outcome | Current Status |
| --- | --- | --- | --- | --- |
| **MT-01** | **Physical Phone QR Camera Scan over LAN** | 1. Set `'base_url'` in `config/app.local.php` to your host PC LAN IP (e.g. `http://192.168.1.50/MemoryWall`).<br>2. Allow Apache port `80` on local Wi-Fi in Windows Firewall.<br>3. Scan the QR code on `admin/edit_event.php` or the slideshow TV corner card using iOS/Android camera apps. | Phone opens `visitor/dashboard.php?qr_token=...`, preserves event banner across login/registration if signed out, and authorizes uploads for that active event. | **MANUAL REQUIRED** *(not executed physically; SVG decoding skipped in `AT-06`)* |
| **MT-02** | **Non-Chromium Browsers & Hardware Smart TV Display** | Open Visitor, Admin, and Slideshow pages on Mozilla Firefox, Microsoft Edge, iOS Safari, Android Chrome, and an actual Smart TV browser (`1280x720` / `1920x1080` + Fullscreen). | No clipped cards, horizontal scroll, overlapping badges, or playback stalls; 44px+ touch controls usable with real touch/remote input. | **MANUAL REQUIRED** *(only headless Chromium verified automatically)* |
| **MT-03** | **Live Drag-and-Drop & Touch Bottom Drawer UX** | On `visitor/upload.php`, drag/drop multiple photos and toggle consent to watch step bar (`Choose photo -> Consent -> Done`) & button enablement; on `visitor/my_photos.php`, tap tiles to open/close the bottom panel (`Share to this event`, `Withdraw consent`, `Request Deletion`). | Previews appear with size hints; submit stays disabled until both file + consent checked; bottom panel buttons perform intended actions cleanly. | **MANUAL REQUIRED** *(DOM logic inspected; manual interactive touch test recommended)* |
| **MT-04** | **Multi-Slide Repeat Cycle Visual Inspection** | Queue 3+ eligible photos in an active event (`10s` duration) and watch an entire cycle complete and restart without repeating prematurely or losing new additions. | Slides cycle `eligible_at DESC, association_id DESC`, then loop after all queued slides have been displayed. | **MANUAL REQUIRED** *(2-slide non-interruption + removal verified in Chromium; full N-slide cycle watch-through recommended)* |
| **MT-05** | **Aggregate POST > `post_max_size` (`> 40 MB`) Browser Test** | Upload an aggregate batch > `40 MB` (e.g., 5 x `9 MB` valid images) to verify browser POST exceeding PHP `post_max_size`. | `visitor/upload.php` reports `"Upload total size exceeds the server limit..."` rather than a generic CSRF session error. | **MANUAL REQUIRED** *(single-file >10 MB tested automatically; aggregate PHP `post_max_size` truncation requires interactive oversized multi-file POST)* |
