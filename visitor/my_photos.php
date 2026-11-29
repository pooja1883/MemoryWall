<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/photo_actions.php';
require_once __DIR__ . '/../includes/ui_layout.php';

if (empty($_SESSION['mw_visitor_authenticated']) || empty($_SESSION['mw_visitor_id'])) {
    $expiredFlag = isset($_COOKIE[session_name()]) ? '?expired=1' : '';
    header('Location: login.php' . $expiredFlag);
    exit;
}

$visitorId = mw_parse_positive_int($_SESSION['mw_visitor_id']);
if ($visitorId === null) {
    $_SESSION = [];
    header('Location: login.php?expired=1');
    exit;
}

$displayName = isset($_SESSION['mw_visitor_display_name']) && is_string($_SESSION['mw_visitor_display_name'])
    ? $_SESSION['mw_visitor_display_name']
    : 'Visitor';

$errors = [];
$notice = '';
if (!empty($_SESSION['mw_visitor_photos_notice']) && is_string($_SESSION['mw_visitor_photos_notice'])) {
    $notice = $_SESSION['mw_visitor_photos_notice'];
    unset($_SESSION['mw_visitor_photos_notice']);
}

$authorizedTokens = isset($_SESSION['mw_authorized_event_tokens']) && is_array($_SESSION['mw_authorized_event_tokens'])
    ? $_SESSION['mw_authorized_event_tokens']
    : [];

$requestedEventId = mw_parse_positive_int($_GET['event_id'] ?? ($_SESSION['mw_active_qr_event_id'] ?? null));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $action = mw_trim_string($_POST['action'] ?? '');
        $postEventId = mw_parse_positive_int($_POST['target_event_id'] ?? ($_POST['return_event_id'] ?? null));
        $redirectSuffix = $postEventId !== null ? '?event_id=' . $postEventId : '';
        try {
            $pdo = mw_get_pdo();
            if ($action === 'withdraw_consent') {
                $assocId = mw_parse_positive_int($_POST['association_id'] ?? null);
                if ($assocId === null) {
                    $errors[] = 'Invalid photo association.';
                } else {
                    $res = mw_visitor_set_consent($pdo, $visitorId, $assocId, false);
                    if ($res['ok']) {
                        $_SESSION['mw_visitor_photos_notice'] = $res['message'];
                        header('Location: my_photos.php' . $redirectSuffix);
                        exit;
                    }
                    $errors[] = $res['message'];
                }
            } elseif ($action === 'grant_consent') {
                $assocId = mw_parse_positive_int($_POST['association_id'] ?? null);
                $freshConsent = isset($_POST['fresh_consent']) && (string) $_POST['fresh_consent'] === '1';
                if ($assocId === null) {
                    $errors[] = 'Invalid photo association.';
                } elseif (!$freshConsent) {
                    $errors[] = 'You must give fresh explicit consent for the event before granting display permission.';
                } else {
                    $gStmt = $pdo->prepare(
                        'SELECT epa.event_id, e.status, e.qr_token_hash
                         FROM event_photo_associations epa
                         INNER JOIN events e ON e.id = epa.event_id
                         INNER JOIN photos p ON p.id = epa.photo_id
                         WHERE epa.id = :aid AND p.visitor_id = :vid
                         LIMIT 1'
                    );
                    $gStmt->execute([':aid' => $assocId, ':vid' => $visitorId]);
                    $gRow = $gStmt->fetch();
                    $gEventId = is_array($gRow) ? (int) $gRow['event_id'] : 0;
                    $sessHash = ($gEventId > 0 && isset($authorizedTokens[$gEventId]) && is_string($authorizedTokens[$gEventId]))
                        ? $authorizedTokens[$gEventId]
                        : null;
                    if (!is_array($gRow) || !is_string($sessHash) || !hash_equals((string) $gRow['qr_token_hash'], $sessHash) || (string) $gRow['status'] !== 'active') {
                        $errors[] = 'You are not authorized for this active event. Enter the event via its QR link or token on your dashboard first.';
                    } else {
                        $res = mw_visitor_set_consent($pdo, $visitorId, $assocId, true);
                        if ($res['ok']) {
                            $_SESSION['mw_visitor_photos_notice'] = $res['message'];
                            header('Location: my_photos.php' . $redirectSuffix);
                            exit;
                        }
                        $errors[] = $res['message'];
                    }
                }
            } elseif ($action === 'reuse_photo') {
                $photoId = mw_parse_positive_int($_POST['photo_id'] ?? null);
                $targetEventId = mw_parse_positive_int($_POST['target_event_id'] ?? null);
                $freshConsent = isset($_POST['fresh_consent']) && (string) $_POST['fresh_consent'] === '1';

                if ($photoId === null || $targetEventId === null) {
                    $errors[] = 'Please select both a photo and an authorized active event.';
                } elseif (!$freshConsent) {
                    $errors[] = 'You must give fresh explicit consent for the destination event before reusing a photo.';
                } else {
                    $sessHash = isset($authorizedTokens[$targetEventId]) && is_string($authorizedTokens[$targetEventId])
                        ? $authorizedTokens[$targetEventId]
                        : null;
                    $evStmt = $pdo->prepare('SELECT status, qr_token_hash FROM events WHERE id = :id LIMIT 1');
                    $evStmt->execute([':id' => $targetEventId]);
                    $evRow = $evStmt->fetch();
                    if (!is_array($evRow) || !is_string($sessHash) || !hash_equals((string) $evRow['qr_token_hash'], $sessHash)) {
                        $errors[] = 'You are not authorized for the destination event. Enter that event via its QR link or token on your dashboard first.';
                    } else {
                        $res = mw_visitor_reuse_photo_in_event($pdo, $visitorId, $photoId, $targetEventId);
                        if ($res['ok']) {
                            $_SESSION['mw_visitor_photos_notice'] = $res['message'];
                            header('Location: my_photos.php?event_id=' . $targetEventId);
                            exit;
                        }
                        $errors[] = $res['message'];
                    }
                }
            } elseif ($action === 'request_deletion') {
                $photoId = mw_parse_positive_int($_POST['photo_id'] ?? null);
                if ($photoId === null) {
                    $errors[] = 'Invalid photo ID.';
                } else {
                    $res = mw_visitor_request_photo_deletion($pdo, $visitorId, $photoId);
                    if ($res['ok']) {
                        $_SESSION['mw_visitor_photos_notice'] = $res['message'];
                        header('Location: my_photos.php' . $redirectSuffix);
                        exit;
                    }
                    $errors[] = $res['message'];
                }
            } else {
                $errors[] = 'Unsupported action.';
            }
        } catch (Throwable $e) {
            error_log('[MemoryWall Visitor My Photos] Action error.');
            $errors[] = 'Unable to update your photo right now.';
        }
    }
}

