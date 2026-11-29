<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

if (empty($_SESSION['mw_visitor_authenticated']) || empty($_SESSION['mw_visitor_id'])) {
    header('Location: login.php');
    exit;
}

$visitorId = mw_parse_positive_int($_SESSION['mw_visitor_id']);
if ($visitorId === null) {
    $_SESSION = [];
    header('Location: login.php');
    exit;
}

const MW_MAX_UPLOAD_BYTES = 10485760; // 10 MB per photo
const MW_MAX_BATCH_FILES = 15;
const MW_LEASE_SECONDS = 300; // 5-minute lease window

$consentStatement = 'I agree this photo may be shown on the slideshow of this event. This does not apply to any other event.';

$displayName = '';
$fatalError = '';
$batchFeedback = null;

/**
 * Normalizes $_FILES['photos'] into a list of individual file entries.
 *
 * @return array<int, array{client_item_id: string, name: string, type: string, tmp_name: string, error: int, size: int}>
 */
function mw_normalize_uploaded_files(array $fileBag, array $postedItemIds): array
{
    if (!isset($fileBag['name'])) {
        return [];
    }

    $items = [];
    if (is_array($fileBag['name'])) {
        $count = count($fileBag['name']);
        for ($i = 0; $i < $count; $i++) {
            $itemId = isset($postedItemIds[$i]) && is_string($postedItemIds[$i]) && trim($postedItemIds[$i]) !== ''
                ? substr(trim($postedItemIds[$i]), 0, 128)
                : 'item_' . ($i + 1);
            $items[] = [
                'client_item_id' => $itemId,
                'name' => is_string($fileBag['name'][$i] ?? null) ? (string) $fileBag['name'][$i] : '',
                'type' => is_string($fileBag['type'][$i] ?? null) ? (string) $fileBag['type'][$i] : '',
                'tmp_name' => is_string($fileBag['tmp_name'][$i] ?? null) ? (string) $fileBag['tmp_name'][$i] : '',
                'error' => isset($fileBag['error'][$i]) ? (int) $fileBag['error'][$i] : UPLOAD_ERR_NO_FILE,
                'size' => isset($fileBag['size'][$i]) ? (int) $fileBag['size'][$i] : 0,
            ];
        }
    } else {
        $itemId = isset($postedItemIds[0]) && is_string($postedItemIds[0]) && trim($postedItemIds[0]) !== ''
            ? substr(trim($postedItemIds[0]), 0, 128)
            : 'item_1';
        $items[] = [
            'client_item_id' => $itemId,
            'name' => is_string($fileBag['name'] ?? null) ? (string) $fileBag['name'] : '',
            'type' => is_string($fileBag['type'] ?? null) ? (string) $fileBag['type'] : '',
            'tmp_name' => is_string($fileBag['tmp_name'] ?? null) ? (string) $fileBag['tmp_name'] : '',
            'error' => isset($fileBag['error']) ? (int) $fileBag['error'] : UPLOAD_ERR_NO_FILE,
            'size' => isset($fileBag['size']) ? (int) $fileBag['size'] : 0,
        ];
    }

    return $items;
}

/**
 * Validates an uploaded image file strictly on the server (error, size, extension, MIME, image content).
 *
 * @return array{ok: bool, mime_type?: string, extension?: string, error_code?: string, message?: string}
 */
function mw_validate_image_upload(array $file): array
{
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError !== UPLOAD_ERR_OK) {
        return [
            'ok' => false,
            'error_code' => 'UPLOAD_ERR_' . $uploadError,
            'message' => 'File upload failed during transfer.',
        ];
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > MW_MAX_UPLOAD_BYTES) {
        return [
            'ok' => false,
            'error_code' => 'INVALID_SIZE',
            'message' => 'File size must be greater than 0 bytes and at most 10 MB.',
        ];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        return [
            'ok' => false,
            'error_code' => 'INVALID_UPLOAD_SOURCE',
            'message' => 'Uploaded temporary file could not be verified.',
        ];
    }

    $origName = (string) ($file['name'] ?? '');
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $extToMime = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    if (!array_key_exists($ext, $extToMime)) {
        return [
            'ok' => false,
            'error_code' => 'UNSUPPORTED_EXTENSION',
            'message' => 'Unsupported file extension. Allowed formats: JPG, JPEG, PNG, WEBP, GIF.',
        ];
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo !== false ? finfo_file($finfo, $tmpPath) : false;
    if ($finfo !== false) {
        finfo_close($finfo);
    }

    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    if (!is_string($detectedMime) || !in_array($detectedMime, $allowedMimes, true)) {
        return [
            'ok' => false,
            'error_code' => 'INVALID_MIME_TYPE',
            'message' => 'Actual file content does not match a supported image MIME type.',
        ];
    }

    if ($extToMime[$ext] !== $detectedMime) {
        return [
            'ok' => false,
            'error_code' => 'MIME_EXTENSION_MISMATCH',
            'message' => 'File extension does not match the detected image format.',
        ];
    }

    $imageInfo = @getimagesize($tmpPath);
    if (!is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
        return [
            'ok' => false,
            'error_code' => 'CORRUPT_IMAGE',
            'message' => 'File content is not a valid image.',
        ];
    }

    $canonicalExt = match ($detectedMime) {
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        default => '',
    };

    return [
        'ok' => true,
        'mime_type' => $detectedMime,
        'extension' => $canonicalExt,
    ];
}

/**
 * Safely removes a file if it exists.
 */
function mw_safe_unlink(?string $path): void
{
    if (is_string($path) && $path !== '' && is_file($path)) {
        @unlink($path);
    }
}

/**
 * Checks whether a PDOException represents a duplicate key constraint violation.
 */
function mw_is_duplicate_key_exception(PDOException $e): bool
{
    if ((string) $e->getCode() === '23000') {
        return true;
    }
    $driverCode = $e->errorInfo[1] ?? null;
    return (int) $driverCode === 1062;
}

/**
 * Stages an uploaded file into the private temp folder and computes its SHA-256 hash.
 *
 * @return array{ok: bool, temp_path?: string, sha256?: string, message?: string}
 */
function mw_stage_and_hash_upload(array $fileEntry): array
{
    $stageName = 'stage_' . bin2hex(random_bytes(12)) . '.tmp';
    $stagedTempPath = mw_resolve_private_file_path('temp', $stageName);

    if (!move_uploaded_file((string) $fileEntry['tmp_name'], $stagedTempPath)) {
        mw_safe_unlink($stagedTempPath);
        return [
            'ok' => false,
            'message' => 'Could not stage uploaded file temporarily.',
        ];
    }

    $hash = hash_file('sha256', $stagedTempPath);
    if (!is_string($hash) || $hash === '') {
        mw_safe_unlink($stagedTempPath);
        return [
            'ok' => false,
            'message' => 'Could not verify file content integrity.',
        ];
    }

    return [
        'ok' => true,
        'temp_path' => $stagedTempPath,
        'sha256' => $hash,
    ];
}

/**
 * Renews the worker's lease expiration and heartbeat timestamp while verifying lease ownership.
 */
