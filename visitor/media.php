<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/media_delivery.php';

if (empty($_SESSION['mw_visitor_authenticated']) || empty($_SESSION['mw_visitor_id'])) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Authentication required.';
    exit;
}

$visitorId = mw_parse_positive_int($_SESSION['mw_visitor_id']);
$photoId = mw_parse_positive_int($_GET['photo_id'] ?? null);
if ($visitorId === null || $photoId === null) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid request.';
    exit;
}

try {
    $pdo = mw_get_pdo();
    $stmt = $pdo->prepare(
        'SELECT storage_key, mime_type, deletion_status
         FROM photos
         WHERE id = :pid AND visitor_id = :vid
         LIMIT 1'
    );
    $stmt->execute([
        ':pid' => $photoId,
        ':vid' => $visitorId,
    ]);
    $row = $stmt->fetch();

    if (!is_array($row) || (string) $row['deletion_status'] === 'deleted') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Photo not found.';
        exit;
    }

    mw_stream_private_photo((string) $row['storage_key'], (string) $row['mime_type']);
} catch (Throwable $e) {
    error_log('[MemoryWall Visitor Media] Failed streaming visitor photo.');
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unable to load photo.';
    exit;
}
