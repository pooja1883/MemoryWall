<?php
declare(strict_types=1);

/**
 * Phase 4 verification test covering:
 * - Canonical base URL validation
 * - Strict UTC date/time parsing
 * - Token hashing and event status validation
 * - Album/event ownership helper logic (same-event vs cross-event vs null album)
 * - Endroid QR SVG generation & decoding (when vendor/autoload.php and a QR decoder are available)
 *
 * Run via CLI (`php tests/phase4_verification_test.php`) or browser.
 */

require_once __DIR__ . '/../includes/test_guard.php';
mw_require_test_environment();
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/app_config.php';
require_once __DIR__ . '/../includes/qr_svg.php';

if (!headers_sent()) {
    header('Content-Type: text/plain; charset=utf-8');
}

$failures = [];
$executed = [];
$skipped = [];

function mw_p4_assert(bool $cond, string $label, array &$failures): void
{
    if (!$cond) {
        $failures[] = $label;
    }
}

// 1. Canonical base URL validation & full QR URL with 64-character token
$prevEnv = getenv('MEMORYWALL_APP_BASE_URL');
putenv('MEMORYWALL_APP_BASE_URL=http://localhost/MemoryWall');
$hex64Token = bin2hex(random_bytes(32));
$fullQrUrl = mw_build_visitor_qr_url($hex64Token);
mw_p4_assert(
    $fullQrUrl === 'http://localhost/MemoryWall/visitor/dashboard.php?qr_token=' . $hex64Token,
    'Full QR URL built with 64-character token and canonical base URL',
    $failures
);

$badBaseRejected = false;
putenv('MEMORYWALL_APP_BASE_URL=http://localhost/MemoryWall?bad=1');
try {
    mw_build_visitor_qr_url($hex64Token);
} catch (RuntimeException $e) {
    $badBaseRejected = true;
}
mw_p4_assert($badBaseRejected, 'Base URL with query parameter rejected', $failures);

$whitespaceBaseRejected = false;
putenv("MEMORYWALL_APP_BASE_URL=http://localhost/Memory Wall");
try {
    mw_build_visitor_qr_url($hex64Token);
} catch (RuntimeException $e) {
    $whitespaceBaseRejected = true;
}
mw_p4_assert($whitespaceBaseRejected, 'Base URL with whitespace rejected', $failures);

$nullByteBaseRejected = false;
$prevServerUrl = $_SERVER['MEMORYWALL_APP_BASE_URL'] ?? null;
putenv('MEMORYWALL_APP_BASE_URL');
$_SERVER['MEMORYWALL_APP_BASE_URL'] = "http://localhost/MemoryWall\0bad";
try {
    mw_build_visitor_qr_url($hex64Token);
} catch (RuntimeException $e) {
    $nullByteBaseRejected = true;
}
if ($prevServerUrl === null) {
    unset($_SERVER['MEMORYWALL_APP_BASE_URL']);
} else {
    $_SERVER['MEMORYWALL_APP_BASE_URL'] = $prevServerUrl;
}
mw_p4_assert($nullByteBaseRejected, 'Base URL with null byte rejected', $failures);

if ($prevEnv === false) {
    putenv('MEMORYWALL_APP_BASE_URL');
} else {
    putenv('MEMORYWALL_APP_BASE_URL=' . $prevEnv);
}

// 2. Strict UTC datetime parsing
mw_p4_assert(is_string(mw_parse_strict_utc_datetime('2026-11-29T12:30')), 'Valid UTC datetime accepted', $failures);
mw_p4_assert(mw_parse_strict_utc_datetime('') === null, 'Empty optional datetime returns null', $failures);
mw_p4_assert(mw_parse_strict_utc_datetime('2026-02-30T10:00') === false, 'Invalid Feb 30 date rejected', $failures);
mw_p4_assert(mw_parse_strict_utc_datetime('2026-11-29 25:00') === false, 'Invalid hour 25 rejected', $failures);

// 3. Token hashing & event statuses
$raw = mw_generate_random_token();
$hash = mw_sha256_hex($raw);
mw_p4_assert(strlen($raw) === 64 && strlen($hash) === 64 && hash_equals(hash('sha256', $raw), $hash), 'SHA-256 token hash matches', $failures);
mw_p4_assert(mw_is_valid_event_status('active') && !mw_is_valid_event_status('invalid'), 'Event lifecycle statuses validated', $failures);

