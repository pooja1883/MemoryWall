<?php
declare(strict_types=1);

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * Generates a scannable QR code SVG using Endroid QR Code v5 (`endroid/qr-code` ^5.0)
 * with explicit pixel size and quiet zone margin, requiring no external network calls.
 *
 * Throws RuntimeException if the library is unavailable or rendering fails.
 */
function mw_render_qr_svg(string $payload, int $sizePx = 280, int $marginPx = 24): string
{
    if ($payload === '' || str_contains($payload, "\0")) {
        throw new RuntimeException('QR payload is empty or invalid.');
    }
    if ($sizePx < 100 || $sizePx > 1200) {
        throw new RuntimeException('Invalid QR image size.');
    }
    if ($marginPx < 4 || $marginPx > 100) {
        throw new RuntimeException('Invalid QR quiet zone margin.');
    }

    $autoloadPath = __DIR__ . '/../vendor/autoload.php';
    if (!is_file($autoloadPath)) {
        error_log('[MemoryWall QR] Composer vendor/autoload.php not found; install endroid/qr-code.');
        throw new RuntimeException('QR code library is not installed (vendor/autoload.php missing). Run `composer require endroid/qr-code`.');
    }

    require_once $autoloadPath;

    if (!class_exists(Builder::class) || !class_exists(SvgWriter::class)) {
        error_log('[MemoryWall QR] Required Endroid QR Code v5 classes are missing.');
        throw new RuntimeException('QR code library classes are unavailable.');
    }

    try {
        $result = Builder::create()
            ->writer(new SvgWriter())
            ->data($payload)
            ->encoding(new Encoding('UTF-8'))
            ->errorCorrectionLevel(ErrorCorrectionLevel::Medium)
            ->size($sizePx)
            ->margin($marginPx)
            ->build();

        $svg = $result->getString();
        if (!is_string($svg) || trim($svg) === '' || stripos($svg, '<svg') === false) {
            throw new RuntimeException('QR library returned empty or non-SVG output.');
        }

        return $svg;
    } catch (Throwable $e) {
        error_log('[MemoryWall QR] QR code rendering failed.');
        throw new RuntimeException('Unable to generate QR code image.', 0, $e);
    }
}

/**
 * Converts a generated QR SVG string into a safe base64 data URI for <img> and download links.
 */
function mw_qr_svg_to_data_uri(string $svg): string
{
    if (trim($svg) === '' || stripos($svg, '<svg') === false) {
        throw new RuntimeException('Cannot encode invalid SVG output.');
    }

    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}
