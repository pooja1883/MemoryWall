<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ui_layout.php';

if (empty($_SESSION['mw_visitor_authenticated']) || empty($_SESSION['mw_visitor_id'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        foreach (['qr_token', 'token', 'qr'] as $qKey) {
            if (!empty($_GET[$qKey]) && is_string($_GET[$qKey])) {
                $pendingToken = substr(mw_trim_string($_GET[$qKey]), 0, 512);
                if ($pendingToken !== '') {
                    $_SESSION['mw_pending_qr_token'] = $pendingToken;
                }
                break;
            }
        }
    }
    $hadSessionCookie = isset($_COOKIE[session_name()]) && empty($_SESSION['mw_pending_qr_token']);
    header('Location: login.php' . ($hadSessionCookie ? '?expired=1' : ''));
    exit;
}

$visitorId = mw_parse_positive_int($_SESSION['mw_visitor_id']);
if ($visitorId === null) {
    $_SESSION = [];
    header('Location: login.php?expired=1');
    exit;
}

$displayName = '';
$errorMessage = '';
$enteredEvent = null;
$qrInput = '';
$autoVerifiedFromQuery = false;

/**
 * Extracts a raw QR token from either a plain token string or a URL/query string.
 */
function mw_extract_qr_token(string $rawInput): string
{
    $trimmed = trim($rawInput);
    if ($trimmed === '') {
        return '';
    }

    if (str_contains($trimmed, '://') || str_starts_with($trimmed, '/') || str_contains($trimmed, '?')) {
        $queryPart = parse_url($trimmed, PHP_URL_QUERY);
        if (is_string($queryPart) && $queryPart !== '') {
            parse_str($queryPart, $params);
            foreach (['qr_token', 'token', 'qr'] as $key) {
                if (!empty($params[$key]) && is_string($params[$key])) {
                    return trim($params[$key]);
                }
            }
        }
    }

    return $trimmed;
}

/**
 * Validates a candidate raw QR token against the `events` table and returns result metadata.
 *
 * @return array{ok: bool, event?: array{id: int, title: string, status: string, qr_token_hash: string}, error?: string}
 */
function mw_verify_event_qr_token(PDO $pdo, string $rawInput): array
{
    $extractedToken = mw_extract_qr_token($rawInput);
    if ($extractedToken === '' || preg_match('/^[0-9a-fA-F]{64}$/', $extractedToken) !== 1) {
        return [
            'ok' => false,
            'error' => 'Please enter a valid event QR link or 64-character access token.',
        ];
    }

    $tokenHash = mw_sha256_hex(strtolower($extractedToken));
    $eventStmt = $pdo->prepare(
        'SELECT id, title, status, qr_token_hash FROM events WHERE qr_token_hash = :qr_token_hash LIMIT 1'
    );
    $eventStmt->execute([':qr_token_hash' => $tokenHash]);
    $eventRow = $eventStmt->fetch();

    if (!is_array($eventRow)) {
        return [
            'ok' => false,
            'error' => 'This event QR code or token is invalid or has been replaced.',
        ];
    }

    $status = (string) $eventRow['status'];
    if ($status === 'active') {
        return [
            'ok' => true,
            'event' => [
                'id' => (int) $eventRow['id'],
                'title' => (string) $eventRow['title'],
                'status' => $status,
                'qr_token_hash' => (string) $eventRow['qr_token_hash'],
            ],
        ];
    }

    if ($status === 'draft') {
        return [
            'ok' => false,
            'error' => 'This event is currently in draft mode and not open for visitor entry.',
        ];
    }

    if ($status === 'paused') {
        return [
            'ok' => false,
            'error' => 'This event is currently paused. Visitor entry and new submissions are temporarily unavailable.',
        ];
    }

    return [
        'ok' => false,
        'error' => 'This event has ended. Visitor entry and new submissions are closed.',
    ];
}

try {
    $pdo = mw_get_pdo();
    $visitorStmt = $pdo->prepare('SELECT display_name FROM visitors WHERE id = :id LIMIT 1');
    $visitorStmt->execute([':id' => $visitorId]);
    $visitorRow = $visitorStmt->fetch();

    if (!is_array($visitorRow)) {
        $_SESSION = [];
        header('Location: login.php?expired=1');
        exit;
    }

    $displayName = (string) $visitorRow['display_name'];
    $_SESSION['mw_visitor_display_name'] = $displayName;
} catch (Throwable $e) {
    error_log('[MemoryWall Dashboard] Failed to load visitor profile.');
    $displayName = isset($_SESSION['mw_visitor_display_name']) && is_string($_SESSION['mw_visitor_display_name'])
        ? $_SESSION['mw_visitor_display_name']
        : 'Visitor';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errorMessage = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $qrInput = mw_trim_string($_POST['qr_input'] ?? '');
        try {
            $pdo = mw_get_pdo();
            $res = mw_verify_event_qr_token($pdo, $qrInput);
            if ($res['ok'] && is_array($res['event'])) {
                $enteredEvent = $res['event'];
                $_SESSION['mw_active_qr_event_id'] = (int) $enteredEvent['id'];
                if (!isset($_SESSION['mw_authorized_event_tokens']) || !is_array($_SESSION['mw_authorized_event_tokens'])) {
                    $_SESSION['mw_authorized_event_tokens'] = [];
                }
                $_SESSION['mw_authorized_event_tokens'][(int) $enteredEvent['id']] = (string) ($enteredEvent['qr_token_hash'] ?? '');
            } else {
                unset($_SESSION['mw_active_qr_event_id']);
                $errorMessage = (string) ($res['error'] ?? 'Unable to verify event QR code.');
            }
        } catch (Throwable $e) {
            error_log('[MemoryWall QR] Event QR validation error occurred.');
            $errorMessage = 'Unable to validate the event QR code right now. Please try again.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $candidateQueryToken = '';
    foreach (['qr_token', 'token', 'qr'] as $qKey) {
        if (!empty($_GET[$qKey]) && is_string($_GET[$qKey])) {
            $candidateQueryToken = mw_trim_string($_GET[$qKey]);
            if ($candidateQueryToken !== '') {
                $autoVerifiedFromQuery = true;
                unset($_SESSION['mw_pending_qr_token']);
                break;
            }
        }
    }

    if ($candidateQueryToken === '' && !empty($_SESSION['mw_pending_qr_token']) && is_string($_SESSION['mw_pending_qr_token'])) {
        $candidateQueryToken = mw_trim_string($_SESSION['mw_pending_qr_token']);
        unset($_SESSION['mw_pending_qr_token']);
    }

    if ($candidateQueryToken !== '') {
        try {
            $pdo = mw_get_pdo();
            $res = mw_verify_event_qr_token($pdo, $candidateQueryToken);
            if ($res['ok'] && is_array($res['event'])) {
                $enteredEvent = $res['event'];
                $_SESSION['mw_active_qr_event_id'] = (int) $enteredEvent['id'];
                if (!isset($_SESSION['mw_authorized_event_tokens']) || !is_array($_SESSION['mw_authorized_event_tokens'])) {
                    $_SESSION['mw_authorized_event_tokens'] = [];
                }
                $_SESSION['mw_authorized_event_tokens'][(int) $enteredEvent['id']] = (string) ($enteredEvent['qr_token_hash'] ?? '');
            } else {
                unset($_SESSION['mw_active_qr_event_id']);
                $errorMessage = (string) ($res['error'] ?? 'Invalid or inactive event QR link.');
            }
        } catch (Throwable $e) {
            error_log('[MemoryWall QR] Automatic GET QR verification error.');
            $errorMessage = 'Unable to verify the event QR link right now. Please try again.';
        }
    }
}

mw_render_html_head('Visitor Dashboard — MemoryWall', '../');
?>
<body class="mw-visitor-page">
  <div class="mw-visitor-shell">
    <header class="mw-visitor-topbar">
      <div class="mw-visitor-topbar-left">
        <a href="../index.php" class="mw-visitor-topbar-brand">
          <span class="mw-brand-dot"><?php echo mw_svg_icon('camera', 'mw-icon-sm'); ?></span>
          <span>MemoryWall</span>
        </a>
        <div class="mw-visitor-user">Hi, <?php echo mw_escape($displayName); ?></div>
      </div>
      <div class="mw-visitor-nav">
        <a href="my_photos.php" class="mw-btn mw-btn-secondary mw-btn-sm">My photos</a>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="mw-btn mw-btn-secondary mw-btn-sm" aria-label="Log out">
            <?php echo mw_svg_icon('logout', 'mw-icon-sm'); ?>
          </button>
        </form>
      </div>
    </header>

    <?php if (is_array($enteredEvent)): ?>
      <div class="mw-event-banner">
        <div class="mw-event-banner-kicker">Event Entry Active</div>
        <h2 class="mw-event-banner-title">You are at <?php echo mw_escape($enteredEvent['title']); ?></h2>
      </div>
    <?php endif; ?>

    <div class="mw-visitor-split">
      <main class="mw-card">
        <h1 class="mw-page-title">Enter Event</h1>
        <p class="mw-subtitle">Scan an event QR code or paste an event link / 64-character access token below.</p>

        <?php if ($errorMessage !== ''): ?>
          <div class="mw-alert mw-alert-error" role="alert">
            <?php echo mw_svg_icon('warning'); ?>
            <div class="mw-alert-body">
              <strong>Event Access Unavailable</strong>
              <div style="margin-top:4px;"><?php echo mw_escape($errorMessage); ?></div>
            </div>
          </div>
        <?php endif; ?>

        <?php if (is_array($enteredEvent)): ?>
          <div class="mw-alert mw-alert-success" role="status">
            <?php echo mw_svg_icon('check'); ?>
            <div class="mw-alert-body">
              <strong>Event Verified:</strong> <?php echo mw_escape($enteredEvent['title']); ?> (Status: <?php echo mw_escape($enteredEvent['status']); ?>).
              <div class="mw-stack" style="gap:8px;margin-top:12px;">
                <a href="upload.php?event_id=<?php echo (int) $enteredEvent['id']; ?>" class="mw-btn mw-btn-primary mw-btn-block">Continue to Photo Upload</a>
                <a href="my_photos.php?event_id=<?php echo (int) $enteredEvent['id']; ?>" class="mw-btn mw-btn-secondary mw-btn-block">Reuse a photo I already uploaded</a>
              </div>
            </div>
          </div>
        <?php endif; ?>

        <form method="post" action="dashboard.php" novalidate>
          <?php echo mw_csrf_input(); ?>

          <div class="mw-field">
            <label for="qr_input" class="mw-label">Event QR URL or Access Token</label>
            <input
              type="text"
              id="qr_input"
              name="qr_input"
              class="mw-input"
              value="<?php echo mw_escape($qrInput); ?>"
              placeholder="Paste QR URL or 64-character QR token"
              required
            >
            <span class="mw-hint">Accepts a full event QR link or a 64-character hex token.</span>
          </div>

          <button type="submit" class="mw-btn mw-btn-primary mw-btn-block">Verify Event Access</button>
        </form>
      </main>

      <aside class="mw-split-aside">
        <div class="mw-card mw-card-muted">
          <h2 class="mw-section-title">How Sharing Works</h2>
          <p class="mw-subtitle" style="margin-bottom:14px;">Every event runs its own independent slideshow queue and consent rules.</p>
          <div class="mw-stack" style="gap:10px;font-size:0.9rem;">
            <div style="display:flex;align-items:flex-start;gap:10px;">
              <?php echo mw_svg_icon('qr', 'mw-icon-sm'); ?>
              <span>Verify access for an active event by scanning its QR code or entering its link/token.</span>
            </div>
            <div style="display:flex;align-items:flex-start;gap:10px;">
              <?php echo mw_svg_icon('upload', 'mw-icon-sm'); ?>
              <span>Upload new JPG, PNG, WEBP, or GIF photos, or reuse photos you uploaded previously.</span>
            </div>
            <div style="display:flex;align-items:flex-start;gap:10px;">
              <?php echo mw_svg_icon('check', 'mw-icon-sm'); ?>
              <span>Manage consent per event or request deletion anytime in <a href="my_photos.php" style="font-weight:600;">My photos</a>.</span>
            </div>
          </div>
        </div>
      </aside>
    </div>
  </div>

  <?php if ($autoVerifiedFromQuery): ?>
    <script>
      if (window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState({}, document.title, window.location.pathname);
      }
    </script>
  <?php endif; ?>
</body>
</html>
