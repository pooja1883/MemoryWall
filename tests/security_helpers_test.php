<?php
declare(strict_types=1);

/**
 * Local verification script for shared session, CSRF, validation, and escaping helpers.
 * Run via browser (http://localhost/MemoryWall/tests/security_helpers_test.php)
 * or CLI (php tests/security_helpers_test.php).
 */

require_once __DIR__ . '/../includes/test_guard.php';
mw_require_test_environment();
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');

$failures = [];

function mw_assert_true(bool $condition, string $label, array &$failures): void
{
    if (!$condition) {
        $failures[] = $label;
    }
}

// 1. Escaping test
$escaped = mw_escape('<script>alert("xss")</script> & \'quotes\'');
mw_assert_true(
    strpos($escaped, '<script>') === false && strpos($escaped, '&amp;') !== false,
    'HTML escaping neutralizes tags and special characters',
    $failures
);

// 2. Display name validation test (2-40 chars, normal name with spaces/punctuation)
mw_assert_true(mw_is_valid_display_name("Aarav Sharma"), 'Valid display name accepted', $failures);
mw_assert_true(mw_is_valid_display_name("O'Connor-Smith Jr."), 'Display name with punctuation accepted', $failures);
mw_assert_true(!mw_is_valid_display_name("A"), 'Single-character display name rejected', $failures);
mw_assert_true(!mw_is_valid_display_name("<img src=x>"), 'HTML markup in display name rejected', $failures);

// 3. Username & positive int & event status checks
mw_assert_true(mw_is_valid_username("visitor_01"), 'Valid username accepted', $failures);
mw_assert_true(!mw_is_valid_username("bad user!"), 'Invalid username rejected', $failures);
mw_assert_true(mw_parse_positive_int("42") === 42, 'Positive integer parsed', $failures);
mw_assert_true(mw_parse_positive_int("0") === null, 'Zero rejected as positive int', $failures);
mw_assert_true(mw_is_valid_event_status("active"), 'Approved event status accepted', $failures);
mw_assert_true(!mw_is_valid_event_status("archived"), 'Unapproved event status rejected', $failures);

// 4. CSRF token generation & verification
$token = mw_get_csrf_token();
$inputHtml = mw_csrf_input();
mw_assert_true(strlen($token) === 64, 'CSRF token is 64-char hex', $failures);
mw_assert_true(mw_verify_csrf_token($token), 'Valid CSRF token passes verification', $failures);
mw_assert_true(!mw_verify_csrf_token('invalid_token_value'), 'Invalid CSRF token fails verification', $failures);
mw_assert_true(strpos($inputHtml, 'name="csrf_token"') !== false, 'CSRF hidden input rendered', $failures);

// 5. Token generation & SHA-256 helper
$rawToken = mw_generate_random_token();
$hashedToken = mw_sha256_hex($rawToken);
mw_assert_true(strlen($rawToken) === 64 && strlen($hashedToken) === 64, 'Random token and SHA-256 hash lengths are 64 hex chars', $failures);

if (empty($failures)) {
    echo "MemoryWall Security & Helpers Test: PASSED
";
    echo "Session Status : " . (session_status() === PHP_SESSION_ACTIVE ? 'ACTIVE' : 'INACTIVE') . "
";
    echo "Default TZ     : " . date_default_timezone_get() . "
";
    echo "All helper assertions succeeded.
";
} else {
    http_response_code(500);
    echo "MemoryWall Security & Helpers Test: FAILED
";
    foreach ($failures as $fail) {
        echo " - " . $fail . "
";
    }
}
