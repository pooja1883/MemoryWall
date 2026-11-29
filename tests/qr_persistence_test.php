<?php
declare(strict_types=1);

/**
 * Verification test for persistent recoverable event QR links and QR codes:
 * - AES-256-GCM token encryption/decryption and tamper/key-mismatch rejection
 * - Event creation stores hashed + encrypted token (never plain text)
 * - Leaving page, logging out, logging back in, and reopening edit_event.php shows the exact same link & QR
 * - Opening admin/events.php and admin/edit_event.php never regenerates tokens automatically
 * - Editing event details preserves the existing link & QR
 * - Legacy events without qr_token_encrypted keep working without silent regeneration
 * - Explicit regeneration replaces & persists the new link/QR and invalidates the old token
 *
 * Run via CLI: php tests/qr_persistence_test.php
 */

require_once __DIR__ . '/../includes/test_guard.php';
mw_require_test_environment();
require_once __DIR__ . '/../includes/bootstrap.php';

if (!headers_sent()) {
    header('Content-Type: text/plain; charset=utf-8');
}

$failures = [];
$executed = [];
$skipped = [];

function mw_qrp_assert(bool $cond, string $label, array &$failures): void
{
    if (!$cond) {
        $failures[] = $label;
    }
}

// =========================================================================
// Part 1: Unit tests for AES-256-GCM token encryption helper
// =========================================================================
try {
    $testKey = bin2hex(random_bytes(32));
    $wrongKey = bin2hex(random_bytes(32));
    $rawTok = mw_generate_random_token();
    $tokHash = mw_sha256_hex($rawTok);

    $enc = mw_encrypt_event_token($rawTok, $tokHash, $testKey);
    mw_qrp_assert(str_starts_with($enc, 'v1:') && !str_contains($enc, $rawTok), 'Encrypted payload uses v1 format and never stores raw token as plain text', $failures);

    $dec = mw_decrypt_event_token($enc, $tokHash, $testKey);
    mw_qrp_assert(hash_equals($rawTok, $dec), 'Decryption recovers exact original 64-char hex token', $failures);

    $wrongKeyRejected = false;
    try {
        mw_decrypt_event_token($enc, $tokHash, $wrongKey);
    } catch (RuntimeException $e) {
        $wrongKeyRejected = true;
    }
    mw_qrp_assert($wrongKeyRejected, 'Decryption rejects wrong encryption key', $failures);

    $wrongHashRejected = false;
    try {
        mw_decrypt_event_token($enc, mw_sha256_hex(mw_generate_random_token()), $testKey);
    } catch (RuntimeException $e) {
        $wrongHashRejected = true;
    }
    mw_qrp_assert($wrongHashRejected, 'Decryption rejects mismatched AAD / qr_token_hash', $failures);

    $tampered = substr($enc, 0, -4) . 'AAAA';
    $tamperRejected = false;
    try {
        mw_decrypt_event_token($tampered, $tokHash, $testKey);
    } catch (RuntimeException $e) {
        $tamperRejected = true;
    }
    mw_qrp_assert($tamperRejected, 'Decryption rejects tampered ciphertext', $failures);

    // Ensure configured/private key file resolves to valid 32-byte key outside DB and repo
    $resolvedKey = mw_get_token_encryption_key();
    mw_qrp_assert(strlen($resolvedKey) === 32, 'Configured or private-storage encryption key resolves to 32 bytes', $failures);

    $executed[] = 'AES-256-GCM token encryption, tamper detection, AAD binding, and key resolution unit checks';
} catch (Throwable $e) {
    $failures[] = 'Token crypto unit test failed: ' . $e->getMessage();
}

// =========================================================================
// Part 2: Live HTTP + MySQL persistence & legacy-event compatibility tests
// =========================================================================
try {
    $pdo = mw_get_pdo();
} catch (Throwable $e) {
    $pdo = null;
}

