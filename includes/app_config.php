<?php
declare(strict_types=1);

/**
 * Loads application configuration and resolves the canonical base URL.
 *
 * @return array<string, mixed>
 */
function mw_get_app_config(): array
{
    static $config = null;
    if (is_array($config)) {
        return $config;
    }

    $baseCfg = require __DIR__ . '/../config/app.php';
    if (!is_array($baseCfg)) {
        throw new RuntimeException('Application configuration is invalid.');
    }

    $localPath = __DIR__ . '/../config/app.local.php';
    if (is_file($localPath)) {
        $localCfg = require $localPath;
        if (is_array($localCfg) && isset($localCfg['base_url']) && is_string($localCfg['base_url'])) {
            $baseCfg['configured_base_url'] = $localCfg['base_url'];
        }
    }

    $config = $baseCfg;
    return $config;
}

/**
 * Returns the validated canonical application base URL (e.g., "http://localhost/MemoryWall")
 * without relying on $_SERVER['HTTP_HOST'].
 */
function mw_get_canonical_base_url(): string
{
    $cfg = mw_get_app_config();
    $envVar = (string) ($cfg['env_base_url_var'] ?? 'MEMORYWALL_APP_BASE_URL');

    $rawUrl = null;
    $envVal = getenv($envVar);
    if (is_string($envVal) && trim($envVal) !== '') {
        $rawUrl = trim($envVal);
    } elseif (isset($_SERVER[$envVar]) && is_string($_SERVER[$envVar]) && trim($_SERVER[$envVar]) !== '') {
        $rawUrl = trim($_SERVER[$envVar]);
    } elseif (isset($cfg['configured_base_url']) && is_string($cfg['configured_base_url']) && trim($cfg['configured_base_url']) !== '') {
        $rawUrl = trim($cfg['configured_base_url']);
    } else {
        $rawUrl = (string) ($cfg['default_base_url'] ?? 'http://localhost/MemoryWall');
    }

    if ($rawUrl === '' || str_contains($rawUrl, "\0") || preg_match('/\s/', $rawUrl) === 1) {
        throw new RuntimeException('Canonical application base URL contains invalid characters.');
    }

    $parts = parse_url($rawUrl);
    if (!is_array($parts)) {
        throw new RuntimeException('Canonical application base URL could not be parsed.');
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        throw new RuntimeException('Canonical application base URL must use http or https and include a host.');
    }

    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        throw new RuntimeException('Canonical application base URL must not contain credentials, query strings, or fragments.');
    }

    $portPart = isset($parts['port']) ? (':' . (int) $parts['port']) : '';
    $pathPart = isset($parts['path']) ? ('/' . trim((string) $parts['path'], '/')) : '';
    if ($pathPart === '/') {
        $pathPart = '';
    }

    return $scheme . '://' . $host . $portPart . $pathPart;
}

/**
 * Builds the visitor QR entry URL for a raw 64-char hex QR token using the canonical base URL.
 */
function mw_build_visitor_qr_url(string $rawQrToken): string
{
    $normalizedToken = strtolower(trim($rawQrToken));
    if (preg_match('/^[0-9a-f]{64}$/', $normalizedToken) !== 1) {
        throw new InvalidArgumentException('Invalid raw QR access token format.');
    }

    $baseUrl = mw_get_canonical_base_url();
    return $baseUrl . '/visitor/dashboard.php?qr_token=' . rawurlencode($normalizedToken);
}

/**
 * Builds the live slideshow display URL for a raw 64-char hex slideshow token using the canonical base URL.
 */
function mw_build_slideshow_url(string $rawSlideshowToken): string
{
    $normalizedToken = strtolower(trim($rawSlideshowToken));
    if (preg_match('/^[0-9a-f]{64}$/', $normalizedToken) !== 1) {
        throw new InvalidArgumentException('Invalid raw slideshow access token format.');
    }

    $baseUrl = mw_get_canonical_base_url();
    return $baseUrl . '/slideshow/index.php?token=' . rawurlencode($normalizedToken);
}

/**
 * Strictly parses an optional UTC datetime input without silent PHP date normalization.
 * Accepts ISO-like `YYYY-MM-DDTHH:MM`, `YYYY-MM-DDTHH:MM:SS`, `YYYY-MM-DD HH:MM`, or `YYYY-MM-DD HH:MM:SS`
 * representing UTC timestamps.
 * Returns null when empty, or false when invalid.
 */