function mw_renew_item_lease(PDO $pdo, int $itemRowId, string $leaseTokenHash, ?int $uploadRequestId = null): bool
{
    $nowUtcExpr = "DATE_ADD(UTC_TIMESTAMP(6), INTERVAL " . MW_LEASE_SECONDS . " SECOND)";
    $pdo->beginTransaction();
    try {
        if ($uploadRequestId === null) {
            $reqIdStmt = $pdo->prepare('SELECT upload_request_id FROM upload_request_items WHERE id = :id LIMIT 1');
            $reqIdStmt->execute([':id' => $itemRowId]);
            $reqIdRow = $reqIdStmt->fetch();
            $uploadRequestId = is_array($reqIdRow) ? (int) ($reqIdRow['upload_request_id'] ?? 0) : 0;
        }

        if ($uploadRequestId > 0) {
            $batchGate = mw_lock_batch_and_check_terminal($pdo, $uploadRequestId);
            if ($batchGate['terminal']) {
                $pdo->rollBack();
                return false;
            }
        }

        $lockItemStmt = $pdo->prepare(
            "SELECT id FROM upload_request_items
             WHERE id = :id
               AND state = 'in_progress'
               AND lease_token_hash = :lease_hash
               AND lease_expires_at IS NOT NULL
               AND lease_expires_at > UTC_TIMESTAMP(6)
             LIMIT 1 FOR UPDATE"
        );
        $lockItemStmt->execute([
            ':id' => $itemRowId,
            ':lease_hash' => $leaseTokenHash,
        ]);
        if ($lockItemStmt->fetch() === false) {
            $pdo->rollBack();
            return false;
        }

        $stmt = $pdo->prepare(
            "UPDATE upload_request_items
             SET lease_expires_at = {$nowUtcExpr},
                 lease_heartbeat_at = UTC_TIMESTAMP(6)
             WHERE id = :id
               AND state = 'in_progress'
               AND lease_token_hash = :lease_hash
               AND lease_expires_at IS NOT NULL
               AND lease_expires_at > UTC_TIMESTAMP(6)"
        );
        $stmt->execute([
            ':id' => $itemRowId,
            ':lease_hash' => $leaseTokenHash,
        ]);
        $renewed = $stmt->rowCount() > 0;
        $pdo->commit();
        return $renewed;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}

/**
 * Locks the parent upload_requests row first (consistent lock ordering before upload_request_items)
 * and checks whether the batch is already in a terminal state ('completed', 'partial_failed', 'failed').
 *
 * @return array{terminal: bool, status: string, items: array<int, array<string, mixed>>}
 */
function mw_lock_batch_and_check_terminal(PDO $pdo, int $uploadRequestId): array
{
    $reqStmt = $pdo->prepare('SELECT status FROM upload_requests WHERE id = :id LIMIT 1 FOR UPDATE');
    $reqStmt->execute([':id' => $uploadRequestId]);
    $reqRow = $reqStmt->fetch();
    $status = is_array($reqRow) ? (string) ($reqRow['status'] ?? 'in_progress') : 'in_progress';

    if (!in_array($status, ['completed', 'partial_failed', 'failed'], true)) {
        return [
            'terminal' => false,
            'status' => $status,
            'items' => [],
        ];
    }

    $itemsStmt = $pdo->prepare(
        'SELECT client_item_id, photo_id, content_hash, state, error_code
         FROM upload_request_items
         WHERE upload_request_id = :req_id
         ORDER BY id ASC
         FOR UPDATE'
    );
    $itemsStmt->execute([':req_id' => $uploadRequestId]);
    $rows = $itemsStmt->fetchAll();

    return [
        'terminal' => true,
        'status' => $status,
        'items' => is_array($rows) ? $rows : [],
    ];
}

/**
 * Formats a persisted terminal batch snapshot into a feedback payload without mutating any batch or item state.
 *
 * @param array<int, array<string, mixed>> $snapItems
 * @return array{type: string, summary: string, items: array<int, array{label: string, status: string, message: string}>}
 */
function mw_build_terminal_batch_feedback(string $snapStatus, array $snapItems): array
{
    $snapSucc = 0;
    $snapFail = 0;
    $snapFeedbackItems = [];
    foreach ($snapItems as $sr) {
        $sState = (string) ($sr['state'] ?? 'failed');
        $sLabel = (string) ($sr['client_item_id'] ?? 'item');
        if ($sState === 'succeeded') {
            $snapSucc++;
            $snapFeedbackItems[] = [
                'label' => $sLabel,
                'status' => 'succeeded',
                'message' => 'Previously completed in this finalized batch; start a new batch to upload different or additional photos.',
            ];
        } elseif ($sState === 'deleted') {
            $snapFail++;
            $snapFeedbackItems[] = [
                'label' => $sLabel,
                'status' => 'deleted',
                'message' => 'Previously deleted in this finalized batch and will not be recreated.',
            ];
        } else {
            $snapFail++;
            $errCode = (string) ($sr['error_code'] ?? '');
            $snapFeedbackItems[] = [
                'label' => $sLabel,
                'status' => 'failed',
                'message' => $errCode !== ''
                    ? 'Previously failed (' . $errCode . ') in this finalized batch; start a new batch to upload different or additional photos.'
                    : 'Previously failed in this finalized batch; start a new batch to upload different or additional photos.',
            ];
        }
    }

    return [
        'type' => $snapStatus === 'failed' ? 'error' : 'success',
        'summary' => sprintf(
            'Batch already finalized (%s: %d succeeded, %d failed). New items were not added; start a new upload batch to submit different or additional photos.',
            strtoupper($snapStatus),
            $snapSucc,
            $snapFail
        ),
        'items' => $snapFeedbackItems,
    ];
}

try {
    $pdo = mw_get_pdo();
    $vStmt = $pdo->prepare('SELECT display_name FROM visitors WHERE id = :id LIMIT 1');
    $vStmt->execute([':id' => $visitorId]);
    $vRow = $vStmt->fetch();
    if (!is_array($vRow)) {
        $_SESSION = [];
        header('Location: login.php');
        exit;
    }
    $displayName = (string) $vRow['display_name'];
    $_SESSION['mw_visitor_display_name'] = $displayName;
} catch (Throwable $e) {
    error_log('[MemoryWall Upload] Failed to verify visitor account.');
    $fatalError = 'Unable to load visitor account right now.';
}

// Determine requested event_id from POST or GET; never trust without DB verification
$candidateEventId = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $candidateEventId = mw_parse_positive_int($_POST['event_id'] ?? null);
} else {
    $candidateEventId = mw_parse_positive_int($_GET['event_id'] ?? ($_SESSION['mw_active_qr_event_id'] ?? null));
}

$eventRecord = null;
if ($fatalError === '' && $candidateEventId !== null) {
    try {
        $pdo = mw_get_pdo();
        $eStmt = $pdo->prepare('SELECT id, title, status, qr_token_hash FROM events WHERE id = :id LIMIT 1');
        $eStmt->execute([':id' => $candidateEventId]);
        $row = $eStmt->fetch();
        if (is_array($row)) {
            $eventRecord = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'status' => (string) $row['status'],
                'qr_token_hash' => (string) $row['qr_token_hash'],
            ];
        }
    } catch (Throwable $e) {
        error_log('[MemoryWall Upload] Event lookup error.');
        $fatalError = 'Unable to verify the selected event right now.';
    }
}

$authorizedEventTokens = isset($_SESSION['mw_authorized_event_tokens']) && is_array($_SESSION['mw_authorized_event_tokens'])
    ? $_SESSION['mw_authorized_event_tokens']
    : [];
$sessionEventTokenHash = ($candidateEventId !== null && isset($authorizedEventTokens[$candidateEventId]) && is_string($authorizedEventTokens[$candidateEventId]))
    ? $authorizedEventTokens[$candidateEventId]
    : null;
$eventAuthorizedForVisitor = is_array($eventRecord)
    && is_string($sessionEventTokenHash)
    && $sessionEventTokenHash !== ''
    && hash_equals((string) $eventRecord['qr_token_hash'], $sessionEventTokenHash);

$eventIsActive = $eventAuthorizedForVisitor && is_array($eventRecord) && $eventRecord['status'] === 'active';
$eventStatusMessage = '';
if ($fatalError === '') {
    if (!is_array($eventRecord)) {
        $eventStatusMessage = 'No event was selected or the event could not be found. Enter an active event from your dashboard first.';
    } elseif (!$eventAuthorizedForVisitor) {
        $eventStatusMessage = 'You are not authorized for this event or its QR access link has changed. Enter the event from your dashboard using a valid QR link or token.';
    } elseif ($eventRecord['status'] === 'draft') {
        $eventStatusMessage = 'This event is in draft status. Uploads are not allowed.';
    } elseif ($eventRecord['status'] === 'paused') {
        $eventStatusMessage = 'This event is currently paused. New uploads are blocked.';
    } elseif ($eventRecord['status'] === 'ended') {
        $eventStatusMessage = 'This event has ended. New uploads are blocked.';
    }
}

