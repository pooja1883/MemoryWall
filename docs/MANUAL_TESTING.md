# MemoryWall — Phase 3 Manual Test Plan

This manual test plan covers the Phase 3 foundation components on Windows XAMPP (PHP 8.1+, MySQL, PDO).

## Test 1: Database Connection & Schema Foundation
* **Target:** `tests/db_connection_test.php` (`http://localhost/MemoryWall/tests/db_connection_test.php`)
* **Preconditions:** Apache and MySQL are running in XAMPP, `database/schema.sql` has been imported into `memorywall_db`, and `config/db.local.php` is configured.
* **Steps:**
  1. Open `http://localhost/MemoryWall/tests/db_connection_test.php` in a browser (or run `php tests/db_connection_test.php`).
  2. Inspect the output for connected database name, session timezone, connection charset, and table count.
* **Expected Result:** Displays `PASSED`, connected database `memorywall_db`, session timezone `+00:00`, connection charset `utf8mb4`, and all 10 tables. Safe generic error message is shown if `config/db.local.php` is missing or MySQL is stopped, without exposing credentials.

## Test 2: Session, CSRF, Validation & Escaping Helpers
* **Target:** `tests/security_helpers_test.php` (`http://localhost/MemoryWall/tests/security_helpers_test.php`)
* **Preconditions:** Apache is running in XAMPP and `includes/bootstrap.php` loads without syntax errors.
* **Steps:**
  1. Open `http://localhost/MemoryWall/tests/security_helpers_test.php` in a browser (or run `php tests/security_helpers_test.php`).
  2. Check that HTML escaping, `display_name` validation (2–40 chars, normal name characters, no `<`/`>`), username validation, positive integer parsing, event status checks, CSRF token generation/verification, and SHA-256 token helpers all succeed.
* **Expected Result:** Displays `MemoryWall Security & Helpers Test: PASSED` with active session status and `UTC` default timezone.

## Test 3: Private Storage Path Validation & Writability Probes
* **Target:** `tests/storage_foundation_test.php` (`http://localhost/MemoryWall/tests/storage_foundation_test.php`) and `C:\xampp\storage_private\MemoryWall` (`photos`, `temp`, `quarantine`)
* **Preconditions:** `C:\xampp\storage_private\MemoryWall\photos`, `temp`, and `quarantine` exist and are writable by Apache/PHP.
* **Steps:**
  1. Run `http://localhost/MemoryWall/tests/storage_foundation_test.php` (or `php tests/storage_foundation_test.php`).
  2. Verify relative paths, paths inside the project/web root, traversal filenames, and disallowed subdirectories are rejected.
  3. Verify temporary write-and-delete probes run on `photos`, `temp`, and `quarantine` and remove probe files cleanly.
* **Expected Result:** Displays `MemoryWall Private Storage Foundation Test: PASSED`, confirms `photos`, `temp`, and `quarantine` pass the temporary write-and-delete probe, confirms unsafe/relative/web-root/traversal paths and disallowed subdirectories are rejected, and leaves zero leftover `.mw_write_probe_*` files in any tested directory.