function mw_parse_strict_utc_datetime(string $raw): string|false|null
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return null;
    }

    $normalized = str_replace('T', ' ', $trimmed);
    $format = null;
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $normalized) === 1) {
        $format = 'Y-m-d H:i';
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $normalized) === 1) {
        $format = 'Y-m-d H:i:s';
    } else {
        return false;
    }

    $utc = new DateTimeZone('UTC');
    $dt = DateTimeImmutable::createFromFormat('!' . $format, $normalized, $utc);
    if (!($dt instanceof DateTimeImmutable)) {
        return false;
    }

    // Verify calendar/clock values were not adjusted or out-of-range
    if ($dt->format($format) !== $normalized) {
        return false;
    }

    return $dt->format('Y-m-d H:i:s.u');
}

/**
 * Formats a database UTC DATETIME(6) value for an HTML `datetime-local` input (UTC `YYYY-MM-DDTHH:MM`).
 */
function mw_format_utc_for_datetime_local(?string $dbUtcValue): string
{
    if (!is_string($dbUtcValue) || trim($dbUtcValue) === '') {
        return '';
    }

    $utc = new DateTimeZone('UTC');
    $trimmed = trim($dbUtcValue);
    foreach (['Y-m-d H:i:s.u', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $fmt) {
        $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $trimmed, $utc);
        if ($dt instanceof DateTimeImmutable && $dt->format($fmt) === $trimmed) {
            return $dt->format('Y-m-d\TH:i');
        }
    }

    return '';
}

/**
 * Formats a database UTC DATETIME(6) value for clear UTC display.
 */
function mw_format_utc_display(?string $dbUtcValue): string
{
    if (!is_string($dbUtcValue) || trim($dbUtcValue) === '') {
        return 'Not set';
    }

    $utc = new DateTimeZone('UTC');
    $trimmed = trim($dbUtcValue);
    foreach (['Y-m-d H:i:s.u', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $fmt) {
        $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $trimmed, $utc);
        if ($dt instanceof DateTimeImmutable && $dt->format($fmt) === $trimmed) {
            return $dt->format('Y-m-d H:i:s') . ' UTC';
        }
    }

    return 'Invalid UTC timestamp';
}

/**
 * Verifies inside an active transaction that an optional album exists and belongs to the given event_id.
 * Returns true when $albumId is null or when the album belongs to $eventId; false otherwise.
 */
function mw_validate_album_event_ownership(PDO $pdo, int $eventId, ?int $albumId): bool
{
    if ($albumId === null) {
        return true;
    }

    $stmt = $pdo->prepare(
        'SELECT id FROM albums WHERE id = :album_id AND event_id = :event_id LIMIT 1 FOR UPDATE'
    );
    $stmt->execute([
        ':album_id' => $albumId,
        ':event_id' => $eventId,
    ]);

    return $stmt->fetch() !== false;
}

/**
 * Safely deletes an album inside a database transaction:
 * 1. Locks and verifies the album exists and belongs to $eventId.
 * 2. Sets event_photo_associations.album_id = NULL for all associations in that event/album
 *    (satisfying ON DELETE RESTRICT without altering event_id or deleting associations/photos).
 * 3. Deletes the album row from `albums`.
 */
function mw_delete_album_safely(PDO $pdo, int $eventId, int $albumId): bool
{
    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        $lockAlbumStmt = $pdo->prepare(
            'SELECT id FROM albums WHERE id = :album_id AND event_id = :event_id LIMIT 1 FOR UPDATE'
        );
        $lockAlbumStmt->execute([
            ':album_id' => $albumId,
            ':event_id' => $eventId,
        ]);
        if ($lockAlbumStmt->fetch() === false) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return false;
        }

        $detachStmt = $pdo->prepare(
            'UPDATE event_photo_associations
             SET album_id = NULL
             WHERE event_id = :event_id
               AND album_id = :album_id'
        );
        $detachStmt->execute([
            ':event_id' => $eventId,
            ':album_id' => $albumId,
        ]);

        $delStmt = $pdo->prepare(
            'DELETE FROM albums WHERE id = :album_id AND event_id = :event_id LIMIT 1'
        );
        $delStmt->execute([
            ':album_id' => $albumId,
            ':event_id' => $eventId,
        ]);

        if ($startedTx) {
            $pdo->commit();
        }
        return $delStmt->rowCount() > 0;
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
