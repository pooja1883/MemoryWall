<?php
declare(strict_types=1);

/**
 * Phase 5 automated verification test covering:
 * - Admin photo moderation (remove/restore) and photo_action_logs recording
 * - Deletion request lifecycle (pending hides globally, reject preserves consent/moderation,
 *   approve checks active leases, preserves association history & audit logs, deletes physical file safely)
 * - Slideshow queue ordering (eligible_at DESC, association_id DESC) and multi-event isolation
 * - AJAX polling diff logic (newly eligible, newly ineligible, repeat-cycle readiness)
 * - Live HTTP tests for admin/event_photos.php, admin/deletion_requests.php, admin/media.php,
 *   visitor/my_photos.php, visitor/media.php, slideshow/index.php, slideshow/poll.php, slideshow/media.php
 *
 * Run via CLI: php tests/phase5_verification_test.php
 */

require_once __DIR__ . '/../includes/test_guard.php';
mw_require_test_environment();
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/photo_actions.php';
require_once __DIR__ . '/../includes/slideshow_queue.php';

if (!headers_sent()) {
    header('Content-Type: text/plain; charset=utf-8');
}

$failures = [];
$executed = [];
$skipped = [];

function mw_p5_assert(bool $cond, string $label, array &$failures): void
{
    if (!$cond) {
        $failures[] = $label;
    }
}

try {
    $pdo = mw_get_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo "MemoryWall Phase 5 Test: SKIPPED / UNAVAILABLE (no live MySQL connection)\n";
    echo "Reason: " . $e->getMessage() . "\n";
    exit(1);
}

$tinyPng = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC',
    true
);

// =========================================================================
// Part 1: Unit & DB tests for queue ordering, isolation, moderation & deletion
// =========================================================================
$suffix = bin2hex(random_bytes(5));
$unitVisitorId = null;
$unitEvent1Id = null;
$unitEvent2Id = null;
$unitStorageFiles = [];

