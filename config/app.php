<?php
declare(strict_types=1);

/**
 * Application-level configuration for MemoryWall.
 *
 * Configure `base_url` via `MEMORYWALL_APP_BASE_URL` or `config/app.local.php`
 * (e.g. "http://localhost/MemoryWall"). Never relies on an untrusted HTTP_HOST header.
 */
return [
    'env_base_url_var' => 'MEMORYWALL_APP_BASE_URL',
    'default_base_url' => 'http://localhost/MemoryWall',
    'qr_cache_ttl_seconds' => 600,
    'enable_web_tests' => false,
];
