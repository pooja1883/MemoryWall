<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/media_delivery.php';

mw_require_admin('login.php');

$photoId = mw_parse_positive_int($_GET['photo_id'] ?? null);
if ($photoId === null) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid photo ID.';
    exit;
}

try {
    $pdo = mw_get_pdo();
    $stmt = $pdo->prepare(
        'SELECT storage_key, mime_type, deletion_status FROM photos WHERE id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $photoId]);
    $row = $stmt->fetch();

    if (!is_array($row) || (string) $row['deletion_status'] === 'deleted') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Photo unavailable.';
        exit;
    }

    mw_stream_private_photo((string) $row['storage_key'], (string) $row['mime_type']);
} catch (Throwable $e) {
    error_log('[MemoryWall Admin Media] Failed streaming photo.');
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unable to load photo.';
    exit;
}
