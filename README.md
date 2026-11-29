# MemoryWall (Phase 3 Setup)

MemoryWall is a browser-based event photo-sharing and live slideshow platform built with HTML5, CSS3, JavaScript, Core PHP (PHP 8.1+), and MySQL (PDO) on XAMPP. All eight project phases remain planned, and Phase 3 covers local setup, database schema, PDO connection foundation, security/helper utilities, private storage validation, and developer documentation.

## Windows XAMPP Local Setup

### 1. Start Apache and MySQL
1. Open the **XAMPP Control Panel** on Windows.
2. Click **Start** next to **Apache** and **MySQL** and confirm both services are running.

### 2. Create and Import the Database
1. Open **phpMyAdmin** at `http://localhost/phpmyadmin`.
2. Import `database/schema.sql` to create the `memorywall_db` database (`InnoDB`, `utf8mb4`, UTC `+00:00`) and all 10 tables.

### 3. Configure the Local PDO Database Connection
1. Copy `config/db.example.php` to `config/db.local.php`.
2. Update `config/db.local.php` with your local XAMPP MySQL credentials (`127.0.0.1`, port `3306`, database `memorywall_db`, `utf8mb4`).
3. Keep `config/db.local.php` local—it is ignored by `.gitignore` and must never be committed to Git.

### 4. Set Up Private Storage Outside the Web Root
1. Create the private storage folder outside `htdocs` at:
   `C:\xampp\storage_private\MemoryWall`
2. Inside `C:\xampp\storage_private\MemoryWall`, create the three required subdirectories:
   * `photos`
   * `temp`
   * `quarantine`
3. Optionally set `MEMORYWALL_PRIVATE_STORAGE_PATH` (see `.env.example`) to another absolute path outside the web root. Note that copying `.env.example` to `.env` does not automatically load environment variables into PHP unless your server/environment or application is configured to load them (no dotenv package is used).

### 5. Open the Project and Run Phase 3 Checks in the Browser
* Project entry point: `http://localhost/MemoryWall/`
* Database connection test: `http://localhost/MemoryWall/tests/db_connection_test.php`
* Security & helpers test: `http://localhost/MemoryWall/tests/security_helpers_test.php`
* Private storage foundation test: `http://localhost/MemoryWall/tests/storage_foundation_test.php`

> **Deployment Note:** Development test scripts under `/tests/` are for local verification only and must be disabled, removed, or protected before public deployment.

## Manual Testing
See `docs/MANUAL_TESTING.md` for step-by-step Phase 3 verification procedures and expected results.
