<?php
declare(strict_types=1);

/**
 * Common application bootstrap for MemoryWall.
 * Loads helpers, session configuration, security helpers, private storage helpers,
 * and PDO database access in a consistent order.
 */

// Safe default runtime error handling (do not leak raw errors in browser)
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

if (date_default_timezone_get() !== 'UTC') {
    date_default_timezone_set('UTC');
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/app_config.php';
require_once __DIR__ . '/token_crypto.php';
require_once __DIR__ . '/../config/database.php';

mw_start_session();
