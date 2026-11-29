<?php
declare(strict_types=1);

/**
 * Local database connection verification script for Phase 3.
 * Run via browser (http://localhost/MemoryWall/tests/db_connection_test.php)
 * or CLI (php tests/db_connection_test.php).
 */

require_once __DIR__ . '/../includes/test_guard.php';
mw_require_test_environment();
require_once __DIR__ . '/../config/database.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = mw_get_pdo();

    $stmt = $pdo->query("SELECT DATABASE() AS db_name, @@session.time_zone AS session_tz, @@character_set_connection AS conn_charset");
    $info = $stmt->fetch();

    $tablesStmt = $pdo->query("SHOW TABLES");
    $tables = $tablesStmt->fetchAll(PDO::FETCH_COLUMN);

    echo "MemoryWall Database Connection Test: PASSED
";
    echo "Connected Database : " . ($info['db_name'] ?? 'unknown') . "
";
    echo "Session Timezone   : " . ($info['session_tz'] ?? 'unknown') . "
";
    echo "Connection Charset : " . ($info['conn_charset'] ?? 'unknown') . "
";
    echo "Tables Found (" . count($tables) . ")  : " . implode(', ', $tables) . "
";
} catch (Throwable $e) {
    http_response_code(500);
    echo "MemoryWall Database Connection Test: FAILED
";
    echo "Message: " . $e->getMessage() . "
";
    echo "Check that MySQL is running in XAMPP and config/db.local.php is configured.
";
}
