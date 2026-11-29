<?php
declare(strict_types=1);

require_once __DIR__ . '/app_config.php';

/**
 * Determines whether HTTP access to test scripts is permitted.
 * Fails closed by default: requires non-production environment, explicit local opt-in,
 * loopback client IP without proxy forwarding headers, and a loopback canonical base URL.
 *
 * @param array<string, mixed>|null $serverOverride
 */
function mw_is_web_test_access_allowed(?array $serverOverride = null, ?string $baseUrlOverride = null): bool
{
    $srv = $serverOverride ?? $_SERVER;

    foreach (['MEMORYWALL_APP_ENV', 'APP_ENV'] as $envKey) {
        $envVal = $srv[$envKey] ?? getenv($envKey);
        if (is_string($envVal) && in_array(strtolower(trim($envVal)), ['production', 'prod', 'staging'], true)) {
            return false;
        }
    }

    $optInEnv = $srv['MEMORYWALL_ENABLE_WEB_TESTS'] ?? getenv('MEMORYWALL_ENABLE_WEB_TESTS');
    $optInFlag = is_string($optInEnv) && trim($optInEnv) === '1';

    if (!$optInFlag) {
        $localPath = __DIR__ . '/../config/app.local.php';
        if ($serverOverride === null && is_file($localPath)) {
            $localCfg = require $localPath;
            $optInFlag = is_array($localCfg) && !empty($localCfg['enable_web_tests']) && $localCfg['enable_web_tests'] === true;
        }
    }

    if (!$optInFlag) {
        return false;
    }

    $proxyHeaders = [
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_FORWARDED_HOST',
        'HTTP_FORWARDED',
        'HTTP_CF_CONNECTING_IP',
        'HTTP_CLIENT_IP',
    ];
    foreach ($proxyHeaders as $hdr) {
        if (!empty($srv[$hdr])) {
            return false;
        }
    }

    $remoteAddr = is_string($srv['REMOTE_ADDR'] ?? null) ? trim($srv['REMOTE_ADDR']) : '';
    if (!in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
        return false;
    }

    try {
        $baseUrl = $baseUrlOverride ?? mw_get_canonical_base_url();
        $host = strtolower((string) (parse_url($baseUrl, PHP_URL_HOST) ?? ''));
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Blocks HTTP access to test scripts in production and unconfigured environments.
 * CLI execution (`php tests/...`) is always permitted.
 */
function mw_require_test_environment(): void
{
    if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        return;
    }

    if (mw_is_web_test_access_allowed()) {
        return;
    }

    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    echo "Forbidden: Test scripts are disabled in this environment.\n";
    exit;
}
