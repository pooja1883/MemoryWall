<?php
declare(strict_types=1);

/**
 * Practical verification test for Phase 4 upload, event-specific consent,
 * photo reuse isolation, and upload idempotency flows.
 *
 * Run via CLI: php tests/upload_consent_idempotency_test.php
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

function mw_uci_assert(bool $cond, string $label, array &$failures): void
{
    if (!$cond) {
        $failures[] = $label;
    }
}

try {
    $pdo = mw_get_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo "MemoryWall Upload, Consent & Idempotency Test: SKIPPED / UNAVAILABLE (no live MySQL connection)\n";
    echo "Reason: " . $e->getMessage() . "\n";
    exit(1);
}

// =========================================================================
// Part 1: Database-level consent isolation & idempotency constraints
// =========================================================================
$suffix = bin2hex(random_bytes(5));
try {
    $pdo->beginTransaction();

    $vStmt = $pdo->prepare('INSERT INTO visitors (username, display_name, password_hash) VALUES (:u, :d, :p)');
    $vStmt->execute([
        ':u' => 'uci_db_' . $suffix,
        ':d' => 'UCI DB Visitor',
        ':p' => password_hash('TestPass123!', PASSWORD_DEFAULT),
    ]);
    $dbVisitorId = (int) $pdo->lastInsertId();

    $eStmt = $pdo->prepare("INSERT INTO events (title, status, qr_token_hash, slideshow_token_hash) VALUES (:t, 'active', :q, :s)");
    $eStmt->execute([
        ':t' => 'UCI Event A ' . $suffix,
        ':q' => mw_sha256_hex(mw_generate_random_token()),
        ':s' => mw_sha256_hex(mw_generate_random_token()),
    ]);
    $eventAId = (int) $pdo->lastInsertId();

    $eStmt->execute([
        ':t' => 'UCI Event B ' . $suffix,
        ':q' => mw_sha256_hex(mw_generate_random_token()),
        ':s' => mw_sha256_hex(mw_generate_random_token()),
    ]);
    $eventBId = (int) $pdo->lastInsertId();

    $pStmt = $pdo->prepare('INSERT INTO photos (visitor_id, storage_key, mime_type, file_size_bytes) VALUES (:vid, :sk, :mt, :sz)');
    $pStmt->execute([
        ':vid' => $dbVisitorId,
        ':sk' => 'uci_test_' . $suffix . '.png',
        ':mt' => 'image/png',
        ':sz' => 67,
    ]);
    $dbPhotoId = (int) $pdo->lastInsertId();

    // Reuse same photo across two events with independent consent states
    $epaIns = $pdo->prepare(
        "INSERT INTO event_photo_associations (event_id, photo_id, consent_status, moderation_status, consented_at, withdrawn_at, eligible_at)
         VALUES (:eid, :pid, :cs, 'active', UTC_TIMESTAMP(6), :wat, :eat)"
    );
    $epaIns->execute([
        ':eid' => $eventAId,
        ':pid' => $dbPhotoId,
        ':cs' => 'granted',
        ':wat' => null,
        ':eat' => gmdate('Y-m-d H:i:s.000000'),
    ]);
    $epaIns->execute([
        ':eid' => $eventBId,
        ':pid' => $dbPhotoId,
        ':cs' => 'withdrawn',
        ':wat' => gmdate('Y-m-d H:i:s.000000'),
        ':eat' => null,
    ]);

    // Withdraw Event A consent; Event B stays isolated (and vice versa)
    $pdo->prepare(
        "UPDATE event_photo_associations
         SET consent_status = 'withdrawn', withdrawn_at = UTC_TIMESTAMP(6), eligible_at = NULL
         WHERE event_id = :eid AND photo_id = :pid"
    )->execute([':eid' => $eventAId, ':pid' => $dbPhotoId]);

    $pdo->prepare(
        "UPDATE event_photo_associations
         SET consent_status = 'granted', withdrawn_at = NULL, consented_at = UTC_TIMESTAMP(6), eligible_at = UTC_TIMESTAMP(6)
         WHERE event_id = :eid AND photo_id = :pid"
    )->execute([':eid' => $eventBId, ':pid' => $dbPhotoId]);

    $chkA = $pdo->query("SELECT consent_status, eligible_at FROM event_photo_associations WHERE event_id = {$eventAId} AND photo_id = {$dbPhotoId}")->fetch();
    $chkB = $pdo->query("SELECT consent_status, eligible_at FROM event_photo_associations WHERE event_id = {$eventBId} AND photo_id = {$dbPhotoId}")->fetch();
    mw_uci_assert(
        is_array($chkA) && $chkA['consent_status'] === 'withdrawn' && $chkA['eligible_at'] === null,
        'Event A consent withdrawal clears eligible_at independently',
        $failures
    );
    mw_uci_assert(
        is_array($chkB) && $chkB['consent_status'] === 'granted' && $chkB['eligible_at'] !== null,
        'Event B re-consent succeeds independently of Event A',
        $failures
    );

    // Duplicate (event_id, photo_id) rejected by unique constraint
    $dupEpaRejected = false;
    try {
        $pdo->exec('SAVEPOINT sp_dup_epa');
        $epaIns->execute([
            ':eid' => $eventAId,
            ':pid' => $dbPhotoId,
            ':cs' => 'granted',
            ':wat' => null,
            ':eat' => gmdate('Y-m-d H:i:s.000000'),
        ]);
        $pdo->exec('RELEASE SAVEPOINT sp_dup_epa');
    } catch (PDOException $e) {
        $dupEpaRejected = true;
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_dup_epa');
        $pdo->exec('RELEASE SAVEPOINT sp_dup_epa');
    }
    mw_uci_assert($dupEpaRejected, 'Unique constraint uq_epa_event_photo prevents duplicate event-photo association', $failures);

    // Idempotency constraints on upload_requests and upload_request_items
    $reqStmt = $pdo->prepare("INSERT INTO upload_requests (visitor_id, event_id, client_request_id, status) VALUES (:vid, :eid, :crid, 'in_progress')");
    $reqStmt->execute([':vid' => $dbVisitorId, ':eid' => $eventAId, ':crid' => 'req_db_' . $suffix]);
    $dbReqId = (int) $pdo->lastInsertId();

    $dupReqRejected = false;
    try {
        $pdo->exec('SAVEPOINT sp_dup_req');
        $reqStmt->execute([':vid' => $dbVisitorId, ':eid' => $eventBId, ':crid' => 'req_db_' . $suffix]);
        $pdo->exec('RELEASE SAVEPOINT sp_dup_req');
    } catch (PDOException $e) {
        $dupReqRejected = true;
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_dup_req');
        $pdo->exec('RELEASE SAVEPOINT sp_dup_req');
    }
    mw_uci_assert($dupReqRejected, 'Unique constraint uq_upload_req_visitor_client blocks duplicate/cross-event client_request_id', $failures);

    $itemStmt = $pdo->prepare("INSERT INTO upload_request_items (upload_request_id, client_item_id, state) VALUES (:rid, :ciid, 'in_progress')");
    $itemStmt->execute([':rid' => $dbReqId, ':ciid' => 'item_1']);

    $dupItemRejected = false;
    try {
        $pdo->exec('SAVEPOINT sp_dup_item');
        $itemStmt->execute([':rid' => $dbReqId, ':ciid' => 'item_1']);
        $pdo->exec('RELEASE SAVEPOINT sp_dup_item');
    } catch (PDOException $e) {
        $dupItemRejected = true;
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_dup_item');
        $pdo->exec('RELEASE SAVEPOINT sp_dup_item');
    }
    mw_uci_assert($dupItemRejected, 'Unique constraint uq_upload_item_req_client prevents duplicate item rows in a batch', $failures);

    $pdo->rollBack();
    $executed[] = 'Database consent isolation, photo reuse independence, and upload idempotency unique constraints (rolled back cleanly)';
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $failures[] = 'DB upload/consent constraint test failed unexpectedly: ' . $e->getMessage();
}

// =========================================================================
// Part 2: Live HTTP multipart upload, consent & idempotency tests (if server reachable)
// =========================================================================
$httpAvailable = function_exists('curl_init');
$baseUrl = null;
if ($httpAvailable) {
    try {
        $baseUrl = mw_get_canonical_base_url();
        $probeCh = curl_init($baseUrl . '/visitor/login.php');
        curl_setopt_array($probeCh, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_NOBODY => false,
        ]);
        $probeBody = curl_exec($probeCh);
        $probeCode = curl_getinfo($probeCh, CURLINFO_HTTP_CODE);
        curl_close($probeCh);
        if ($probeBody === false || $probeCode < 200 || $probeCode >= 500) {
            $httpAvailable = false;
        }
    } catch (Throwable $e) {
        $httpAvailable = false;
    }
}

if (!$httpAvailable || $baseUrl === null) {
    $skipped[] = 'Live HTTP visitor/upload.php tests skipped: local web server not reachable at canonical base URL or curl extension unavailable.';
} else {
    $httpSuffix = bin2hex(random_bytes(5));
    $httpVisitorUser = 'uci_http_' . $httpSuffix;
    $httpVisitorPass = 'TestUploadPass123!';
    $httpVisitorId = null;
    $httpEvent1Id = null;
    $httpEvent2Id = null;
    $cookieFile = tempnam(sys_get_temp_dir(), 'mw_uci_cookie_');
    $validPngFile = tempnam(sys_get_temp_dir(), 'mw_uci_png_') . '.png';
    $badJpgFile = tempnam(sys_get_temp_dir(), 'mw_uci_bad_') . '.jpg';
    $createdStorageKeys = [];

    $httpCall = static function (string $url, string $cookie, array|string|null $postFields = null): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR => $cookie,
            CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_TIMEOUT => 10,
        ]);
        if ($postFields !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        }
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        if ($body === false) {
            throw new RuntimeException('HTTP request failed for ' . $url);
        }
        return ['code' => $code, 'url' => $effectiveUrl, 'body' => $body];
    };

    $extractCsrf = static function (string $html): string {
        if (preg_match('/name="csrf_token"\s+value="([0-9a-f]{64})"/i', $html, $m) !== 1) {
            throw new RuntimeException('CSRF token not found in HTML response.');
        }
        return $m[1];
    };

    try {
        // Minimal valid 1x1 RGB PNG (67 bytes)
        $tinyPng = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC',
            true
        );
        file_put_contents($validPngFile, $tinyPng);
        file_put_contents($badJpgFile, 'not a real jpeg image payload');

        // Provision temporary visitor and two events
        $insV = $pdo->prepare('INSERT INTO visitors (username, display_name, password_hash) VALUES (:u, :d, :p)');
        $insV->execute([
            ':u' => $httpVisitorUser,
            ':d' => 'Upload Test Visitor',
            ':p' => password_hash($httpVisitorPass, PASSWORD_DEFAULT),
        ]);
        $httpVisitorId = (int) $pdo->lastInsertId();

        $ev1Token = mw_generate_random_token();
        $ev2Token = mw_generate_random_token();
        $insE = $pdo->prepare("INSERT INTO events (title, status, qr_token_hash, slideshow_token_hash) VALUES (:t, :st, :q, :s)");
        $insE->execute([
            ':t' => 'UCI HTTP Event 1 ' . $httpSuffix,
            ':st' => 'active',
            ':q' => mw_sha256_hex($ev1Token),
            ':s' => mw_sha256_hex(mw_generate_random_token()),
        ]);
        $httpEvent1Id = (int) $pdo->lastInsertId();

        $insE->execute([
            ':t' => 'UCI HTTP Event 2 ' . $httpSuffix,
            ':st' => 'active',
            ':q' => mw_sha256_hex($ev2Token),
            ':s' => mw_sha256_hex(mw_generate_random_token()),
        ]);
        $httpEvent2Id = (int) $pdo->lastInsertId();

        // Log in as temporary visitor
        $loginGet = $httpCall($baseUrl . '/visitor/login.php', $cookieFile);
        $loginCsrf = $extractCsrf($loginGet['body']);
        $loginPost = $httpCall($baseUrl . '/visitor/login.php', $cookieFile, http_build_query([
            'csrf_token' => $loginCsrf,
            'username' => $httpVisitorUser,
            'password' => $httpVisitorPass,
        ]));
        mw_uci_assert(str_contains($loginPost['url'], '/visitor/dashboard.php'), 'Temporary visitor logged in for HTTP upload tests', $failures);

        // Security check: direct upload access without QR verification must be rejected
        $unauthEventGet = $httpCall($baseUrl . '/visitor/upload.php?event_id=' . $httpEvent1Id, $cookieFile);
        mw_uci_assert(
            str_contains($unauthEventGet['body'], 'not authorized for this event'),
            'Direct visitor/upload.php?event_id=... access without QR verification is blocked',
            $failures
        );

        // Authorize Event 1 and Event 2 through visitor dashboard QR verification
        $dashEv1 = $httpCall($baseUrl . '/visitor/dashboard.php?qr_token=' . $ev1Token, $cookieFile);
        mw_uci_assert(str_contains($dashEv1['body'], 'Event Verified:'), 'Visitor verified Event 1 via QR token', $failures);
        $dashEv2 = $httpCall($baseUrl . '/visitor/dashboard.php?qr_token=' . $ev2Token, $cookieFile);
        mw_uci_assert(str_contains($dashEv2['body'], 'Event Verified:'), 'Visitor verified Event 2 via QR token', $failures);

        // Fetch upload page for Event 1
        $upGet = $httpCall($baseUrl . '/visitor/upload.php?event_id=' . $httpEvent1Id, $cookieFile);
        $upCsrf = $extractCsrf($upGet['body']);

        // Test A: Upload rejected without event_consent=1
        $noConsentReqId = 'req_noconsent_' . $httpSuffix;
        $noConsentRes = $httpCall($baseUrl . '/visitor/upload.php?event_id=' . $httpEvent1Id, $cookieFile, [
            'csrf_token' => $upCsrf,
            'event_id' => (string) $httpEvent1Id,
            'client_request_id' => $noConsentReqId,
            'client_item_ids[0]' => 'item_1',
            'photos[0]' => new CURLFile($validPngFile, 'image/png', 'photo.png'),
        ]);
        mw_uci_assert(
            str_contains($noConsentRes['body'], 'agree to the event-specific slideshow consent statement'),
            'HTTP upload without event consent is rejected',
            $failures
        );

        // Test B: Invalid fake JPG rejected and batch marked FAILED
        $badFileReqId = 'req_badfile_' . $httpSuffix;
        $badFileRes = $httpCall($baseUrl . '/visitor/upload.php?event_id=' . $httpEvent1Id, $cookieFile, [
            'csrf_token' => $upCsrf,
            'event_id' => (string) $httpEvent1Id,
            'client_request_id' => $badFileReqId,
            'event_consent' => '1',
            'client_item_ids[0]' => 'item_1',
            'photos[0]' => new CURLFile($badJpgFile, 'image/jpeg', 'fake.jpg'),
        ]);
        mw_uci_assert(
            str_contains($badFileRes['body'], 'Batch status: FAILED'),
            'HTTP upload of invalid/non-image .jpg is rejected',
            $failures
        );

        // Test C: Valid PNG upload with consent succeeds & stores privately
        $goodReqId = 'req_good_' . $httpSuffix;
        $goodRes = $httpCall($baseUrl . '/visitor/upload.php?event_id=' . $httpEvent1Id, $cookieFile, [
            'csrf_token' => $upCsrf,
            'event_id' => (string) $httpEvent1Id,
            'client_request_id' => $goodReqId,
            'event_consent' => '1',
            'client_item_ids[0]' => 'item_1',
            'photos[0]' => new CURLFile($validPngFile, 'image/png', 'valid.png'),
        ]);
        mw_uci_assert(
            str_contains($goodRes['body'], 'Batch status: COMPLETED (1 succeeded, 0 failed)'),
            'HTTP upload of valid PNG with consent succeeds',
            $failures
        );

        $photoRows = $pdo->query("SELECT id, storage_key FROM photos WHERE visitor_id = {$httpVisitorId}")->fetchAll();
        mw_uci_assert(count($photoRows) === 1, 'Exactly 1 photos row created for valid upload', $failures);
        if (isset($photoRows[0]['storage_key'])) {
            $createdStorageKeys[] = (string) $photoRows[0]['storage_key'];
            $privatePath = mw_resolve_private_file_path('photos', (string) $photoRows[0]['storage_key']);
            mw_uci_assert(is_file($privatePath), 'Uploaded photo stored in private photos/ directory outside web root', $failures);
        }

        // Test D: Idempotent retry of finalized client_request_id does not duplicate photo or association
        $retryRes = $httpCall($baseUrl . '/visitor/upload.php?event_id=' . $httpEvent1Id, $cookieFile, [
            'csrf_token' => $upCsrf,
            'event_id' => (string) $httpEvent1Id,
            'client_request_id' => $goodReqId,
            'event_consent' => '1',
            'client_item_ids[0]' => 'item_1',
            'photos[0]' => new CURLFile($validPngFile, 'image/png', 'valid.png'),
        ]);
        mw_uci_assert(
            str_contains($retryRes['body'], 'Batch already finalized (COMPLETED: 1 succeeded, 0 failed)'),
            'Idempotent retry of finalized client_request_id returns persisted snapshot',
            $failures
        );
        $photoCountAfterRetry = (int) $pdo->query("SELECT COUNT(*) FROM photos WHERE visitor_id = {$httpVisitorId}")->fetchColumn();
        mw_uci_assert($photoCountAfterRetry === 1, 'Idempotent retry does not create duplicate photos row', $failures);

        // Test E: Reusing same client_request_id for Event 2 rejected
        $crossEventRes = $httpCall($baseUrl . '/visitor/upload.php?event_id=' . $httpEvent2Id, $cookieFile, [
            'csrf_token' => $upCsrf,
            'event_id' => (string) $httpEvent2Id,
            'client_request_id' => $goodReqId,
            'event_consent' => '1',
            'client_item_ids[0]' => 'item_1',
            'photos[0]' => new CURLFile($validPngFile, 'image/png', 'valid.png'),
        ]);
        mw_uci_assert(
            str_contains($crossEventRes['body'], 'belongs to a different event'),
            'Reusing client_request_id across events is rejected',
            $failures
        );

        // Test F: Inactive (paused) event blocks upload
        $pdo->prepare("UPDATE events SET status = 'paused' WHERE id = :id")->execute([':id' => $httpEvent2Id]);
        $pausedRes = $httpCall($baseUrl . '/visitor/upload.php?event_id=' . $httpEvent2Id, $cookieFile, [
            'csrf_token' => $upCsrf,
            'event_id' => (string) $httpEvent2Id,
            'client_request_id' => 'req_paused_' . $httpSuffix,
            'event_consent' => '1',
            'client_item_ids[0]' => 'item_1',
            'photos[0]' => new CURLFile($validPngFile, 'image/png', 'valid.png'),
        ]);
        mw_uci_assert(
            str_contains($pausedRes['body'], 'currently paused'),
            'Paused event blocks HTTP photo upload',
            $failures
        );

        // Test G: Regenerating event QR token invalidates existing upload session authorization
        $newEv1Hash = mw_sha256_hex(mw_generate_random_token());
        $pdo->prepare('UPDATE events SET qr_token_hash = :qh WHERE id = :id')->execute([':qh' => $newEv1Hash, ':id' => $httpEvent1Id]);
        $rotatedGet = $httpCall($baseUrl . '/visitor/upload.php?event_id=' . $httpEvent1Id, $cookieFile);
        mw_uci_assert(
            str_contains($rotatedGet['body'], 'not authorized for this event'),
            'Rotating event QR token immediately invalidates prior upload session authorization',
            $failures
        );

        $executed[] = 'Live HTTP visitor/upload.php checks (event QR authorization, consent required, invalid file rejected, valid PNG stored privately, idempotent retry, cross-event request conflict, paused event block, QR rotation invalidation)';
    } catch (Throwable $e) {
        $failures[] = 'HTTP upload/consent/idempotency test failed: ' . $e->getMessage();
    } finally {
        foreach ($createdStorageKeys as $sk) {
            try {
                mw_safe_unlink_test_file(mw_resolve_private_file_path('photos', $sk));
            } catch (Throwable $ignore) {
            }
        }
        if ($httpEvent1Id !== null) {
            $pdo->prepare('DELETE FROM events WHERE id = :id')->execute([':id' => $httpEvent1Id]);
        }
        if ($httpEvent2Id !== null) {
            $pdo->prepare('DELETE FROM events WHERE id = :id')->execute([':id' => $httpEvent2Id]);
        }
        if ($httpVisitorId !== null) {
            $pdo->prepare('DELETE FROM visitors WHERE id = :id')->execute([':id' => $httpVisitorId]);
        }
        @unlink($cookieFile);
        @unlink($validPngFile);
        @unlink($badJpgFile);
    }
}

function mw_safe_unlink_test_file(string $path): void
{
    if ($path !== '' && is_file($path)) {
        @unlink($path);
    }
}

if (empty($failures)) {
    echo "MemoryWall Upload, Consent & Idempotency Test: PASSED" . (empty($skipped) ? '' : ' (with skipped checks noted below)') . "\n";
    foreach ($executed as $ex) {
        echo " [PASS] {$ex}\n";
    }
    foreach ($skipped as $sk) {
        echo " [SKIPPED] {$sk}\n";
    }
} else {
    http_response_code(500);
    echo "MemoryWall Upload, Consent & Idempotency Test: FAILED\n";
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
