<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/slideshow_queue.php';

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

if ($rawToken !== '') {
    if (preg_match('/^[0-9a-fA-F]{64}$/', $rawToken) !== 1) {
        $errorMessage = 'Please enter a valid 64-character slideshow display token.';
    } else {
        try {
            $pdo = mw_get_pdo();
            $tokenHash = mw_sha256_hex(strtolower($rawToken));
            $evStmt = $pdo->prepare(
                'SELECT id, title, status, slideshow_token_hash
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
                            $statusNotice = 'This event is currently paused. Waiting for administrator to resume.';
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo is_array($eventConfig) ? mw_escape($eventConfig['title']) . ' — Live Slideshow' : 'Live Slideshow — MemoryWall'; ?></title>
  <style>
    * { box-sizing: border-box; }
    html, body {
      margin: 0;
      padding: 0;
      width: 100%;
      height: 100%;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    }
    body.stage-body {
      background: #0b0f19;
      color: #f9fafb;
      display: flex;
      flex-direction: column;
      overflow: hidden;
    }
    body.entry-body {
      background: #f4f6f9;
      color: #1f2937;
      padding: 40px 16px;
    }
    .entry-card {
      max-width: 480px;
      margin: 0 auto;
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      padding: 24px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
    }
    .alert-error {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.9rem;
    }
    input[type="text"] {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      font-size: 0.95rem;
      margin-bottom: 12px;
    }
    .btn-primary {
      width: 100%;
      padding: 11px 16px;
      background: #2563eb;
      color: #ffffff;
      border: none;
      border-radius: 7px;
      font-size: 0.95rem;
      font-weight: 600;
      cursor: pointer;
    }
    .hud {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
      padding: 12px 20px;
      background: rgba(17, 24, 39, 0.92);
      border-bottom: 1px solid #1f2937;
      z-index: 2;
    }
    .hud-title {
      font-size: 1.1rem;
      font-weight: 700;
      margin: 0;
    }
    .hud-meta {
      display: flex;
      align-items: center;
      gap: 12px;
      font-size: 0.86rem;
      color: #d1d5db;
    }
    .hud-btn {
      padding: 6px 12px;
      border-radius: 6px;
      border: 1px solid #4b5563;
      background: #1f2937;
      color: #f9fafb;
      font-size: 0.82rem;
      font-weight: 600;
      cursor: pointer;
    }
    .stage {
      flex: 1 1 auto;
      display: flex;
      align-items: center;
      justify-content: center;
      position: relative;
      padding: 20px;
      min-height: 0;
    }
    .stage img {
      max-width: 100%;
      max-height: 100%;
      object-fit: contain;
      border-radius: 8px;
      box-shadow: 0 12px 36px rgba(0, 0, 0, 0.55);
      display: none;
    }
    .empty-state {
      text-align: center;
      max-width: 520px;
      color: #d1d5db;
      padding: 28px;
      border: 1px dashed #374151;
      border-radius: 12px;
      background: rgba(17, 24, 39, 0.6);
    }
    .caption-bar {
      padding: 12px 22px;
      background: rgba(17, 24, 39, 0.92);
      border-top: 1px solid #1f2937;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
      font-size: 0.96rem;
    }
    .badge {
      display: inline-block;
      padding: 3px 9px;
      border-radius: 999px;
      font-size: 0.78rem;
      font-weight: 700;
      background: #065f46;
      color: #ecfdf5;
    }
    .badge-paused { background: #92400e; color: #fffbeb; }
    .badge-ended { background: #991b1b; color: #fef2f2; }
  </style>
</head>
<?php if ($displayId === null || !is_array($eventConfig)): ?>
<body class="entry-body">
  <main class="entry-card">
    <h1 style="margin:0 0 8px;font-size:1.35rem;">Open Event Slideshow</h1>
    <p style="margin:0 0 18px;color:#4b5563;font-size:0.92rem;">Open a valid event slideshow link or enter the event's 64-character slideshow token.</p>

    <?php if ($errorMessage !== ''): ?>
      <div class="alert-error" role="alert"><?php echo mw_escape($errorMessage); ?></div>
    <?php endif; ?>

    <form method="post" action="index.php" novalidate>
      <?php echo mw_csrf_input(); ?>
      <label for="tokenInput" style="display:block;font-weight:600;font-size:0.9rem;margin-bottom:6px;">Slideshow Access Token</label>
      <input type="text" id="tokenInput" name="token" placeholder="Enter 64-character slideshow token" required>
      <button type="submit" class="btn-primary">Launch Slideshow Display</button>
    </form>
  </main>
</body>
<?php else: ?>
<body class="stage-body">
  <header class="hud">
    <h1 class="hud-title"><?php echo mw_escape((string) $eventConfig['title']); ?></h1>
    <div class="hud-meta">
      <span id="statusBadge" class="badge <?php echo $eventConfig['status'] === 'paused' ? 'badge-paused' : ''; ?>">
        <?php echo mw_escape(strtoupper((string) $eventConfig['status'])); ?>
      </span>
      <span id="durationLabel">Duration: <?php echo (int) $eventConfig['slide_duration_seconds']; ?>s</span>
      <span id="queueLabel">Queue: <?php echo count($initialItems); ?> eligible</span>
      <button type="button" id="fullscreenBtn" class="hud-btn">Fullscreen</button>
    </div>
  </header>

  <main class="stage">
    <img id="slideImage" alt="Event slideshow photo">
    <div id="emptyState" class="empty-state">
      <h2 id="emptyHeading" style="margin:0 0 8px;font-size:1.2rem;">
        <?php echo $statusNotice !== '' ? 'Slideshow Paused' : 'Waiting for Photos'; ?>
      </h2>
      <p id="emptyMessage" style="margin:0;font-size:0.95rem;line-height:1.45;">
        <?php echo $statusNotice !== '' ? mw_escape($statusNotice) : 'Consented visitor photos for this event will appear here automatically.'; ?>
      </p>
    </div>
  </main>

  <footer class="caption-bar">
    <div id="slideCaption">Ready</div>
    <div id="pollStatus" style="font-size:0.8rem;color:#9ca3af;">Live updates active</div>
  </footer>

  <?php if ($hadQueryToken): ?>
  <script>
    if (window.history && typeof window.history.replaceState === 'function') {
      window.history.replaceState({}, document.title, window.location.pathname);
    }
  </script>
  <?php endif; ?>

  <script>
    (function () {
      const displayId = <?php echo (int) $displayId; ?>;
      let eventStatus = <?php echo json_encode((string) $eventConfig['status']); ?>;
      let slideDurationSeconds = <?php echo (int) $eventConfig['slide_duration_seconds']; ?>;
      let eligibleOrder = <?php echo json_encode($initialItems, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;

      let pendingQueue = eligibleOrder.slice();
      let currentSlide = null;
      let displayedIds = new Set();
      let slideTimer = null;
      let pollInFlight = false;

      const imgEl = document.getElementById('slideImage');
      const emptyEl = document.getElementById('emptyState');
      const emptyHeadingEl = document.getElementById('emptyHeading');
      const emptyMsgEl = document.getElementById('emptyMessage');
      const captionEl = document.getElementById('slideCaption');
      const queueLabelEl = document.getElementById('queueLabel');
      const durationLabelEl = document.getElementById('durationLabel');
      const statusBadgeEl = document.getElementById('statusBadge');
      const pollStatusEl = document.getElementById('pollStatus');
      const fullscreenBtn = document.getElementById('fullscreenBtn');

      function updateHud() {
        durationLabelEl.textContent = 'Duration: ' + slideDurationSeconds + 's';
        queueLabelEl.textContent = 'Eligible: ' + eligibleOrder.length + ' · Pending: ' + pendingQueue.length;
        statusBadgeEl.textContent = String(eventStatus).toUpperCase();
        statusBadgeEl.className = 'badge' + (eventStatus === 'paused' ? ' badge-paused' : (eventStatus === 'ended' || eventStatus === 'revoked' ? ' badge-ended' : ''));
      }

      function showEmpty(heading, message) {
        if (slideTimer !== null) {
          clearTimeout(slideTimer);
          slideTimer = null;
        }
        currentSlide = null;
        imgEl.style.display = 'none';
        imgEl.removeAttribute('src');
        emptyHeadingEl.textContent = heading;
        emptyMsgEl.textContent = message;
        emptyEl.style.display = 'block';
        captionEl.textContent = heading;
        updateHud();
      }

      function displaySlide(slide) {
        if (slideTimer !== null) {
          clearTimeout(slideTimer);
          slideTimer = null;
        }
        currentSlide = slide;
        displayedIds.add(slide.association_id);

        emptyEl.style.display = 'none';
        imgEl.style.display = 'block';
        imgEl.src = 'media.php?display_id=' + encodeURIComponent(displayId) + '&association_id=' + encodeURIComponent(slide.association_id) + '&t=' + Date.now();
        captionEl.textContent = 'Shared by ' + slide.visitor_display_name;
        updateHud();

        slideTimer = setTimeout(function () {
          advanceSlide();
        }, Math.max(1, slideDurationSeconds) * 1000);
      }

      function advanceSlide() {
        if (eventStatus !== 'active') {
          if (eventStatus === 'paused') {
            showEmpty('Slideshow Paused', 'This event is currently paused. Waiting for administrator to resume.');
          } else if (eventStatus === 'revoked') {
            showEmpty('Display Access Revoked', 'This slideshow link was regenerated or revoked by an administrator.');
          } else {
            showEmpty('Event Ended', 'This event has ended. Slideshow playback is closed.');
          }
          return;
        }

        if (pendingQueue.length > 0) {
          const next = pendingQueue.shift();
          displaySlide(next);
          return;
        }

        if (eligibleOrder.length === 0) {
          showEmpty('Waiting for Photos', 'Consented visitor photos for this event will appear here automatically.');
          return;
        }

        // Start a new repeat cycle only after all pending photos have been shown
        displayedIds.clear();
        pendingQueue = eligibleOrder.slice();
        const nextCycleSlide = pendingQueue.shift();
        displaySlide(nextCycleSlide);
      }

      function getKnownIds() {
        const known = new Set(displayedIds);
        if (currentSlide !== null) {
          known.add(currentSlide.association_id);
        }
        for (let i = 0; i < pendingQueue.length; i++) {
          known.add(pendingQueue[i].association_id);
        }
        return Array.from(known);
      }

      function applyPollUpdate(data) {
        if (!data || !data.ok) {
          if (data && data.error === 'REVOKED') {
            eventStatus = 'revoked';
            eligibleOrder = [];
            pendingQueue = [];
            displayedIds.clear();
            showEmpty('Display Access Revoked', 'This slideshow link was regenerated or revoked by an administrator.');
          }
          return;
        }

        eventStatus = data.event_status || eventStatus;
        if (typeof data.slide_duration_seconds === 'number' && data.slide_duration_seconds > 0) {
          slideDurationSeconds = data.slide_duration_seconds;
        }
        eligibleOrder = Array.isArray(data.eligible_order) ? data.eligible_order : [];

        const newlyIneligible = new Set(Array.isArray(data.newly_ineligible_ids) ? data.newly_ineligible_ids : []);
        if (newlyIneligible.size > 0) {
          pendingQueue = pendingQueue.filter(function (item) {
            return !newlyIneligible.has(item.association_id);
          });
          newlyIneligible.forEach(function (id) {
            displayedIds.delete(id);
          });
          if (currentSlide !== null && newlyIneligible.has(currentSlide.association_id)) {
            currentSlide = null;
            if (slideTimer !== null) {
              clearTimeout(slideTimer);
              slideTimer = null;
            }
            imgEl.style.display = 'none';
            imgEl.removeAttribute('src');
            advanceSlide();
            return;
          }
        }

        if (eventStatus !== 'active') {
          if (currentSlide !== null || pendingQueue.length > 0) {
            pendingQueue = [];
            displayedIds.clear();
            advanceSlide();
            return;
          }
          updateHud();
          return;
        }

        const newlyEligible = Array.isArray(data.newly_eligible) ? data.newly_eligible : [];
        if (newlyEligible.length > 0) {
          const existingPendingIds = new Set(pendingQueue.map(function (item) { return item.association_id; }));
          const toPrepend = newlyEligible.filter(function (item) {
            if (currentSlide !== null && currentSlide.association_id === item.association_id) {
              return false;
            }
            return !existingPendingIds.has(item.association_id);
          });
          if (toPrepend.length > 0) {
            // New arrivals join the front of the pending queue without interrupting the current photo
            pendingQueue = toPrepend.concat(pendingQueue);
          }
        }

        if (currentSlide === null && pendingQueue.length > 0) {
          advanceSlide();
        } else {
          updateHud();
        }
      }

      function pollServer() {
        if (pollInFlight || eventStatus === 'revoked' || eventStatus === 'ended') {
          return;
        }
        pollInFlight = true;
        const knownParam = getKnownIds().join(',');
        fetch('poll.php?display_id=' + encodeURIComponent(displayId) + '&known_ids=' + encodeURIComponent(knownParam), {
          credentials: 'same-origin',
          cache: 'no-store'
        })
          .then(function (resp) {
            return resp.json().catch(function () { return null; });
          })
          .then(function (data) {
            pollStatusEl.textContent = 'Synced at ' + new Date().toLocaleTimeString();
            applyPollUpdate(data);
          })
          .catch(function () {
            pollStatusEl.textContent = 'Connection issue — retrying...';
          })
          .finally(function () {
            pollInFlight = false;
          });
      }

      if (imgEl) {
        imgEl.addEventListener('error', function () {
          if (currentSlide !== null) {
            advanceSlide();
          }
        });
      }

      if (fullscreenBtn) {
        fullscreenBtn.addEventListener('click', function () {
          if (!document.fullscreenElement && document.documentElement.requestFullscreen) {
            document.documentElement.requestFullscreen().catch(function () {});
          } else if (document.fullscreenElement && document.exitFullscreen) {
            document.exitFullscreen().catch(function () {});
          }
        });
      }

      advanceSlide();
      setInterval(pollServer, 3000);
    })();
  </script>
</body>
<?php endif; ?>
</html>
