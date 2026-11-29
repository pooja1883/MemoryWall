<?php
declare(strict_types=1);

/**
 * Loads local database configuration without hardcoding credentials in application code.
 *
 * @return array<string, mixed>
 */
function mw_get_db_config(): array
{
    $localConfigPath = __DIR__ . '/db.local.php';

    if (!is_file($localConfigPath)) {
        error_log('[MemoryWall DB] Missing local configuration file: config/db.local.php');
        throw new RuntimeException('Database configuration is unavailable.');
    }

    $config = require $localConfigPath;

    if (!is_array($config)) {
        error_log('[MemoryWall DB] Invalid configuration format in config/db.local.php');
        throw new RuntimeException('Database configuration is invalid.');
    }

    $requiredKeys = ['host', 'port', 'dbname', 'username', 'password', 'charset'];
    foreach ($requiredKeys as $key) {
        if (!array_key_exists($key, $config)) {
            error_log('[MemoryWall DB] Missing required configuration key: ' . $key);
            throw new RuntimeException('Database configuration is incomplete.');
        }
    }

    return $config;
}

/**
 * Returns a shared PDO instance configured for MemoryWall:
 * - Exception error mode
 * - Native prepared statements (emulated prepares disabled)
 * - utf8mb4 charset
 * - UTC (+00:00) session timezone
 */
function mw_get_pdo(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = mw_get_db_config();

    $host = (string) $config['host'];
    $port = (int) $config['port'];
    $dbname = (string) $config['dbname'];
    $username = (string) $config['username'];
    $password = (string) $config['password'];
    $charset = (string) $config['charset'];

    if ($charset !== 'utf8mb4') {
        error_log('[MemoryWall DB] Unsupported charset configured; utf8mb4 is required.');
        throw new RuntimeException('Database configuration is invalid.');
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $host,
        $port,
        $dbname,
        $charset
    );

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    try {
        $pdo = new PDO($dsn, $username, $password, $options);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("SET time_zone = '+00:00'");
    } catch (PDOException $e) {
        // Log a safe diagnostic category server-side without credentials or raw DSN details.
        error_log('[MemoryWall DB] Connection failed (SQLSTATE: ' . (string) $e->getCode() . ')');
        throw new RuntimeException('Unable to connect to the database.');
    }

    return $pdo;
}
