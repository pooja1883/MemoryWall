<?php
declare(strict_types=1);

/**
 * Escapes text safely for HTML body or attribute output using UTF-8.
 */
function mw_escape(mixed $value): string
{
    if ($value === null) {
        return '';
    }

    if (is_bool($value)) {
        return $value ? '1' : '0';
    }

    if (is_scalar($value)) {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    return '';
}

/**
 * Trims leading and trailing whitespace safely in UTF-8.
 */
function mw_trim_string(mixed $value): string
{
    if (!is_string($value)) {
        return '';
    }

    return trim($value);
}

/**
 * Returns UTF-8 character count of a string.
 */
function mw_str_length(string $value): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    return strlen($value);
}

/**
 * Validates a visitor username (letters, numbers, underscores, hyphens; 3-32 chars).
 */
function mw_is_valid_username(string $username): bool
{
    $trimmed = trim($username);
    $len = mw_str_length($trimmed);
    if ($len < 3 || $len > 32) {
        return false;
    }

    return preg_match('/^[A-Za-z0-9_-]+$/', $trimmed) === 1;
}

/**
 * Validates a visitor display name according to approved rules:
 * required, 2-40 characters, normal names with spaces and common punctuation,
 * no control characters or HTML/angle brackets.
 */
function mw_is_valid_display_name(string $displayName): bool
{
    $trimmed = trim($displayName);
    $len = mw_str_length($trimmed);
    if ($len < 2 || $len > 40) {
        return false;
    }

    // Disallow control characters and '<' or '>' to avoid markup injection
    if (preg_match('/[\x00-\x1F\x7F<>]/u', $trimmed) === 1) {
        return false;
    }

    // Allow Unicode letters, spaces, apostrophes, hyphens, and periods
    return preg_match('/^[\p{L}\s\'\.-]+$/u', $trimmed) === 1;
}

/**
 * Parses a positive integer ID safely, returning null if invalid.
 */
function mw_parse_positive_int(mixed $value): ?int
{
    if (is_int($value)) {
        return $value > 0 ? $value : null;
    }

    if (!is_string($value)) {
        return null;
    }

    $trimmed = trim($value);
    if (preg_match('/^[1-9][0-9]*$/', $trimmed) !== 1) {
        return null;
    }

    $intVal = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $intVal === false ? null : $intVal;
}

/**
 * Validates an event lifecycle status against the four approved statuses.
 */
function mw_is_valid_event_status(string $status): bool
{
    return in_array($status, ['draft', 'active', 'paused', 'ended'], true);
}

/**
 * Sends a JSON response cleanly and stops execution.
 */
function mw_json_response(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