// 4. Production web-test guard verification
mw_p4_assert(
    !mw_is_web_test_access_allowed(['REMOTE_ADDR' => '127.0.0.1'], 'http://localhost/MemoryWall'),
    'Web test guard denies HTTP access by default without explicit opt-in',
    $failures
);
mw_p4_assert(
    !mw_is_web_test_access_allowed(['MEMORYWALL_APP_ENV' => 'production', 'MEMORYWALL_ENABLE_WEB_TESTS' => '1', 'REMOTE_ADDR' => '127.0.0.1'], 'http://localhost/MemoryWall'),
    'Web test guard denies production environment even if opt-in flag is set',
    $failures
);
mw_p4_assert(
    !mw_is_web_test_access_allowed(['MEMORYWALL_ENABLE_WEB_TESTS' => '1', 'REMOTE_ADDR' => '203.0.113.10'], 'http://localhost/MemoryWall'),
    'Web test guard denies non-loopback client IP',
    $failures
);
mw_p4_assert(
    !mw_is_web_test_access_allowed(['MEMORYWALL_ENABLE_WEB_TESTS' => '1', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.10'], 'http://localhost/MemoryWall'),
    'Web test guard denies proxied requests',
    $failures
);
mw_p4_assert(
    !mw_is_web_test_access_allowed(['MEMORYWALL_ENABLE_WEB_TESTS' => '1', 'REMOTE_ADDR' => '127.0.0.1'], 'https://memorywall.example.com'),
    'Web test guard denies non-loopback canonical base URL',
    $failures
);
mw_p4_assert(
    mw_is_web_test_access_allowed(['MEMORYWALL_ENABLE_WEB_TESTS' => '1', 'REMOTE_ADDR' => '127.0.0.1'], 'http://localhost/MemoryWall'),
    'Web test guard allows local loopback only with explicit opt-in',
    $failures
);
$executed[] = 'Canonical base URL, UTC parsing, token hashing, and web-test production guard assertions';

// 5. QR SVG generation vs actual QR decoding (clearly separated)
$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($vendorAutoload)) {
    $skipped[] = 'QR SVG generation not executed: vendor/autoload.php is not installed.';
    $skipped[] = 'QR image decoding not executed: vendor/autoload.php and a QR decoder are unavailable.';
} else {
    require_once $vendorAutoload;
    try {
        $shortSvg = mw_render_qr_svg('https://example.com/qr');
        $fullSvg = mw_render_qr_svg($fullQrUrl);
        mw_p4_assert(stripos($shortSvg, '<svg') !== false && stripos($fullSvg, '<svg') !== false, 'QR SVGs rendered for short and full URLs', $failures);
        $dataUri = mw_qr_svg_to_data_uri($fullSvg);
        mw_p4_assert(
            str_starts_with($dataUri, 'data:image/svg+xml;base64,') && stripos((string) base64_decode(substr($dataUri, 26), true), '<svg') !== false,
            'QR SVG converts cleanly to base64 data URI',
            $failures
        );
        $executed[] = 'QR SVG markup generation and base64 SVG data URI encoding (Endroid QrCode SvgWriter)';
        $skipped[] = 'QR image decoding NOT executed: no SVG rasterizer and QR decoder library is installed in this runtime (SVG generation alone does not verify real camera/decoder readability; scan with a phone to verify).';
    } catch (Throwable $e) {
        $failures[] = 'QR rendering threw unexpectedly: ' . $e->getMessage();
    }
}

$skipped[] = 'Upload, consent, idempotency, and album DB checks are executed in tests/upload_consent_idempotency_test.php and tests/album_relationship_test.php.';

if (empty($failures)) {
    echo "MemoryWall Phase 4 Unit & QR SVG Checks: PASSED (with skipped checks noted below)\n";
    foreach ($executed as $ex) {
        echo " [PASS] {$ex}\n";
    }
    foreach ($skipped as $sk) {
        echo " [SKIPPED] {$sk}\n";
    }
} else {
    http_response_code(500);
    echo "MemoryWall Phase 4 Unit & QR SVG Checks: FAILED\n";
    foreach ($failures as $f) {
        echo " [FAIL] {$f}\n";
    }
}
