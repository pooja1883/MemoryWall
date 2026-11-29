# MemoryWall

MemoryWall is an event photo-sharing web application built with PHP, MySQL (PDO), HTML5, CSS3, and JavaScript for local XAMPP setups.

## Local XAMPP Setup

### 1. Start Apache and MySQL
1. Open the **XAMPP Control Panel** and start **Apache** and **MySQL**.
2. Open **phpMyAdmin** at `http://localhost/phpmyadmin` and import `database/schema.sql` into `memorywall_db` (`InnoDB`, `utf8mb4`, UTC `+00:00`).

### 2. Configure Database & Canonical Base URL
1. Copy `config/db.example.php` to `config/db.local.php` and set your local MySQL credentials.
2. Set the canonical application base URL (default: `http://localhost/MemoryWall`) via `MEMORYWALL_APP_BASE_URL` or by copying `config/app.example.php` to `config/app.local.php`.
   * **Note for scanning QR codes with a phone:** `localhost` resolves to the phone itself. To test QR scanning from a phone on the same Wi-Fi, set `base_url` in `config/app.local.php` to your PC's LAN IP (for example `http://192.168.1.50/MemoryWall`).

### 3. Install QR Code Library (`endroid/qr-code`)
1. Ensure PHP's `zip` extension is enabled in `C:\xampp\php\php.ini` (`extension=zip`), or pass `-d extension=zip` on the CLI when running Composer.
2. Inside the `MemoryWall` project directory, run:
   ```bash
   composer install
   ```
   (or `php -d extension=zip composer.phar install` using `composer.json` / `composer.lock`).
3. `includes/qr_svg.php` requires `vendor/autoload.php` and renders QR SVGs locally with quiet-zone margin and sizing without external network requests at runtime (no `gd` extension required).

### 4. Set Up Private Storage Outside the Web Root
1. Create `C:\xampp\storage_private\MemoryWall` (or set `MEMORYWALL_PRIVATE_STORAGE_PATH`) outside the web root with subdirectories:
   * `photos`
   * `temp`
   * `quarantine`
2. *(Optional)* Set `MEMORYWALL_TOKEN_ENCRYPTION_KEY` (64-char hex or `base64:...`) in your environment or `'token_encryption_key'` in `config/app.local.php`. If unset locally, `includes/token_crypto.php` automatically creates and uses `<private_storage_root>/keys/token_encryption.key` outside the repository and web root to encrypt recoverable event QR access tokens with AES-256-GCM.

### 5. Provision Initial Admin Account (CLI)
There is no public web setup page for administrator accounts. Run the CLI script and enter/confirm the password interactively when prompted (never pass passwords as command-line arguments):
```bash
php bin/provision_admin.php <admin_username>
```
The script suppresses echo where supported (including Windows XAMPP CLI via PowerShell when available and Unix/POSIX via `stty`), restores terminal echo in `finally` even if an error occurs, validates username/password and duplicate usernames, and hashes passwords with `password_hash($password, PASSWORD_DEFAULT)`.

## Implemented Phase 4 Features
* **Visitor Authentication & Dashboard:** Visitor registration (`visitor/register.php`), login (`visitor/login.php`), logout (`visitor/logout.php`), dashboard (`visitor/dashboard.php`), and automatic or manual QR entry token verification for active events (preserving scanned QR tokens across login/registration redirects).
* **Admin Authentication & Event Management:** Separate admin login (`admin/login.php`), logout (`admin/logout.php`), event creation (`admin/create_event.php`) using Post/Redirect/Get (PRG) with default `10`-second `slideshow_settings` in a single transaction plus AES-256-GCM encrypted QR token persistence, copy-link control, and scannable QR SVG display; event status switching (`draft`, `active`, `paused`, `ended`), `View Link & QR`, and explicit visitor/slideshow token regeneration in `admin/events.php` and `admin/edit_event.php` (automatically displaying the saved original visitor link & QR code when reopening an event); and strict UTC date/time validation.
* **Photo Upload & Concurrency Controls:** Active-event photo upload (`visitor/upload.php`) with server-side file validation, private storage outside web root, per-event consent, content-hash checks, item leases, terminal batch immutability, and idempotent retries.

## Database Schema & Migrations
`database/schema.sql` defines the 11 core tables:
1. `visitors`
2. `admins`
3. `events`
4. `albums` (with `UNIQUE KEY uq_albums_event_id (event_id, id)`)
5. `photos`
6. `event_photo_associations` (with nullable `album_id` and composite foreign key `fk_epa_event_album (event_id, album_id)` referencing `albums (event_id, id)` with `ON DELETE RESTRICT ON UPDATE CASCADE`; album deletion runs inside a transaction via `mw_delete_album_safely()` to set `album_id = NULL` before deleting the album row so `event_id` and photo associations remain intact)
7. `upload_requests`
8. `upload_request_items`
9. `slideshow_settings`
10. `slideshow_displays`
11. `photo_action_logs`

For existing databases, run `database/migrations/001_add_albums_and_photo_action_logs.sql`. It is safe to rerun and preserves existing records; if a legacy `action_logs` table exists, it renames it to `_archived_action_logs` rather than discarding its rows.

## Testing & Verification
* Test scripts are in `tests/` (`db_connection_test.php`, `security_helpers_test.php`, `storage_foundation_test.php`, `phase4_verification_test.php`, `album_relationship_test.php`) and `docs/MANUAL_TESTING.md`.
* Full `php -l` syntax checks, live MySQL database/migration/foreign-key/concurrency tests, browser session/CSRF tests, and actual QR code generation + decoder scanning require a local PHP + MySQL/XAMPP runtime with `vendor/autoload.php` and a QR decoder installed.