$photosList = [];
$assocsByPhoto = [];
$authorizedActiveEvents = [];
$currentEvent = null;

try {
    $pdo = mw_get_pdo();
    $vStmt = $pdo->prepare('SELECT display_name FROM visitors WHERE id = :id LIMIT 1');
    $vStmt->execute([':id' => $visitorId]);
    $vRow = $vStmt->fetch();
    if (!is_array($vRow)) {
        $_SESSION = [];
        header('Location: login.php?expired=1');
        exit;
    }
    $displayName = (string) $vRow['display_name'];

    $pStmt = $pdo->prepare(
        'SELECT id, mime_type, file_size_bytes, deletion_status, deletion_requested_at, deleted_at, created_at
         FROM photos
         WHERE visitor_id = :vid
         ORDER BY id DESC'
    );
    $pStmt->execute([':vid' => $visitorId]);
    $photosList = $pStmt->fetchAll() ?: [];

    if (!empty($photosList)) {
        $aStmt = $pdo->prepare(
            'SELECT epa.id AS association_id, epa.photo_id, epa.event_id, epa.consent_status, epa.moderation_status,
                    epa.eligible_at, e.title AS event_title, e.status AS event_status
             FROM event_photo_associations epa
             INNER JOIN events e ON e.id = epa.event_id
             INNER JOIN photos p ON p.id = epa.photo_id
             WHERE p.visitor_id = :vid
             ORDER BY epa.id DESC'
        );
        $aStmt->execute([':vid' => $visitorId]);
        foreach ($aStmt->fetchAll() ?: [] as $ar) {
            $pid = (int) $ar['photo_id'];
            if (!isset($assocsByPhoto[$pid])) {
                $assocsByPhoto[$pid] = [];
            }
            $assocsByPhoto[$pid][] = $ar;
        }
    }

    if (!empty($authorizedTokens)) {
        $ids = array_values(array_filter(array_map('intval', array_keys($authorizedTokens)), static fn(int $id): bool => $id > 0));
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $evStmt = $pdo->prepare("SELECT id, title, status, qr_token_hash FROM events WHERE id IN ({$placeholders}) ORDER BY id DESC");
            $evStmt->execute($ids);
            foreach ($evStmt->fetchAll() ?: [] as $er) {
                $eid = (int) $er['id'];
                $sessH = isset($authorizedTokens[$eid]) && is_string($authorizedTokens[$eid]) ? $authorizedTokens[$eid] : '';
                if ((string) $er['status'] === 'active' && $sessH !== '' && hash_equals((string) $er['qr_token_hash'], $sessH)) {
                    $evEntry = ['id' => $eid, 'title' => (string) $er['title']];
                    $authorizedActiveEvents[] = $evEntry;
                    if ($requestedEventId === $eid) {
                        $currentEvent = $evEntry;
                    }
                }
            }
        }
    }

    if ($currentEvent === null && !empty($authorizedActiveEvents)) {
        $currentEvent = $authorizedActiveEvents[0];
    }
} catch (Throwable $e) {
    error_log('[MemoryWall Visitor My Photos] Load error.');
    $errors[] = 'Unable to load your photos right now.';
}

