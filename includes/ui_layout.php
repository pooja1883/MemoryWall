<?php
declare(strict_types=1);

/**
 * Shared UI layout helpers, Google Fonts head loader, inline SVG icons (no emojis),
 * and the dark navy Admin sidebar shell.
 */

/**
 * Builds a cache-busted asset href relative to the current page prefix.
 */
function mw_asset_href(string $assetPrefix, string $relativePath): string
{
    $cleanRel = ltrim($relativePath, '/');
    $fullFsPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRel);
    $version = is_file($fullFsPath) ? (string) @filemtime($fullFsPath) : '1';
    if ($version === '' || $version === '0') {
        $version = '1';
    }

    return htmlspecialchars($assetPrefix . $cleanRel . '?v=' . $version, ENT_QUOTES, 'UTF-8');
}

/**
 * Renders a crisp inline SVG icon (100% accessible, no emojis).
 */
function mw_svg_icon(string $name, string $extraClass = ''): string
{
    $cls = trim('mw-icon ' . $extraClass);
    $paths = match ($name) {
        'camera' => '<path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/>',
        'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
        'check' => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
        'alert' => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
        'warning' => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        'qr' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="3" height="3"/><line x1="21" y1="14" x2="21" y2="21"/><line x1="14" y1="21" x2="21" y2="21"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
        'image' => '<rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
        'trash' => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
        'list' => '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>',
        'tv' => '<rect x="2" y="7" width="20" height="15" rx="2" ry="2"/><polyline points="17 2 12 7 7 2"/>',
        'copy' => '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'menu' => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
        'plus' => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
        default => '<circle cx="12" cy="12" r="9"/>',
    };

    return '<svg class="' . htmlspecialchars($cls, ENT_QUOTES, 'UTF-8') . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
}

/**
 * Outputs the shared HTML5 <head> including Google Fonts (Space Grotesk + Inter)
 * and the shared MemoryWall CSS stylesheet with cache busting.
 */
function mw_render_html_head(string $title, string $assetPrefix = '../'): void
{
    $cssHref = mw_asset_href($assetPrefix, 'assets/css/memorywall.css');
    $safeTitle = mw_escape($title);
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$safeTitle}</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Space+Grotesk:wght@600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="{$cssHref}">
</head>
HTML;
}

/**
 * Renders the shared Admin shell with collapsible mobile/tablet navigation
 * and persistent dark navy sidebar on desktop (1024px+).
 */
function mw_render_admin_shell_start(
    string $activeNav,
    string $adminUsername,
    int $pendingDeletionCount = 0,
    ?int $contextEventId = null
): void {
    $eventsHref = 'events.php';
    $photosHref = $contextEventId !== null ? 'event_photos.php?event_id=' . $contextEventId : 'event_photos.php';
    $delHref = 'deletion_requests.php';
    $logHref = $contextEventId !== null ? 'action_log.php?event_id=' . $contextEventId : 'action_log.php';

    $navItems = [
        ['key' => 'events', 'label' => 'Events', 'href' => $eventsHref, 'icon' => 'calendar', 'badge' => null],
        ['key' => 'photos', 'label' => 'Photos', 'href' => $photosHref, 'icon' => 'image', 'badge' => null],
        ['key' => 'deletions', 'label' => 'Deletion requests', 'href' => $delHref, 'icon' => 'trash', 'badge' => $pendingDeletionCount > 0 ? (string) $pendingDeletionCount : null],
        ['key' => 'logs', 'label' => 'Action log', 'href' => $logHref, 'icon' => 'list', 'badge' => null],
    ];
    ?>
<body>
  <div class="mw-admin-mobile-bar">
    <a href="events.php" class="mw-sidebar-brand" style="padding:0;">
      <span class="mw-brand-dot"><?php echo mw_svg_icon('camera', 'mw-icon-sm'); ?></span>
      <span>MemoryWall Admin</span>
    </a>
    <button type="button" class="mw-btn mw-btn-navy mw-btn-sm" id="mwSidebarToggle" aria-label="Toggle navigation menu" aria-expanded="false" aria-controls="mwAdminSidebar">
      <?php echo mw_svg_icon('menu'); ?>
    </button>
  </div>

  <div class="mw-sidebar-backdrop" id="mwSidebarBackdrop" aria-hidden="true"></div>

  <div class="mw-admin-shell">
    <aside class="mw-sidebar" id="mwAdminSidebar" aria-label="Administrator Navigation">
      <a href="events.php" class="mw-sidebar-brand">
        <span class="mw-brand-dot"><?php echo mw_svg_icon('camera', 'mw-icon-sm'); ?></span>
        <span>MemoryWall</span>
      </a>
      <div class="mw-sidebar-sub">Administrator Workspace</div>

      <nav class="mw-sidebar-nav">
        <?php foreach ($navItems as $item): ?>
          <a href="<?php echo mw_escape($item['href']); ?>" class="mw-nav-link <?php echo $activeNav === $item['key'] ? 'is-active' : ''; ?>">
            <span class="mw-nav-link-inner">
              <?php echo mw_svg_icon($item['icon']); ?>
              <span><?php echo mw_escape($item['label']); ?></span>
            </span>
            <?php if ($item['badge'] !== null): ?>
              <span class="mw-nav-count"><?php echo mw_escape($item['badge']); ?></span>
            <?php endif; ?>
          </a>
        <?php endforeach; ?>
      </nav>

      <div class="mw-sidebar-footer">
        <div class="mw-sidebar-user">Signed in as <strong><?php echo mw_escape($adminUsername); ?></strong></div>
        <a href="../index.php" class="mw-nav-link" style="padding:8px 10px;">
          <span class="mw-nav-link-inner"><?php echo mw_svg_icon('qr', 'mw-icon-sm'); ?><span>Public Portal</span></span>
        </a>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="mw-btn mw-btn-secondary mw-btn-block mw-btn-sm">
            <?php echo mw_svg_icon('logout', 'mw-icon-sm'); ?>
            <span>Log Out</span>
          </button>
        </form>
      </div>
    </aside>

    <main class="mw-admin-main">
    <?php
}

/**
 * Closes the Admin shell and includes shared admin JavaScript with cache busting.
 */
function mw_render_admin_shell_end(): void
{
    $jsHref = mw_asset_href('../', 'assets/js/admin-ui.js');
    ?>
    </main>
  </div>
  <script src="<?php echo $jsHref; ?>"></script>
</body>
</html>
    <?php
}
