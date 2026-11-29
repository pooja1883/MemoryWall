<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/**
 * Checks whether the current session is authenticated as an administrator.
 * Completely independent of visitor session flags.
 */
function mw_is_admin_authenticated(): bool
{
    if (empty($_SESSION['mw_admin_authenticated']) || empty($_SESSION['mw_admin_id'])) {
        return false;
    }

    return mw_parse_positive_int($_SESSION['mw_admin_id']) !== null;
}

/**
 * Returns the authenticated admin ID or null if not authenticated as an admin.
 */
function mw_get_current_admin_id(): ?int
{
    if (!mw_is_admin_authenticated()) {
        return null;
    }

    return mw_parse_positive_int($_SESSION['mw_admin_id']);
}

/**
 * Enforces server-side admin authentication and verifies the admin record exists in `admins`.
 * Redirects to admin/login.php if unauthorized.
 */
function mw_require_admin(string $loginRedirect = 'login.php'): int
{
    $adminId = mw_get_current_admin_id();
    if ($adminId === null) {
        header('Location: ' . $loginRedirect);
        exit;
    }

    try {
        $pdo = mw_get_pdo();
        $stmt = $pdo->prepare('SELECT id, username FROM admins WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $adminId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            unset(
                $_SESSION['mw_admin_authenticated'],
                $_SESSION['mw_admin_id'],
                $_SESSION['mw_admin_username']
            );
            header('Location: ' . $loginRedirect);
            exit;
        }
        $_SESSION['mw_admin_username'] = (string) $row['username'];
        return (int) $row['id'];
    } catch (Throwable $e) {
        error_log('[MemoryWall Admin Auth] Failed to verify admin account.');
        throw new RuntimeException('Unable to verify administrator session right now.');
    }
}

/**
 * Establishes an authenticated admin session with regenerated session ID and rotated CSRF token.
 */
function mw_login_admin_session(int $adminId, string $username): void
{
    mw_regenerate_session();
    mw_rotate_csrf_token();

    $_SESSION['mw_admin_authenticated'] = true;
    $_SESSION['mw_admin_id'] = $adminId;
    $_SESSION['mw_admin_username'] = $username;
}

/**
 * Clears admin authentication session state cleanly without destroying unrelated session data.
 */
function mw_logout_admin_session(): void
{
    unset(
        $_SESSION['mw_admin_authenticated'],
        $_SESSION['mw_admin_id'],
        $_SESSION['mw_admin_username']
    );
    mw_regenerate_session();
    mw_rotate_csrf_token();
}