mw_render_html_head('My photos — MemoryWall', '../');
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
        <a href="dashboard.php" class="mw-btn mw-btn-secondary mw-btn-sm">Events</a>
        <?php if (is_array($currentEvent)): ?>
          <a href="upload.php?event_id=<?php echo (int) $currentEvent['id']; ?>" class="mw-btn mw-btn-secondary mw-btn-sm">Upload</a>
        <?php endif; ?>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="mw-btn mw-btn-secondary mw-btn-sm" aria-label="Log out">
            <?php echo mw_svg_icon('logout', 'mw-icon-sm'); ?>
          </button>
        </form>
      </div>
    </header>

    <?php if (is_array($currentEvent)): ?>
      <div class="mw-event-banner">
        <div class="mw-event-banner-kicker">Current Event</div>
        <h2 class="mw-event-banner-title">You are at <?php echo mw_escape($currentEvent['title']); ?></h2>
      </div>
    <?php endif; ?>

    <main>
      <div style="margin-bottom:14px;">
        <h1 class="mw-page-title">My photos</h1>
        <p class="mw-subtitle" style="margin-bottom:10px;">Tap any photo you uploaded to share it to the current event, withdraw consent, or request deletion.</p>

        <?php if (count($authorizedActiveEvents) > 1): ?>
          <form method="get" action="my_photos.php" style="margin-bottom:12px;">
            <label for="eventSwitcher" class="mw-label">Viewing status for event</label>
            <select id="eventSwitcher" name="event_id" class="mw-select" onchange="this.form.submit()">
              <?php foreach ($authorizedActiveEvents as $aev): ?>
                <option value="<?php echo (int) $aev['id']; ?>"<?php echo (is_array($currentEvent) && $currentEvent['id'] === $aev['id']) ? ' selected' : ''; ?>>
                  <?php echo mw_escape($aev['title']); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </form>
        <?php endif; ?>
      </div>

      <?php if ($notice !== ''): ?>
        <div class="mw-alert mw-alert-success" role="status">
          <?php echo mw_svg_icon('check'); ?>
          <div class="mw-alert-body"><?php echo mw_escape($notice); ?></div>
        </div>
      <?php endif; ?>
      <?php if (!empty($errors)): ?>
        <div class="mw-alert mw-alert-error" role="alert">
          <?php echo mw_svg_icon('alert'); ?>
          <div class="mw-alert-body">
            <?php foreach ($errors as $err): ?>
              <div><?php echo mw_escape($err); ?></div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>

      <?php if (!is_array($currentEvent)): ?>
        <div class="mw-alert mw-alert-info" role="note">
          <?php echo mw_svg_icon('qr'); ?>
          <div class="mw-alert-body">
            Enter an active event via QR on your <a href="dashboard.php" style="font-weight:600;">Dashboard</a> to share existing photos to that event.
          </div>
        </div>
      <?php endif; ?>

      <?php if (empty($photosList)): ?>
        <div class="mw-card" style="text-align:center;">
          <p class="mw-subtitle" style="margin-bottom:16px;">You have not uploaded any photos yet.</p>
          <a href="dashboard.php" class="mw-btn mw-btn-primary mw-btn-block">Enter an Event</a>
        </div>
      <?php else: ?>
        <div class="mw-reuse-grid">
          <?php foreach ($photosList as $p): ?>
            <?php
              $pid = (int) $p['id'];
              $delStatus = (string) $p['deletion_status'];
              $assocs = $assocsByPhoto[$pid] ?? [];

              $curAssoc = null;
              if (is_array($currentEvent)) {
                  foreach ($assocs as $ar) {
                      if ((int) $ar['event_id'] === (int) $currentEvent['id']) {
                          $curAssoc = $ar;
                          break;
                      }
                  }
              }

              $statusLabel = 'Not shared here';
              $statusClass = 'mw-badge mw-badge-neutral';
              $canShare = is_array($currentEvent) && $delStatus === 'none';
              $canWithdraw = false;
              $canDelete = $delStatus === 'none';
              $curAssocId = $curAssoc !== null ? (string) ((int) $curAssoc['association_id']) : '';

              if ($delStatus === 'deleted') {
                  $statusLabel = 'Deleted';
                  $statusClass = 'mw-badge mw-badge-danger';
                  $canShare = false;
                  $canDelete = false;
              } elseif ($delStatus === 'pending') {
                  $statusLabel = 'Deletion Pending';
                  $statusClass = 'mw-badge mw-badge-warning';
                  $canShare = false;
                  $canDelete = false;
                  if ($curAssoc !== null && (string) $curAssoc['consent_status'] === 'granted') {
                      $canWithdraw = true;
                  }
              } elseif ($curAssoc !== null) {
                  $cSt = (string) $curAssoc['consent_status'];
                  $mSt = (string) $curAssoc['moderation_status'];
                  if ($mSt === 'removed') {
                      $statusLabel = 'Removed here';
                      $statusClass = 'mw-badge mw-badge-danger';
                      $canShare = false;
                      if ($cSt === 'granted') {
                          $canWithdraw = true;
                      }
                  } elseif ($cSt === 'granted') {
                      $statusLabel = 'On display here';
                      $statusClass = 'mw-badge mw-badge-success';
                      $canShare = false;
                      $canWithdraw = true;
                  } else {
                      $statusLabel = 'Withdrawn here';
                      $statusClass = 'mw-badge mw-badge-warning';
                      $canShare = is_array($currentEvent);
                  }
              }

              $thumbUrl = $delStatus !== 'deleted' ? ('media.php?photo_id=' . $pid) : '';
            ?>
            <button
              type="button"
              class="mw-photo-tile"
              data-mw-photo-tile
              data-photo-id="<?php echo $pid; ?>"
              data-assoc-id="<?php echo mw_escape($curAssocId); ?>"
              data-thumb-src="<?php echo mw_escape($thumbUrl); ?>"
              data-status-label="<?php echo mw_escape($statusLabel); ?>"
              data-status-class="<?php echo mw_escape($statusClass); ?>"
              data-can-share="<?php echo $canShare ? '1' : '0'; ?>"
              data-can-withdraw="<?php echo $canWithdraw ? '1' : '0'; ?>"
              data-can-delete="<?php echo $canDelete ? '1' : '0'; ?>"
            >
              <?php if ($delStatus === 'deleted'): ?>
                <div class="mw-photo-tile-deleted">Deleted</div>
              <?php else: ?>
                <img src="<?php echo mw_escape($thumbUrl); ?>" alt="Photo #<?php echo $pid; ?>" class="mw-photo-tile-img">
              <?php endif; ?>
              <div class="mw-photo-tile-body">
                <div style="font-size:0.84rem;font-weight:700;color:var(--mw-text);">Photo #<?php echo $pid; ?></div>
                <div>
                  <span class="<?php echo mw_escape($statusClass); ?>" data-mw-status-badge><?php echo mw_escape($statusLabel); ?></span>
                </div>
              </div>
            </button>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </main>
  </div>

  <!-- Bottom selection panel for photo reuse / consent withdrawal / deletion request -->
  <aside class="mw-bottom-panel" id="mwReuseBottomPanel" aria-label="Selected Photo Actions">
    <div class="mw-bottom-panel-inner">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px;">
        <div style="display:flex;align-items:center;gap:12px;min-width:0;">
          <img id="mwPanelThumb" src="" alt="Selected photo preview" style="width:54px;height:54px;object-fit:cover;border-radius:10px;border:1px solid var(--mw-border);display:none;">
          <div style="min-width:0;">
            <div id="mwPanelTitle" style="font-family:var(--mw-font-heading);font-weight:700;font-size:1rem;">Photo</div>
            <div id="mwPanelStatusText" class="mw-muted" style="font-size:0.84rem;"></div>
          </div>
        </div>
        <button type="button" id="mwPanelCloseBtn" class="mw-btn mw-btn-secondary mw-btn-sm" aria-label="Close photo actions">Close</button>
      </div>

      <?php if (is_array($currentEvent)): ?>
        <form id="mwPanelReuseForm" method="post" action="my_photos.php?event_id=<?php echo (int) $currentEvent['id']; ?>" style="display:none;">
          <?php echo mw_csrf_input(); ?>
          <input type="hidden" name="action" value="reuse_photo">
          <input type="hidden" name="photo_id" id="mwPanelReusePhotoId" value="">
          <input type="hidden" name="target_event_id" value="<?php echo (int) $currentEvent['id']; ?>">

          <div class="mw-alert mw-alert-info" style="margin-bottom:10px;padding:10px 12px;font-size:0.84rem;">
            <?php echo mw_svg_icon('alert', 'mw-icon-sm'); ?>
            <div class="mw-alert-body">Consent given at another event does not carry over.</div>
          </div>

          <label class="mw-consent-card" for="mwPanelFreshConsent" style="margin:0 0 12px;">
            <input type="checkbox" id="mwPanelFreshConsent" name="fresh_consent" value="1" required>
            <span style="font-size:0.86rem;">I agree this photo may be shown on the slideshow of <?php echo mw_escape($currentEvent['title']); ?>. This does not apply to any other event.</span>
          </label>

          <button type="submit" id="mwPanelShareBtn" class="mw-btn mw-btn-primary mw-btn-block" disabled>Share to this event</button>
        </form>
      <?php endif; ?>

      <div class="mw-bottom-actions">
        <form id="mwPanelWithdrawForm" method="post" action="my_photos.php<?php echo is_array($currentEvent) ? '?event_id=' . (int) $currentEvent['id'] : ''; ?>" style="display:none;">
          <?php echo mw_csrf_input(); ?>
          <input type="hidden" name="action" value="withdraw_consent">
          <input type="hidden" name="association_id" id="mwPanelWithdrawAssocId" value="">
          <?php if (is_array($currentEvent)): ?>
            <input type="hidden" name="return_event_id" value="<?php echo (int) $currentEvent['id']; ?>">
          <?php endif; ?>
          <button type="submit" class="mw-btn mw-btn-secondary mw-btn-block">Withdraw consent</button>
        </form>

        <form
          id="mwPanelDeleteForm"
          method="post"
          action="my_photos.php<?php echo is_array($currentEvent) ? '?event_id=' . (int) $currentEvent['id'] : ''; ?>"
          style="display:none;"
          onsubmit="return confirm('Request global deletion for this photo?\n\nThis immediately hides the photo from all event slideshows while an administrator reviews your request.');"
        >
          <?php echo mw_csrf_input(); ?>
          <input type="hidden" name="action" value="request_deletion">
          <input type="hidden" name="photo_id" id="mwPanelDeletePhotoId" value="">
          <?php if (is_array($currentEvent)): ?>
            <input type="hidden" name="return_event_id" value="<?php echo (int) $currentEvent['id']; ?>">
          <?php endif; ?>
          <button type="submit" class="mw-btn mw-btn-outline-danger mw-btn-block">Request Deletion</button>
        </form>
      </div>
    </div>
  </aside>

  <script src="<?php echo mw_asset_href('../', 'assets/js/visitor-reuse.js'); ?>"></script>
</body>
</html>
