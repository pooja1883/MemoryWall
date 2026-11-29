<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/slideshow_queue.php';

$displayId = mw_parse_positive_int($_GET['display_id'] ?? null);
if ($displayId === null) {
    mw_json_response(['ok' => false, 'error' => 'INVALID_DISPLAY'], 400);
}

$displays = isset($_SESSION['mw_slideshow_displays']) && is_array($_SESSION['mw_slideshow_displays'])
    ? $_SESSION['mw_slideshow_displays']
    : [];
$sessionDisplay = $displays[$displayId] ?? null;

if (!is_array($sessionDisplay) || empty($sessionDisplay['event_id']) || empty($sessionDisplay['slideshow_token_hash'])) {
    mw_json_response(['ok' => false, 'error' => 'UNAUTHORIZED'], 403);
}

$eventId = (int) $sessionDisplay['event_id'];
$sessionTokenHash = (string) $sessionDisplay['slideshow_token_hash'];

$knownIdsRaw = isset($_GET['known_ids']) && is_string($_GET['known_ids']) ? trim($_GET['known_ids']) : '';
$knownIds = [];
if ($knownIdsRaw !== '') {
    foreach (explode(',', $knownIdsRaw) as $part) {
        $parsed = mw_parse_positive_int($part);
        if ($parsed !== null) {
            $knownIds[] = $parsed;
        }
    }
    $knownIds = array_values(array_unique($knownIds));
}

try {
    $pdo = mw_get_pdo();
    $cfg = mw_get_event_slideshow_config($pdo, $eventId);

    if (!is_array($cfg) || !hash_equals($cfg['slideshow_token_hash'], $sessionTokenHash)) {
        unset($_SESSION['mw_slideshow_displays'][$displayId]);
        mw_json_response(['ok' => false, 'error' => 'REVOKED'], 403);
    }

    $hbStmt = $pdo->prepare(
        'UPDATE slideshow_displays
         SET last_seen_at = UTC_TIMESTAMP(6)
         WHERE id = :did AND event_id = :eid'
    );
    $hbStmt->execute([':did' => $displayId, ':eid' => $eventId]);

    if ($cfg['status'] !== 'active') {
        mw_json_response([
            'ok' => true,
            'event_id' => $eventId,
            'event_status' => $cfg['status'],
            'slide_duration_seconds' => $cfg['slide_duration_seconds'],
            'newly_eligible' => [],
            'newly_ineligible_ids' => $knownIds,
            'eligible_order' => [],
        ]);
    }

    $eligible = mw_get_eligible_slideshow_items($pdo, $eventId);
    $diff = mw_compute_slideshow_poll_diff($eligible, $knownIds);

    mw_json_response([
        'ok' => true,
        'event_id' => $eventId,
        'event_status' => $cfg['status'],
        'slide_duration_seconds' => $cfg['slide_duration_seconds'],
        'newly_eligible' => $diff['newly_eligible'],
        'newly_ineligible_ids' => $diff['newly_ineligible_ids'],
        'eligible_order' => $diff['eligible_order'],
    ]);
} catch (Throwable $e) {
    error_log('[MemoryWall Slideshow Poll] Poll query failed.');
    mw_json_response(['ok' => false, 'error' => 'SERVER_ERROR'], 500);
}
