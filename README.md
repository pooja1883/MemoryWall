# MemoryWall

**MemoryWall** is an event-based photo-sharing and live slideshow web application built with **Core PHP (8.1+)**, **MySQL / MariaDB (PDO)**, **HTML5**, **CSS3**, and **vanilla JavaScript** for local XAMPP and Apache deployments.

Visitors scan an event QR code (or enter the event link/token), register or sign in, upload photos with strict **event-specific slideshow consent**, optionally reuse previously uploaded photos with fresh per-event consent, and see approved photos play live on the event's dedicated 16:9 slideshow display. Administrators manage events, persistent encrypted visitor QR codes, photo moderation, global deletion requests, and audit history from a separate admin workspace.

---

## Main Features

- **Separate Visitor & Administrator Authentication:**
  - Visitor registration, login, and logout (`visitor/register.php`, `visitor/login.php`, `visitor/logout.php`) storing private login `username` and public `display_name`.
  - Separate administrator login (`admin/login.php`, `admin/logout.php`) provisioned only via CLI (`bin/provision_admin.php`), with role-isolated session checks.
- **Event Lifecycle & Persistent QR Access:**
  - Events support `draft`, `active`, `paused`, and `ended` statuses with UTC schedules (`starts_at`, `ends_at`).
  - Cryptographic 256-bit visitor QR and slideshow display tokens stored as SHA-256 hashes (`qr_token_hash`, `slideshow_token_hash`).
  - Visitor QR links are encrypted at rest with AES-256-GCM (`qr_token_encrypted`) using a key kept outside the database and repository so admins see the exact saved link & SVG QR code when reopening an event, and can explicitly regenerate tokens to invalidate old ones.
- **Resilient Private Photo Uploads & Idempotency:**
  - Server-side validation of transfer errors, file size (`10 MB` max per photo, `15` files max per batch), extension, `finfo` MIME type (`image/jpeg`, `image/png`, `image/webp`, `image/gif`), and `getimagesize()`.
  - Private storage outside Apache `DOCUMENT_ROOT` (`photos/`, `temp/`, `quarantine/`).
  - Request/item idempotency (`upload_requests`, `upload_request_items`) with SHA-256 content-hash checks, worker leases, failed upload cleanup, and immutable terminal batch snapshots so duplicate/concurrent submissions never create duplicate records.
- **Event-Specific Consent, Reuse & Global Deletion Requests:**
  - Consent is tracked per `(event_id, photo_id)` association (`event_photo_associations`). Granting or withdrawing consent in Event A never affects Event B.
  - Visitors can view and manage their own photos in `visitor/my_photos.php`, withdraw or re-grant consent, reuse photos into another active event with fresh explicit consent, or submit a global deletion request.
  - Pending deletion requests immediately hide a photo from **all** event slideshows while preserving audit history; admin approval deletes the physical file safely once active lease and reference checks pass.
- **Live 16:9 Slideshow & AJAX Polling:**
  - Independent event displays (`slideshow/index.php`, `slideshow/poll.php`, `slideshow/media.php`) streaming private media through authorization-checked PHP endpoints.
  - Newest-first priority queue (`eligible_at DESC, association_id DESC`), configurable duration (default `10` seconds), repeating queue cycles, **uninterrupted** current slide playback when new photos arrive, and immediate removal on poll when consent is withdrawn, an admin removes the photo, or deletion is requested.
- **Responsive Mobile, Tablet, Desktop & Smart TV UI:**
  - Shared design system (`assets/css/memorywall.css`) built for mobile (`390px+`), tablet (`768px+`), laptop/desktop (`1024px+` / `1440px+`), and 16:9 Smart TV (`1280x720`, `1920x1080`) displays.

---

## Prerequisites & Technology Stack

- **XAMPP** (Windows/Linux) with:
  - **Apache 2.4+** (`AllowOverride All` enabled so directory `.htaccess` access guards apply)
  - **PHP 8.1+** (`pdo_mysql`, `fileinfo`, `openssl`, `curl`, `mbstring`, and `zip` for Composer install)
  - **MySQL 8.0+ / MariaDB 10.4+** (`InnoDB`, `utf8mb4`)
- **Composer** (or included `composer.json` / `composer.lock` dependency `endroid/qr-code` `^5.0` for local SVG QR rendering)

---

## Local XAMPP Setup Instructions

### 1. Clone / Place Project Files
Place the repository inside your XAMPP document root, for example:
`C:\xampp\htdocs\MemoryWall`

### 2. Start Apache & MySQL
1. Open the **XAMPP Control Panel** and start **Apache** and **MySQL**.
2. Open **phpMyAdmin** at `http://localhost/phpmyadmin` (or use `mysql` CLI).