try {
    $vStmt = $pdo->prepare('INSERT INTO visitors (username, display_name, password_hash) VALUES (:u, :d, :p)');
    $vStmt->execute([
        ':u' => 'p5_unit_' . $suffix,
        ':d' => 'Phase5 Unit Visitor',
        ':p' => password_hash('TestPass123!', PASSWORD_DEFAULT),
    ]);
    $unitVisitorId = (int) $pdo->lastInsertId();

    $eStmt = $pdo->prepare("INSERT INTO events (title, status, qr_token_hash, slideshow_token_hash) VALUES (:t, 'active', :q, :s)");
    $eStmt->execute([
        ':t' => 'P5 Unit Event 1 ' . $suffix,
        ':q' => mw_sha256_hex(mw_generate_random_token()),
        ':s' => mw_sha256_hex(mw_generate_random_token()),
    ]);
    $unitEvent1Id = (int) $pdo->lastInsertId();

    $eStmt->execute([
        ':t' => 'P5 Unit Event 2 ' . $suffix,
        ':q' => mw_sha256_hex(mw_generate_random_token()),
        ':s' => mw_sha256_hex(mw_generate_random_token()),
    ]);
    $unitEvent2Id = (int) $pdo->lastInsertId();

    // Create 3 physical test photos in private storage
    $photoIds = [];
    for ($i = 1; $i <= 3; $i++) {
        $sk = 'p5_unit_' . $suffix . '_' . $i . '.png';
        $fullPath = mw_resolve_private_file_path('photos', $sk);
        file_put_contents(str_replace('/', DIRECTORY_SEPARATOR, $fullPath), $tinyPng);
        $unitStorageFiles[] = ['key' => $sk, 'path' => str_replace('/', DIRECTORY_SEPARATOR, $fullPath)];

        $pStmt = $pdo->prepare('INSERT INTO photos (visitor_id, storage_key, mime_type, file_size_bytes) VALUES (:vid, :sk, :mt, :sz)');
        $pStmt->execute([
            ':vid' => $unitVisitorId,
            ':sk' => $sk,
            ':mt' => 'image/png',
            ':sz' => strlen((string) $tinyPng),
        ]);
        $photoIds[] = (int) $pdo->lastInsertId();
    }

    // Insert associations with controlled eligible_at timestamps (including tie on eligible_at for P2 & P3)
    $aStmt = $pdo->prepare(
        "INSERT INTO event_photo_associations
           (event_id, photo_id, consent_status, moderation_status, consented_at, withdrawn_at, eligible_at)
         VALUES (:eid, :pid, :cs, :ms, UTC_TIMESTAMP(6), :wat, :eat)"
    );
    // Event 1: P1 (older), P2 (newer tie), P3 (newer tie -> higher association_id)
    $aStmt->execute([':eid' => $unitEvent1Id, ':pid' => $photoIds[0], ':cs' => 'granted', ':ms' => 'active', ':wat' => null, ':eat' => '2026-11-29 10:00:00.000000']);
    $assocE1P1 = (int) $pdo->lastInsertId();
    $aStmt->execute([':eid' => $unitEvent1Id, ':pid' => $photoIds[1], ':cs' => 'granted', ':ms' => 'active', ':wat' => null, ':eat' => '2026-11-29 11:00:00.000000']);
    $assocE1P2 = (int) $pdo->lastInsertId();
    $aStmt->execute([':eid' => $unitEvent1Id, ':pid' => $photoIds[2], ':cs' => 'granted', ':ms' => 'active', ':wat' => null, ':eat' => '2026-11-29 11:00:00.000000']);
    $assocE1P3 = (int) $pdo->lastInsertId();

    // Event 2: P1 reused with withdrawn consent, P2 reused with granted consent
    $aStmt->execute([':eid' => $unitEvent2Id, ':pid' => $photoIds[0], ':cs' => 'withdrawn', ':ms' => 'active', ':wat' => '2026-11-29 10:30:00.000000', ':eat' => null]);
    $assocE2P1 = (int) $pdo->lastInsertId();
    $aStmt->execute([':eid' => $unitEvent2Id, ':pid' => $photoIds[1], ':cs' => 'granted', ':ms' => 'active', ':wat' => null, ':eat' => '2026-11-29 12:00:00.000000']);
    $assocE2P2 = (int) $pdo->lastInsertId();

    // 1. Check queue ordering: eligible_at DESC, then association_id DESC & strict event isolation
    $q1 = mw_get_eligible_slideshow_items($pdo, $unitEvent1Id);
    $q1Ids = array_column($q1, 'association_id');
    mw_p5_assert($q1Ids === [$assocE1P3, $assocE1P2, $assocE1P1], 'Event 1 queue ordered by eligible_at DESC, association_id DESC', $failures);

    $q2 = mw_get_eligible_slideshow_items($pdo, $unitEvent2Id);
    $q2Ids = array_column($q2, 'association_id');
    mw_p5_assert($q2Ids === [$assocE2P2], 'Event 2 queue contains only Event 2 eligible association (isolated from Event 1)', $failures);

    // 2. Check AJAX poll diff logic
    $diffInitial = mw_compute_slideshow_poll_diff($q1, [$assocE1P2, $assocE1P1]);
    mw_p5_assert(count($diffInitial['newly_eligible']) === 1 && (int) $diffInitial['newly_eligible'][0]['association_id'] === $assocE1P3, 'Poll diff detects newly eligible association', $failures);
    mw_p5_assert(empty($diffInitial['newly_ineligible_ids']), 'Poll diff reports no ineligible IDs when all known IDs remain active', $failures);

    // 3. Admin remove & restore moderation + withdrawn consent protection
    $remRes = mw_admin_moderate_association($pdo, $assocE1P3, 'remove');
    mw_p5_assert($remRes['ok'], 'Admin remove association succeeds', $failures);
    $q1AfterRemove = mw_get_eligible_slideshow_items($pdo, $unitEvent1Id);
    $diffAfterRemove = mw_compute_slideshow_poll_diff($q1AfterRemove, [$assocE1P3, $assocE1P2, $assocE1P1]);
    mw_p5_assert($diffAfterRemove['newly_ineligible_ids'] === [$assocE1P3], 'Removed association reported in newly_ineligible_ids immediately', $failures);

    $restRes = mw_admin_moderate_association($pdo, $assocE1P3, 'restore');
    mw_p5_assert($restRes['ok'], 'Admin restore association succeeds', $failures);
    $q1AfterRestore = mw_get_eligible_slideshow_items($pdo, $unitEvent1Id);
    mw_p5_assert(in_array($assocE1P3, array_column($q1AfterRestore, 'association_id'), true), 'Restored consented association becomes eligible again', $failures);

    // Verify restoring moderation on a withdrawn-consent association does NOT grant consent
    mw_admin_moderate_association($pdo, $assocE2P1, 'remove');
    mw_admin_moderate_association($pdo, $assocE2P1, 'restore');
    $chkE2P1 = $pdo->query("SELECT consent_status, moderation_status, eligible_at FROM event_photo_associations WHERE id = {$assocE2P1}")->fetch();
    mw_p5_assert(
        is_array($chkE2P1) && $chkE2P1['consent_status'] === 'withdrawn' && $chkE2P1['moderation_status'] === 'active' && $chkE2P1['eligible_at'] === null,
        'Admin restore never re-grants withdrawn consent',
        $failures
    );

    // 4. Global deletion request lifecycle: pending hides across ALL events; reject preserves existing consent/moderation
    // Mark assocE1P2 withdrawn + assocE2P2 active granted for P2, then request deletion on P2
    mw_visitor_set_consent($pdo, $unitVisitorId, $assocE1P2, false);
    $delReqRes = mw_visitor_request_photo_deletion($pdo, $unitVisitorId, $photoIds[1]);
    mw_p5_assert($delReqRes['ok'], 'Visitor deletion request marks P2 pending', $failures);
    mw_p5_assert(empty(mw_get_eligible_slideshow_items($pdo, $unitEvent2Id)), 'Pending deletion request hides P2 globally from Event 2 slideshow', $failures);

    $rejRes = mw_admin_handle_deletion_request($pdo, $photoIds[1], 'reject');
    mw_p5_assert($rejRes['ok'], 'Admin rejects P2 deletion request', $failures);
    $q1AfterRej = array_column(mw_get_eligible_slideshow_items($pdo, $unitEvent1Id), 'association_id');
    $q2AfterRej = array_column(mw_get_eligible_slideshow_items($pdo, $unitEvent2Id), 'association_id');
    mw_p5_assert(!in_array($assocE1P2, $q1AfterRej, true), 'Rejecting deletion request does NOT re-grant withdrawn consent in Event 1', $failures);
    mw_p5_assert(in_array($assocE2P2, $q2AfterRej, true), 'Rejecting deletion request restores Event 2 eligibility where consent+moderation were active', $failures);

    // 5. Approve deletion: active lease check, preserves association consent/moderation history, tombstones upload_request_items, deletes physical file
    $urStmt = $pdo->prepare("INSERT INTO upload_requests (visitor_id, event_id, client_request_id, status) VALUES (:vid, :eid, :crid, 'completed')");
    $urStmt->execute([':vid' => $unitVisitorId, ':eid' => $unitEvent2Id, ':crid' => 'p5_req_' . $suffix]);
    $urId = (int) $pdo->lastInsertId();

    $uriStmt = $pdo->prepare(
        "INSERT INTO upload_request_items (upload_request_id, client_item_id, photo_id, state, lease_expires_at)
         VALUES (:rid, 'item_p2', :pid, 'in_progress', DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 300 SECOND))"
    );
    $uriStmt->execute([':rid' => $urId, ':pid' => $photoIds[1]]);
    $uriId = (int) $pdo->lastInsertId();

    mw_visitor_request_photo_deletion($pdo, $unitVisitorId, $photoIds[1]);
    $blockedApprove = mw_admin_handle_deletion_request($pdo, $photoIds[1], 'approve');
    mw_p5_assert(!$blockedApprove['ok'], 'Approval blocked while active upload lease references photo', $failures);
    mw_p5_assert(is_file($unitStorageFiles[1]['path']), 'Physical file NOT deleted when active lease blocks approval', $failures);

    // Mark upload item succeeded & clear lease, then approve
    $pdo->exec("UPDATE upload_request_items SET state = 'succeeded', lease_expires_at = NULL WHERE id = {$uriId}");
    $approveRes = mw_admin_handle_deletion_request($pdo, $photoIds[1], 'approve');
    mw_p5_assert($approveRes['ok'] && !empty($approveRes['physical_deleted']), 'Approved deletion deletes physical file safely after lease clears', $failures);
    mw_p5_assert(!is_file($unitStorageFiles[1]['path']), 'Physical file for P2 removed from private storage', $failures);

    // Verify association history preserved intact & upload item tombstoned & audit logs kept
    $e1p2AfterDel = $pdo->query("SELECT consent_status, moderation_status FROM event_photo_associations WHERE id = {$assocE1P2}")->fetch();
    $e2p2AfterDel = $pdo->query("SELECT consent_status, moderation_status, eligible_at FROM event_photo_associations WHERE id = {$assocE2P2}")->fetch();
    mw_p5_assert(
        is_array($e1p2AfterDel) && $e1p2AfterDel['consent_status'] === 'withdrawn'
        && is_array($e2p2AfterDel) && $e2p2AfterDel['consent_status'] === 'granted' && $e2p2AfterDel['moderation_status'] === 'active' && $e2p2AfterDel['eligible_at'] !== null,
        'Global deletion preserves existing event-photo association consent and moderation history intact',
        $failures
    );
    mw_p5_assert(empty(mw_get_eligible_slideshow_items($pdo, $unitEvent2Id)), 'Approved global deletion hides P2 from all slideshows', $failures);
    $uriStateAfter = $pdo->query("SELECT state FROM upload_request_items WHERE id = {$uriId}")->fetchColumn();
    mw_p5_assert($uriStateAfter === 'deleted', 'upload_request_items row marked deleted tombstone', $failures);

    $logCount = (int) $pdo->query("SELECT COUNT(*) FROM photo_action_logs WHERE event_photo_association_id = {$assocE2P2} AND action_type = 'deletion_approved'")->fetchColumn();
    mw_p5_assert($logCount >= 1, 'photo_action_logs retains deletion_approved audit record', $failures);

    $executed[] = 'Queue ordering (eligible_at DESC, association_id DESC), multi-event isolation, moderation logging, and deletion request safety checks';
} catch (Throwable $e) {
    $failures[] = 'Phase 5 unit/DB check threw unexpectedly: ' . $e->getMessage();
} finally {
    if ($unitEvent1Id !== null) {
        $pdo->prepare('DELETE FROM events WHERE id = :id')->execute([':id' => $unitEvent1Id]);
    }
    if ($unitEvent2Id !== null) {
        $pdo->prepare('DELETE FROM events WHERE id = :id')->execute([':id' => $unitEvent2Id]);
    }
    if ($unitVisitorId !== null) {
        $pdo->prepare('DELETE FROM visitors WHERE id = :id')->execute([':id' => $unitVisitorId]);
    }
    foreach ($unitStorageFiles as $sf) {
        if (is_file($sf['path'])) {
            @unlink($sf['path']);
        }
    }
}

