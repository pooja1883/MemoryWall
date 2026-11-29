<?php
declare(strict_types=1);

require_once __DIR__ . '/storage.php';

/**
 * Streams a validated image file from private `photos` storage with safe headers.
 * Terminates execution after streaming or sends 404/500 without exposing filesystem paths.
 */
function mw_stream_private_photo(string $storageKey, string $mimeType): never
{
    $allowedMimes = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    if (!in_array($mimeType, $allowedMimes, true)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Media not available.';
        exit;
    }

    try {
        $filePath = mw_resolve_private_file_path('photos', $storageKey);
    } catch (Throwable $e) {
        error_log('[MemoryWall Media] Invalid storage key requested.');
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Media not found.';
        exit;
    }

    $osPath = str_replace('/', DIRECTORY_SEPARATOR, $filePath);
    if (!is_file($osPath) || !is_readable($osPath)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Media not found.';
        exit;
    }

    $fileSize = filesize($osPath);
    if (!is_int($fileSize) || $fileSize <= 0) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Media not found.';
        exit;
    }

    if (ob_get_level() > 0) {
        @ob_end_clean();
    }

    header('Content-Type: ' . $mimeType);
    header('Content-Length: ' . $fileSize);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    readfile($osPath);
    exit;
}
