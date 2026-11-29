# MemoryWall — System Architecture

MemoryWall uses a modular, server-rendered **Core PHP + MySQL/PDO** architecture backed by isolated role sessions, encrypted token persistence, private filesystem storage outside Apache's web root, and AJAX polling for live event displays.

---

## 1. High-Level Architecture Diagram

```mermaid
flowchart TD
    subgraph Clients["Client Interfaces"]
        V["Visitor Mobile / Desktop Browser"]
        A["Admin Desktop / Tablet Browser"]
        T["Live Slideshow (PC / Smart TV 16:9)"]
    end

    subgraph Apache["Apache + Core PHP Application (MemoryWall)"]
        Idx["index.php & Shared UI Shell (includes/ui_layout.php, assets/)"]
        VisEP["visitor/ (login, register, dashboard, upload, my_photos, media)"]
        AdmEP["admin/ (login, events, create_event, edit_event, event_photos, deletion_requests, action_log, media)"]
        SldEP["slideshow/ (index.php, poll.php, media.php)"]
        Core["includes/ (bootstrap, security, admin_auth, photo_actions, slideshow_queue, token_crypto, qr_svg, media_delivery, storage)"]
    end

    subgraph Data["Persistence & Private Storage"]
        DB[("MySQL / MariaDB (memorywall_db: 11 Core Tables)")]
        FS["Private Storage Outside DOCUMENT_ROOT (photos/, temp/, quarantine/, keys/token_encryption.key)"]
    end

    V --> Idx
    V --> VisEP
    A --> Idx
    A --> AdmEP
    T --> SldEP

    VisEP --> Core
    AdmEP --> Core
    SldEP --> Core

    Core --> DB
    Core --> FS
```

---

## 2. Directory & Component Structure

| Path | Responsibility |
| --- | --- |
| `index.php` | Public landing page linking Visitor and Admin entry flows. |
| `visitor/` | Visitor auth (`login.php`, `register.php`, `logout.php`), QR entry verification (`dashboard.php`), batch photo upload (`upload.php`), photo reuse/consent/deletion requests (`my_photos.php`), and owner-scoped private streaming (`media.php`). |
| `admin/` | Admin auth (`login.php`, `logout.php`), event management (`events.php`, `create_event.php`, `edit_event.php`), moderation & duration settings (`event_photos.php`), global deletion approvals (`deletion_requests.php`), audit viewer (`action_log.php`), and admin media streaming (`media.php`). |
| `slideshow/` | Event slideshow launcher/stage (`index.php`), AJAX diff polling endpoint (`poll.php`), and active-event eligible image delivery (`media.php`). |
| `includes/` | Shared security helpers (`session.php`, `security.php`, `helpers.php`, `admin_auth.php`), DB/app bootstrap (`bootstrap.php`, `app_config.php`), AES-256-GCM token crypto (`token_crypto.php`), Endroid SVG QR generation (`qr_svg.php`), upload/moderation/deletion services (`photo_actions.php`), queue derivation (`slideshow_queue.php`), private storage/streaming (`storage.php`, `media_delivery.php`), shared layout (`ui_layout.php`, `admin_qr_panel.php`), and HTTP test guard (`test_guard.php`). |
| `assets/` | Responsive stylesheet (`css/memorywall.css`) and modular vanilla JS (`js/visitor-upload.js`, `js/visitor-reuse.js`, `js/admin-ui.js`, `js/slideshow.js`). |
| `config/` | Local configuration loaders and templates (`database.php`, `db.example.php`, `app.php`, `app.example.php`, `storage.php`), blocked over HTTP by `.htaccess`. |
| `database/` | Full schema (`schema.sql`) and incremental migrations (`migrations/001..003_*.sql`), blocked over HTTP by `.htaccess`. |
| `bin/` | CLI-only tools (`provision_admin.php`), blocked over HTTP by `.htaccess`. |
| `tests/` | Automated DB, unit, security, persistence, and HTTP E2E test scripts (`*_test.php`), blocked over HTTP via `.htaccess` and `includes/test_guard.php`. |

---

## 3. Database Structure & Key Relationships

`database/schema.sql` enforces InnoDB referential integrity across **11 core tables** (all timestamps stored in UTC `DATETIME(6)`):

```mermaid
erDiagram
    visitors ||--o{ photos : "owns (visitor_id)"
    visitors ||--o{ upload_requests : "submits"
    events ||--o{ albums : "has (UNIQUE event_id, id)"
    events ||--o{ event_photo_associations : "tracks"
    events ||--|| slideshow_settings : "configures duration"
    events ||--o{ slideshow_displays : "logs active displays"
    events ||--o{ upload_requests : "scopes"
    photos ||--o{ event_photo_associations : "shared per event"
    albums ||--o{ event_photo_associations : "optional composite FK (event_id, album_id)"
    upload_requests ||--o{ upload_request_items : "tracks batch items"
    photos |o--o{ upload_request_items : "links photo_id (ON DELETE SET NULL)"
    event_photo_associations ||--o{ photo_action_logs : "records audit trail"
```

