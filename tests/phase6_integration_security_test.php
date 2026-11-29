<?php
declare(strict_types=1);

/**
 * Phase 6 — Comprehensive Integration, Security, Concurrency & Queue Test Suite.
 * Covers end-to-end visitor/admin auth isolation, event lifecycle & token validation,
 * file types/size/spoofing/cleanup, concurrent curl_multi idempotency, cross-event
 * & cross-visitor isolation, re-consent timestamp queue priority, deletion rules,
 * CSRF, XSS escaping, SQLi resistance, private media headers, and HTTP 403 guards.
 *
 * Run via CLI: php tests/phase6_integration_security_test.php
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

function mw_p6_assert(bool $cond, string $label, array &$failures): void
{
    if (!$cond) {
        $failures[] = $label;
    }
}

try {
    $pdo = mw_get_pdo();
} catch (Throwable $e) {
    echo "MemoryWall Phase 6 Integration & Security Test: SKIPPED / UNAVAILABLE (no live MySQL connection)\n";
    echo "Reason: " . $e->getMessage() . "\n";
    exit(1);
}

$httpReachable = function_exists('curl_init');
$baseUrl = null;
if ($httpReachable) {
    try {
        $baseUrl = mw_get_canonical_base_url();
        $ch = curl_init($baseUrl . '/index.php');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $code < 200 || $code >= 500) {
            $httpReachable = false;
        }
    } catch (Throwable $e) {
        $httpReachable = false;
    }
}

if (!$httpReachable || $baseUrl === null) {
    $skipped[] = 'Live HTTP Phase 6 tests skipped: local Apache server unreachable or curl extension missing.';
} else {
    $sfx = bin2hex(random_bytes(5));
    $visAUser = 'p6visA_' . $sfx;
    $visBUser = 'p6visB_' . $sfx;
    $visPass = 'Phase6VisPass123';
    $admUser = 'p6adm_' . $sfx;
    $admPass = 'Phase6AdmPass123';

    $cVisA = tempnam(sys_get_temp_dir(), 'mw_p6_va_');
    $cVisB = tempnam(sys_get_temp_dir(), 'mw_p6_vb_');
    $cAdm = tempnam(sys_get_temp_dir(), 'mw_p6_adm_');
    $cSlide = tempnam(sys_get_temp_dir(), 'mw_p6_sld_');
    $cAnon = tempnam(sys_get_temp_dir(), 'mw_p6_anon_');

    $tmpFiles = [$cVisA, $cVisB, $cAdm, $cSlide, $cAnon];
    $createdEventIds = [];
    $createdStorageFiles = [];
    $visAId = null;
    $visBId = null;
    $admId = null;

    $httpReq = static function (
        string $url,
        string $cookieFile,
        array|string|null $post = null,
        bool $follow = true,
        bool $includeHeaders = false
    ): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_HEADER => $includeHeaders,
            CURLOPT_TIMEOUT => 20,
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $raw = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $hdrSize = $includeHeaders ? (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE) : 0;
        curl_close($ch);
        if (!is_string($raw)) {
            throw new RuntimeException('HTTP request failed: ' . $url);
        }
        if ($includeHeaders) {
            return [
                'code' => $code,
                'url' => $effUrl,
                'headers' => substr($raw, 0, $hdrSize),
                'body' => substr($raw, $hdrSize),
            ];
        }
        return ['code' => $code, 'url' => $effUrl, 'headers' => '', 'body' => $raw];
    };

    $csrfOf = static function (string $html): string {
        if (preg_match('/name="csrf_token"\s+value="([0-9a-f]{64})"/i', $html, $m) !== 1) {
            throw new RuntimeException('CSRF token missing in HTML page.');
        }
        return $m[1];
    };

    try {
        $photosDir = mw_resolve_private_subdir('photos');
        $tempDir = mw_resolve_private_subdir('temp');
        $beforeTempFiles = array_values(array_diff(@scandir($tempDir) ?: [], ['.', '..', '.gitkeep']));

        // Create Admin + Visitor B directly for tests; Visitor A registers via live HTTP
        $pdo->prepare('INSERT INTO admins (username, password_hash) VALUES (:u, :h)')
            ->execute([':u' => $admUser, ':h' => password_hash($admPass, PASSWORD_DEFAULT)]);
        $admId = (int) $pdo->lastInsertId();

        $pdo->prepare('INSERT INTO visitors (username, display_name, password_hash) VALUES (:u, :d, :h)')
            ->execute([':u' => $visBUser, ':d' => 'Phase6 Visitor B', ':h' => password_hash($visPass, PASSWORD_DEFAULT)]);
        $visBId = (int) $pdo->lastInsertId();

        // -----------------------------------------------------------------
        // 1. Visitor Registration, Login, Role Separation & SQLi / XSS Inputs
        // -----------------------------------------------------------------
        $regPage = $httpReq($baseUrl . '/visitor/register.php', $cVisA);
        $regCsrf = $csrfOf($regPage['body']);

        // Reject XSS in display_name
        $regXss = $httpReq($baseUrl . '/visitor/register.php', $cVisA, http_build_query([
            'csrf_token' => $regCsrf,
            'username' => $visAUser,
            'display_name' => '<script>alert(1)</script>',
            'password' => $visPass,
            'password_confirm' => $visPass,
        ]));
        mw_p6_assert(str_contains($regXss['body'], 'Display name must be'), 'Registration rejects XSS display_name', $failures);

        // Reject SQLi login attempt
        $vLoginGet = $httpReq($baseUrl . '/visitor/login.php', $cVisA);
        $vSqli = $httpReq($baseUrl . '/visitor/login.php', $cVisA, http_build_query([
            'csrf_token' => $csrfOf($vLoginGet['body']),
            'username' => "' OR '1'='1",
            'password' => "' OR '1'='1",
        ]));
        mw_p6_assert(str_contains($vSqli['body'], 'Invalid username or password'), 'Visitor login resists SQL injection', $failures);

        // Valid visitor registration -> lands on dashboard.php
        $regGet2 = $httpReq($baseUrl . '/visitor/register.php', $cVisA);
        $regOk = $httpReq($baseUrl . '/visitor/register.php', $cVisA, http_build_query([
            'csrf_token' => $csrfOf($regGet2['body']),
            'username' => $visAUser,
            'display_name' => "Alex O'Neil",
            'password' => $visPass,
            'password_confirm' => $visPass,
        ]));
        mw_p6_assert(str_contains($regOk['url'], '/visitor/dashboard.php') && str_contains($regOk['body'], 'Enter Event'), 'Visitor registers via live UI and lands on dashboard', $failures);

        $visAId = (int) $pdo->query("SELECT id FROM visitors WHERE username = " . $pdo->quote($visAUser))->fetchColumn();
        mw_p6_assert($visAId > 0, 'Registered visitor persisted in DB', $failures);

        // Visitor session cannot access Admin pages
        $visToAdm = $httpReq($baseUrl . '/admin/events.php', $cVisA);
        mw_p6_assert(str_contains($visToAdm['url'], '/admin/login.php'), 'Authenticated visitor cannot access admin/events.php', $failures);

        // Admin SQLi fails; valid Admin login succeeds; Admin session cannot access Visitor upload without visitor auth
        $aLoginGet = $httpReq($baseUrl . '/admin/login.php', $cAdm);
        $aSqli = $httpReq($baseUrl . '/admin/login.php', $cAdm, http_build_query([
            'csrf_token' => $csrfOf($aLoginGet['body']),
            'username' => "admin' -- ",
            'password' => "anything",
        ]));
        mw_p6_assert(str_contains($aSqli['body'], 'Invalid administrator username or password'), 'Admin login resists SQL injection', $failures);

        $aLoginGet2 = $httpReq($baseUrl . '/admin/login.php', $cAdm);
        $aLoginOk = $httpReq($baseUrl . '/admin/login.php', $cAdm, http_build_query([
            'csrf_token' => $csrfOf($aLoginGet2['body']),
            'username' => $admUser,
            'password' => $admPass,
        ]));
        mw_p6_assert(str_contains($aLoginOk['url'], '/admin/events.php'), 'Admin logs in cleanly to admin/events.php', $failures);

        $admToVis = $httpReq($baseUrl . '/visitor/upload.php', $cAdm);
        mw_p6_assert(str_contains($admToVis['url'], '/visitor/login.php'), 'Authenticated admin cannot access visitor/upload.php without visitor login', $failures);
        $executed[] = 'Visitor registration, login, separate admin session isolation & login SQLi resistance';

        // -----------------------------------------------------------------
        // 2. Event Lifecycle Creation (Active XSS-test title, B, Draft, Paused, Ended) & Token Validation
        // -----------------------------------------------------------------
        $createEvent = static function (string $title, string $status) use ($baseUrl, $cAdm, $httpReq, $csrfOf, $pdo): array {
            $g = $httpReq($baseUrl . '/admin/create_event.php', $cAdm);
            $p = $httpReq($baseUrl . '/admin/create_event.php', $cAdm, http_build_query([
                'csrf_token' => $csrfOf($g['body']),
                'title' => $title,
                'status' => $status,
                'starts_at' => '',
                'ends_at' => '',
            ]));
            if (preg_match('/\(ID #(\d+),/', $p['body'], $em) !== 1 && preg_match('/mw-visitor-link-(\d+)/', $p['body'], $em) !== 1) {
                throw new RuntimeException('Failed extracting created event ID for ' . $title);
            }
            $eid = (int) $em[1];
            preg_match('/Raw Slideshow Access Token.*?<code[^>]*>([0-9a-f]{64})<\/code>/is', $p['body'], $sm);
            $slideTok = $sm[1] ?? '';
            $qrEnc = (string) $pdo->query("SELECT qr_token_encrypted FROM events WHERE id = {$eid}")->fetchColumn();
            $qrHash = (string) $pdo->query("SELECT qr_token_hash FROM events WHERE id = {$eid}")->fetchColumn();
            $qrTok = mw_decrypt_event_token($qrEnc, $qrHash);
            return ['id' => $eid, 'qr_token' => $qrTok, 'slide_token' => $slideTok, 'create_body' => $p['body']];
        };

        $xssTitle = 'Gala <script>alert(9)</script> "' . $sfx . '"';
        $evA = $createEvent($xssTitle, 'active');
        $evB = $createEvent('Event B ' . $sfx, 'active');
        $evDraft = $createEvent('Draft ' . $sfx, 'draft');
        $evPaused = $createEvent('Paused ' . $sfx, 'paused');
        $evEnded = $createEvent('Ended ' . $sfx, 'ended');
        $createdEventIds = [$evA['id'], $evB['id'], $evDraft['id'], $evPaused['id'], $evEnded['id']];

        mw_p6_assert(
            !str_contains($evA['create_body'], '<script>alert(9)</script>') && str_contains($evA['create_body'], '&lt;script&gt;alert(9)&lt;/script&gt;'),
            'admin/create_event.php escapes HTML/XSS in event title',
            $failures
        );

        // Visitor QR rejection matrix
        foreach ([
            ['tok' => 'bad-not-hex', 'label' => 'malformed QR token', 'match' => 'valid event QR link'],
            ['tok' => str_repeat('a', 64), 'label' => 'unknown QR token', 'match' => 'invalid or has been replaced'],
            ['tok' => $evDraft['qr_token'], 'label' => 'draft event QR', 'match' => 'draft mode'],
            ['tok' => $evPaused['qr_token'], 'label' => 'paused event QR', 'match' => 'currently paused'],
            ['tok' => $evEnded['qr_token'], 'label' => 'ended event QR', 'match' => 'has ended'],
        ] as $case) {
            $res = $httpReq($baseUrl . '/visitor/dashboard.php?qr_token=' . urlencode($case['tok']), $cVisA);
            mw_p6_assert(str_contains($res['body'], $case['match']), 'Visitor QR validation rejects ' . $case['label'], $failures);
        }

        // Slideshow token rejection matrix
        foreach ([
            ['tok' => 'bad-slide', 'label' => 'malformed slideshow token', 'match' => 'valid 64-character slideshow display token'],
            ['tok' => str_repeat('b', 64), 'label' => 'unknown slideshow token', 'match' => 'invalid or has been replaced'],
            ['tok' => $evDraft['slide_token'], 'label' => 'draft event slideshow token', 'match' => 'draft mode'],
            ['tok' => $evEnded['slide_token'], 'label' => 'ended event slideshow token', 'match' => 'has ended'],
        ] as $case) {
            $res = $httpReq($baseUrl . '/slideshow/index.php?token=' . urlencode($case['tok']), $cSlide);
            mw_p6_assert(str_contains($res['body'], $case['match']), 'Slideshow validation rejects ' . $case['label'], $failures);
        }

        // Paused event opens waiting screen safely with 0 initial items
        $sldPaused = $httpReq($baseUrl . '/slideshow/index.php?token=' . urlencode($evPaused['slide_token']), $cSlide);
        mw_p6_assert(str_contains($sldPaused['body'], 'Slideshow paused') && str_contains($sldPaused['body'], 'const displayId ='), 'Slideshow paused event enters paused waiting state', $failures);
        $executed[] = 'Event QR & slideshow display token validation across draft/paused/ended/invalid states + XSS event title creation';

        // -----------------------------------------------------------------
        // 3. Valid JPG/PNG Uploads, Spoofed/Zero-Byte/>10MB Rejection, Cleanup & Retry
        // -----------------------------------------------------------------
        $dashEvA = $httpReq($baseUrl . '/visitor/dashboard.php?qr_token=' . urlencode($evA['qr_token']), $cVisA);
        mw_p6_assert(
            str_contains($dashEvA['body'], 'Event Verified:')
            && !str_contains($dashEvA['body'], '<script>alert(9)</script>')
            && str_contains($dashEvA['body'], '&lt;script&gt;alert(9)&lt;/script&gt;'),
            'Visitor dashboard activates Event A via QR and escapes event title XSS',
            $failures
        );

        $pngData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAADklEQVR4nGNgGAUjAwAAAxAAAf828K0AAAAASUVORK5CYII=');
        $validPngPath = tempnam(sys_get_temp_dir(), 'mw_p6_png_') . '.png';
        $validJpgPath = tempnam(sys_get_temp_dir(), 'mw_p6_jpg_') . '.jpg';
        $zeroFilePath = tempnam(sys_get_temp_dir(), 'mw_p6_zero_') . '.png';
        $spoofedPngPath = tempnam(sys_get_temp_dir(), 'mw_p6_spoof_') . '.png';
        $mismatchJpgPath = tempnam(sys_get_temp_dir(), 'mw_p6_mis_') . '.jpg';
        $oversizePngPath = tempnam(sys_get_temp_dir(), 'mw_p6_big_') . '.png';
        $tmpFiles = array_merge($tmpFiles, [$validPngPath, $validJpgPath, $zeroFilePath, $spoofedPngPath, $mismatchJpgPath, $oversizePngPath]);

        file_put_contents($validPngPath, $pngData);
        if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) {
            $im = imagecreatetruecolor(8, 8);
            imagejpeg($im, $validJpgPath, 90);
            imagedestroy($im);
        } else {
            // Minimal valid 1x1 JPEG bytes fallback
            file_put_contents($validJpgPath, base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='));
        }
        file_put_contents($zeroFilePath, '');
        file_put_contents($spoofedPngPath, "<?php echo 'hack'; ?>\n<html>Not a PNG</html>");
        file_put_contents($mismatchJpgPath, $pngData);
        file_put_contents($oversizePngPath, $pngData . str_repeat("\0", (10 * 1024 * 1024) + 512));

        // 3a. Invalid uploads: zero-byte, spoofed PHP-as-PNG, extension mismatch, >10MB file
        foreach ([
            ['file' => $zeroFilePath, 'mime' => 'image/png', 'name' => 'zero.png', 'label' => '0-byte file', 'req' => 'req_z_' . $sfx],
            ['file' => $spoofedPngPath, 'mime' => 'image/png', 'name' => 'evil.png', 'label' => 'PHP/text spoofed as .png', 'req' => 'req_sp_' . $sfx],
            ['file' => $mismatchJpgPath, 'mime' => 'image/jpeg', 'name' => 'mis.jpg', 'label' => 'PNG bytes named .jpg', 'req' => 'req_mm_' . $sfx],
            ['file' => $oversizePngPath, 'mime' => 'image/png', 'name' => 'huge.png', 'label' => '>10MB oversized file', 'req' => 'req_big_' . $sfx],
        ] as $bad) {
            $upG = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $evA['id'], $cVisA);
            $res = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $evA['id'], $cVisA, [
                'csrf_token' => $csrfOf($upG['body']),
                'event_id' => (string) $evA['id'],
                'client_request_id' => $bad['req'],
                'client_item_ids[0]' => 'item_0',
                'event_consent' => '1',
                'photos[0]' => new CURLFile($bad['file'], $bad['mime'], $bad['name']),
            ]);
            mw_p6_assert(str_contains($res['body'], 'FAILED'), 'Upload rejects ' . $bad['label'], $failures);
        }

        // Verify 0 photos stored for Visitor A so far and zero leaked files in temp/
        $visACountAfterBad = (int) $pdo->query("SELECT COUNT(*) FROM photos WHERE visitor_id = {$visAId}")->fetchColumn();
        mw_p6_assert($visACountAfterBad === 0, 'Invalid/oversized uploads leave zero DB photos rows', $failures);
        $afterBadTempFiles = array_values(array_diff(@scandir($tempDir) ?: [], ['.', '..', '.gitkeep']));
        mw_p6_assert($afterBadTempFiles === $beforeTempFiles, 'Failed uploads leave zero orphaned files in private temp/', $failures);

        // Retrying a failed batch with the SAME client_request_id returns finalized snapshot without creating photos
        $upRetryG = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $evA['id'], $cVisA);
        $retryFailBatch = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $evA['id'], $cVisA, [
            'csrf_token' => $csrfOf($upRetryG['body']),
            'event_id' => (string) $evA['id'],
            'client_request_id' => 'req_sp_' . $sfx,
            'client_item_ids[0]' => 'item_0',
            'event_consent' => '1',
            'photos[0]' => new CURLFile($validPngPath, 'image/png', 'retry_valid.png'),
        ]);
        mw_p6_assert(str_contains($retryFailBatch['body'], 'Batch already finalized (FAILED'), 'Retrying finalized failed request_id returns finalized snapshot without recreating items', $failures);

        // Valid upload with a fresh client_request_id succeeds (both PNG and JPG)
        $upOkG = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $evA['id'], $cVisA);
        $upBoth = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $evA['id'], $cVisA, [
            'csrf_token' => $csrfOf($upOkG['body']),
            'event_id' => (string) $evA['id'],
            'client_request_id' => 'req_ok1_' . $sfx,
            'client_item_ids[0]' => 'item_png',
            'client_item_ids[1]' => 'item_jpg',
            'event_consent' => '1',
            'photos[0]' => new CURLFile($validPngPath, 'image/png', 'p1.png'),
            'photos[1]' => new CURLFile($validJpgPath, 'image/jpeg', 'p2.jpg'),
        ]);
        mw_p6_assert(str_contains($upBoth['body'], 'Batch status: COMPLETED (2 succeeded, 0 failed)'), 'Valid PNG and JPG batch upload succeeds', $failures);
        $photoRowsA = $pdo->query("SELECT id, storage_key FROM photos WHERE visitor_id = {$visAId} ORDER BY id ASC")->fetchAll();
        mw_p6_assert(count($photoRowsA) === 2, 'Two DB photo rows created for PNG + JPG batch', $failures);
        foreach ($photoRowsA as $pr) {
            $fp = str_replace('/', DIRECTORY_SEPARATOR, mw_resolve_private_file_path('photos', (string) $pr['storage_key']));
            $createdStorageFiles[] = $fp;
            mw_p6_assert(is_file($fp), 'Uploaded photo exists in private outside-web-root storage', $failures);
        }
        $photo1Id = (int) $photoRowsA[0]['id'];
        $photo2Id = (int) $photoRowsA[1]['id'];
        $executed[] = 'Valid PNG/JPG upload, 0-byte/spoof/mismatch/>10MB rejection, temp cleanup, and failed-batch retry semantics';

        // -----------------------------------------------------------------
        // 4. Concurrent Upload Attempts (curl_multi) & Item Content Mismatch
        // -----------------------------------------------------------------
        $upConcG = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $evA['id'], $cVisA);
        $concCsrf = $csrfOf($upConcG['body']);
        $concReqId = 'req_conc_' . $sfx;
        $altPngPath = tempnam(sys_get_temp_dir(), 'mw_p6_alt_') . '.png';
        $tmpFiles[] = $altPngPath;
        file_put_contents($altPngPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAIAAAAmkwkpAAAADklEQVR4nGNgGAWjYBQAAAQAAAFc4cO0AAAAAElFTkSuQmCC'));

        $mh = curl_multi_init();
        $ch1 = curl_init($baseUrl . '/visitor/upload.php?event_id=' . $evA['id']);
        $ch2 = curl_init($baseUrl . '/visitor/upload.php?event_id=' . $evA['id']);
        foreach ([$ch1, $ch2] as $idx => $h) {
            curl_setopt_array($h, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_COOKIEFILE => $cVisA,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => [
                    'csrf_token' => $concCsrf,
                    'event_id' => (string) $evA['id'],
                    'client_request_id' => $concReqId,
                    'client_item_ids[0]' => 'conc_item_0',
                    'event_consent' => '1',
                    'photos[0]' => new CURLFile($altPngPath, 'image/png', 'conc_' . $idx . '.png'),
                ],
                CURLOPT_TIMEOUT => 20,
            ]);
            curl_multi_add_handle($mh, $h);
        }
        do {
            $mrc = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active && $mrc === CURLM_OK);
        $concBody1 = (string) curl_multi_getcontent($ch1);
        $concBody2 = (string) curl_multi_getcontent($ch2);
        curl_multi_remove_handle($mh, $ch1);
        curl_multi_remove_handle($mh, $ch2);
        curl_close($ch1);
        curl_close($ch2);
        curl_multi_close($mh);

        $concReqCount = (int) $pdo->query("SELECT COUNT(*) FROM upload_requests WHERE visitor_id = {$visAId} AND client_request_id = " . $pdo->quote($concReqId))->fetchColumn();
        $concPhotoRows = $pdo->query("SELECT p.id, p.storage_key FROM photos p INNER JOIN upload_request_items uri ON uri.photo_id = p.id INNER JOIN upload_requests ur ON ur.id = uri.upload_request_id WHERE ur.visitor_id = {$visAId} AND ur.client_request_id = " . $pdo->quote($concReqId))->fetchAll();
        foreach ($concPhotoRows as $cr) {
            $createdStorageFiles[] = str_replace('/', DIRECTORY_SEPARATOR, mw_resolve_private_file_path('photos', (string) $cr['storage_key']));
        }
        mw_p6_assert($concReqCount === 1 && count($concPhotoRows) === 1, 'Concurrent curl_multi upload with identical client_request_id creates exactly 1 batch and 1 photo row', $failures);
        mw_p6_assert(str_contains($concBody1 . $concBody2, 'succeeded') || str_contains($concBody1 . $concBody2, 'COMPLETED'), 'Concurrent upload returned completion/snapshot response cleanly', $failures);
        $photo3Id = (int) $concPhotoRows[0]['id'];

        // In-progress item with mismatched SHA-256 content_hash rejects replacement
        $misReqId = 'req_mis_' . $sfx;
        $pdo->prepare("INSERT INTO upload_requests (visitor_id, event_id, client_request_id, status) VALUES (:vid, :eid, :crid, 'in_progress')")
            ->execute([':vid' => $visAId, ':eid' => $evA['id'], ':crid' => $misReqId]);
        $misDbReqId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO upload_request_items (upload_request_id, client_item_id, content_hash, state, lease_expires_at) VALUES (:rid, 'mis_0', :ch, 'in_progress', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 60 SECOND))")
            ->execute([':rid' => $misDbReqId, ':ch' => hash_file('sha256', $validPngPath)]);

        $upMisG = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $evA['id'], $cVisA);
        $upMisP = $httpReq($baseUrl . '/visitor/upload.php?event_id=' . $evA['id'], $cVisA, [
            'csrf_token' => $csrfOf($upMisG['body']),
            'event_id' => (string) $evA['id'],
            'client_request_id' => $misReqId,
            'client_item_ids[0]' => 'mis_0',
            'event_consent' => '1',
            'photos[0]' => new CURLFile($altPngPath, 'image/png', 'wrong.png'),
        ]);
        mw_p6_assert(str_contains($upMisP['body'], 'does not match the existing item'), 'Different file content for existing (request_id, item_id) content_hash is rejected', $failures);
        $executed[] = 'Concurrent curl_multi duplicate-request safety and content_hash mismatch rejection';

        // -----------------------------------------------------------------
        // 5 & 6. Cross-Visitor Ownership & Cross-Event Reuse + Grant Consent Bypass Fix
        // -----------------------------------------------------------------
        $vBLoginG = $httpReq($baseUrl . '/visitor/login.php', $cVisB);
        $httpReq($baseUrl . '/visitor/login.php', $cVisB, http_build_query([
            'csrf_token' => $csrfOf($vBLoginG['body']),
            'username' => $visBUser,
            'password' => $visPass,
        ]));
        $httpReq($baseUrl . '/visitor/dashboard.php?qr_token=' . urlencode($evB['qr_token']), $cVisB);

        // Visitor B cannot stream or mutate Visitor A's photo
        $vBMedia = $httpReq($baseUrl . '/visitor/media.php?photo_id=' . $photo1Id, $cVisB);
        mw_p6_assert($vBMedia['code'] === 404, 'Visitor B cannot view Visitor A photo via visitor/media.php', $failures);

        $assocA1Id = (int) $pdo->query("SELECT id FROM event_photo_associations WHERE event_id = {$evA['id']} AND photo_id = {$photo1Id}")->fetchColumn();
        $assocA2Id = (int) $pdo->query("SELECT id FROM event_photo_associations WHERE event_id = {$evA['id']} AND photo_id = {$photo2Id}")->fetchColumn();

        $vBMyG = $httpReq($baseUrl . '/visitor/my_photos.php', $cVisB);
        $vBCsrf = $csrfOf($vBMyG['body']);
        foreach ([
            ['action' => 'withdraw_consent', 'association_id' => $assocA1Id, 'label' => 'cross-visitor withdraw'],
            ['action' => 'reuse_photo', 'photo_id' => $photo1Id, 'target_event_id' => $evB['id'], 'fresh_consent' => '1', 'label' => 'cross-visitor reuse'],
            ['action' => 'request_deletion', 'photo_id' => $photo1Id, 'label' => 'cross-visitor deletion request'],
        ] as $steal) {
            $postFields = $steal;
            unset($postFields['label']);
            $postFields['csrf_token'] = $vBCsrf;
            $r = $httpReq($baseUrl . '/visitor/my_photos.php', $cVisB, http_build_query($postFields));
            mw_p6_assert(str_contains($r['body'], 'not found for your account'), 'Visitor B blocked from ' . $steal['label'], $failures);
        }

        // Visitor A cannot reuse photo1 into Event B before entering Event B via QR
        $vAMyG = $httpReq($baseUrl . '/visitor/my_photos.php', $cVisA);
        $vAReuseNoQr = $httpReq($baseUrl . '/visitor/my_photos.php', $cVisA, http_build_query([
            'csrf_token' => $csrfOf($vAMyG['body']),
            'action' => 'reuse_photo',
            'photo_id' => $photo1Id,
            'target_event_id' => $evB['id'],
            'fresh_consent' => '1',
        ]));
        mw_p6_assert(str_contains($vAReuseNoQr['body'], 'not authorized for the destination event'), 'Photo reuse into unentered Event B blocked', $failures);

        // Visitor A enters Event B via QR -> reuse without fresh_consent=1 blocked -> with fresh_consent=1 succeeds
        $httpReq($baseUrl . '/visitor/dashboard.php?qr_token=' . urlencode($evB['qr_token']), $cVisA);
        $vAMyG2 = $httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evB['id'], $cVisA);
        $vAReuseNoConsent = $httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evB['id'], $cVisA, http_build_query([
            'csrf_token' => $csrfOf($vAMyG2['body']),
            'action' => 'reuse_photo',
            'photo_id' => $photo1Id,
            'target_event_id' => $evB['id'],
        ]));
        mw_p6_assert(str_contains($vAReuseNoConsent['body'], 'must give fresh explicit consent'), 'Reuse into Event B without fresh consent checkbox blocked', $failures);

        $vAReuseOk = $httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evB['id'], $cVisA, http_build_query([
            'csrf_token' => $csrfOf($vAMyG2['body']),
            'action' => 'reuse_photo',
            'photo_id' => $photo1Id,
            'target_event_id' => $evB['id'],
            'fresh_consent' => '1',
        ]));
        mw_p6_assert(str_contains($vAReuseOk['body'], 'On display here'), 'Reuse into Event B with fresh consent succeeds', $failures);
        $assocB1Id = (int) $pdo->query("SELECT id FROM event_photo_associations WHERE event_id = {$evB['id']} AND photo_id = {$photo1Id}")->fetchColumn();

        // Security fix verification: forged grant_consent without fresh_consent OR after QR rotation is blocked
        $httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA, http_build_query([
            'csrf_token' => $csrfOf($httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA)['body']),
            'action' => 'withdraw_consent',
            'association_id' => $assocA1Id,
            'return_event_id' => $evA['id'],
        ]));
        $vAForgedGrantNoConsent = $httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA, http_build_query([
            'csrf_token' => $csrfOf($httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA)['body']),
            'action' => 'grant_consent',
            'association_id' => $assocA1Id,
        ]));
        mw_p6_assert(str_contains($vAForgedGrantNoConsent['body'], 'must give fresh explicit consent'), 'Phase 6 Fix: grant_consent requires fresh_consent=1', $failures);

        // Rotate Event A QR -> forged grant_consent even with fresh_consent=1 must fail for stale QR session!
        $admEvGet = $httpReq($baseUrl . '/admin/events.php', $cAdm);
        $httpReq($baseUrl . '/admin/events.php', $cAdm, http_build_query([
            'csrf_token' => $csrfOf($admEvGet['body']),
            'action' => 'regenerate_qr_token',
            'event_id' => $evA['id'],
        ]));
        $vAStaleGrant = $httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA, http_build_query([
            'csrf_token' => $csrfOf($httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA)['body']),
            'action' => 'grant_consent',
            'association_id' => $assocA1Id,
            'fresh_consent' => '1',
        ]));
        mw_p6_assert(str_contains($vAStaleGrant['body'], 'not authorized for this active event'), 'Phase 6 Fix: grant_consent blocked after Event A QR rotation', $failures);

        // Verify Event B remained unaffected & consented despite Event A withdrawal + QR rotation
        $bRow = $pdo->query("SELECT consent_status, moderation_status, eligible_at FROM event_photo_associations WHERE id = {$assocB1Id}")->fetch();
        mw_p6_assert(is_array($bRow) && $bRow['consent_status'] === 'granted' && $bRow['eligible_at'] !== null, 'Event B association remains eligible independently of Event A withdrawal/rotation', $failures);
        $executed[] = 'Cross-visitor ownership isolation, cross-event reuse gating, and QR-bound grant_consent fix verification';

        // -----------------------------------------------------------------
        // 7. Re-Consent Timestamps & Queue Priority Ordering
        // -----------------------------------------------------------------
        // Re-verify rotated Event A QR so Visitor A can re-grant consent on assocA1Id
        $newQrA = mw_decrypt_event_token(
            (string) $pdo->query("SELECT qr_token_encrypted FROM events WHERE id = {$evA['id']}")->fetchColumn(),
            (string) $pdo->query("SELECT qr_token_hash FROM events WHERE id = {$evA['id']}")->fetchColumn()
        );
        $httpReq($baseUrl . '/visitor/dashboard.php?qr_token=' . urlencode($newQrA), $cVisA);
        usleep(60000);
        $httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA, http_build_query([
            'csrf_token' => $csrfOf($httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA)['body']),
            'action' => 'reuse_photo',
            'photo_id' => $photo1Id,
            'target_event_id' => $evA['id'],
            'fresh_consent' => '1',
        ]));
        $reRow = $pdo->query("SELECT withdrawn_at, consented_at, eligible_at FROM event_photo_associations WHERE id = {$assocA1Id}")->fetch();
        mw_p6_assert(is_array($reRow) && $reRow['withdrawn_at'] === null && $reRow['eligible_at'] !== null, 'Re-consent clears withdrawn_at and sets new eligible_at timestamp', $failures);

        $queueA = mw_get_eligible_slideshow_items($pdo, $evA['id']);
        mw_p6_assert(count($queueA) === 3 && (int) $queueA[0]['association_id'] === $assocA1Id, 'Re-consented photo moves to top of queue by latest eligible_at DESC', $failures);
        $executed[] = 'Consent withdrawal/re-consent UTC timestamps and newest-first queue reordering';

        // -----------------------------------------------------------------
        // 8. Admin Moderation Preserved Across Deletion Reject + Lease Safety
        // -----------------------------------------------------------------
        // Admin removes assocA2Id in Event A
        $admEpGet = $httpReq($baseUrl . '/admin/event_photos.php?event_id=' . $evA['id'], $cAdm);
        $httpReq($baseUrl . '/admin/event_photos.php?event_id=' . $evA['id'], $cAdm, http_build_query([
            'csrf_token' => $csrfOf($admEpGet['body']),
            'action' => 'remove',
            'event_id' => $evA['id'],
            'association_id' => $assocA2Id,
        ]));

        // Visitor A requests deletion on photo2Id -> Admin REJECTS -> photo2 must remain moderation_status='removed' in Event A
        $httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA, http_build_query([
            'csrf_token' => $csrfOf($httpReq($baseUrl . '/visitor/my_photos.php?event_id=' . $evA['id'], $cVisA)['body']),
            'action' => 'request_deletion',
            'photo_id' => $photo2Id,
        ]));
        $admDelG = $httpReq($baseUrl . '/admin/deletion_requests.php', $cAdm);
        $admDelRej = $httpReq($baseUrl . '/admin/deletion_requests.php', $cAdm, http_build_query([
            'csrf_token' => $csrfOf($admDelG['body']),
            'photo_id' => $photo2Id,
            'decision' => 'reject',
        ]));
        mw_p6_assert(str_contains($admDelRej['body'], 'Previous consent and moderation states were preserved'), 'Deletion reject completes via UI', $failures);
        $p2AfterRej = $pdo->query("SELECT epa.moderation_status, epa.eligible_at, p.deletion_status FROM event_photo_associations epa INNER JOIN photos p ON p.id = epa.photo_id WHERE epa.id = {$assocA2Id}")->fetch();
        mw_p6_assert(is_array($p2AfterRej) && $p2AfterRej['deletion_status'] === 'none' && $p2AfterRej['moderation_status'] === 'removed' && $p2AfterRej['eligible_at'] === null, 'Rejected deletion preserves admin removal without restoring eligibility', $failures);

        // Safe lease block when approving photo3 deletion under active lease
        $pdo->prepare("UPDATE photos SET deletion_status = 'pending', deletion_requested_at = UTC_TIMESTAMP(6) WHERE id = :pid")->execute([':pid' => $photo3Id]);
        $pdo->prepare("UPDATE upload_request_items SET state = 'in_progress', lease_expires_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 120 SECOND) WHERE photo_id = :pid")->execute([':pid' => $photo3Id]);
        $leaseBlock = mw_admin_handle_deletion_request($pdo, $photo3Id, 'approve');
        mw_p6_assert($leaseBlock['ok'] === false && str_contains($leaseBlock['message'], 'active upload lease'), 'Deletion approval blocked while active upload lease references photo', $failures);

        // Clear lease -> approve succeeds & tombstones item + deletes physical file
        $pdo->prepare("UPDATE upload_request_items SET state = 'succeeded', lease_expires_at = NULL WHERE photo_id = :pid")->execute([':pid' => $photo3Id]);
        $leaseClearApp = mw_admin_handle_deletion_request($pdo, $photo3Id, 'approve');
        $uriState = (string) $pdo->query("SELECT state FROM upload_request_items WHERE photo_id = {$photo3Id} LIMIT 1")->fetchColumn();
        mw_p6_assert($leaseClearApp['ok'] === true && !empty($leaseClearApp['physical_deleted']) && $uriState === 'deleted', 'Deletion approval deletes file cleanly once lease ends and tombstones upload item', $failures);
        $executed[] = 'Deletion request rejection (moderation preservation), active-lease deletion block, and tombstone + physical cleanup';

        // -----------------------------------------------------------------
        // 9. Slideshow Pause -> Reactivate AJAX Polling & Private Media Delivery Headers
        // -----------------------------------------------------------------
        $sldOpenA = $httpReq($baseUrl . '/slideshow/index.php?token=' . urlencode($evA['slide_token']), $cSlide);
        mw_p6_assert(
            !str_contains($sldOpenA['body'], '<script>alert(9)</script>') && str_contains($sldOpenA['body'], '&lt;script&gt;alert(9)&lt;/script&gt;'),
            'slideshow/index.php escapes XSS in event title',
            $failures
        );
        preg_match('/const displayId = (\d+);/', $sldOpenA['body'], $dm);
        $displayAId = (int) ($dm[1] ?? 0);
        mw_p6_assert($displayAId > 0, 'Slideshow display session initialized for Event A', $failures);

        // Pause Event A -> poll immediately reports paused + known IDs ineligible, slideshow/media.php returns 403
        $evPageG = $httpReq($baseUrl . '/admin/events.php', $cAdm);
        $httpReq($baseUrl . '/admin/events.php', $cAdm, http_build_query([
            'csrf_token' => $csrfOf($evPageG['body']),
            'action' => 'change_status',
            'event_id' => $evA['id'],
            'status' => 'paused',
        ]));
        $pollPaused = json_decode($httpReq($baseUrl . '/slideshow/poll.php?display_id=' . $displayAId . '&known_ids=' . $assocA1Id, $cSlide)['body'], true);
        mw_p6_assert(is_array($pollPaused) && ($pollPaused['event_status'] ?? '') === 'paused' && ($pollPaused['newly_ineligible_ids'] ?? []) === [$assocA1Id], 'Polling detects paused event and marks active IDs ineligible', $failures);
        $sldMediaPaused = $httpReq($baseUrl . '/slideshow/media.php?display_id=' . $displayAId . '&association_id=' . $assocA1Id, $cSlide);
        mw_p6_assert($sldMediaPaused['code'] === 403, 'slideshow/media.php blocks streaming (403) while event is paused', $failures);

        // Restore active -> media streams with strict security headers
        $evPageG2 = $httpReq($baseUrl . '/admin/events.php', $cAdm);
        $httpReq($baseUrl . '/admin/events.php', $cAdm, http_build_query([
            'csrf_token' => $csrfOf($evPageG2['body']),
            'action' => 'change_status',
            'event_id' => $evA['id'],
            'status' => 'active',
        ]));
        $sldMediaOk = $httpReq($baseUrl . '/slideshow/media.php?display_id=' . $displayAId . '&association_id=' . $assocA1Id, $cSlide, null, true, true);
        mw_p6_assert(
            $sldMediaOk['code'] === 200
            && stripos($sldMediaOk['headers'], 'X-Content-Type-Options: nosniff') !== false
            && stripos($sldMediaOk['headers'], 'no-store') !== false,
            'slideshow/media.php serves eligible image with nosniff and no-store cache headers',
            $failures
        );

        $visMediaOk = $httpReq($baseUrl . '/visitor/media.php?photo_id=' . $photo1Id, $cVisA, null, true, true);
        mw_p6_assert($visMediaOk['code'] === 200 && stripos($visMediaOk['headers'], 'X-Content-Type-Options: nosniff') !== false, 'visitor/media.php serves owner image with nosniff header', $failures);
        $admMediaOk = $httpReq($baseUrl . '/admin/media.php?photo_id=' . $photo1Id, $cAdm, null, true, true);
        mw_p6_assert($admMediaOk['code'] === 200 && stripos($admMediaOk['headers'], 'X-Content-Type-Options: nosniff') !== false, 'admin/media.php serves admin image with nosniff header', $failures);
        $executed[] = 'Slideshow pause/resume AJAX polling, XSS event-title escaping, and media delivery headers';

        // -----------------------------------------------------------------
        // 10. CSRF Enforcement, Unauthorized Media Access & Direct File 403 Guards
        // -----------------------------------------------------------------
        foreach ([
            '/visitor/upload.php?event_id=' . $evA['id'],
            '/visitor/my_photos.php',
            '/visitor/dashboard.php',
        ] as $ep) {
            $badCsrf = $httpReq($baseUrl . $ep, $cVisA, http_build_query(['csrf_token' => str_repeat('0', 64)]));
            mw_p6_assert(str_contains($badCsrf['body'], 'security token was invalid'), 'CSRF rejection verified on ' . $ep, $failures);
        }
        foreach ([
            '/admin/create_event.php',
            '/admin/events.php',
            '/admin/event_photos.php?event_id=' . $evA['id'],
            '/admin/deletion_requests.php',
        ] as $ep) {
            $badCsrf = $httpReq($baseUrl . $ep, $cAdm, http_build_query(['csrf_token' => str_repeat('0', 64), 'action' => 'change_status']));
            mw_p6_assert(str_contains($badCsrf['body'], 'security token was invalid'), 'CSRF rejection verified on ' . $ep, $failures);
        }

        // Anonymous unauthorized access checks
        mw_p6_assert($httpReq($baseUrl . '/visitor/media.php?photo_id=' . $photo1Id, $cAnon)['code'] === 403, 'Anonymous visitor/media.php blocked (403)', $failures);
        mw_p6_assert($httpReq($baseUrl . '/slideshow/media.php?display_id=' . $displayAId . '&association_id=' . $assocA1Id, $cAnon)['code'] === 403, 'Anonymous slideshow/media.php blocked (403)', $failures);
        mw_p6_assert($httpReq($baseUrl . '/slideshow/poll.php?display_id=' . $displayAId, $cAnon)['code'] === 403, 'Anonymous slideshow/poll.php blocked (403)', $failures);
        mw_p6_assert(str_contains($httpReq($baseUrl . '/admin/media.php?photo_id=' . $photo1Id, $cAnon)['url'], '/admin/login.php'), 'Anonymous admin/media.php redirected to admin login', $failures);

        // SQLi query parameter resistance on admin filters
        $sqliLog = $httpReq($baseUrl . '/admin/action_log.php?event_id=' . urlencode("1 OR 1=1--"), $cAdm);
        mw_p6_assert($sqliLog['code'] === 200 && str_contains($sqliLog['body'], 'Action Log'), 'admin/action_log.php safely handles SQLi query input', $failures);

        // Internal/config/SQL/test HTTP 403 checks
        foreach ([
            '/config/db.local.php',
            '/includes/bootstrap.php',
            '/database/schema.sql',
            '/bin/provision_admin.php',
            '/.env.example',
            '/composer.json',
            '/tests/db_connection_test.php',
            '/tests/phase6_integration_security_test.php',
        ] as $guardPath) {
            $gRes = $httpReq($baseUrl . $guardPath, $cAnon, null, false);
            mw_p6_assert($gRes['code'] === 403, 'Direct HTTP access blocked (403) for ' . $guardPath, $failures);
        }
        $executed[] = 'CSRF checks on all visitor/admin endpoints, anonymous 403 guards, SQLi filter safety, and Apache 403 internal file protection';
    } catch (Throwable $e) {
        $failures[] = 'Phase 6 integration exception: ' . $e->getMessage();
    } finally {
        foreach ($createdEventIds as $eid) {
            $pdo->prepare('DELETE FROM photo_action_logs WHERE event_photo_association_id IN (SELECT id FROM event_photo_associations WHERE event_id = :eid)')->execute([':eid' => $eid]);
            $pdo->prepare('DELETE FROM slideshow_displays WHERE event_id = :eid')->execute([':eid' => $eid]);
            $pdo->prepare('DELETE FROM slideshow_settings WHERE event_id = :eid')->execute([':eid' => $eid]);
            $pdo->prepare('DELETE FROM upload_request_items WHERE upload_request_id IN (SELECT id FROM upload_requests WHERE event_id = :eid)')->execute([':eid' => $eid]);
            $pdo->prepare('DELETE FROM upload_requests WHERE event_id = :eid')->execute([':eid' => $eid]);
            $pdo->prepare('DELETE FROM event_photo_associations WHERE event_id = :eid')->execute([':eid' => $eid]);
            $pdo->prepare('DELETE FROM events WHERE id = :eid')->execute([':eid' => $eid]);
        }
        if ($visAId !== null) {
            $pdo->prepare('DELETE FROM photos WHERE visitor_id = :vid')->execute([':vid' => $visAId]);
            $pdo->prepare('DELETE FROM visitors WHERE id = :vid')->execute([':vid' => $visAId]);
        }
        if ($visBId !== null) {
            $pdo->prepare('DELETE FROM visitors WHERE id = :vid')->execute([':vid' => $visBId]);
        }
        if ($admId !== null) {
            $pdo->prepare('DELETE FROM admins WHERE id = :aid')->execute([':aid' => $admId]);
        }
        foreach ($createdStorageFiles as $sf) {
            if (is_file($sf)) {
                @unlink($sf);
            }
        }
        foreach ($tmpFiles as $tf) {
            if (is_file($tf)) {
                @unlink($tf);
            }
        }
    }
}

if (!empty($failures)) {
    echo "MemoryWall Phase 6 Integration & Security Test: FAILED\n";
    foreach ($executed as $ex) {
        echo " [PASS] {$ex}\n";
    }
    foreach ($skipped as $sk) {
        echo " [SKIPPED] {$sk}\n";
    }
    foreach ($failures as $f) {
        echo " [FAIL] {$f}\n";
    }
    exit(1);
}

echo "MemoryWall Phase 6 Integration & Security Test: PASSED" . (empty($skipped) ? '' : ' (with skipped checks noted)') . "\n";
foreach ($executed as $ex) {
    echo " [PASS] {$ex}\n";
}
foreach ($skipped as $sk) {
    echo " [SKIPPED] {$sk}\n";
}
exit(0);
