<?php
declare(strict_types=1);

/**
 * Private storage path resolution, containment/symlink validation,
 * and temporary write-and-delete writability probes.
 */

/**
 * Loads private storage configuration settings.
 *
 * @return array<string, mixed>
 */
function mw_get_storage_config(): array
{
    static $config = null;

    if (is_array($config)) {
        return $config;
    }

    $loaded = require __DIR__ . '/../config/storage.php';
    if (!is_array($loaded)) {
        error_log('[MemoryWall Storage] Invalid storage configuration format.');
        throw new RuntimeException('Private storage configuration is invalid.');
    }

    $config = $loaded;
    return $config;
}

/**
 * Checks whether the current runtime OS is Windows.
 */
function mw_is_windows_os(): bool
{
    return DIRECTORY_SEPARATOR === '\\' || stripos(PHP_OS_FAMILY, 'Windows') === 0;
}

/**
 * Normalizes path separators to forward slashes and strips trailing slashes (except root '/' or 'C:/').
 */
function mw_normalize_slashes(string $path): string
{
    $norm = str_replace('\\', '/', trim($path));
    if ($norm === '/') {
        return '/';
    }

    if (preg_match('#^[A-Za-z]:/$#', $norm) === 1) {
        return strtoupper($norm[0]) . ':/';
    }

    return rtrim($norm, '/');
}

/**
 * Checks whether a path string is absolute on Windows (drive or UNC) or POSIX.
 */
function mw_is_absolute_path(string $path): bool
{
    $trimmed = trim($path);
    if ($trimmed === '') {
        return false;
    }

    $normalized = str_replace('\\', '/', $trimmed);

    if (str_starts_with($normalized, '/')) {
        return true;
    }

    // Windows drive letter path (e.g., C:/... or C:\...)
    if (preg_match('#^[A-Za-z]:/#', $normalized) === 1) {
        return true;
    }

    // Windows UNC path (//server/share or \\server\share)
    if (preg_match('#^//[^/]+/[^/]+#', $normalized) === 1) {
        return true;
    }

    return false;
}

/**
 * Returns normalized candidate web-root and DOCUMENT_ROOT boundaries to reject.
 *
 * @return string[]
 */
