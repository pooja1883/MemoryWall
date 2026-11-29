# MemoryWall — AI Collaboration Log

This log documents genuine user prompts, technical decisions, mistakes discovered during verification, and corrections made while building **MemoryWall**. All entries below are derived from actual workspace conversation logs (`2026-11-29`) and Git commit history (`f08e3b1`–`220ef94` plus Phase 6 verification).

---

## Record Scope & Missing History Note
- **Phases 1–3 Origin:** The project brief, requirements PDF, initial `.md` development plan, and pre-existing `memorywall_db` database instance were provided before commit `f08e3b1`. Early exploratory prompts/responses from before `2026-11-29T07:56:00Z` outside this workspace session are not present in this repository's logs and are therefore not fabricated here.

---

## Genuine Prompt & Interaction Log (Chronological)

### 1. Phase 4 QR Generation & Visitor Entry Flow (`2026-11-29T07:57Z`, Commit `1b96b72`)
- **Prompt Summary:** Asked the assistant to inspect the existing Phase 3/4 MemoryWall codebase and development plan, then fix event QR code generation, `admin/events.php` link/token regeneration, and the visitor QR entry flow (`visitor/dashboard.php`, `visitor/login.php`, `visitor/register.php`).
- **Outcome:** Added local SVG QR generation (`endroid/qr-code` via `includes/qr_svg.php`), canonical base URL helpers (`includes/app_config.php`), `admin/create_event.php` PRG flow, `admin/events.php` lifecycle controls + token regeneration, and QR session token handoff across visitor login/registration.

### 2. Local Database Backup & Migration `001` Verification (`2026-11-29T09:29Z–09:39Z`)
- **Prompt Summary:** Requested inspection and application of `database/migrations/001_add_albums_and_photo_action_logs.sql` to local `memorywall_db` only after creating and verifying a full SQL backup and reporting record counts.
- **Outcome:** Backed up `memorywall_db`, executed migration `001`, verified the 11 core tables (`albums`, `photo_action_logs`, composite FK `fk_epa_event_album`) while archiving legacy rows (`_archived_action_logs`), and added `tests/album_relationship_test.php`.

