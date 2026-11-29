<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/media_delivery.php';
require_once __DIR__ . '/../includes/slideshow_queue.php';

$displayId = mw_parse_positive_int($_GET['display_id'] ?? null);
$associationId = mw_parse_positive_int($_GET['association_id'] ?? null);

if ($displayId === null || $associationId === null) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid media request.';
    exit;
}

$displays = isset($_SESSION['mw_slideshow_displays']) && is_array($_SESSION['mw_slideshow_displays'])
    ? $_SESSION['mw_slideshow_displays']
    : [];
$sessionDisplay = $displays[$displayId] ?? null;

if (!is_array($sessionDisplay) || empty($sessionDisplay['event_id']) || empty($sessionDisplay['slideshow_token_hash'])) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unauthorized slideshow display.';
    exit;
}

$eventId = (int) $sessionDisplay['event_id'];
$sessionTokenHash = (string) $sessionDisplay['slideshow_token_hash'];

try {
    $pdo = mw_get_pdo();
    $cfg = mw_get_event_slideshow_config($pdo, $eventId);

    if (!is_array($cfg) || !hash_equals($cfg['slideshow_token_hash'], $sessionTokenHash)) {
        unset($_SESSION['mw_slideshow_displays'][$displayId]);
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Display access revoked.';
        exit;
    }

    if ($cfg['status'] !== 'active') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Slideshow event is not active.';
        exit;
    }

    $stmt = $pdo->prepare(
        "SELECT p.storage_key, p.mime_type
         FROM event_photo_associations epa
         INNER JOIN photos p ON p.id = epa.photo_id
         WHERE epa.id = :aid
           AND epa.event_id = :eid
           AND epa.consent_status = 'granted'
           AND epa.moderation_status = 'active'
           AND epa.eligible_at IS NOT NULL
           AND p.deletion_status = 'none'
         LIMIT 1"
    );
    $stmt->execute([
        ':aid' => $associationId,
        ':eid' => $eventId,
    ]);
    $row = $stmt->fetch();

    if (!is_array($row)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Media not eligible or not found for this event.';
        exit;
    }

    mw_stream_private_photo((string) $row['storage_key'], (string) $row['mime_type']);
} catch (Throwable $e) {
    error_log('[MemoryWall Slideshow Media] Failed streaming slideshow photo.');
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unable to load media.';
    exit;
}