$httpAvailable = $pdo instanceof PDO && function_exists('curl_init');
$baseUrl = null;
if ($httpAvailable) {
    try {
        $baseUrl = mw_get_canonical_base_url();
        $ch = curl_init($baseUrl . '/index.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
        $probe = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($probe === false || $code < 200 || $code >= 500) {
            $httpAvailable = false;
        }
    } catch (Throwable $e) {
        $httpAvailable = false;
    }
}

if (!$httpAvailable || $baseUrl === null || !($pdo instanceof PDO)) {
    $skipped[] = 'Live HTTP/DB QR persistence checks skipped: local MySQL or Apache server not reachable.';
} else {
    $hs = bin2hex(random_bytes(5));
    $admUser = 'qrp_adm_' . $hs;
    $visUser = 'qrp_vis_' . $hs;
    $pass = 'QrpTestPass123!';
    $admId = null;
    $visId = null;
    $newEventId = null;
    $legacyEventId = null;

    $cAdm1 = tempnam(sys_get_temp_dir(), 'qrp_a1_');
    $cAdm2 = tempnam(sys_get_temp_dir(), 'qrp_a2_');
    $cVis = tempnam(sys_get_temp_dir(), 'qrp_v_');

    $httpReq = static function (string $url, string $cookie, array|string|null $post = null): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR => $cookie,
            CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_TIMEOUT => 10,
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false) {
            throw new RuntimeException('HTTP request failed: ' . $url);
        }
        return ['code' => $code, 'body' => $body];
    };

    $csrfOf = static function (string $html): string {
        if (preg_match('/name="csrf_token"\s+value="([0-9a-f]{64})"/i', $html, $m) !== 1) {
            throw new RuntimeException('CSRF token missing in response.');
        }
        return $m[1];
    };

    $existingBefore = $pdo->query('SELECT id, title, status, qr_token_hash, qr_token_encrypted FROM events ORDER BY id ASC')->fetchAll();

    try {
        $pdo->prepare('INSERT INTO admins (username, password_hash) VALUES (:u, :p)')
            ->execute([':u' => $admUser, ':p' => password_hash($pass, PASSWORD_DEFAULT)]);
        $admId = (int) $pdo->lastInsertId();

        $pdo->prepare('INSERT INTO visitors (username, display_name, password_hash) VALUES (:u, :d, :p)')
            ->execute([':u' => $visUser, ':d' => 'QR Persist Visitor', ':p' => password_hash($pass, PASSWORD_DEFAULT)]);
        $visId = (int) $pdo->lastInsertId();

        // Admin Session 1: Create event
        $l1 = $httpReq($baseUrl . '/admin/login.php', $cAdm1);
        $httpReq($baseUrl . '/admin/login.php', $cAdm1, http_build_query([
            'csrf_token' => $csrfOf($l1['body']),
            'username' => $admUser,
            'password' => $pass,
        ]));

        $cGet = $httpReq($baseUrl . '/admin/create_event.php', $cAdm1);
        $title = 'QR Persist Event ' . $hs;
        $cPost = $httpReq($baseUrl . '/admin/create_event.php', $cAdm1, http_build_query([
            'csrf_token' => $csrfOf($cGet['body']),
            'title' => $title,
            'status' => 'active',
            'starts_at' => '',
            'ends_at' => '',
        ]));

        $linkPat = '#' . preg_quote($baseUrl, '#') . '/visitor/dashboard\.php\?qr_token=([0-9a-f]{64})#';
        mw_qrp_assert(preg_match($linkPat, $cPost['body'], $lm1) === 1, 'Creation page displays visitor access link', $failures);
        $link1 = $lm1[0] ?? '';
        $tok1 = $lm1[1] ?? '';

        mw_qrp_assert(preg_match('#src="data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)"#', $cPost['body'], $qm1) === 1, 'Creation page displays QR code image', $failures);
        $qrB64_1 = $qm1[1] ?? '';

        $evStmt = $pdo->prepare('SELECT id, qr_token_hash, qr_token_encrypted FROM events WHERE title = :t LIMIT 1');
        $evStmt->execute([':t' => $title]);
        $evRow = $evStmt->fetch();
        mw_qrp_assert(is_array($evRow), 'Created event persisted in MySQL', $failures);
        $newEventId = (int) ($evRow['id'] ?? 0);
        mw_qrp_assert(
            !empty($evRow['qr_token_encrypted']) && !str_contains((string) $evRow['qr_token_encrypted'], $tok1),
            'Database stores encrypted QR token (not raw plain text)',
            $failures
        );

        // Log out Admin Session 1, log into fresh Admin Session 2 (simulating logout/restart)
        $evListForLogout = $httpReq($baseUrl . '/admin/events.php', $cAdm1);
        $httpReq($baseUrl . '/admin/logout.php', $cAdm1, http_build_query([
            'csrf_token' => $csrfOf($evListForLogout['body']),
        ]));

        $l2 = $httpReq($baseUrl . '/admin/login.php', $cAdm2);
        $httpReq($baseUrl . '/admin/login.php', $cAdm2, http_build_query([
            'csrf_token' => $csrfOf($l2['body']),
            'username' => $admUser,
            'password' => $pass,
        ]));

        // Reopen admin/events.php and verify View Link & QR link + zero silent regeneration
        $eventsPage = $httpReq($baseUrl . '/admin/events.php', $cAdm2);
        mw_qrp_assert(str_contains($eventsPage['body'], 'edit_event.php?id=' . $newEventId . '#visitor-qr'), 'Events page provides View Link & QR link', $failures);

        // Reopen admin/edit_event.php twice and verify identical original link and QR code
        $reopen1 = $httpReq($baseUrl . '/admin/edit_event.php?id=' . $newEventId, $cAdm2);
        mw_qrp_assert(preg_match($linkPat, $reopen1['body'], $lmRe1) === 1 && $lmRe1[0] === $link1, 'Reopening event after logout shows exact same original visitor link', $failures);
        mw_qrp_assert(preg_match('#src="data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)"#', $reopen1['body'], $qmRe1) === 1 && $qmRe1[1] === $qrB64_1, 'Reopening event after logout shows exact same original QR image', $failures);

        $reopen2 = $httpReq($baseUrl . '/admin/edit_event.php?id=' . $newEventId, $cAdm2);
        mw_qrp_assert(preg_match($linkPat, $reopen2['body'], $lmRe2) === 1 && $lmRe2[0] === $link1, 'Second reopen preserves exact same visitor link without regeneration', $failures);

        // Save event title change -> link & QR remain unchanged
        $updatedTitle = 'QR Persist Updated ' . $hs;
        $saveDetails = $httpReq($baseUrl . '/admin/edit_event.php?id=' . $newEventId, $cAdm2, http_build_query([
            'csrf_token' => $csrfOf($reopen2['body']),
            'event_id' => $newEventId,
            'title' => $updatedTitle,
            'status' => 'active',
            'starts_at' => '',
            'ends_at' => '',
        ]));
        mw_qrp_assert(
            str_contains($saveDetails['body'], 'Event details updated')
            && preg_match($linkPat, $saveDetails['body'], $lmSave) === 1 && $lmSave[0] === $link1,
            'Updating event details preserves original visitor link & QR',
            $failures
        );

        // Visitor verifies original link works
        $vlGet = $httpReq($baseUrl . '/visitor/login.php', $cVis);
        $httpReq($baseUrl . '/visitor/login.php', $cVis, http_build_query([
            'csrf_token' => $csrfOf($vlGet['body']),
            'username' => $visUser,
            'password' => $pass,
        ]));
        $visVerify1 = $httpReq($link1, $cVis);
        mw_qrp_assert(str_contains($visVerify1['body'], 'Event Verified:') && str_contains($visVerify1['body'], $updatedTitle), 'Original persisted visitor link authenticates visitor into event', $failures);

        // Legacy event compatibility (qr_token_encrypted IS NULL): reopening does NOT silently regenerate, old token keeps working
        $legacyTok = mw_generate_random_token();
        $legacyHash = mw_sha256_hex($legacyTok);
        $pdo->prepare("INSERT INTO events (title, status, qr_token_hash, qr_token_encrypted, slideshow_token_hash) VALUES (:t, 'active', :qh, NULL, :sh)")
            ->execute([':t' => 'QR Legacy Event ' . $hs, ':qh' => $legacyHash, ':sh' => mw_sha256_hex(mw_generate_random_token())]);
        $legacyEventId = (int) $pdo->lastInsertId();

        $legacyOpen = $httpReq($baseUrl . '/admin/edit_event.php?id=' . $legacyEventId, $cAdm2);
        mw_qrp_assert(str_contains($legacyOpen['body'], 'existing QR code and visitor link continue to work'), 'Legacy event without encrypted token shows non-destructive legacy notice', $failures);
        $legacyHashAfterOpen = $pdo->query("SELECT qr_token_hash FROM events WHERE id = {$legacyEventId}")->fetchColumn();
        mw_qrp_assert($legacyHashAfterOpen === $legacyHash, 'Opening legacy event does NOT silently overwrite qr_token_hash', $failures);

        $visLegacy = $httpReq($baseUrl . '/visitor/dashboard.php?qr_token=' . $legacyTok, $cVis);
        mw_qrp_assert(str_contains($visLegacy['body'], 'Event Verified:'), 'Legacy event original QR token continues working', $failures);

        // Explicit regeneration on edit_event.php replaces & persists new link/QR and invalidates old token
        $regenEdit = $httpReq($baseUrl . '/admin/edit_event.php?id=' . $newEventId, $cAdm2, http_build_query([
            'csrf_token' => $csrfOf($saveDetails['body']),
            'event_id' => $newEventId,
            'action' => 'regenerate_qr_token',
        ]));
        mw_qrp_assert(preg_match($linkPat, $regenEdit['body'], $lm2) === 1 && $lm2[0] !== $link1, 'Explicit regeneration on edit_event.php issues a new visitor link', $failures);
        $link2 = $lm2[0] ?? '';

        $reopenAfterRegen = $httpReq($baseUrl . '/admin/edit_event.php?id=' . $newEventId, $cAdm2);
        mw_qrp_assert(preg_match($linkPat, $reopenAfterRegen['body'], $lmReRegen) === 1 && $lmReRegen[0] === $link2, 'Regenerated link persists across subsequent page reloads', $failures);

        $visOldRejected = $httpReq($link1, $cVis);
        mw_qrp_assert(str_contains($visOldRejected['body'], 'invalid or has been replaced'), 'Old visitor link is rejected after explicit regeneration', $failures);

        $visNewOk = $httpReq($link2, $cVis);
        mw_qrp_assert(str_contains($visNewOk['body'], 'Event Verified:'), 'New regenerated visitor link succeeds', $failures);

        $executed[] = 'Live HTTP/MySQL QR persistence, logout/reopen recovery, legacy event compatibility, and explicit regeneration checks';
    } catch (Throwable $e) {
        $failures[] = 'Live QR persistence test failed: ' . $e->getMessage();
    } finally {
        if ($newEventId !== null) {
            $pdo->prepare('DELETE FROM events WHERE id = :id')->execute([':id' => $newEventId]);
        }
        if ($legacyEventId !== null) {
            $pdo->prepare('DELETE FROM events WHERE id = :id')->execute([':id' => $legacyEventId]);
        }
        if ($admId !== null) {
            $pdo->prepare('DELETE FROM admins WHERE id = :id')->execute([':id' => $admId]);
        }
        if ($visId !== null) {
            $pdo->prepare('DELETE FROM visitors WHERE id = :id')->execute([':id' => $visId]);
        }
        @unlink($cAdm1);
        @unlink($cAdm2);
        @unlink($cVis);
    }

    $existingAfter = $pdo->query('SELECT id, title, status, qr_token_hash, qr_token_encrypted FROM events ORDER BY id ASC')->fetchAll();
    mw_qrp_assert($existingBefore === $existingAfter, 'Pre-existing events in MySQL remained completely intact', $failures);
}

if (empty($failures)) {
    echo "MemoryWall QR Persistence Test: PASSED" . (empty($skipped) ? '' : ' (with skipped checks noted below)') . "\n";
    foreach ($executed as $ex) {
        echo " [PASS] {$ex}\n";
    }
    foreach ($skipped as $sk) {
        echo " [SKIPPED] {$sk}\n";
    }
} else {
    http_response_code(500);
    echo "MemoryWall QR Persistence Test: FAILED\n";
    foreach ($executed as $ex) {
        echo " [PASS] {$ex}\n";
    }
    foreach ($failures as $f) {
        echo " [FAIL] {$f}\n";
    }
    foreach ($skipped as $sk) {
        echo " [SKIPPED] {$sk}\n";
    }
}
