<?php
declare(strict_types=1);

/**
 * Focused foundation test for MemoryWall private storage validation & probes.
 * Run via browser (http://localhost/MemoryWall/tests/storage_foundation_test.php)
 * or CLI (php tests/storage_foundation_test.php).
 */

require_once __DIR__ . '/../includes/test_guard.php';
mw_require_test_environment();
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');

$failures = [];

function mw_storage_assert(bool $condition, string $label, array &$failures): void
{
    if (!$condition) {
        $failures[] = $label;
    }
}

// 1. Reject relative path
$relativeRejected = false;
try {
    mw_resolve_private_storage_root('storage_private/MemoryWall');
} catch (RuntimeException $e) {
    $relativeRejected = true;
}
mw_storage_assert($relativeRejected, 'Relative storage path is rejected', $failures);

// 2. Reject path inside project root / htdocs / DOCUMENT_ROOT
$webRootRejected = false;
try {
    mw_resolve_private_storage_root(__DIR__ . '/../private_uploads');
} catch (RuntimeException $e) {
    $webRootRejected = true;
}
mw_storage_assert($webRootRejected, 'Path inside project web root is rejected', $failures);

// 3. Reject traversal filename inside a private subdirectory
$traversalRejected = false;
try {
    mw_resolve_private_file_path('photos', '../evil.jpg', '/var/lib/storage_private/MemoryWall');
} catch (RuntimeException $e) {
    $traversalRejected = true;
}
mw_storage_assert($traversalRejected, 'Traversal filename in private file resolution is rejected', $failures);

// 4. Reject unknown subdirectory
$badSubdirRejected = false;
try {
    mw_resolve_private_subdir('logs', '/var/lib/storage_private/MemoryWall');
} catch (RuntimeException $e) {
    $badSubdirRejected = true;
}
mw_storage_assert($badSubdirRejected, 'Disallowed subdirectory name is rejected', $failures);

// 5. Verify temporary temp-root probe and write-and-delete cleanup when present
$tempTestRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mw_storage_probe_' . bin2hex(random_bytes(4));
$createdDirs = [];
try {
    foreach (['photos', 'temp', 'quarantine'] as $sub) {
        $d = $tempTestRoot . DIRECTORY_SEPARATOR . $sub;
        if (mkdir($d, 0750, true)) {
            $createdDirs[] = $d;
        }
    }
    if (count($createdDirs) === 3) {
        $verifiedMap = mw_verify_private_storage_foundation($tempTestRoot);
        mw_storage_assert(
            isset($verifiedMap['photos'], $verifiedMap['temp'], $verifiedMap['quarantine']),
            'Write-and-delete probe succeeds on photos, temp, and quarantine',
            $failures
        );

        foreach ($createdDirs as $d) {
            $leftovers = glob($d . DIRECTORY_SEPARATOR . '.mw_write_probe_*');
            mw_storage_assert(
                is_array($leftovers) && count($leftovers) === 0,
                'Probe temporary files are cleaned up after test',
                $failures
            );
        }
    }
} finally {
    foreach ($createdDirs as $d) {
        if (is_dir($d)) {
            @rmdir($d);
        }
    }
    if (is_dir($tempTestRoot)) {
        @rmdir($tempTestRoot);
    }
}

if (empty($failures)) {
    echo "MemoryWall Private Storage Foundation Test: PASSED
";
    echo "Required Subdirectories : photos, temp, quarantine
";
    echo "All storage path & probe assertions succeeded.
";
} else {
    http_response_code(500);
    echo "MemoryWall Private Storage Foundation Test: FAILED
";
    foreach ($failures as $fail) {
        echo " - " . $fail . "
";
    }
}