// =========================================================================
// Part 2: Live HTTP E2E tests (Admin, Visitor & Live Slideshow + Polling)
// =========================================================================
$httpAvailable = function_exists('curl_init');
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

if (!$httpAvailable || $baseUrl === null) {
    $skipped[] = 'Live HTTP Phase 5 tests skipped: local web server not reachable or curl unavailable.';
} else {
    $hs = bin2hex(random_bytes(5));
    $admUser = 'p5_adm_' . $hs;
    $vis1User = 'p5_vis1_' . $hs;
    $vis2User = 'p5_vis2_' . $hs;
    $pass = 'Phase5TestPass123!';

    $admId = null;
    $vis1Id = null;
    $vis2Id = null;
    $ev1Id = null;
    $ev2Id = null;

    $cAdm = tempnam(sys_get_temp_dir(), 'p5_adm_');
    $cVis1 = tempnam(sys_get_temp_dir(), 'p5_v1_');
    $cVis2 = tempnam(sys_get_temp_dir(), 'p5_v2_');
    $cSlide = tempnam(sys_get_temp_dir(), 'p5_sl_');
    $tmpPng = tempnam(sys_get_temp_dir(), 'p5_png_') . '.png';
    $createdStoragePaths = [];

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
        $eff = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        if ($body === false) {
            throw new RuntimeException('HTTP request failed: ' . $url);
        }
        return ['code' => $code, 'url' => $eff, 'body' => $body];
    };

    $csrfOf = static function (string $html): string {
        if (preg_match('/name="csrf_token"\s+value="([0-9a-f]{64})"/i', $html, $m) !== 1) {
            throw new RuntimeException('CSRF token missing in response.');
        }
        return $m[1];
    };

    try {
        file_put_contents($tmpPng, $tinyPng);

        $pdo->prepare('INSERT INTO admins (username, password_hash) VALUES (:u, :p)')
            ->execute([':u' => $admUser, ':p' => password_hash($pass, PASSWORD_DEFAULT)]);
        $admId = (int) $pdo->lastInsertId();

        $insVis = $pdo->prepare('INSERT INTO visitors (username, display_name, password_hash) VALUES (:u, :d, :p)');
        $insVis->execute([':u' => $vis1User, ':d' => 'Visitor One', ':p' => password_hash($pass, PASSWORD_DEFAULT)]);
        $vis1Id = (int) $pdo->lastInsertId();
        $insVis->execute([':u' => $vis2User, ':d' => 'Visitor Two', ':p' => password_hash($pass, PASSWORD_DEFAULT)]);
        $vis2Id = (int) $pdo->lastInsertId();

        $ev1Qr = mw_generate_random_token();
        $ev1Slide = mw_generate_random_token();
        $ev2Qr = mw_generate_random_token();
        $ev2Slide = mw_generate_random_token();

        $insEv = $pdo->prepare("INSERT INTO events (title, status, qr_token_hash, slideshow_token_hash) VALUES (:t, 'active', :q, :s)");
        $insEv->execute([':t' => 'P5 HTTP Event 1 ' . $hs, ':q' => mw_sha256_hex($ev1Qr), ':s' => mw_sha256_hex($ev1Slide)]);
        $ev1Id = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO slideshow_settings (event_id, slide_duration_seconds) VALUES (:eid, 10)')->execute([':eid' => $ev1Id]);

        $insEv->execute([':t' => 'P5 HTTP Event 2 ' . $hs, ':q' => mw_sha256_hex($ev2Qr), ':s' => mw_sha256_hex($ev2Slide)]);
        $ev2Id = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO slideshow_settings (event_id, slide_duration_seconds) VALUES (:eid, 10)')->execute([':eid' => $ev2Id]);

        // Visitor 1 logs in, verifies Event 1 & Event 2, uploads 1 photo into Event 1
        $v1LoginGet = $httpReq($baseUrl . '/visitor/login.php', $cVis1);
        $httpReq($baseUrl . '/visitor/login.php', $cVis1, http_build_query([
            'csrf_token' => $csrfOf($v1LoginGet['body']),
            'username' => $vis1User,
            'password' => $pass,
        ]));
        $httpReq($baseUrl . '/visitor/dashboard.php?qr_token=' . $ev1Qr, $cVis1);
        $httpReq($baseUrl . '/visitor/dashboard.php?qr_token=' . $ev2Qr, $cVis1);

        $upGet = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $ev1Id, $cVis1);
        $upRes = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $ev1Id, $cVis1, [
            'csrf_token' => $csrfOf($upGet['body']),
            'event_id' => (string) $ev1Id,
            'client_request_id' => 'p5_http_req1_' . $hs,
            'event_consent' => '1',
            'client_item_ids[0]' => 'item_1',
            'photos[0]' => new CURLFile($tmpPng, 'image/png', 'p5.png'),
        ]);
        mw_p5_assert(str_contains($upRes['body'], 'COMPLETED'), 'Visitor 1 uploaded photo to Event 1', $failures);

        $photoRow = $pdo->query("SELECT id, storage_key FROM photos WHERE visitor_id = {$vis1Id} LIMIT 1")->fetch();
        $photo1Id = (int) $photoRow['id'];
        $createdStoragePaths[] = str_replace('/', DIRECTORY_SEPARATOR, mw_resolve_private_file_path('photos', (string) $photoRow['storage_key']));
        $assoc1Id = (int) $pdo->query("SELECT id FROM event_photo_associations WHERE event_id = {$ev1Id} AND photo_id = {$photo1Id}")->fetchColumn();

        // Visitor 2 cannot view Visitor 1's photo via visitor/media.php
        $v2LoginGet = $httpReq($baseUrl . '/visitor/login.php', $cVis2);
        $httpReq($baseUrl . '/visitor/login.php', $cVis2, http_build_query([
            'csrf_token' => $csrfOf($v2LoginGet['body']),
            'username' => $vis2User,
            'password' => $pass,
        ]));
        $v2MediaTry = $httpReq($baseUrl . '/visitor/media.php?photo_id=' . $photo1Id, $cVis2);
        mw_p5_assert($v2MediaTry['code'] === 404, 'Visitor 2 blocked from reading Visitor 1 photo via visitor/media.php', $failures);

        // Open Event 1 slideshow with valid token
        $badSlide = $httpReq($baseUrl . '/slideshow/index.php?token=' . str_repeat('0', 64), $cSlide);
        mw_p5_assert(str_contains($badSlide['body'], 'invalid or has been replaced'), 'Invalid slideshow token rejected', $failures);

        $slideOpen = $httpReq($baseUrl . '/slideshow/index.php?token=' . $ev1Slide, $cSlide);
        mw_p5_assert(str_contains($slideOpen['body'], 'P5 HTTP Event 1 ' . $hs) && preg_match('/const displayId = (\d+);/', $slideOpen['body'], $dm) === 1, 'Valid slideshow token initializes Event 1 display', $failures);
        $display1Id = (int) ($dm[1] ?? 0);

        // Serve Event 1 eligible photo via slideshow/media.php
        $slideMediaOk = $httpReq($baseUrl . '/slideshow/media.php?display_id=' . $display1Id . '&association_id=' . $assoc1Id, $cSlide);
        mw_p5_assert($slideMediaOk['code'] === 200 && $slideMediaOk['body'] === $tinyPng, 'slideshow/media.php streams eligible Event 1 photo', $failures);

        // Visitor 1 reuses photo in Event 2 with fresh consent
        $myPhGet = $httpReq($baseUrl . '/visitor/my_photos.php', $cVis1);
        $reusePost = $httpReq($baseUrl . '/visitor/my_photos.php', $cVis1, http_build_query([
            'csrf_token' => $csrfOf($myPhGet['body']),
            'action' => 'reuse_photo',
            'photo_id' => $photo1Id,
            'target_event_id' => $ev2Id,
            'fresh_consent' => '1',
        ]));
        mw_p5_assert(str_contains($reusePost['body'], 'reused in the selected event'), 'Visitor 1 reused photo in Event 2 with fresh consent', $failures);
        $assoc2Id = (int) $pdo->query("SELECT id FROM event_photo_associations WHERE event_id = {$ev2Id} AND photo_id = {$photo1Id}")->fetchColumn();

        // Event 1 slideshow MUST reject Event 2's association_id!
        $crossSlideMedia = $httpReq($baseUrl . '/slideshow/media.php?display_id=' . $display1Id . '&association_id=' . $assoc2Id, $cSlide);
        mw_p5_assert($crossSlideMedia['code'] === 404, 'Event 1 slideshow media endpoint rejects Event 2 association_id', $failures);

        // Poll Event 1 with empty known_ids -> returns assoc1Id only
        $poll1 = $httpReq($baseUrl . '/slideshow/poll.php?display_id=' . $display1Id . '&known_ids=', $cSlide);
        $poll1Json = json_decode($poll1['body'], true);
        mw_p5_assert(
            is_array($poll1Json) && !empty($poll1Json['ok'])
            && count($poll1Json['newly_eligible'] ?? []) === 1
            && (int) $poll1Json['newly_eligible'][0]['association_id'] === $assoc1Id,
            'Slideshow poll returns Event 1 eligible association only (isolated from Event 2)',
            $failures
        );

        // Admin logs in, updates Event 1 slide duration to 15s, removes assoc1Id
        $admGet = $httpReq($baseUrl . '/admin/login.php', $cAdm);
        $httpReq($baseUrl . '/admin/login.php', $cAdm, http_build_query([
            'csrf_token' => $csrfOf($admGet['body']),
            'username' => $admUser,
            'password' => $pass,
        ]));

        $evPhGet = $httpReq($baseUrl . '/admin/event_photos.php?event_id=' . $ev1Id, $cAdm);
        mw_p5_assert(str_contains($evPhGet['body'], 'Visitor One') && str_contains($evPhGet['body'], 'Eligible for Slideshow'), 'Admin event_photos.php displays visitor info and eligibility', $failures);

        $durRes = $httpReq($baseUrl . '/admin/event_photos.php?event_id=' . $ev1Id, $cAdm, http_build_query([
            'csrf_token' => $csrfOf($evPhGet['body']),
            'action' => 'update_duration',
            'event_id' => $ev1Id,
            'slide_duration_seconds' => 15,
        ]));
        mw_p5_assert(str_contains($durRes['body'], '15 seconds'), 'Admin updates slide duration to 15 seconds', $failures);

        $remPost = $httpReq($baseUrl . '/admin/event_photos.php?event_id=' . $ev1Id, $cAdm, http_build_query([
            'csrf_token' => $csrfOf($durRes['body']),
            'action' => 'remove',
            'event_id' => $ev1Id,
            'association_id' => $assoc1Id,
        ]));
        mw_p5_assert(str_contains($remPost['body'], 'admin_removed'), 'Admin removal logged in photo_action_logs on event_photos.php', $failures);

        // Poll Event 1 with known_ids=$assoc1Id -> immediately reports assoc1Id as newly_ineligible and duration=15
        $poll2 = $httpReq($baseUrl . '/slideshow/poll.php?display_id=' . $display1Id . '&known_ids=' . $assoc1Id, $cSlide);
        $poll2Json = json_decode($poll2['body'], true);
        mw_p5_assert(
            is_array($poll2Json) && ($poll2Json['slide_duration_seconds'] ?? 0) === 15
            && ($poll2Json['newly_ineligible_ids'] ?? []) === [$assoc1Id],
            'Slideshow poll reports removed association as newly_ineligible and reflects 15s duration',
            $failures
        );

        // Regenerate slideshow token on admin/events.php -> old display immediately revoked (403)
        $evPageGet = $httpReq($baseUrl . '/admin/events.php', $cAdm);
        $regenSlide = $httpReq($baseUrl . '/admin/events.php', $cAdm, http_build_query([
            'csrf_token' => $csrfOf($evPageGet['body']),
            'action' => 'regenerate_slideshow_token',
            'event_id' => $ev1Id,
        ]));
        mw_p5_assert(str_contains($regenSlide['body'], 'New Slideshow Display Link Generated'), 'Admin regenerates slideshow link', $failures);

        $pollRevoked = $httpReq($baseUrl . '/slideshow/poll.php?display_id=' . $display1Id . '&known_ids=', $cSlide);
        mw_p5_assert($pollRevoked['code'] === 403 && str_contains($pollRevoked['body'], 'REVOKED'), 'Old slideshow display session immediately revoked after token regeneration', $failures);

        // Visitor 1 requests deletion -> Admin approves via deletion_requests.php -> physical file deleted & admin/media.php returns 404
        $myPhGet2 = $httpReq($baseUrl . '/visitor/my_photos.php', $cVis1);
        $delReqPost = $httpReq($baseUrl . '/visitor/my_photos.php', $cVis1, http_build_query([
            'csrf_token' => $csrfOf($myPhGet2['body']),
            'action' => 'request_deletion',
            'photo_id' => $photo1Id,
        ]));
        mw_p5_assert(str_contains($delReqPost['body'], 'Deletion Pending'), 'Visitor submits deletion request in UI', $failures);

        $admDelGet = $httpReq($baseUrl . '/admin/deletion_requests.php', $cAdm);
        mw_p5_assert(str_contains($admDelGet['body'], 'Photo #' . $photo1Id), 'Admin deletion_requests.php lists pending photo', $failures);

        $admDelApp = $httpReq($baseUrl . '/admin/deletion_requests.php', $cAdm, http_build_query([
            'csrf_token' => $csrfOf($admDelGet['body']),
            'photo_id' => $photo1Id,
            'decision' => 'approve',
        ]));
        mw_p5_assert(str_contains($admDelApp['body'], 'private photo file deleted'), 'Admin approves global deletion and deletes private file', $failures);
        clearstatcache(true, $createdStoragePaths[0]);
        mw_p5_assert(!is_file($createdStoragePaths[0]), 'Private file confirmed deleted from disk after HTTP approval (' . $createdStoragePaths[0] . ')', $failures);

        $admMediaAfter = $httpReq($baseUrl . '/admin/media.php?photo_id=' . $photo1Id, $cAdm);
        mw_p5_assert($admMediaAfter['code'] === 404, 'admin/media.php returns 404 after global deletion approval', $failures);

        $executed[] = 'Live HTTP Phase 5 E2E checks (admin moderation, deletion requests, visitor my_photos/media, slideshow token & revocation, event isolation, AJAX polling)';
    } catch (Throwable $e) {
        $failures[] = 'Live HTTP Phase 5 test failed: ' . $e->getMessage();
    } finally {
        foreach ($createdStoragePaths as $sp) {
            if (is_file($sp)) {
                @unlink($sp);
            }
        }
        if ($ev1Id !== null) {
            $pdo->prepare('DELETE FROM events WHERE id = :id')->execute([':id' => $ev1Id]);
        }
        if ($ev2Id !== null) {
            $pdo->prepare('DELETE FROM events WHERE id = :id')->execute([':id' => $ev2Id]);
        }
        if ($vis1Id !== null) {
            $pdo->prepare('DELETE FROM visitors WHERE id = :id')->execute([':id' => $vis1Id]);
        }
        if ($vis2Id !== null) {
            $pdo->prepare('DELETE FROM visitors WHERE id = :id')->execute([':id' => $vis2Id]);
        }
        if ($admId !== null) {
            $pdo->prepare('DELETE FROM admins WHERE id = :id')->execute([':id' => $admId]);
        }
        @unlink($cAdm);
        @unlink($cVis1);
        @unlink($cVis2);
        @unlink($cSlide);
        @unlink($tmpPng);
    }
}

if (empty($failures)) {
    echo "MemoryWall Phase 5 Verification Test: PASSED" . (empty($skipped) ? '' : ' (with skipped checks noted below)') . "\n";
    foreach ($executed as $ex) {
        echo " [PASS] {$ex}\n";
    }
    foreach ($skipped as $sk) {
        echo " [SKIPPED] {$sk}\n";
    }
} else {
    http_response_code(500);
    echo "MemoryWall Phase 5 Verification Test: FAILED\n";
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