- **Key Integrity Constraints:**
  - `uq_epa_event_photo (event_id, photo_id)`: guarantees one association row per photo per event.
  - `fk_epa_event_album (event_id, album_id) -> albums (event_id, id)` (`ON DELETE RESTRICT`): prevents attaching another event's album; `mw_delete_album_safely()` resets `album_id = NULL` inside a transaction before deleting the album.
  - `uq_upload_req_visitor_client (visitor_id, client_request_id)` and `uq_upload_item_req_client (upload_request_id, client_item_id)`: enforce batch and per-item idempotency.
  - `idx_epa_queue (event_id, consent_status, moderation_status, eligible_at, id)`: indexes live slideshow queue selection.

---

## 4. Main Application Workflows

### A. Separate Authentication & Role Isolation
- Visitor sessions authenticate against `visitors` (`password_verify()`) setting `mw_visitor_authenticated` / `mw_visitor_id` (`mw_regenerate_session()` + CSRF rotation). If a visitor arrives via QR while logged out, `visitor/dashboard.php` preserves `mw_pending_qr_token` in session across login/registration redirects and resumes automatic event verification after sign-in.
- Admin sessions authenticate against `admins` via `includes/admin_auth.php` (`mw_admin_authenticated` / `mw_admin_id`). Visitor and Admin flags are separate and enforced on every protected page and media endpoint.

### B. Event Creation, QR Persistence & Token Security
- `admin/create_event.php` generates two 256-bit random tokens: a **Visitor QR Token** and a **Slideshow Token**, hashing both via SHA-256 (`qr_token_hash`, `slideshow_token_hash`).
- The Visitor QR token is encrypted via AES-256-GCM (`mw_encrypt_event_token()` with `qr_token_hash` as AAD) and saved to `events.qr_token_encrypted`, using the key resolved outside DB/repo (`includes/token_crypto.php`). Reopening `admin/edit_event.php` decrypts and displays the original QR SVG/link without regenerating tokens unless the admin explicitly submits `regenerate_qr_token`.

### C. Event QR Entry & Upload Concurrency Pipeline
1. `visitor/dashboard.php` accepts `qr_token` URL/POST input, hashes it cleanly, verifies `events.status === 'active'`, and binds `(event_id => qr_token_hash)` into `$_SESSION['mw_authorized_event_tokens']`.
2. `visitor/upload.php` verifies CSRF, active event status, session QR hash match (`hash_equals()`), explicit consent (`event_consent = '1'`), and batch limits (`<= 15` files, `<= 10 MB` each).
3. Files pass extension, `finfo`, and `getimagesize()` checks, stage to private `temp/`, and compute SHA-256 `content_hash`.
4. Short InnoDB transactions (`upload_requests` -> `upload_request_items` -> `events`) guard terminal snapshots (`completed` / `partial_failed` / `failed`), active leases (`lease_token_hash`, `lease_expires_at`), and `content_hash` consistency before moving files to private `photos/` and creating `photos` + `event_photo_associations`. Any validation, move, lease, inactive-event, or DB failure unlinks staged/target files.

### D. Consent, Photo Reuse, Moderation & Global Deletion
- **Reuse & Consent (`includes/photo_actions.php`, `visitor/my_photos.php`):** Visitors can reuse their own `photos` into another active QR-authorized event only with fresh consent. Consent withdrawal clears `eligible_at = NULL`, sets `withdrawn_at = UTC_TIMESTAMP(6)`, and logs `consent_withdrawn`.
- **Admin Moderation (`admin/event_photos.php`):** Admins remove or restore associations (`moderation_status` `'removed'` / `'active'`), logging `admin_removed` / `admin_restored` to `photo_action_logs` without overriding withdrawn visitor consent.
- **Global Deletion (`admin/deletion_requests.php`):** Requesting deletion sets `photos.deletion_status = 'pending'`, hiding the photo from all slideshows immediately. Rejecting restores `deletion_status = 'none'` without restoring withdrawn consent or undoing admin removals. Approving blocks if an unexpired upload lease references the photo, otherwise marks `photos.deletion_status = 'deleted'` + `upload_request_items.state = 'deleted'`, commits DB first, and unlinks the physical file only if zero non-deleted `photos` rows share the `storage_key`.

### E. Live Slideshow & AJAX Polling
1. `slideshow/index.php` validates the 64-char `slideshow_token_hash` for `active`/`paused` events (rejecting `draft`/`ended`/invalid tokens), inserts a `slideshow_displays` row, binds `$displayId` to session, and boots `assets/js/slideshow.js` with `initialItems` sorted newest-first (`eligible_at DESC, association_id DESC`) plus an optional corner visitor QR card.
2. `assets/js/slideshow.js` displays each slide for `slide_duration_seconds` (default `10`s), tracking `displayedIds` until pending items finish before restarting a repeat cycle.
3. Every `3` seconds, `slideshow/poll.php?display_id=...&known_ids=...` validates the session token hash (returning `403 REVOKED` immediately if regenerated), updates `last_seen_at`, and returns `newly_eligible` items (prepended behind the active slide so the current photo is **never interrupted**) plus `newly_ineligible_ids` (removing them immediately if currently displayed).
4. Images stream exclusively via `slideshow/media.php` with `X-Content-Type-Options: nosniff` and `Cache-Control: no-store`.