$clientRequestIdInput = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $fatalError === '') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $batchFeedback = [
            'type' => 'error',
            'summary' => 'Your session expired or the security token was invalid. Please try again.',
            'items' => [],
        ];
    } elseif (!$eventIsActive || !is_array($eventRecord)) {
        $batchFeedback = [
            'type' => 'error',
            'summary' => $eventStatusMessage !== '' ? $eventStatusMessage : 'Uploads are only allowed for active events.',
            'items' => [],
        ];
    } else {
        $rawReqId = mw_trim_string($_POST['client_request_id'] ?? '');
        if ($rawReqId === '' || preg_match('/^[A-Za-z0-9._-]{8,128}$/', $rawReqId) !== 1) {
            $rawReqId = 'req_' . bin2hex(random_bytes(16));
        }
        $clientRequestIdInput = $rawReqId;

        $consentChecked = isset($_POST['event_consent']) && (string) $_POST['event_consent'] === '1';
        if (!$consentChecked) {
            $batchFeedback = [
                'type' => 'error',
                'summary' => 'You must agree to the event-specific slideshow consent statement before uploading.',
                'items' => [],
            ];
        } else {
            $postedItemIds = isset($_POST['client_item_ids']) && is_array($_POST['client_item_ids'])
                ? $_POST['client_item_ids']
                : [];
            $files = isset($_FILES['photos']) && is_array($_FILES['photos'])
                ? mw_normalize_uploaded_files($_FILES['photos'], $postedItemIds)
                : [];

            if (empty($files)) {
                $batchFeedback = [
                    'type' => 'error',
                    'summary' => 'Please select at least one photo to upload.',
                    'items' => [],
                ];
            } elseif (count($files) > MW_MAX_BATCH_FILES) {
                $batchFeedback = [
                    'type' => 'error',
                    'summary' => 'You can upload at most ' . MW_MAX_BATCH_FILES . ' photos per submission.',
                    'items' => [],
                ];
            } else {
                try {
                    $pdo = mw_get_pdo();
                    mw_verify_private_storage_foundation();

                    $eventId = (int) $eventRecord['id'];
                    $uploadRequestId = null;
                    $eventConflict = false;

                    $terminalBatchSnapshot = null;

                    // Short transaction to get or create upload_requests safely under concurrent requests
                    try {
                        $pdo->beginTransaction();
                        $reqLookup = $pdo->prepare(
                            'SELECT id, event_id, status FROM upload_requests WHERE visitor_id = :visitor_id AND client_request_id = :client_request_id LIMIT 1 FOR UPDATE'
                        );
                        $reqLookup->execute([
                            ':visitor_id' => $visitorId,
                            ':client_request_id' => $clientRequestIdInput,
                        ]);
                        $existingReq = $reqLookup->fetch();

                        if (is_array($existingReq)) {
                            if ((int) $existingReq['event_id'] !== $eventId) {
                                $eventConflict = true;
                            } else {
                                $uploadRequestId = (int) $existingReq['id'];
                                $reqStatus = (string) ($existingReq['status'] ?? 'in_progress');
                                if (in_array($reqStatus, ['completed', 'partial_failed', 'failed'], true)) {
                                    $snapStmt = $pdo->prepare(
                                        'SELECT client_item_id, photo_id, content_hash, state, error_code
                                         FROM upload_request_items
                                         WHERE upload_request_id = :req_id
                                         ORDER BY id ASC'
                                    );
                                    $snapStmt->execute([':req_id' => $uploadRequestId]);
                                    $snapRows = $snapStmt->fetchAll();
                                    $terminalBatchSnapshot = [
                                        'status' => $reqStatus,
                                        'items' => is_array($snapRows) ? $snapRows : [],
                                    ];
                                }
                            }
                        } else {
                            $insReq = $pdo->prepare(
                                "INSERT INTO upload_requests (visitor_id, event_id, client_request_id, status) VALUES (:visitor_id, :event_id, :client_request_id, 'in_progress')"
                            );
                            $insReq->execute([
                                ':visitor_id' => $visitorId,
                                ':event_id' => $eventId,
                                ':client_request_id' => $clientRequestIdInput,
                            ]);
                            $uploadRequestId = (int) $pdo->lastInsertId();
                        }
                        $pdo->commit();
                    } catch (PDOException $dupErr) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        if (!mw_is_duplicate_key_exception($dupErr)) {
                            throw $dupErr;
                        }
                        // Another concurrent request inserted the same (visitor_id, client_request_id)
                        $pdo->beginTransaction();
                        $reqRetry = $pdo->prepare(
                            'SELECT id, event_id, status FROM upload_requests WHERE visitor_id = :visitor_id AND client_request_id = :client_request_id LIMIT 1 FOR UPDATE'
                        );
                        $reqRetry->execute([
                            ':visitor_id' => $visitorId,
                            ':client_request_id' => $clientRequestIdInput,
                        ]);
                        $existingReq = $reqRetry->fetch();

                        if (is_array($existingReq) && (int) $existingReq['event_id'] === $eventId) {
                            $uploadRequestId = (int) $existingReq['id'];
                            $reqStatus = (string) ($existingReq['status'] ?? 'in_progress');
                            if (in_array($reqStatus, ['completed', 'partial_failed', 'failed'], true)) {
                                $snapStmt = $pdo->prepare(
                                    'SELECT client_item_id, photo_id, content_hash, state, error_code
                                     FROM upload_request_items
                                     WHERE upload_request_id = :req_id
                                     ORDER BY id ASC'
                                );
                                $snapStmt->execute([':req_id' => $uploadRequestId]);
                                $snapRows = $snapStmt->fetchAll();
                                $terminalBatchSnapshot = [
                                    'status' => $reqStatus,
                                    'items' => is_array($snapRows) ? $snapRows : [],
                                ];
                            }
                        }
                        $pdo->commit();

                        if (!is_array($existingReq)) {
                            throw $dupErr;
                        }
                        if ((int) $existingReq['event_id'] !== $eventId) {
                            $eventConflict = true;
                        }
                    }

                    if ($eventConflict || $uploadRequestId === null) {
                        $batchFeedback = [
                            'type' => 'error',
                            'summary' => 'This upload request ID belongs to a different event and cannot be reused here.',
                            'items' => [],
                        ];
                    } elseif (is_array($terminalBatchSnapshot)) {
                        $snapStatus = (string) $terminalBatchSnapshot['status'];
                        $snapItems = $terminalBatchSnapshot['items'];
                        $snapSucc = 0;
                        $snapFail = 0;
                        $snapFeedbackItems = [];
                        foreach ($snapItems as $sr) {
                            $sState = (string) ($sr['state'] ?? 'failed');
                            $sLabel = (string) ($sr['client_item_id'] ?? 'item');
                            if ($sState === 'succeeded') {
                                $snapSucc++;
                                $snapFeedbackItems[] = [
                                    'label' => $sLabel,
                                    'status' => 'succeeded',
                                    'message' => 'Previously completed in this finalized batch; start a new batch to upload different or additional photos.',
                                ];
                            } elseif ($sState === 'deleted') {
                                $snapFail++;
                                $snapFeedbackItems[] = [
                                    'label' => $sLabel,
                                    'status' => 'deleted',
                                    'message' => 'Previously deleted in this finalized batch and will not be recreated.',
                                ];
                            } else {
                                $snapFail++;
                                $errCode = (string) ($sr['error_code'] ?? '');
                                $snapFeedbackItems[] = [
                                    'label' => $sLabel,
                                    'status' => 'failed',
                                    'message' => $errCode !== ''
                                        ? 'Previously failed (' . $errCode . ') in this finalized batch; start a new batch to upload different or additional photos.'
                                        : 'Previously failed in this finalized batch; start a new batch to upload different or additional photos.',
                                ];
                            }
                        }
                        $batchFeedback = [
                            'type' => $snapStatus === 'failed' ? 'error' : 'success',
                            'summary' => sprintf(
                                'Batch already finalized (%s: %d succeeded, %d failed). New items were not added; start a new upload batch to submit different or additional photos.',
                                strtoupper($snapStatus),
                                $snapSucc,
                                $snapFail
                            ),
                            'items' => $snapFeedbackItems,
                        ];
                    } else {
                        $itemResults = [];
                        $succeededCount = 0;
                        $failedCount = 0;
                        $eventBecameInactive = false;

                        foreach ($files as $fileEntry) {
                            $clientItemId = $fileEntry['client_item_id'];
                            $origLabel = $fileEntry['name'] !== '' ? $fileEntry['name'] : $clientItemId;
                            $stagedTempPath = null;
                            $finalPhotoPath = null;

                            if ($eventBecameInactive) {
                                $failedCount++;
                                $itemResults[] = [
                                    'label' => $origLabel,
                                    'status' => 'failed',
                                    'message' => 'Skipped because the event became inactive during upload processing.',
                                ];
                                continue;
                            }

                            // Verify event is still active and QR token has not been rotated before processing this item
                            $evCheck = $pdo->prepare('SELECT status, qr_token_hash FROM events WHERE id = :id LIMIT 1');
                            $evCheck->execute([':id' => $eventId]);
                            $evNow = $evCheck->fetch();
                            if (!is_array($evNow) || (string) $evNow['status'] !== 'active' || !hash_equals((string) $evNow['qr_token_hash'], (string) $sessionEventTokenHash)) {
                                $eventBecameInactive = true;
                                $failedCount++;
                                $itemResults[] = [
                                    'label' => $origLabel,
                                    'status' => 'failed',
                                    'message' => 'Event is no longer active or its access token changed; upload blocked.',
                                ];
                                continue;
                            }

                            // Validate image and compute SHA-256 content hash outside DB transactions
                            $val = mw_validate_image_upload($fileEntry);
                            if (!$val['ok']) {
                                $pdo->beginTransaction();
                                $batchGate = mw_lock_batch_and_check_terminal($pdo, $uploadRequestId);
                                if ($batchGate['terminal']) {
                                    $pdo->commit();
                                    $batchFeedback = mw_build_terminal_batch_feedback($batchGate['status'], $batchGate['items']);
                                    $eventBecameInactive = true;
                                    break;
                                }

                                $itemLookup = $pdo->prepare(
                                    "SELECT id, state, lease_expires_at, (lease_expires_at IS NOT NULL AND lease_expires_at > UTC_TIMESTAMP(6)) AS has_active_lease
                                     FROM upload_request_items
                                     WHERE upload_request_id = :req_id AND client_item_id = :item_id
                                     LIMIT 1 FOR UPDATE"
                                );
                                $itemLookup->execute([':req_id' => $uploadRequestId, ':item_id' => $clientItemId]);
                                $curRow = $itemLookup->fetch();
                                if (is_array($curRow)) {
                                    $curState = (string) $curRow['state'];
                                    if ($curState === 'deleted') {
                                        $pdo->commit();
                                        $failedCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'deleted',
                                            'message' => 'This upload item was previously deleted and will not be recreated.',
                                        ];
                                        continue;
                                    }
                                    if ($curState === 'succeeded') {
                                        $pdo->commit();
                                        $failedCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'failed',
                                            'message' => 'Submitted file failed validation; existing succeeded item was preserved without content-hash match verification.',
                                        ];
                                        continue;
                                    }
                                    if ($curState === 'in_progress' && !empty($curRow['has_active_lease'])) {
                                        $pdo->commit();
                                        $failedCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'failed',
                                            'message' => 'This photo is currently being processed under an active lease; please retry shortly.',
                                        ];
                                        continue;
                                    }
                                    $pdo->prepare(
                                        "UPDATE upload_request_items
                                         SET state = 'failed', error_code = :err, lease_token_hash = NULL, lease_expires_at = NULL
                                         WHERE id = :id"
                                    )->execute([
                                        ':err' => (string) ($val['error_code'] ?? 'INVALID_FILE'),
                                        ':id' => (int) $curRow['id'],
                                    ]);
                                } else {
                                    $pdo->prepare(
                                        "INSERT INTO upload_request_items (upload_request_id, client_item_id, state, error_code) VALUES (:req_id, :item_id, 'failed', :err)"
                                    )->execute([
                                        ':req_id' => $uploadRequestId,
                                        ':item_id' => $clientItemId,
                                        ':err' => (string) ($val['error_code'] ?? 'INVALID_FILE'),
                                    ]);
                                }
                                $pdo->commit();
                                $failedCount++;
                                $itemResults[] = [
                                    'label' => $origLabel,
                                    'status' => 'failed',
                                    'message' => (string) ($val['message'] ?? 'Invalid image file.'),
                                ];
                                continue;
                            }

                            $staged = mw_stage_and_hash_upload($fileEntry);
                            if (!$staged['ok']) {
                                $pdo->beginTransaction();
                                $batchGate = mw_lock_batch_and_check_terminal($pdo, $uploadRequestId);
                                if ($batchGate['terminal']) {
                                    $pdo->commit();
                                    $batchFeedback = mw_build_terminal_batch_feedback($batchGate['status'], $batchGate['items']);
                                    $eventBecameInactive = true;
                                    break;
                                }

                                $itemLookup = $pdo->prepare(
                                    "SELECT id, state, lease_expires_at, (lease_expires_at IS NOT NULL AND lease_expires_at > UTC_TIMESTAMP(6)) AS has_active_lease
                                     FROM upload_request_items
                                     WHERE upload_request_id = :req_id AND client_item_id = :item_id
                                     LIMIT 1 FOR UPDATE"
                                );
                                $itemLookup->execute([':req_id' => $uploadRequestId, ':item_id' => $clientItemId]);
                                $curRow = $itemLookup->fetch();
                                if (is_array($curRow)) {
                                    $curState = (string) $curRow['state'];
                                    if ($curState === 'deleted') {
                                        $pdo->commit();
                                        $failedCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'deleted',
                                            'message' => 'This upload item was previously deleted and will not be recreated.',
                                        ];
                                        continue;
                                    }
                                    if ($curState === 'succeeded') {
                                        $pdo->commit();
                                        $failedCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'failed',
                                            'message' => 'Submitted file failed validation; existing succeeded item was preserved without content-hash match verification.',
                                        ];
                                        continue;
                                    }
                                    if ($curState === 'in_progress' && !empty($curRow['has_active_lease'])) {
                                        $pdo->commit();
                                        $failedCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'failed',
                                            'message' => 'This photo is currently being processed under an active lease; please retry shortly.',
                                        ];
                                        continue;
                                    }
                                    $pdo->prepare(
                                        "UPDATE upload_request_items
                                         SET state = 'failed', error_code = 'STAGE_OR_HASH_FAILED', lease_token_hash = NULL, lease_expires_at = NULL
                                         WHERE id = :id"
                                    )->execute([':id' => (int) $curRow['id']]);
                                } else {
                                    $pdo->prepare(
                                        "INSERT INTO upload_request_items (upload_request_id, client_item_id, state, error_code) VALUES (:req_id, :item_id, 'failed', 'STAGE_OR_HASH_FAILED')"
                                    )->execute([
                                        ':req_id' => $uploadRequestId,
                                        ':item_id' => $clientItemId,
                                    ]);
                                }
                                $pdo->commit();
                                $failedCount++;
                                $itemResults[] = [
                                    'label' => $origLabel,
                                    'status' => 'failed',
                                    'message' => (string) ($staged['message'] ?? 'Could not process uploaded file.'),
                                ];
                                continue;
                            }

                            $stagedTempPath = (string) $staged['temp_path'];
                            $incomingHash = (string) $staged['sha256'];

                            $leaseRawToken = mw_generate_random_token();
                            $leaseTokenHash = mw_sha256_hex($leaseRawToken);
                            $nowUtcExpr = "DATE_ADD(UTC_TIMESTAMP(6), INTERVAL " . MW_LEASE_SECONDS . " SECOND)";

                            // Short DB transaction (lock order: upload_requests -> upload_request_items -> events):
                            // verify parent batch is still in_progress before inserting new items or acquiring/reclaiming leases
                            $pdo->beginTransaction();
                            $batchGate = mw_lock_batch_and_check_terminal($pdo, $uploadRequestId);
                            if ($batchGate['terminal']) {
                                $pdo->commit();
                                mw_safe_unlink($stagedTempPath);
                                $batchFeedback = mw_build_terminal_batch_feedback($batchGate['status'], $batchGate['items']);
                                $eventBecameInactive = true;
                                break;
                            }

                            $itemStmt = $pdo->prepare(
                                'SELECT id, photo_id, content_hash, state, lease_expires_at FROM upload_request_items WHERE upload_request_id = :req_id AND client_item_id = :item_id LIMIT 1 FOR UPDATE'
                            );
                            $itemStmt->execute([
                                ':req_id' => $uploadRequestId,
                                ':item_id' => $clientItemId,
                            ]);
                            $existingItem = $itemStmt->fetch();

                            if (is_array($existingItem)) {
                                $itemRowId = (int) $existingItem['id'];
                                $prevState = (string) $existingItem['state'];
                                $prevHash = isset($existingItem['content_hash']) ? (string) $existingItem['content_hash'] : '';

                                // Never recreate an item marked deleted
                                if ($prevState === 'deleted') {
                                    $pdo->commit();
                                    mw_safe_unlink($stagedTempPath);
                                    $failedCount++;
                                    $itemResults[] = [
                                        'label' => $origLabel,
                                        'status' => 'deleted',
                                        'message' => 'This upload item was previously deleted and will not be recreated.',
                                    ];
                                    continue;
                                }

                                // Always verify incoming SHA-256 hash against existing content_hash when present
                                if ($prevHash !== '' && !hash_equals($prevHash, $incomingHash)) {
                                    $mismatchLeaseStmt = $pdo->prepare(
                                        "SELECT state, (lease_expires_at IS NOT NULL AND lease_expires_at > UTC_TIMESTAMP(6)) AS has_active_lease
                                         FROM upload_request_items
                                         WHERE id = :id
                                         LIMIT 1 FOR UPDATE"
                                    );
                                    $mismatchLeaseStmt->execute([':id' => $itemRowId]);
                                    $mismatchRow = $mismatchLeaseStmt->fetch();
                                    $curState = is_array($mismatchRow) ? (string) $mismatchRow['state'] : $prevState;
                                    $hasActiveLease = is_array($mismatchRow) && !empty($mismatchRow['has_active_lease']);

                                    if ($curState === 'deleted') {
                                        $pdo->commit();
                                        mw_safe_unlink($stagedTempPath);
                                        $failedCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'deleted',
                                            'message' => 'This upload item was previously deleted and will not be recreated.',
                                        ];
                                        continue;
                                    }

                                    if ($curState === 'succeeded') {
                                        $pdo->commit();
                                        mw_safe_unlink($stagedTempPath);
                                        $failedCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'failed',
                                            'message' => 'Submitted file content does not match the existing item; existing record preserved and new content rejected.',
                                        ];
                                        continue;
                                    }

                                    if ($curState === 'in_progress' && $hasActiveLease) {
                                        $pdo->commit();
                                        mw_safe_unlink($stagedTempPath);
                                        $failedCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'failed',
                                            'message' => 'This photo is currently being processed by another request. Please retry shortly.',
                                        ];
                                        continue;
                                    }

                                    $pdo->prepare(
                                        "UPDATE upload_request_items
                                         SET state = 'failed', error_code = 'ITEM_CONTENT_MISMATCH', lease_token_hash = NULL, lease_expires_at = NULL
                                         WHERE id = :id"
                                    )->execute([':id' => $itemRowId]);
                                    $pdo->commit();
                                    mw_safe_unlink($stagedTempPath);
                                    $failedCount++;
                                    $itemResults[] = [
                                        'label' => $origLabel,
                                        'status' => 'failed',
                                        'message' => 'Submitted file content does not match the existing item; existing record preserved and new content rejected.',
                                    ];
                                    continue;
                                }

                                if ($prevState === 'succeeded' && !empty($existingItem['photo_id'])) {
                                    $existingPhotoId = (int) $existingItem['photo_id'];
                                    $pChk = $pdo->prepare('SELECT id FROM photos WHERE id = :pid AND visitor_id = :vid LIMIT 1');
                                    $pChk->execute([':pid' => $existingPhotoId, ':vid' => $visitorId]);
                                    if ($pChk->fetch() !== false) {
                                        $txEvStmt = $pdo->prepare("SELECT status FROM events WHERE id = :id FOR UPDATE");
                                        $txEvStmt->execute([':id' => $eventId]);
                                        $txEvRow = $txEvStmt->fetch();
                                        if (!is_array($txEvRow) || (string) $txEvRow['status'] !== 'active') {
                                            $pdo->rollBack();
                                            mw_safe_unlink($stagedTempPath);
                                            $eventBecameInactive = true;
                                            $failedCount++;
                                            $itemResults[] = [
                                                'label' => $origLabel,
                                                'status' => 'failed',
                                                'message' => 'Event is no longer active; consent and association were not saved.',
                                            ];
                                            continue;
                                        }

                                        $epaStmt = $pdo->prepare(
                                            "INSERT INTO event_photo_associations (event_id, photo_id, consent_status, moderation_status, consented_at, withdrawn_at, eligible_at)
                                             VALUES (:event_id, :photo_id, 'granted', 'active', UTC_TIMESTAMP(6), NULL, UTC_TIMESTAMP(6))
                                             ON DUPLICATE KEY UPDATE
                                               consent_status = 'granted',
                                               withdrawn_at = NULL,
                                               consented_at = UTC_TIMESTAMP(6),
                                               eligible_at = UTC_TIMESTAMP(6)"
                                        );
                                        $epaStmt->execute([
                                            ':event_id' => $eventId,
                                            ':photo_id' => $existingPhotoId,
                                        ]);
                                        $pdo->commit();
                                        mw_safe_unlink($stagedTempPath);
                                        $succeededCount++;
                                        $itemResults[] = [
                                            'label' => $origLabel,
                                            'status' => 'succeeded',
                                            'message' => 'Already uploaded with matching content (idempotent retry); consent and eligibility updated for this event.',
                                        ];
                                        continue;
                                    }
                                }

                                // Prevent concurrent worker from overwriting an active unexpired lease
                                $activeLeaseStmt = $pdo->prepare(
                                    "SELECT id FROM upload_request_items WHERE id = :id AND state = 'in_progress' AND lease_expires_at IS NOT NULL AND lease_expires_at > UTC_TIMESTAMP(6) LIMIT 1"
                                );
                                $activeLeaseStmt->execute([':id' => $itemRowId]);
                                if ($activeLeaseStmt->fetch() !== false) {
                                    $pdo->commit();
                                    mw_safe_unlink($stagedTempPath);
                                    $failedCount++;
                                    $itemResults[] = [
                                        'label' => $origLabel,
                                        'status' => 'failed',
                                        'message' => 'This photo is currently being processed by another request. Please retry shortly.',
                                    ];
                                    continue;
                                }

                                // Acquire or reclaim expired/stale lease
                                $reclaimStmt = $pdo->prepare(
                                    "UPDATE upload_request_items
                                     SET state = 'in_progress',
                                         content_hash = :hash,
                                         error_code = NULL,
                                         lease_token_hash = :lease_hash,
                                         lease_expires_at = {$nowUtcExpr},
                                         lease_heartbeat_at = UTC_TIMESTAMP(6)
                                     WHERE id = :id"
                                );
                                $reclaimStmt->execute([
                                    ':hash' => $incomingHash,
                                    ':lease_hash' => $leaseTokenHash,
                                    ':id' => $itemRowId,
                                ]);
                                $pdo->commit();
                            } else {
                                $insItem = $pdo->prepare(
                                    "INSERT INTO upload_request_items
                                       (upload_request_id, client_item_id, content_hash, state, lease_token_hash, lease_expires_at, lease_heartbeat_at)
                                     VALUES
                                       (:req_id, :item_id, :hash, 'in_progress', :lease_hash, {$nowUtcExpr}, UTC_TIMESTAMP(6))"
                                );
                                $insItem->execute([
                                    ':req_id' => $uploadRequestId,
                                    ':item_id' => $clientItemId,
                                    ':hash' => $incomingHash,
                                    ':lease_hash' => $leaseTokenHash,
                                ]);
                                $itemRowId = (int) $pdo->lastInsertId();
                                $pdo->commit();
                            }

                            // Renew lease before moving file to private photos directory
                            if (!mw_renew_item_lease($pdo, $itemRowId, $leaseTokenHash, $uploadRequestId)) {
                                mw_safe_unlink($stagedTempPath);
                                $failedCount++;
                                $itemResults[] = [
                                    'label' => $origLabel,
                                    'status' => 'failed',
                                    'message' => 'Upload lease expired or was reclaimed before file storage.',
                                ];
                                continue;
                            }

                            $ext = (string) ($val['extension'] ?? 'jpg');
                            $mimeType = (string) ($val['mime_type'] ?? 'image/jpeg');
                            $finalStorageKey = bin2hex(random_bytes(16)) . '.' . $ext;
                            $finalPhotoPath = mw_resolve_private_file_path('photos', $finalStorageKey);

                            if (!rename($stagedTempPath, $finalPhotoPath)) {
                                mw_safe_unlink($stagedTempPath);
                                $pdo->beginTransaction();
                                $batchGate = mw_lock_batch_and_check_terminal($pdo, $uploadRequestId);
                                if ($batchGate['terminal']) {
                                    $pdo->commit();
                                    $batchFeedback = mw_build_terminal_batch_feedback($batchGate['status'], $batchGate['items']);
                                    $eventBecameInactive = true;
                                    break;
                                }
                                $pdo->prepare(
                                    "UPDATE upload_request_items SET state = 'failed', error_code = 'STORE_MOVE_FAILED', lease_token_hash = NULL, lease_expires_at = NULL WHERE id = :id AND lease_token_hash = :lease_hash"
                                )->execute([':id' => $itemRowId, ':lease_hash' => $leaseTokenHash]);
                                $pdo->commit();
                                $failedCount++;
                                $itemResults[] = [
                                    'label' => $origLabel,
                                    'status' => 'failed',
                                    'message' => 'Failed to store photo in private storage.',
                                ];
                                continue;
                            }
                            $stagedTempPath = null;

                            // Renew lease once more right before final commit transaction
                            if (!mw_renew_item_lease($pdo, $itemRowId, $leaseTokenHash, $uploadRequestId)) {
                                mw_safe_unlink($finalPhotoPath);
                                $failedCount++;
                                $itemResults[] = [
                                    'label' => $origLabel,
                                    'status' => 'failed',
                                    'message' => 'Upload lease expired or was replaced before final save.',
                                ];
                                continue;
                            }

                            // Short DB transaction (lock order: upload_requests -> upload_request_items -> events):
                            // lock parent batch first; if terminal, roll back, clean up final file, and return persisted snapshot
                            try {
                                $pdo->beginTransaction();

                                $batchGate = mw_lock_batch_and_check_terminal($pdo, $uploadRequestId);
                                if ($batchGate['terminal']) {
                                    $pdo->rollBack();
                                    mw_safe_unlink($finalPhotoPath);
                                    $batchFeedback = mw_build_terminal_batch_feedback($batchGate['status'], $batchGate['items']);
                                    $eventBecameInactive = true;
                                    break;
                                }

                                $leaseVerifyStmt = $pdo->prepare(
                                    "SELECT id FROM upload_request_items
                                     WHERE id = :id
                                       AND state = 'in_progress'
                                       AND lease_token_hash = :lease_hash
                                       AND lease_expires_at IS NOT NULL
                                       AND lease_expires_at > UTC_TIMESTAMP(6)
                                     LIMIT 1 FOR UPDATE"
                                );
                                $leaseVerifyStmt->execute([
                                    ':id' => $itemRowId,
                                    ':lease_hash' => $leaseTokenHash,
                                ]);
                                if ($leaseVerifyStmt->fetch() === false) {
                                    $pdo->rollBack();
                                    mw_safe_unlink($finalPhotoPath);
                                    $failedCount++;
                                    $itemResults[] = [
                                        'label' => $origLabel,
                                        'status' => 'failed',
                                        'message' => 'Lease ownership was lost or expired before commit; photo was not saved.',
                                    ];
                                    continue;
                                }

                                $txEvSaveStmt = $pdo->prepare("SELECT status, qr_token_hash FROM events WHERE id = :id FOR UPDATE");
                                $txEvSaveStmt->execute([':id' => $eventId]);
                                $txEvSaveRow = $txEvSaveStmt->fetch();
                                if (!is_array($txEvSaveRow) || (string) $txEvSaveRow['status'] !== 'active' || !hash_equals((string) $txEvSaveRow['qr_token_hash'], (string) $sessionEventTokenHash)) {
                                    $pdo->rollBack();
                                    mw_safe_unlink($finalPhotoPath);
                                    $eventBecameInactive = true;
                                    $pdo->beginTransaction();
                                    $evInactGate = mw_lock_batch_and_check_terminal($pdo, $uploadRequestId);
                                    if ($evInactGate['terminal']) {
                                        $pdo->commit();
                                        $batchFeedback = mw_build_terminal_batch_feedback($evInactGate['status'], $evInactGate['items']);
                                        break;
                                    }
                                    $pdo->prepare(
                                        "UPDATE upload_request_items
                                         SET state = 'failed', error_code = 'EVENT_NOT_ACTIVE', lease_token_hash = NULL, lease_expires_at = NULL
                                         WHERE id = :id AND state = 'in_progress' AND lease_token_hash = :lease_hash"
                                    )->execute([':id' => $itemRowId, ':lease_hash' => $leaseTokenHash]);
                                    $pdo->commit();
                                    $failedCount++;
                                    $itemResults[] = [
                                        'label' => $origLabel,
                                        'status' => 'failed',
                                        'message' => 'Event is no longer active; photo and association were not saved.',
                                    ];
                                    continue;
                                }

                                $insPhoto = $pdo->prepare(
                                    'INSERT INTO photos (visitor_id, storage_key, mime_type, file_size_bytes)
                                     VALUES (:visitor_id, :storage_key, :mime_type, :size_bytes)'
                                );
                                $insPhoto->execute([
                                    ':visitor_id' => $visitorId,
                                    ':storage_key' => $finalStorageKey,
                                    ':mime_type' => $mimeType,
                                    ':size_bytes' => (int) $fileEntry['size'],
                                ]);
                                $photoId = (int) $pdo->lastInsertId();

                                $insAssoc = $pdo->prepare(
                                    "INSERT INTO event_photo_associations
                                       (event_id, photo_id, consent_status, moderation_status, consented_at, withdrawn_at, eligible_at)
                                     VALUES
                                       (:event_id, :photo_id, 'granted', 'active', UTC_TIMESTAMP(6), NULL, UTC_TIMESTAMP(6))"
                                );
                                $insAssoc->execute([
                                    ':event_id' => $eventId,
                                    ':photo_id' => $photoId,
                                ]);

                                $updSucc = $pdo->prepare(
                                    "UPDATE upload_request_items
                                     SET photo_id = :photo_id,
                                         state = 'succeeded',
                                         error_code = NULL,
                                         lease_token_hash = NULL,
                                         lease_expires_at = NULL,
                                         lease_heartbeat_at = NULL
                                     WHERE id = :id
                                       AND lease_token_hash = :lease_hash"
                                );
                                $updSucc->execute([
                                    ':photo_id' => $photoId,
                                    ':id' => $itemRowId,
                                    ':lease_hash' => $leaseTokenHash,
                                ]);
                                if ($updSucc->rowCount() === 0) {
                                    throw new RuntimeException('Lease token mismatch during completion update.');
                                }

                                $pdo->commit();
                                $succeededCount++;
                                $itemResults[] = [
                                    'label' => $origLabel,
                                    'status' => 'succeeded',
                                    'message' => 'Uploaded and consented for this event.',
                                ];
                            } catch (Throwable $dbItemErr) {
                                if ($pdo->inTransaction()) {
                                    $pdo->rollBack();
                                }
                                mw_safe_unlink($finalPhotoPath);
                                error_log('[MemoryWall Upload] Item DB commit failed; cleaned up file.');
                                $pdo->beginTransaction();
                                $dbErrGate = mw_lock_batch_and_check_terminal($pdo, $uploadRequestId);
                                if ($dbErrGate['terminal']) {
                                    $pdo->commit();
                                    $batchFeedback = mw_build_terminal_batch_feedback($dbErrGate['status'], $dbErrGate['items']);
                                    $eventBecameInactive = true;
                                    $failedCount++;
                                    $itemResults[] = [
                                        'label' => $origLabel,
                                        'status' => 'failed',
                                        'message' => 'Could not save photo record; batch was already finalized.',
                                    ];
                                    break;
                                }
                                $pdo->prepare(
                                    "UPDATE upload_request_items
                                     SET state = 'failed', error_code = 'DB_SAVE_FAILED', lease_token_hash = NULL, lease_expires_at = NULL
                                     WHERE id = :id AND state = 'in_progress' AND lease_token_hash = :lease_hash"
                                )->execute([':id' => $itemRowId, ':lease_hash' => $leaseTokenHash]);
                                $pdo->commit();
                                $failedCount++;
                                $itemResults[] = [
                                    'label' => $origLabel,
                                    'status' => 'failed',
                                    'message' => 'Could not save photo record. Please try again.',
                                ];
                            }
                        }

                        $pdo->beginTransaction();
                        $reqLockStmt = $pdo->prepare(
                            'SELECT status FROM upload_requests WHERE id = :id LIMIT 1 FOR UPDATE'
                        );
                        $reqLockStmt->execute([':id' => $uploadRequestId]);
                        $reqLockRow = $reqLockStmt->fetch();
                        $curBatchStatus = is_array($reqLockRow) ? (string) ($reqLockRow['status'] ?? 'in_progress') : 'in_progress';

                        $lockItemsStmt = $pdo->prepare(
                            "SELECT
                               state,
                               lease_expires_at,
                               (lease_expires_at IS NOT NULL AND lease_expires_at > UTC_TIMESTAMP(6)) AS has_active_lease
                             FROM upload_request_items
                             WHERE upload_request_id = :req_id
                             FOR UPDATE"
                        );
                        $lockItemsStmt->execute([':req_id' => $uploadRequestId]);
                        $lockedItems = $lockItemsStmt->fetchAll();

                        $totalDbItems = is_array($lockedItems) ? count($lockedItems) : 0;
                        $dbSucceeded = 0;
                        $dbFailed = 0;
                        $dbDeleted = 0;
                        $activeLeasedItems = 0;
                        $stalledOrPendingItems = 0;

                        if (is_array($lockedItems)) {
                            foreach ($lockedItems as $row) {
                                $rState = (string) ($row['state'] ?? '');
                                $hasLease = !empty($row['has_active_lease']);
                                if ($rState === 'succeeded') {
                                    $dbSucceeded++;
                                } elseif ($rState === 'failed') {
                                    $dbFailed++;
                                } elseif ($rState === 'deleted') {
                                    $dbDeleted++;
                                } elseif ($rState === 'in_progress') {
                                    if ($hasLease) {
                                        $activeLeasedItems++;
                                    } else {
                                        $stalledOrPendingItems++;
                                    }
                                }
                            }
                        }

                        if ($activeLeasedItems > 0 || $stalledOrPendingItems > 0) {
                            $computedBatchStatus = 'in_progress';
                        } elseif ($totalDbItems > 0 && $dbSucceeded === $totalDbItems) {
                            $computedBatchStatus = 'completed';
                        } elseif ($dbSucceeded > 0 && ($dbFailed > 0 || $dbDeleted > 0)) {
                            $computedBatchStatus = 'partial_failed';
                        } elseif ($dbFailed > 0 || $dbDeleted > 0 || $failedCount > 0) {
                            $computedBatchStatus = 'failed';
                        } else {
                            $computedBatchStatus = $succeededCount > 0 ? 'completed' : 'failed';
                        }

                        $terminalStatuses = ['completed', 'partial_failed', 'failed'];
                        if (in_array($curBatchStatus, $terminalStatuses, true)) {
                            // Preserve existing terminal status permanently once set
                            $finalBatchStatus = $curBatchStatus;
                        } else {
                            $finalBatchStatus = $computedBatchStatus;
                            $updReq = $pdo->prepare(
                                'UPDATE upload_requests SET status = :status WHERE id = :id'
                            );
                            $updReq->execute([
                                ':status' => $finalBatchStatus,
                                ':id' => $uploadRequestId,
                            ]);
                        }
                        $pdo->commit();

                        if (!is_array($batchFeedback)) {
                            $batchFeedback = [
                                'type' => $finalBatchStatus === 'failed' ? 'error' : 'success',
                                'summary' => sprintf(
                                    'Batch status: %s (%d succeeded, %d failed).',
                                    strtoupper($finalBatchStatus),
                                    $succeededCount,
                                    $failedCount
                                ),
                                'items' => $itemResults,
                            ];
                        }
                    }
                } catch (Throwable $e) {
                    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('[MemoryWall Upload] Batch upload processing error.');
                    $batchFeedback = [
                        'type' => 'error',
                        'summary' => 'Unable to process your upload right now. Please try again.',
                        'items' => [],
                    ];
                }
            }
        }
    }
}