### 3. Create Database & Import SQL Schema
1. Create database `memorywall_db` (or run `database/schema.sql`, which runs `CREATE DATABASE IF NOT EXISTS memorywall_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`).
2. Import [`database/schema.sql`](database/schema.sql) cleanly for a fresh installation (creates all 11 core tables with UTC `+00:00` session timezone and foreign keys).
3. If upgrading an earlier database instead of starting fresh, run migrations in order after taking a full backup:
   - `database/migrations/001_add_albums_and_photo_action_logs.sql`
   - `database/migrations/002_add_photo_deletion_status.sql`
   - `database/migrations/003_add_encrypted_qr_token.sql`

### 4. Configure Database & Application Environment
1. **Database credentials:** Copy [`config/db.example.php`](config/db.example.php) to `config/db.local.php` and set your local MySQL host, port, `dbname` (`memorywall_db`), `username`, and `password`.
2. **Base URL & optional config:** Either set environment variables shown in [`.env.example`](.env.example) (`MEMORYWALL_APP_BASE_URL`, `MEMORYWALL_PRIVATE_STORAGE_PATH`, `MEMORYWALL_TOKEN_ENCRYPTION_KEY`, `MEMORYWALL_APP_ENV`) via Apache/OS environment, or copy [`config/app.example.php`](config/app.example.php) to `config/app.local.php` and set `'base_url'`.
   - *Tip for scanning QR codes with a phone:* Replace `http://localhost/MemoryWall` with your computer's LAN IP (for example `http://192.168.1.50/MemoryWall`) in `config/app.local.php`, because `localhost` resolves to the phone itself.
   - *Note:* Core PHP does not auto-parse a `.env` file directly; `.env.example` documents the supported environment variable names for server/environment configuration alongside `config/db.local.php` and `config/app.local.php`.

### 5. Install PHP Dependencies (`endroid/qr-code`)
1. Ensure `extension=zip` is enabled in `C:\xampp\php\php.ini` (or pass `-d extension=zip` when invoking PHP).
2. Inside `C:\xampp\htdocs\MemoryWall`, run:
   ```bash
   composer install
   ```
   *(Or `C:\xampp\php\php.exe -d extension=zip composer.phar install` if using a local PHAR.)*

### 6. Prepare Private Media Storage Outside the Web Root
1. Create the private storage root outside `htdocs` (default on Windows XAMPP: `C:\xampp\storage_private\MemoryWall`, or custom `MEMORYWALL_PRIVATE_STORAGE_PATH`) containing:
   - `photos/`
   - `temp/`
   - `quarantine/`
2. Ensure Apache/PHP has read/write permission to those folders.
3. On first event QR creation/encryption, if `MEMORYWALL_TOKEN_ENCRYPTION_KEY` is unset, `includes/token_crypto.php` automatically generates and stores a 32-byte key in `<private_storage_root>/keys/token_encryption.key`.

### 7. Provision an Administrator Account (CLI Only)
Admin accounts cannot be self-registered over HTTP. Run from CLI:
```bash
C:\xampp\php\php.exe bin/provision_admin.php <admin_username>
```
Follow the interactive hidden prompt to enter and confirm an 8–128 character password.

---

## Running Locally & Testing

- **Landing Portal:** `http://localhost/MemoryWall/`
- **Visitor Login / Register / Dashboard:** `http://localhost/MemoryWall/visitor/login.php`
- **Admin Workspace:** `http://localhost/MemoryWall/admin/login.php`
- **Live Slideshow Launch:** `http://localhost/MemoryWall/slideshow/index.php`

*(Screenshot files are not committed in the repository; see [ARCHITECTURE.md](ARCHITECTURE.md) for page/component diagrams and responsive viewport notes covering Mobile `390px`, Tablet `768px`, Laptop `1366px`, and Desktop/TV `1920px`.)*

Run the automated CLI verification suite (`tests/` is intentionally blocked with `403 Forbidden` over HTTP):
```bash
C:\xampp\php\php.exe tests/db_connection_test.php
C:\xampp\php\php.exe tests/security_helpers_test.php
C:\xampp\php\php.exe tests/storage_foundation_test.php
C:\xampp\php\php.exe tests/album_relationship_test.php
C:\xampp\php\php.exe tests/phase4_verification_test.php
C:\xampp\php\php.exe tests/upload_consent_idempotency_test.php
C:\xampp\php\php.exe tests/phase5_verification_test.php
C:\xampp\php\php.exe tests/qr_persistence_test.php
C:\xampp\php\php.exe tests/phase6_integration_security_test.php
```
For detailed manual checks and recorded results, see [docs/MANUAL_TESTING.md](docs/MANUAL_TESTING.md). Further system details are in [ARCHITECTURE.md](ARCHITECTURE.md), [ASSUMPTIONS.md](ASSUMPTIONS.md), and [AI_LOG.md](AI_LOG.md).

## Deployment & Final Submission

- Production Linux VPS deployment runbook: [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md)
- Production Apache VirtualHost template: [deploy/apache-memorywall.conf.example](deploy/apache-memorywall.conf.example)
- Live demonstration sequence and submission checklist: [docs/DEMO_AND_SUBMISSION.md](docs/DEMO_AND_SUBMISSION.md)
