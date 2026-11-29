<?php
declare(strict_types=1);

/**
 * Optional local application configuration override for MemoryWall.
 * Copy this file to config/app.local.php if you need a custom canonical base URL
 * instead of setting MEMORYWALL_APP_BASE_URL in your server/environment.
 * Keep config/app.local.php local and never commit secrets.
 */
return [
    'base_url' => 'http://localhost/MemoryWall',
];