$isBatchRetry = ($_SERVER['REQUEST_METHOD'] === 'POST' && $clientRequestIdInput !== '');
$generatedRequestId = $isBatchRetry
    ? $clientRequestIdInput
    : 'req_' . bin2hex(random_bytes(16));
$preservedItemIds = [];
if ($isBatchRetry && isset($_POST['client_item_ids']) && is_array($_POST['client_item_ids'])) {
    foreach ($_POST['client_item_ids'] as $k => $v) {
        if (is_string($v) && trim($v) !== '') {
            $preservedItemIds[(int) $k] = substr(trim($v), 0, 128);
        }
    }
}
$batchNonce = bin2hex(random_bytes(6));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Upload Event Photos — MemoryWall</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 24px 16px;
    }
    .container {
      max-width: 640px;
      margin: 0 auto;
    }
    .topbar {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      padding: 16px 20px;
      margin-bottom: 18px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
    }
    .topbar-title {
      margin: 0;
      font-size: 1.1rem;
      font-weight: 700;
    }
    .topbar-actions {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .link-btn {
      padding: 8px 12px;
      background: #ffffff;
      color: #2563eb;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      text-decoration: none;
      font-size: 0.88rem;
      font-weight: 600;
    }
    .btn-logout {
      padding: 8px 12px;
      background: #ffffff;
      color: #374151;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      font-size: 0.88rem;
      font-weight: 600;
      cursor: pointer;
    }
    .card {
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      padding: 22px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
    }
    h1 {
      margin: 0 0 6px;
      font-size: 1.35rem;
    }
    .subtitle {
      margin: 0 0 18px;
      color: #4b5563;
      font-size: 0.92rem;
    }
    .alert-error {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.9rem;
    }
    .alert-success {
      background: #f0fdf4;
      border: 1px solid #bbf7d0;
      color: #166534;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.9rem;
    }
    .item-list {
      margin: 8px 0 0;
      padding-left: 18px;
      font-size: 0.86rem;
    }
    .field {
      margin-bottom: 16px;
    }
    label.field-label {
      display: block;
      font-weight: 600;
      font-size: 0.9rem;
      margin-bottom: 6px;
    }
    input[type="file"] {
      width: 100%;
      padding: 8px;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      background: #f9fafb;
      font-size: 0.9rem;
    }
    .hint {
      display: block;
      font-size: 0.78rem;
      color: #6b7280;
      margin-top: 4px;
    }
    .consent-box {
      display: flex;
      align-items: flex-start;
      gap: 10px;
      background: #f9fafb;
      border: 1px solid #d1d5db;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 18px;
      font-size: 0.9rem;
      line-height: 1.4;
    }
    .consent-box input[type="checkbox"] {
      margin-top: 3px;
      width: 16px;
      height: 16px;
      flex-shrink: 0;
    }
    .btn-primary {
      width: 100%;
      padding: 11px 16px;
      background: #2563eb;
      color: #ffffff;
      border: none;
      border-radius: 7px;
      font-size: 0.95rem;
      font-weight: 600;
      cursor: pointer;
    }
    .btn-primary:hover {
      background: #1d4ed8;
    }
  </style>
</head>
<body>
  <div class="container">
    <header class="topbar">
      <p class="topbar-title">Visitor: <?php echo mw_escape($displayName); ?></p>
      <div class="topbar-actions">
        <a href="dashboard.php" class="link-btn">Dashboard</a>
        <a href="my_photos.php" class="link-btn">My Photos &amp; Consent</a>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="btn-logout">Log Out</button>
        </form>
      </div>
    </header>

    <main class="card">
      <?php if ($fatalError !== ''): ?>
        <div class="alert-error" role="alert"><?php echo mw_escape($fatalError); ?></div>
      <?php elseif (!$eventIsActive): ?>
        <h1>Photo Upload Unavailable</h1>
        <div class="alert-error" role="alert">
          <?php echo mw_escape($eventStatusMessage); ?>
        </div>
        <a href="dashboard.php" class="link-btn">Return to Dashboard</a>
      <?php else: ?>
        <h1>Upload Photos — <?php echo mw_escape((string) $eventRecord['title']); ?></h1>
        <p class="subtitle">Select one or more photos (JPG, JPEG, PNG, WEBP, or GIF; up to 10 MB each) for this active event.</p>

        <?php if (is_array($batchFeedback)): ?>
          <div class="<?php echo $batchFeedback['type'] === 'error' ? 'alert-error' : 'alert-success'; ?>" role="status">
            <strong><?php echo mw_escape((string) $batchFeedback['summary']); ?></strong>
            <?php if (!empty($batchFeedback['items'])): ?>
              <ul class="item-list">
                <?php foreach ($batchFeedback['items'] as $item): ?>
                  <li>
                    <strong><?php echo mw_escape((string) $item['label']); ?></strong>
                    [<?php echo mw_escape(strtoupper((string) $item['status'])); ?>]:
                    <?php echo mw_escape((string) $item['message']); ?>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
            <div style="margin-top:10px;">
              <a href="upload.php?event_id=<?php echo (int) $eventRecord['id']; ?>" class="link-btn">Start a new upload batch</a>
            </div>
          </div>
        <?php endif; ?>

        <form id="mwUploadForm" method="post" action="upload.php?event_id=<?php echo (int) $eventRecord['id']; ?>" enctype="multipart/form-data">
          <?php echo mw_csrf_input(); ?>
          <input type="hidden" name="event_id" value="<?php echo (int) $eventRecord['id']; ?>">
          <input type="hidden" name="client_request_id" id="clientRequestId" value="<?php echo mw_escape($generatedRequestId); ?>">
          <div id="itemIdContainer">
            <?php if ($isBatchRetry && !empty($preservedItemIds)): ?>
              <?php foreach ($preservedItemIds as $idx => $pid): ?>
                <input type="hidden" name="client_item_ids[<?php echo (int) $idx; ?>]" value="<?php echo mw_escape($pid); ?>">
              <?php endforeach; ?>
            <?php endif; ?>
          </div>

          <div class="field">
            <label for="photosInput" class="field-label">Select Photos</label>
            <input type="file" id="photosInput" name="photos[]" accept=".jpg,.jpeg,.png,.webp,.gif,image/jpeg,image/png,image/webp,image/gif" multiple required>
            <span class="hint">Supported formats: JPG, JPEG, PNG, WEBP, GIF. Maximum 10 MB per photo, up to <?php echo MW_MAX_BATCH_FILES; ?> photos per batch.</span>
          </div>

          <div class="consent-box">
            <input type="checkbox" id="eventConsent" name="event_consent" value="1" required>
            <label for="eventConsent"><?php echo mw_escape($consentStatement); ?></label>
          </div>

          <button type="submit" class="btn-primary">Upload &amp; Consent for This Event</button>
        </form>

        <script>
          (function () {
            const form = document.getElementById('mwUploadForm');
            const fileInput = document.getElementById('photosInput');
            const itemIdContainer = document.getElementById('itemIdContainer');
            const reqIdInput = document.getElementById('clientRequestId');
            const isBatchRetry = <?php echo $isBatchRetry ? 'true' : 'false'; ?>;
            const isBatchTerminal = <?php echo (isset($terminalBatchSnapshot) && is_array($terminalBatchSnapshot)) ? 'true' : 'false'; ?>;
            const preservedItemIds = <?php echo json_encode(array_values($preservedItemIds), JSON_UNESCAPED_SLASHES); ?>;
            const batchNonce = <?php echo json_encode($batchNonce, JSON_UNESCAPED_SLASHES); ?>;

            function createNonce() {
              return Date.now().toString(36) + '_' + Math.random().toString(16).slice(2, 10);
            }

            function syncItemIds(allowPreserved) {
              itemIdContainer.innerHTML = '';
              if (!fileInput || !fileInput.files) {
                return;
              }
              const usePreserved = Boolean(allowPreserved) && isBatchRetry && !isBatchTerminal && Array.isArray(preservedItemIds) && preservedItemIds.length === fileInput.files.length;
              const selectionPrefix = usePreserved ? batchNonce : createNonce();
              for (let i = 0; i < fileInput.files.length; i++) {
                const f = fileInput.files[i];
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'client_item_ids[' + i + ']';
                if (usePreserved && typeof preservedItemIds[i] === 'string' && preservedItemIds[i] !== '') {
                  hidden.value = preservedItemIds[i];
                } else {
                  const safeName = (f.name || 'file').replace(/[^A-Za-z0-9._-]/g, '_').slice(0, 48);
                  hidden.value = 'item_' + i + '_' + selectionPrefix + '_' + safeName;
                }
                itemIdContainer.appendChild(hidden);
              }
            }

            if (fileInput) {
              fileInput.addEventListener('change', function () {
                const sameCountAsRetry = isBatchRetry && !isBatchTerminal && Array.isArray(preservedItemIds) && fileInput.files && preservedItemIds.length === fileInput.files.length;
                if (!sameCountAsRetry && reqIdInput) {
                  reqIdInput.value = 'req_' + createNonce();
                }
                syncItemIds(sameCountAsRetry);
              });
            }
            if (form && reqIdInput && !reqIdInput.value) {
              reqIdInput.value = 'req_' + createNonce();
            }
          })();
        </script>
      <?php endif; ?>
    </main>
  </div>
</body>
</html>
