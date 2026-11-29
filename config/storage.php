<?php
declare(strict_types=1);

/**
 * Private storage configuration for MemoryWall.
 * Stores uploaded media outside the public web root and outside DOCUMENT_ROOT.
 * Required subdirectories: photos, temp, quarantine.
 */
return [
    'env_override_var' => 'MEMORYWALL_PRIVATE_STORAGE_PATH',
    'windows_default_root' => 'C:/xampp/storage_private/MemoryWall',
    'linux_default_root' => '/var/lib/storage_private/MemoryWall',
    'required_subdirs' => ['photos', 'temp', 'quarantine'],
    'probe_prefix' => '.mw_write_probe_',
];
