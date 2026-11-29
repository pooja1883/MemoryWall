<?php
declare(strict_types=1);

require_once __DIR__ . '/session.php';

/**
 * Generates or retrieves the CSRF token stored in the current session.
 */
function mw_get_csrf_token(): string
{
    mw_start_session();

    if (empty($_SESSION['_mw_csrf_token']) || !is_string($_SESSION['_mw_csrf_token'])) {
        $_SESSION['_mw_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['_mw_csrf_token'];
}

/**
 * Rotates and returns a fresh CSRF token.
 */
function mw_rotate_csrf_token(): string
{
    mw_start_session();
    $_SESSION['_mw_csrf_token'] = bin2hex(random_bytes(32));

    return $_SESSION['_mw_csrf_token'];
}

/**
 * Renders a hidden HTML input field containing the current CSRF token.
 */
function mw_csrf_input(string $fieldName = 'csrf_token'): string
{
    $safeName = htmlspecialchars($fieldName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeToken = htmlspecialchars(mw_get_csrf_token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return '<input type="hidden" name="' . $safeName . '" value="' . $safeToken . '">';
}

/**
 * Verifies a submitted CSRF token using timing-safe comparison.
 */
function mw_verify_csrf_token(?string $submittedToken): bool
{
    mw_start_session();

    $sessionToken = $_SESSION['_mw_csrf_token'] ?? null;
    if (!is_string($sessionToken) || $sessionToken === '' || !is_string($submittedToken) || $submittedToken === '') {
        return false;
    }

    return hash_equals($sessionToken, $submittedToken);
}

/**
 * Computes a SHA-256 hex digest for tokens or content fingerprints.
 */
function mw_sha256_hex(string $value): string
{
    return hash('sha256', $value);
}

/**
 * Generates a cryptographically random token from 32 random bytes (64-char hex).
 */
function mw_generate_random_token(): string
{
    return bin2hex(random_bytes(32));
}