function mw_get_forbidden_web_roots(): array
{
    $roots = [];

    $projectRootReal = realpath(__DIR__ . '/..');
    if ($projectRootReal !== false) {
        $roots[] = mw_normalize_slashes($projectRootReal);
        $publicCandidate = $projectRootReal . DIRECTORY_SEPARATOR . 'public';
        $publicReal = realpath($publicCandidate);
        $roots[] = mw_normalize_slashes($publicReal !== false ? $publicReal : $publicCandidate);
    }

    if (!empty($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT'])) {
        $docRootRaw = trim($_SERVER['DOCUMENT_ROOT']);
        if ($docRootRaw !== '') {
            $docRootReal = realpath($docRootRaw);
            $roots[] = mw_normalize_slashes($docRootReal !== false ? $docRootReal : $docRootRaw);
        }
    }

    if (mw_is_windows_os()) {
        $xamppHtdocsReal = realpath('C:/xampp/htdocs');
        $roots[] = mw_normalize_slashes($xamppHtdocsReal !== false ? $xamppHtdocsReal : 'C:/xampp/htdocs');
    } else {
        $lamppHtdocsReal = realpath('/opt/lampp/htdocs');
        if ($lamppHtdocsReal !== false) {
            $roots[] = mw_normalize_slashes($lamppHtdocsReal);
        }
    }

    return array_values(array_unique(array_filter($roots, static fn(string $p): bool => $p !== '')));
}

/**
 * Checks whether $candidatePath is equal to or nested inside $boundaryPath.
 */
function mw_path_is_within(string $candidatePath, string $boundaryPath): bool
{
    $cand = mw_normalize_slashes($candidatePath);
    $bound = mw_normalize_slashes($boundaryPath);

    if (mw_is_windows_os()) {
        $candCmp = strtolower($cand);
        $boundCmp = strtolower($bound);
    } else {
        $candCmp = $cand;
        $boundCmp = $bound;
    }

    if ($candCmp === $boundCmp) {
        return true;
    }

    $prefix = ($boundCmp === '/') ? '/' : rtrim($boundCmp, '/') . '/';
    return str_starts_with($candCmp, $prefix);
}

/**
 * Walks an existing or partially existing path to ensure no existing component
 * is a symlink pointing to a forbidden web root or using '..' traversal.
 */
function mw_has_unsafe_symlink(string $path): bool
{
    $normalized = mw_normalize_slashes($path);
    if ($normalized === '') {
        return true;
    }

    $parts = explode('/', $normalized);
    $current = '';

    if (str_starts_with($normalized, '/')) {
        $current = '/';
        $parts = array_slice($parts, 1);
    } elseif (preg_match('#^[A-Za-z]:$#', $parts[0] ?? '') === 1) {
        $current = strtoupper($parts[0][0]) . ':/';
        $parts = array_slice($parts, 1);
    }

    foreach ($parts as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            return true;
        }

        $current = ($current === '/' || preg_match('#^[A-Za-z]:/$#', $current) === 1)
            ? $current . $segment
            : $current . '/' . $segment;

        $osPath = str_replace('/', DIRECTORY_SEPARATOR, $current);
        if (is_link($osPath)) {
            $target = realpath($osPath);
            if ($target === false) {
                return true;
            }
            foreach (mw_get_forbidden_web_roots() as $webRoot) {
                if (mw_path_is_within($target, $webRoot)) {
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * Resolves and validates the private storage root directory.
 * Throws RuntimeException if invalid or inside a web root.
 */
function mw_resolve_private_storage_root(?string $overridePath = null): string
{
    $config = mw_get_storage_config();
    $envVar = (string) ($config['env_override_var'] ?? 'MEMORYWALL_PRIVATE_STORAGE_PATH');

    $rawPath = null;
    if ($overridePath !== null) {
        $rawPath = $overridePath;
    } else {
        $envVal = getenv($envVar);
        if (is_string($envVal) && trim($envVal) !== '') {
            $rawPath = $envVal;
        } elseif (isset($_SERVER[$envVar]) && is_string($_SERVER[$envVar]) && trim($_SERVER[$envVar]) !== '') {
            $rawPath = $_SERVER[$envVar];
        } else {
            $rawPath = mw_is_windows_os()
                ? (string) ($config['windows_default_root'] ?? 'C:/xampp/storage_private/MemoryWall')
                : (string) ($config['linux_default_root'] ?? '/var/lib/storage_private/MemoryWall');
        }
    }

    $trimmed = trim($rawPath);
    if ($trimmed === '' || str_contains($trimmed, "\0")) {
        error_log('[MemoryWall Storage] Empty or null-byte storage path rejected.');
        throw new RuntimeException('Private storage path is invalid.');
    }

    $normalizedForCheck = str_replace('\\', '/', $trimmed);
    if (preg_match('#(?:^|/)\.\.(?:/|$)#', $normalizedForCheck) === 1) {
        error_log('[MemoryWall Storage] Path traversal segment rejected in storage root.');
        throw new RuntimeException('Private storage path must not contain parent traversal segments.');
    }

    if (!mw_is_absolute_path($trimmed)) {
        error_log('[MemoryWall Storage] Relative storage path rejected; absolute path required.');
        throw new RuntimeException('Private storage path must be an absolute path.');
    }

    if (mw_has_unsafe_symlink($trimmed)) {
        error_log('[MemoryWall Storage] Unsafe symlink detected in storage root.');
        throw new RuntimeException('Private storage path failed symlink validation.');
    }

    $normalized = mw_normalize_slashes($trimmed);
    $realPath = realpath(str_replace('/', DIRECTORY_SEPARATOR, $normalized));
    $candidateResolved = $realPath !== false ? mw_normalize_slashes($realPath) : $normalized;

    foreach (mw_get_forbidden_web_roots() as $webRoot) {
        if (mw_path_is_within($normalized, $webRoot) || mw_path_is_within($candidateResolved, $webRoot)) {
            error_log('[MemoryWall Storage] Storage path inside web root or DOCUMENT_ROOT rejected.');
            throw new RuntimeException('Private storage path must be outside the public web root.');
        }
    }

    return $candidateResolved;
}

/**
 * Resolves and validates a required private subdirectory (photos, temp, quarantine)
 * strictly contained within the validated private storage root.
 */
function mw_resolve_private_subdir(string $subdir, ?string $overrideRoot = null): string
{
    $config = mw_get_storage_config();
    $allowedSubdirs = $config['required_subdirs'] ?? ['photos', 'temp', 'quarantine'];

    if (!in_array($subdir, $allowedSubdirs, true)) {
        error_log('[MemoryWall Storage] Disallowed private subdirectory requested: ' . $subdir);
        throw new RuntimeException('Invalid private storage subdirectory.');
    }

    $rootResolved = mw_resolve_private_storage_root($overrideRoot);
    $candidate = $rootResolved . '/' . $subdir;

    if (mw_has_unsafe_symlink($candidate)) {
        error_log('[MemoryWall Storage] Unsafe symlink detected in subdirectory: ' . $subdir);
        throw new RuntimeException('Private storage subdirectory failed symlink validation.');
    }

    $osCandidate = str_replace('/', DIRECTORY_SEPARATOR, $candidate);
    $realSubdir = realpath($osCandidate);
    $finalCandidate = $realSubdir !== false ? mw_normalize_slashes($realSubdir) : mw_normalize_slashes($candidate);

    if (!mw_path_is_within($finalCandidate, $rootResolved) || $finalCandidate === $rootResolved) {
        error_log('[MemoryWall Storage] Subdirectory escaped private storage root boundary.');
        throw new RuntimeException('Private storage subdirectory is outside the storage root.');
    }

    foreach (mw_get_forbidden_web_roots() as $webRoot) {
        if (mw_path_is_within($finalCandidate, $webRoot)) {
            error_log('[MemoryWall Storage] Subdirectory inside web root rejected.');
            throw new RuntimeException('Private storage subdirectory must be outside the public web root.');
        }
    }

    return $finalCandidate;
}

/**
 * Performs a real temporary write-and-delete probe on a private directory
 * to verify it exists and is writable. Removes the probe file even on failure.
 */
function mw_verify_dir_writable_probe(string $dirPath): bool
{
    $config = mw_get_storage_config();
    $prefix = (string) ($config['probe_prefix'] ?? '.mw_write_probe_');

    $osDir = str_replace('/', DIRECTORY_SEPARATOR, $dirPath);
    if (!is_dir($osDir)) {
        return false;
    }

    $realDir = realpath($osDir);
    if ($realDir === false) {
        return false;
    }

    $probeName = $prefix . bin2hex(random_bytes(8)) . '.tmp';
    $probeOsPath = $realDir . DIRECTORY_SEPARATOR . $probeName;

    $bytesWritten = @file_put_contents($probeOsPath, 'mw_probe', LOCK_EX);
    if ($bytesWritten === false) {
        if (is_file($probeOsPath)) {
            @unlink($probeOsPath);
        }
        return false;
    }

    $deleted = @unlink($probeOsPath);
    if (!$deleted && is_file($probeOsPath)) {
        @unlink($probeOsPath);
    }

    return $deleted;
}

/**
 * Validates all required private subdirectories (photos, temp, quarantine)
 * using real temporary write-and-delete probes.
 *
 * @return array<string, string> Map of subdirectory name => resolved path
 */
function mw_verify_private_storage_foundation(?string $overrideRoot = null): array
{
    $config = mw_get_storage_config();
    $subdirs = $config['required_subdirs'] ?? ['photos', 'temp', 'quarantine'];
    $verified = [];

    foreach ($subdirs as $subdir) {
        $resolvedSubdir = mw_resolve_private_subdir((string) $subdir, $overrideRoot);
        if (!mw_verify_dir_writable_probe($resolvedSubdir)) {
            error_log('[MemoryWall Storage] Writable probe failed for subdirectory: ' . $subdir);
            throw new RuntimeException('Private storage directory is missing or not writable.');
        }
        $verified[(string) $subdir] = $resolvedSubdir;
    }

    return $verified;
}

/**
 * Resolves a safe target file path inside a validated private subdirectory
 * using a basename only (no directory traversal or nested slashes).
 */
function mw_resolve_private_file_path(string $subdir, string $filename, ?string $overrideRoot = null): string
{
    if ($filename === '' || str_contains($filename, "\0")) {
        throw new RuntimeException('Invalid private file name.');
    }

    if (str_contains($filename, '/') || str_contains($filename, '\\') || $filename === '.' || $filename === '..') {
        throw new RuntimeException('Private file name must not contain path separators or traversal.');
    }

    if (preg_match('/^[A-Za-z0-9._-]+$/', $filename) !== 1) {
        throw new RuntimeException('Private file name contains disallowed characters.');
    }

    $dirResolved = mw_resolve_private_subdir($subdir, $overrideRoot);
    $candidate = $dirResolved . '/' . $filename;

    if (mw_has_unsafe_symlink($candidate)) {
        throw new RuntimeException('Target private file path failed symlink validation.');
    }

    $osCandidate = str_replace('/', DIRECTORY_SEPARATOR, $candidate);
    $realCandidate = realpath($osCandidate);
    $finalPath = $realCandidate !== false ? mw_normalize_slashes($realCandidate) : mw_normalize_slashes($candidate);

    if (!mw_path_is_within($finalPath, $dirResolved) || $finalPath === $dirResolved) {
        throw new RuntimeException('Target private file path escaped directory boundary.');
    }

    return $finalPath;
}
