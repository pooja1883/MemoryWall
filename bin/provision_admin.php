<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'Forbidden: CLI only.';
    exit(1);
}

require_once __DIR__ . '/../includes/bootstrap.php';

/**
 * Restores terminal echo on Unix-like systems when suppressed.
 */
function mw_cli_restore_echo(bool &$echoSuppressed): void
{
    if (!$echoSuppressed) {
        return;
    }
    if (DIRECTORY_SEPARATOR !== '\\') {
        @shell_exec('stty echo 2>/dev/null');
    }
    $echoSuppressed = false;
}

/**
 * Prompts for a secret line on CLI without accepting passwords via command-line arguments,
 * suppressing echo on Windows (via PowerShell when available) and Unix/POSIX (via stty).
 * Always restores terminal echo on completion or error.
 */
function mw_cli_prompt_secret(string $promptText): string
{
    $echoSuppressed = false;
    try {
        fwrite(STDOUT, $promptText);

        if (DIRECTORY_SEPARATOR === '\\') {
            if (function_exists('stream_isatty') && @stream_isatty(STDIN)) {
                $psCmd = 'powershell -NoProfile -Command "$s = Read-Host -AsSecureString; $b = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($s); try { [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($b) } finally { [System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }"';
                $psOut = @shell_exec($psCmd);
                if (is_string($psOut)) {
                    return rtrim($psOut, "\r\n");
                }
            }
        } else {
            if (function_exists('stream_isatty') && @stream_isatty(STDIN)) {
                $sttyOut = @shell_exec('stty -echo 2>/dev/null');
                if ($sttyOut !== null) {
                    $echoSuppressed = true;
                }
            }
        }

        $line = fgets(STDIN);
        if ($echoSuppressed) {
            mw_cli_restore_echo($echoSuppressed);
            fwrite(STDOUT, "\n");
        }

        if (!is_string($line)) {
            return '';
        }

        return rtrim($line, "\r\n");
    } finally {
        mw_cli_restore_echo($echoSuppressed);
    }
}

$usernameArg = ($argc >= 2 && is_string($argv[1])) ? mw_trim_string($argv[1]) : '';
if ($usernameArg === '') {
    fwrite(STDOUT, "Enter admin username (3-32 chars, A-Za-z0-9_-): ");
    $uLine = fgets(STDIN);
    $username = is_string($uLine) ? mw_trim_string($uLine) : '';
} else {
    $username = $usernameArg;
}

if (!mw_is_valid_username($username)) {
    fwrite(STDERR, "Error: Username must be 3-32 characters (letters, numbers, underscores, hyphens).\n");
    exit(1);
}

$password = mw_cli_prompt_secret("Enter admin password (8-128 chars): ");
$passwordConfirm = mw_cli_prompt_secret("Confirm admin password: ");

if ($password === '' || strlen($password) < 8 || strlen($password) > 128) {
    fwrite(STDERR, "Error: Password must be between 8 and 128 characters.\n");
    exit(1);
}

if (!hash_equals($password, $passwordConfirm)) {
    fwrite(STDERR, "Error: Passwords do not match.\n");
    exit(1);
}

try {
    $pdo = mw_get_pdo();
    $pdo->beginTransaction();

    $chk = $pdo->prepare('SELECT id FROM admins WHERE username = :username LIMIT 1 FOR UPDATE');
    $chk->execute([':username' => $username]);
    if ($chk->fetch() !== false) {
        $pdo->rollBack();
        fwrite(STDERR, "Error: Admin username already exists.\n");
        exit(1);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($hash === false) {
        $pdo->rollBack();
        fwrite(STDERR, "Error: Could not hash password.\n");
        exit(1);
    }

    $ins = $pdo->prepare('INSERT INTO admins (username, password_hash) VALUES (:username, :password_hash)');
    $ins->execute([
        ':username' => $username,
        ':password_hash' => $hash,
    ]);
    $newId = (int) $pdo->lastInsertId();
    $pdo->commit();

    fwrite(STDOUT, "Admin account provisioned (ID #{$newId}, username: {$username}).\n");
    exit(0);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Error: Failed to provision admin account.\n");
    exit(1);
}
