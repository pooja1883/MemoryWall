# MemoryWall — Production Deployment Guide (Linux VPS + Apache + PHP 8.2 + MySQL + HTTPS)

This guide covers deploying **MemoryWall** onto an Ubuntu/Debian Linux VPS using Apache 2.4, PHP 8.2+, MySQL 8 / MariaDB 10+, and Let's Encrypt HTTPS while keeping database credentials, encryption keys, and uploaded photos strictly outside the public web root.

---

## 1. Install Required Server Packages

```bash
sudo apt update
sudo apt install -y apache2 mariadb-server composer unzip \
  php8.2 libapache2-mod-php8.2 php8.2-mysql php8.2-mbstring \
  php8.2-xml php8.2-curl php8.2-zip php8.2-fileinfo \
  certbot python3-certbot-apache
```

*(Note: verify `php -m` includes `pdo_mysql`, `openssl`, `fileinfo`, `mbstring`, `json`, `ctype`.)*

---

## 2. Deploy Application Files & Dependencies

```bash
cd /var/www
sudo git clone https://github.com/ChiragPatelK/temp1.git MemoryWall
cd /var/www/MemoryWall
sudo composer install --no-dev --optimize-autoloader
sudo chown -R root:www-data /var/www/MemoryWall
sudo find /var/www/MemoryWall -type d -exec chmod 750 {} \;
sudo find /var/www/MemoryWall -type f -exec chmod 640 {} \;
```

---

## 3. Configure Private Storage Outside the Web Root

MemoryWall defaults on Linux to `/var/lib/storage_private/MemoryWall` (outside `/var/www/MemoryWall`):

```bash
sudo mkdir -p /var/lib/storage_private/MemoryWall/{photos,temp,quarantine,keys}
sudo chown -R www-data:www-data /var/lib/storage_private/MemoryWall
sudo chmod 750 /var/lib/storage_private/MemoryWall
sudo chmod 750 /var/lib/storage_private/MemoryWall/{photos,temp,quarantine,keys}
```

Generate a 64-character hex encryption key for `MEMORYWALL_TOKEN_ENCRYPTION_KEY` directly on the server (do not paste into chat or commit to Git):

```bash
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

---

## 4. Database Creation & Schema Import

Log into MySQL as root on the VPS and create the database and a dedicated least-privilege application account (replace `'CHANGE_STRONG_PASSWORD'` directly inside the MySQL prompt):

```sql
CREATE DATABASE IF NOT EXISTS memorywall_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE USER IF NOT EXISTS 'memorywall_app'@'127.0.0.1'
  IDENTIFIED BY 'CHANGE_STRONG_PASSWORD';

GRANT SELECT, INSERT, UPDATE, DELETE ON memorywall_db.* TO 'memorywall_app'@'127.0.0.1';
FLUSH PRIVILEGES;
```

Import the approved schema and verify all 11 core tables exist:

```bash
sudo mysql memorywall_db < /var/www/MemoryWall/database/schema.sql
sudo mysql -e "USE memorywall_db; SHOW TABLES;"
```

Create `/var/www/MemoryWall/config/db.local.php` from `config/db.example.php` directly on the server:

```bash
sudo cp /var/www/MemoryWall/config/db.example.php /var/www/MemoryWall/config/db.local.php
sudo nano /var/www/MemoryWall/config/db.local.php
sudo chown root:www-data /var/www/MemoryWall/config/db.local.php
sudo chmod 640 /var/www/MemoryWall/config/db.local.php
```

---

## 5. Configure Apache VirtualHost, Production Environment & HTTPS

1. Enable required Apache modules:
   ```bash
   sudo a2enmod rewrite headers ssl
   ```
2. Copy [`deploy/apache-memorywall.conf.example`](../deploy/apache-memorywall.conf.example) to `/etc/apache2/sites-available/memorywall.conf`, set your real domain, set the generated `MEMORYWALL_TOKEN_ENCRYPTION_KEY`, and verify `MEMORYWALL_APP_ENV production` and `MEMORYWALL_ENABLE_WEB_TESTS 0`.
3. Enable the site and obtain a TLS certificate via Certbot:
   ```bash
   sudo a2ensite memorywall.conf
   sudo a2dissite 000-default.conf
   sudo apache2ctl configtest
   sudo systemctl reload apache2
   sudo certbot --apache -d YOUR_DOMAIN
   ```
4. If using PHP-FPM instead of `mod_php`, mirror `display_errors = Off`, `log_errors = On`, `upload_max_filesize = 16M`, and `post_max_size = 48M` in `/etc/php/8.2/fpm/conf.d/99-memorywall.ini`.

---

## 6. Provision Administrator Account

Create the initial admin account interactively via SSH CLI:

```bash
cd /var/www/MemoryWall
sudo -u www-data php bin/provision_admin.php admin
```

---

## 7. Production Verification Steps (Run After Server Setup)

Run non-destructive CLI diagnostics on the VPS (ensure env vars are exported in shell if only set inside Apache VirtualHost):

```bash
php tests/db_connection_test.php
php tests/storage_foundation_test.php
php tests/security_helpers_test.php
```

Verify over `https://YOUR_DOMAIN` from an external browser / `curl -I`:
1. HTTP (`http://YOUR_DOMAIN`) redirects `301` to `https://YOUR_DOMAIN/`.
2. Protected endpoints return **HTTP `403 Forbidden`**:
   - `/tests/db_connection_test.php`
   - `/config/db.local.php`
   - `/includes/bootstrap.php`
   - `/database/schema.sql`
   - `/bin/provision_admin.php`
   - `/.env.example`
   - `/composer.json`
3. Inspect `Set-Cookie` on login to confirm `HttpOnly; SameSite=Lax; Secure`.
4. Complete live E2E smoke test: Visitor register/login, Admin login, Event create (`active`) + saved QR reload check, QR link access + upload + consent check, photo reuse with fresh Event B consent, Admin moderation/deletion approval, and live `16:9` slideshow polling (`poll.php` + `media.php`).