### 3. Phase 4 Security Verification & Upload Authorization Review (`2026-11-29T10:04Z`, Commits `db0f881`, `b7b2338`)
- **Prompt Summary:** Requested an independent verification of Phase 4 database migration, automated tests, upload idempotency, QR token invalidation, security controls, and honest reporting of skipped tests (such as physical QR scanning).
- **Outcome:** Added `includes/test_guard.php`, `tests/.htaccess`, and `tests/upload_consent_idempotency_test.php`; identified and fixed the missing QR-session authorization check on `visitor/upload.php` (see Mistake #1 below).

### 4. Phase 5 Admin Moderation, Deletion Workflow & Live Slideshow (`2026-11-29T10:31Z`, Commit `be739c1`)
- **Prompt Summary:** Requested Phase 5 implementation: admin photo moderation + audit logging, global deletion request approval/rejection rules, independent per-event live slideshows, newest-first queue (`eligible_at DESC, association_id DESC`), and AJAX polling without interrupting the active slide — preceded by approval of minimal schema migration `002` after full DB backup.
- **Outcome:** Applied migration `002_add_photo_deletion_status.sql`, created `includes/photo_actions.php`, `includes/slideshow_queue.php`, `includes/media_delivery.php`, `admin/event_photos.php`, `admin/deletion_requests.php`, `admin/media.php`, `visitor/my_photos.php`, `visitor/media.php`, `slideshow/index.php`, `slideshow/poll.php`, `slideshow/media.php`, and `tests/phase5_verification_test.php`.

### 5. Recoverable Event QR Link Persistence (`2026-11-29T11:38Z`, Commit `e655844`)
- **Prompt Summary:** Reported that reopening an existing event asked the admin to regenerate the QR code because the link disappeared after leaving the page, and required a secure recoverable solution without storing plain-text tokens in the database.
- **Outcome:** Added migration `003_add_encrypted_qr_token.sql`, `includes/token_crypto.php` (AES-256-GCM authenticated encryption bound to `qr_token_hash`, key kept outside DB/repo), updated `admin/create_event.php`, `admin/events.php`, `admin/edit_event.php`, `includes/admin_qr_panel.php`, and verified with `tests/qr_persistence_test.php` (see Mistake #2 below).

### 6. Unified Warm-Paper UI Redesign & Responsive Layout Repair (`2026-11-29T11:56Z` & `12:22Z`, Commits `58305d6`, `220ef94`)
- **Prompt Summary:** Provided a 9-screen UI specification (warm paper `#FBF8F3`, deep navy `#1B1A2E`, coral `#C2410C`, white rounded cards, Space Grotesk + Inter) while preserving backend behavior; followed by reporting that the desktop site displayed a narrow phone-like column and mobile also rendered improperly.
- **Outcome:** Built `assets/css/memorywall.css`, `includes/ui_layout.php`, `assets/js/*.js`, and `admin/action_log.php` in `58305d6`, then fixed the fixed-width `430px` container lock, broken slideshow launch CSS classes, and mobile grid overflow bugs in `220ef94` (see Mistake #3 below).

### 7. Phase 6 Full Integration, Concurrency & Security Testing (`2026-11-29T13:07Z`)
- **Prompt Summary:** Requested comprehensive Phase 6 testing across all 11 functional and security areas (auth isolation, QR/slideshow validation, file/size limits, concurrent uploads, cross-event consent isolation, queue timestamps, deletion rules, XSS/CSRF/SQLi/media delivery, and viewports) without breaking existing working features.
- **Outcome:** Added `tests/phase6_integration_security_test.php`, hardened Apache internal paths (`config/`, `includes/`, `database/`, `bin/`, root `.htaccess`), patched `visitor/my_photos.php` `grant_consent`, improved `visitor/upload.php` error feedback/cleanup, and ran live Chrome CDP behavioral tests on `slideshow.js`.

### 8. Phase 7 Documentation & Public GitHub Organization (`2026-11-29T13:30Z`)
- **Prompt Summary:** Requested `README.md`, `ASSUMPTIONS.md`, `ARCHITECTURE.md` (with architecture diagram), `AI_LOG.md`, updated `docs/MANUAL_TESTING.md`, `.env.example`, `.gitignore`, and GitHub repository verification using small descriptive commits without altering app behavior.
- **Outcome:** Updated all documentation, environment examples, and `.gitignore`, re-verified all tests, and verified public GitHub access (`HTTP 200`).

---

## Genuine Mistakes Identified & How They Were Corrected

### Mistake #1: `visitor/upload.php` Trusted `event_id` Without Verifying QR Session Authorization
- **How It Was Identified:** During Phase 4 verification (`step_index 266`, before commit `b7b2338`), security review and live HTTP testing showed that once logged in, a visitor could directly request `visitor/upload.php?event_id=<id>` and submit an upload to any active event even without having scanned/verified its QR token in `visitor/dashboard.php` (and could continue uploading in the old session even after an admin regenerated the QR token).
- **Correction Applied (Commit `b7b2338`):** Updated `visitor/dashboard.php` to store `$_SESSION['mw_authorized_event_tokens'][$eventId] = $qrTokenHash`, updated `visitor/upload.php` to verify hash equality against `events.qr_token_hash` both before rendering and inside the database save transaction, and added regression assertions in `tests/upload_consent_idempotency_test.php`.

### Mistake #2: Hashing-Only QR Storage Prevented Re-Displaying Saved Event Links on Reopen
- **How It Was Identified:** Initial Phase 4 design stored only `events.qr_token_hash` (irreversible SHA-256). When testing the UX flow (`step_index 403`), leaving `admin/create_event.php` or reopening `admin/edit_event.php` forced admins to regenerate a brand-new QR code instead of seeing the existing saved one.
- **Correction Applied (Commit `e655844`):** Added nullable `events.qr_token_encrypted` via migration `003_add_encrypted_qr_token.sql` and `includes/token_crypto.php` using AES-256-GCM authenticated encryption (key stored in `<private_storage_root>/keys/token_encryption.key` or `MEMORYWALL_TOKEN_ENCRYPTION_KEY`, never in DB or Git), preserving existing links and legacy events.

### Mistake #3: Hardcoded `430px` Visitor Shell & Undefined Slideshow Launch Classes Break Responsive UI
- **How It Was Identified:** After the initial UI redesign (`58305d6`), the user tested laptop and mobile screens (`step_index 579`) and reported narrow phone-sized pages on desktop and broken mobile behavior. Inspection and headless Chrome CDP audits also revealed three additional issues: (a) `.mw-visitor-shell` and `.mw-bottom-panel-inner` lacked tablet/desktop breakpoints, (b) `slideshow/index.php` launch view used non-existent CSS classes (`mw-auth-wrap`, `mw-title`, `mw-alert-danger`), and (c) mobile `.mw-admin-shell` used `1fr` instead of `minmax(0, 1fr)`, while `@media (min-width: 1440px)` unintentionally widened `.mw-visitor-shell-narrow` from `560px` to `1240px`.
- **Correction Applied (Commit `220ef94`):** Refactored `assets/css/memorywall.css` to a true mobile-first progression (`<=767px`, `768px+`, `1024px+`, `1440px+`, `1600px+`), fixed `slideshow/index.php` launch classes, fixed `minmax(0, 1fr)` containment, added multi-column desktop/tablet grids, and re-verified zero overflow across `390px`, `768px`, `1280px`, `1366px`, and `1920px`.

### Mistake #4: `'Deletion pending'` Case Regression, Unguarded `grant_consent`, & Exposed Config Routes Caught in Phase 6
- **How It Was Identified:** During responsive refactoring and Phase 6 integration/security auditing:
  1. Running `tests/phase5_verification_test.php` caught `[FAIL] Visitor submits deletion request in UI` because `visitor/my_photos.php` rendered `'Deletion pending'` instead of `'Deletion Pending'`.
  2. Live HTTP probes showed `/config/db.local.php`, `/database/schema.sql`, `/.env.example`, and `/composer.json` returned HTTP `200` over Apache.
  3. Code audit found `visitor/my_photos.php` `action = 'grant_consent'` lacked the `fresh_consent` and active `qr_token_hash` checks enforced on `reuse_photo`, and `visitor/upload.php` hid `$batchFeedback` when `$eventIsActive` was `false`.
- **Correction Applied (Phase 6):** Restored `'Deletion Pending'`, added directory/root `.htaccess` `403` blocks, tightened `grant_consent` to require `fresh_consent=1` plus active QR session authorization, surfaced `$batchFeedback` in `visitor/upload.php` even on inactive/CSRF failures, and added automated checks for all of them in `tests/phase6_integration_security_test.php`.
