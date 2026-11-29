<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/slideshow_queue.php';
require_once __DIR__ . '/../includes/ui_layout.php';
require_once __DIR__ . '/../includes/qr_svg.php';

$rawToken = '';
$hadQueryToken = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (mw_verify_csrf_token($csrf)) {
        $rawToken = mw_trim_string($_POST['token'] ?? '');
    } else {
        $errorMessage = 'Your session expired or the security token was invalid. Please try again.';
    }
} elseif (!empty($_GET['token']) && is_string($_GET['token'])) {
    $rawToken = mw_trim_string($_GET['token']);
    $hadQueryToken = $rawToken !== '';
}

$errorMessage = $errorMessage ?? '';
$statusNotice = '';
$displayId = null;
$eventConfig = null;
$initialItems = [];
$qrDataUri = '';

if ($rawToken !== '') {
    if (preg_match('/^[0-9a-fA-F]{64}$/', $rawToken) !== 1) {
        $errorMessage = 'Please enter a valid 64-character slideshow display token.';
    } else {
        try {
            $pdo = mw_get_pdo();
            $tokenHash = mw_sha256_hex(strtolower($rawToken));
            $evStmt = $pdo->prepare(
                'SELECT id, title, status, slideshow_token_hash, qr_token_hash, qr_token_encrypted
                 FROM events
                 WHERE slideshow_token_hash = :hash
                 LIMIT 1'
            );
            $evStmt->execute([':hash' => $tokenHash]);
            $evRow = $evStmt->fetch();

            if (!is_array($evRow)) {
                $errorMessage = 'This slideshow link or token is invalid or has been replaced.';
            } else {
                $eventId = (int) $evRow['id'];
                $evStatus = (string) $evRow['status'];

                if ($evStatus === 'draft') {
                    $errorMessage = 'This event is currently in draft mode. Live slideshow display is not open yet.';
                } elseif ($evStatus === 'ended') {
                    $errorMessage = 'This event has ended. Live slideshow playback is closed.';
                } else {
                    $eventConfig = mw_get_event_slideshow_config($pdo, $eventId);
                    if (!is_array($eventConfig)) {
                        $errorMessage = 'Unable to load slideshow settings for this event.';
                    } else {
                        $insDisplay = $pdo->prepare(
                            'INSERT INTO slideshow_displays (event_id, started_at, last_seen_at)
                             VALUES (:eid, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
                        );
                        $insDisplay->execute([':eid' => $eventId]);
                        $displayId = (int) $pdo->lastInsertId();

                        if (!isset($_SESSION['mw_slideshow_displays']) || !is_array($_SESSION['mw_slideshow_displays'])) {
                            $_SESSION['mw_slideshow_displays'] = [];
                        }
                        $_SESSION['mw_slideshow_displays'][$displayId] = [
                            'event_id' => $eventId,
                            'slideshow_token_hash' => (string) $eventConfig['slideshow_token_hash'],
                        ];

                        if ($evStatus === 'active') {
                            $initialItems = mw_get_eligible_slideshow_items($pdo, $eventId);
                        } else {
                            $statusNotice = 'This event is currently paused. Waiting for the administrator to resume.';
                        }

                        $qrHash = (string) ($evRow['qr_token_hash'] ?? '');
                        $qrEnc = (string) ($evRow['qr_token_encrypted'] ?? '');
                        if ($qrHash !== '' && $qrEnc !== '') {
                            try {
                                $rawQrToken = mw_decrypt_event_token($qrEnc, $qrHash);
                                $eventQrUrl = mw_build_visitor_qr_url($rawQrToken);
                                $qrDataUri = mw_qr_svg_to_data_uri(mw_render_qr_svg($eventQrUrl, 240, 18));
                            } catch (Throwable $qrErr) {
                                error_log('[MemoryWall Slideshow] Could not decrypt event QR for TV corner card.');
                                $qrDataUri = '';
                            }
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[MemoryWall Slideshow] Failed initializing display session.');
            $errorMessage = 'Unable to initialize the slideshow display right now.';
        }
    }
}

$pageTitle = is_array($eventConfig)
    ? ((string) $eventConfig['title'] . ' — Live Slideshow · MemoryWall')
    : 'Live Slideshow · MemoryWall';

mw_render_html_head($pageTitle, '../');
?>
<?php if ($displayId === null || !is_array($eventConfig)): ?>
<body class="mw-visitor-page mw-visitor-page-centered">
  <main class="mw-visitor-shell mw-visitor-shell-narrow" role="main">
    <div class="mw-card">
      <div class="mw-brand-pill" style="margin-bottom:14px;">
        <?php echo mw_svg_icon('tv'); ?>
        <span>MemoryWall &middot; Live Display</span>
      </div>
      <h1 class="mw-page-title">Live Slideshow</h1>
      <p class="mw-subtitle">Open the display link provided by your event host, or enter the 64-character slideshow access token below.</p>

      <?php if ($errorMessage !== ''): ?>
        <div class="mw-alert mw-alert-error" role="alert">
          <?php echo mw_svg_icon('alert'); ?>
          <div class="mw-alert-body">
            <p class="mw-alert-title">Display Unavailable</p>
            <div><?php echo mw_escape($errorMessage); ?></div>
          </div>
        </div>
      <?php endif; ?>

      <form method="post" action="index.php" class="mw-stack">
        <?php echo mw_csrf_input(); ?>
        <div class="mw-field" style="margin-bottom:4px;">
          <label for="tokenInput" class="mw-label">Slideshow Access Token</label>
          <input
            type="text"
            id="tokenInput"
            name="token"
            class="mw-input"
            placeholder="Paste 64-character slideshow token"
            autocomplete="off"
            required
          >
        </div>
        <button type="submit" class="mw-btn mw-btn-primary mw-btn-block">
          <?php echo mw_svg_icon('tv'); ?>
          <span>Launch Slideshow Display</span>
        </button>
      </form>
    </div>
  </main>
</body>
<?php else: ?>
<?php
  $bootPayload = [
      'displayId' => (int) $displayId,
      'eventStatus' => (string) $eventConfig['status'],
      'slideDurationSeconds' => (int) $eventConfig['slide_duration_seconds'],
      'initialItems' => $initialItems,
  ];
  $bootJson = json_encode(
      $bootPayload,
      JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
  );
  if (!is_string($bootJson)) {
      $bootJson = '{}';
  }
?>
<body class="mw-tv-body">
  <main class="mw-tv-main" role="main" aria-label="Live event slideshow">
    <div class="mw-tv-top-pill">
      <span class="mw-badge <?php echo $eventConfig['status'] === 'paused' ? 'mw-badge-warning' : 'mw-badge-success'; ?>">
        <?php echo $eventConfig['status'] === 'paused' ? 'Paused' : 'Live'; ?>
      </span>
      <button type="button" id="fullscreenBtn" class="mw-tv-fs-btn">Fullscreen</button>
    </div>

    <img id="slideImage" class="mw-tv-photo" alt="Event slideshow photo">

    <div id="emptyState" class="mw-tv-empty">
      <h2 id="emptyHeading">
        <?php echo $statusNotice !== '' ? 'Slideshow paused' : 'Waiting for the first photo'; ?>
      </h2>
      <p id="emptyMessage">
        <?php echo $statusNotice !== '' ? mw_escape($statusNotice) : 'Scan the QR code to upload and share your photo to this event.'; ?>
      </p>
    </div>

    <div id="slideOverlay" class="mw-tv-overlay" style="display:none;">
      <div class="mw-tv-overlay-row">
        <div>
          <h1 class="mw-tv-event-title"><?php echo mw_escape((string) $eventConfig['title']); ?></h1>
          <p id="slideSharedBy" class="mw-tv-shared-by">Shared by Visitor</p>
        </div>
        <span class="mw-badge mw-badge-neutral" style="background:rgba(255,255,255,0.14);color:#FBF8F3;border-color:rgba(255,255,255,0.22);">
          <?php echo (int) $eventConfig['slide_duration_seconds']; ?>s per photo
        </span>
      </div>
      <div class="mw-tv-progress-track" aria-hidden="true">
        <div id="slideProgressFill" class="mw-tv-progress-fill"></div>
      </div>
    </div>
  </main>

  <aside class="mw-tv-side" aria-label="Upcoming photos and event QR code">
    <div style="min-height:0;display:flex;flex-direction:column;flex:1 1 auto;">
      <h2 class="mw-tv-upnext-title">
        <span>Up next</span>
        <span id="upNextCount"><?php echo count($initialItems); ?></span>
      </h2>
      <div id="upNextList" class="mw-tv-upnext-list"></div>
    </div>

    <div class="mw-tv-qr-card">
      <?php if ($qrDataUri !== ''): ?>
        <img src="<?php echo mw_escape($qrDataUri); ?>" alt="QR code to add photos to this event">
        <p class="mw-tv-qr-label">Scan to add your photos</p>
      <?php else: ?>
        <p class="mw-tv-qr-label">QR unavailable</p>
        <p class="mw-help" style="margin:4px 0 0;color:#5B5870;">Generate a visitor QR in Event Settings to display it here.</p>
      <?php endif; ?>
    </div>
  </aside>

  <script type="application/json" id="mwSlideshowBoot"><?php echo $bootJson; ?></script>
  <script>
    const displayId = <?php echo (int) $displayId; ?>;
    if (window.history && typeof window.history.replaceState === 'function' && <?php echo $hadQueryToken ? 'true' : 'false'; ?>) {
      window.history.replaceState({}, document.title, window.location.pathname);
    }
  </script>
  <script src="<?php echo mw_asset_href('../', 'assets/js/slideshow.js'); ?>"></script>
</body>
<?php endif; ?>
</html>
