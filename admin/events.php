<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/qr_svg.php';
require_once __DIR__ . '/../includes/admin_qr_panel.php';

$adminId = mw_require_admin('login.php');
$adminUsername = isset($_SESSION['mw_admin_username']) && is_string($_SESSION['mw_admin_username'])
    ? $_SESSION['mw_admin_username']
    : 'Admin';

$errors = [];
$notice = '';
$regeneratedQrFlash = null;
$regeneratedSlideshowFlash = null;

if (!empty($_SESSION['mw_admin_events_notice']) && is_string($_SESSION['mw_admin_events_notice'])) {
    $notice = $_SESSION['mw_admin_events_notice'];
    unset($_SESSION['mw_admin_events_notice']);
}

// Consume one-time flash results from PRG redirects (never persisted to DB or logs)
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_SESSION['mw_admin_regenerated_qr_flash']) && is_array($_SESSION['mw_admin_regenerated_qr_flash'])) {
    $regeneratedQrFlash = $_SESSION['mw_admin_regenerated_qr_flash'];
    unset($_SESSION['mw_admin_regenerated_qr_flash']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_SESSION['mw_admin_regenerated_slideshow_flash']) && is_array($_SESSION['mw_admin_regenerated_slideshow_flash'])) {
    $regeneratedSlideshowFlash = $_SESSION['mw_admin_regenerated_slideshow_flash'];
    unset($_SESSION['mw_admin_regenerated_slideshow_flash']);
}

$qrRenderError = '';
$qrSvgHtml = null;
if (is_array($regeneratedQrFlash) && !empty($regeneratedQrFlash['visitor_qr_link']) && is_string($regeneratedQrFlash['visitor_qr_link'])) {
    try {
        $qrSvgHtml = mw_render_qr_svg($regeneratedQrFlash['visitor_qr_link']);
    } catch (Throwable $qrErr) {
        error_log('[MemoryWall Admin Events] QR SVG rendering failed after token regeneration.');
        $qrRenderError = 'New visitor access token was saved, but QR code image rendering failed. You can copy the new visitor link below.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_status') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $eventId = mw_parse_positive_int($_POST['event_id'] ?? null);
        $newStatus = strtolower(mw_trim_string($_POST['status'] ?? ''));

        if ($eventId === null) {
            $errors[] = 'Invalid event ID.';
        } elseif (!mw_is_valid_event_status($newStatus)) {
            $errors[] = 'Invalid event status.';
        } else {
            try {
                $pdo = mw_get_pdo();
                $pdo->beginTransaction();

                $chkStmt = $pdo->prepare('SELECT id FROM events WHERE id = :id LIMIT 1 FOR UPDATE');
                $chkStmt->execute([':id' => $eventId]);
                if ($chkStmt->fetch() === false) {
                    $pdo->rollBack();
                    $errors[] = 'Event not found.';
                } else {
                    $updStmt = $pdo->prepare('UPDATE events SET status = :status WHERE id = :id');
                    $updStmt->execute([':status' => $newStatus, ':id' => $eventId]);
                    $pdo->commit();

                    $_SESSION['mw_admin_events_notice'] = 'Event #' . $eventId . ' status updated to ' . strtoupper($newStatus) . '.';
                    header('Location: events.php');
                    exit;
                }
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[MemoryWall Admin Events] Status update failed.');
                $errors[] = 'Unable to update event status right now.';
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'regenerate_qr_token') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $eventId = mw_parse_positive_int($_POST['event_id'] ?? null);
        if ($eventId === null) {
            $errors[] = 'Invalid event ID.';
        } else {
            $regeneratedPayload = null;
            try {
                $rawQrToken = mw_generate_random_token();
                $qrTokenHash = mw_sha256_hex($rawQrToken);
                $qrTokenEncrypted = mw_encrypt_event_token($rawQrToken, $qrTokenHash);
                $visitorQrLink = mw_build_visitor_qr_url($rawQrToken);

                $pdo = mw_get_pdo();
                $pdo->beginTransaction();

                $lockStmt = $pdo->prepare('SELECT id, title, status FROM events WHERE id = :id LIMIT 1 FOR UPDATE');
                $lockStmt->execute([':id' => $eventId]);
                $eventRow = $lockStmt->fetch();

                if (!is_array($eventRow)) {
                    $pdo->rollBack();
                    $errors[] = 'Event not found.';
                } else {
                    $updStmt = $pdo->prepare(
                        'UPDATE events
                         SET qr_token_hash = :qr_token_hash,
                             qr_token_encrypted = :qr_token_encrypted
                         WHERE id = :id'
                    );
                    $updStmt->execute([
                        ':qr_token_hash' => $qrTokenHash,
                        ':qr_token_encrypted' => $qrTokenEncrypted,
                        ':id' => $eventId,
                    ]);
                    $pdo->commit();

                    $regeneratedPayload = [
                        'id' => (int) $eventRow['id'],
                        'title' => (string) $eventRow['title'],
                        'status' => (string) $eventRow['status'],
                        'raw_qr_token' => $rawQrToken,
                        'visitor_qr_link' => $visitorQrLink,
                    ];
                }
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[MemoryWall Admin Events] Visitor QR token regeneration failed.');
                $errors[] = 'Unable to regenerate the visitor link and QR code right now.';
                $regeneratedPayload = null;
            }

            if (is_array($regeneratedPayload)) {
                $_SESSION['mw_admin_regenerated_qr_flash'] = $regeneratedPayload;
                header('Location: events.php?qr_regenerated=1');
                exit;
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'regenerate_slideshow_token') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $eventId = mw_parse_positive_int($_POST['event_id'] ?? null);
        if ($eventId === null) {
            $errors[] = 'Invalid event ID.';
        } else {
            $regenSlidePayload = null;
            try {
                $rawSlideshowToken = mw_generate_random_token();
                $slideshowTokenHash = mw_sha256_hex($rawSlideshowToken);
                $slideshowLink = mw_build_slideshow_url($rawSlideshowToken);

                $pdo = mw_get_pdo();
                $pdo->beginTransaction();

                $lockStmt = $pdo->prepare('SELECT id, title, status FROM events WHERE id = :id LIMIT 1 FOR UPDATE');
                $lockStmt->execute([':id' => $eventId]);
                $eventRow = $lockStmt->fetch();

                if (!is_array($eventRow)) {
                    $pdo->rollBack();
                    $errors[] = 'Event not found.';
                } else {
                    $updStmt = $pdo->prepare('UPDATE events SET slideshow_token_hash = :slideshow_token_hash WHERE id = :id');
                    $updStmt->execute([
                        ':slideshow_token_hash' => $slideshowTokenHash,
                        ':id' => $eventId,
                    ]);
                    $pdo->commit();

                    $regenSlidePayload = [
                        'id' => (int) $eventRow['id'],
                        'title' => (string) $eventRow['title'],
                        'status' => (string) $eventRow['status'],
                        'raw_slideshow_token' => $rawSlideshowToken,
                        'slideshow_link' => $slideshowLink,
                    ];
                }
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[MemoryWall Admin Events] Slideshow token regeneration failed.');
                $errors[] = 'Unable to regenerate the slideshow display link right now.';
                $regenSlidePayload = null;
            }

            if (is_array($regenSlidePayload)) {
                $_SESSION['mw_admin_regenerated_slideshow_flash'] = $regenSlidePayload;
                header('Location: events.php?slideshow_regenerated=1');
                exit;
            }
        }
    }
}

$eventsList = [];
$pendingDeletionCount = 0;
try {
    $pdo = mw_get_pdo();
    $listStmt = $pdo->query(
        'SELECT e.id, e.title, e.status, e.starts_at, e.ends_at, s.slide_duration_seconds,
                (SELECT COUNT(*) FROM event_photo_associations epa WHERE epa.event_id = e.id) AS photo_count
         FROM events e
         LEFT JOIN slideshow_settings s ON s.event_id = e.id
         ORDER BY e.id DESC'
    );
    $rows = $listStmt->fetchAll();
    if (is_array($rows)) {
        $eventsList = $rows;
    }
    $pendingDeletionCount = (int) $pdo->query("SELECT COUNT(*) FROM photos WHERE deletion_status = 'pending'")->fetchColumn();
} catch (Throwable $e) {
    error_log('[MemoryWall Admin Events] Failed loading events.');
    $errors[] = 'Unable to load events right now.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Events — MemoryWall Admin</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 24px 16px;
    }
    .container { max-width: 920px; margin: 0 auto; }
    .topbar {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      padding: 16px 20px;
      margin-bottom: 18px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
    }
    .topbar-title { margin: 0; font-size: 1.05rem; font-weight: 700; }
    .topbar-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .link-btn {
      padding: 8px 12px;
      background: #ffffff;
      color: #2563eb;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      text-decoration: none;
      font-size: 0.88rem;
      font-weight: 600;
    }
    .btn-primary-sm {
      padding: 8px 12px;
      background: #2563eb;
      color: #ffffff;
      border: none;
      border-radius: 7px;
      text-decoration: none;
      font-size: 0.88rem;
      font-weight: 600;
    }
    .btn-logout {
      padding: 8px 12px;
      background: #ffffff;
      color: #374151;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      font-size: 0.88rem;
      font-weight: 600;
      cursor: pointer;
    }
    .card {
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      padding: 22px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
      margin-bottom: 18px;
    }
    h1 { margin: 0 0 6px; font-size: 1.35rem; }
    .subtitle { margin: 0 0 18px; color: #4b5563; font-size: 0.92rem; }
    .alert-error {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.9rem;
    }
    .alert-warn {
      background: #fffbeb;
      border: 1px solid #fde68a;
      color: #92400e;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.9rem;
    }
    .alert-info {
      background: #eff6ff;
      border: 1px solid #bfdbfe;
      color: #1e40af;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.88rem;
      line-height: 1.45;
    }
    .alert-success {
      background: #f0fdf4;
      border: 1px solid #bbf7d0;
      color: #166534;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.9rem;
    }
    .hint { display: block; font-size: 0.78rem; color: #6b7280; margin-top: 4px; }
    .token-box {
      background: #f9fafb;
      border: 1px solid #d1d5db;
      border-radius: 8px;
      padding: 12px;
      margin-top: 12px;
      font-size: 0.86rem;
      word-break: break-all;
    }
    .qr-wrap {
      margin-top: 14px;
      padding: 14px;
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 8px;
      text-align: center;
    }
    table { width: 100%; border-collapse: collapse; font-size: 0.88rem; }
    th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: middle; }
    th { font-weight: 700; color: #374151; }
    select, button.sm-btn, button.sm-btn-secondary {
      padding: 6px 8px;
      border-radius: 6px;
      border: 1px solid #d1d5db;
      font-size: 0.84rem;
    }
    button.sm-btn {
      background: #2563eb;
      color: #ffffff;
      border-color: #2563eb;
      font-weight: 600;
      cursor: pointer;
    }
    button.sm-btn:hover { background: #1d4ed8; }
    button.sm-btn-secondary {
      background: #ffffff;
      color: #1f2937;
      border-color: #d1d5db;
      font-weight: 600;
      cursor: pointer;
    }
    button.sm-btn-secondary:hover { background: #f9fafb; border-color: #9ca3af; }
    .actions-cell {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      align-items: center;
    }
  </style>
</head>
<body>
  <div class="container">
    <header class="topbar">
      <p class="topbar-title">Admin: <?php echo mw_escape($adminUsername); ?></p>
      <div class="topbar-actions">
        <a href="create_event.php" class="btn-primary-sm">+ Create Event</a>
        <a href="deletion_requests.php" class="link-btn">Deletion Requests (<?php echo $pendingDeletionCount; ?>)</a>
        <a href="../index.php" class="link-btn">Home</a>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="btn-logout">Log Out</button>
        </form>
      </div>
    </header>

    <?php if (is_array($regeneratedQrFlash)): ?>
      <?php
      echo mw_render_visitor_access_panel(
          $regeneratedQrFlash,
          $qrSvgHtml,
          $qrRenderError,
          [
              'banner_heading' => 'New Visitor Link & QR Code Generated',
              'banner_note' => 'The previous visitor access link and QR code for this event have been invalidated and will no longer work.',
              'show_schedule' => false,
              'show_slideshow_token' => false,
              'fallback_details_url' => 'edit_event.php?id=' . (int) ($regeneratedQrFlash['id'] ?? 0),
          ]
      );
      ?>
    <?php endif; ?>

    <?php if (is_array($regeneratedSlideshowFlash)): ?>
      <section class="card" aria-label="Regenerated Slideshow Link">
        <div class="alert-success" role="status">
          <strong>New Slideshow Display Link Generated:</strong>
          <?php echo mw_escape((string) ($regeneratedSlideshowFlash['title'] ?? '')); ?>
          (ID #<?php echo (int) ($regeneratedSlideshowFlash['id'] ?? 0); ?>, Status: <strong><?php echo mw_escape((string) ($regeneratedSlideshowFlash['status'] ?? '')); ?></strong>).
          <div style="margin-top:6px;font-size:0.86rem;">
            Any previous slideshow display link or active display session for this event has been invalidated.
          </div>
        </div>
        <div class="alert-warn" role="note" style="margin-top:0;">
          <strong>Shown Once for Security:</strong> Copy or open this slideshow link now — only the SHA-256 hash is stored in the database.
        </div>
        <div class="token-box">
          <strong>Live Slideshow Display Link:</strong>
          <div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <input
              type="text"
              id="mw-slideshow-link-input"
              value="<?php echo mw_escape((string) ($regeneratedSlideshowFlash['slideshow_link'] ?? '')); ?>"
              readonly
              aria-label="Live Slideshow Display Link"
              style="flex:1 1 280px;padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:0.86rem;background:#ffffff;color:#111827;"
              onclick="this.select();"
            >
            <a href="<?php echo mw_escape((string) ($regeneratedSlideshowFlash['slideshow_link'] ?? '')); ?>" target="_blank" rel="noopener" class="link-btn">Open Slideshow</a>
          </div>
          <div style="margin-top:8px;">
            <strong>Raw Slideshow Token (Shown Once):</strong>
            <code><?php echo mw_escape((string) ($regeneratedSlideshowFlash['raw_slideshow_token'] ?? '')); ?></code>
          </div>
        </div>
      </section>
    <?php endif; ?>

    <main class="card">
      <h1>Events</h1>
      <p class="subtitle">Update event details or change lifecycle status (<strong>draft</strong>, <strong>active</strong>, <strong>paused</strong>, <strong>ended</strong>). Timestamps are stored and displayed in <strong>UTC</strong>.</p>

      <div class="alert-info" role="note">
        <strong>About Visitor Links &amp; QR Codes:</strong> Visitor access links and QR codes are encrypted at rest and stay available when you reopen an event. Click <strong>View Link &amp; QR</strong> on any event to view or copy its saved visitor link and QR code. Only click <strong>Regenerate Link &amp; QR</strong> if you intentionally want to replace an existing link and invalidate the previous one.
      </div>

      <?php if ($notice !== ''): ?>
        <div class="alert-success" role="status"><?php echo mw_escape($notice); ?></div>
      <?php endif; ?>

      <?php if (!empty($errors)): ?>
        <div class="alert-error" role="alert">
          <?php foreach ($errors as $err): ?>
            <div><?php echo mw_escape($err); ?></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if (empty($eventsList)): ?>
        <p class="subtitle">No events found yet. Use <strong>Create Event</strong> to create one.</p>
      <?php else: ?>
        <table>
          <thead>
            <tr>
              <th>ID</th>
              <th>Event Name</th>
              <th>Status</th>
              <th>Schedule (UTC)</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($eventsList as $ev): ?>
              <?php $eid = (int) $ev['id']; $curSt = (string) $ev['status']; ?>
              <tr>
                <td>#<?php echo $eid; ?></td>
                <td><strong><?php echo mw_escape((string) $ev['title']); ?></strong></td>
                <td>
                  <form method="post" action="events.php" style="display:flex;gap:6px;align-items:center;">
                    <?php echo mw_csrf_input(); ?>
                    <input type="hidden" name="action" value="change_status">
                    <input type="hidden" name="event_id" value="<?php echo $eid; ?>">
                    <select name="status" aria-label="Status for event <?php echo $eid; ?>">
                      <?php foreach (['draft', 'active', 'paused', 'ended'] as $stOpt): ?>
                        <option value="<?php echo mw_escape($stOpt); ?>"<?php echo $curSt === $stOpt ? ' selected' : ''; ?>>
                          <?php echo mw_escape($stOpt); ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                    <button type="submit" class="sm-btn">Save</button>
                  </form>
                </td>
                <td>
                  <div>Start: <?php echo mw_escape(mw_format_utc_display(isset($ev['starts_at']) ? (string) $ev['starts_at'] : null)); ?></div>
                  <div>End: <?php echo mw_escape(mw_format_utc_display(isset($ev['ends_at']) ? (string) $ev['ends_at'] : null)); ?></div>
                </td>
                <td>
                  <div class="actions-cell">
                    <a href="edit_event.php?id=<?php echo $eid; ?>#visitor-qr" class="link-btn">View Link &amp; QR</a>
                    <a href="event_photos.php?event_id=<?php echo $eid; ?>" class="link-btn">Photos (<?php echo (int) ($ev['photo_count'] ?? 0); ?>)</a>
                    <a href="edit_event.php?id=<?php echo $eid; ?>" class="link-btn">Edit Details</a>
                    <form
                      method="post"
                      action="events.php"
                      onsubmit="return confirm('Generate a new visitor access link and QR code for this event?\n\nThe previous visitor link and QR code will stop working immediately, and the new one will be displayed only once.');"
                    >
                      <?php echo mw_csrf_input(); ?>
                      <input type="hidden" name="action" value="regenerate_qr_token">
                      <input type="hidden" name="event_id" value="<?php echo $eid; ?>">
                      <button type="submit" class="sm-btn-secondary">Regenerate Link &amp; QR</button>
                    </form>
                    <form
                      method="post"
                      action="events.php"
                      onsubmit="return confirm('Generate a new slideshow display link for this event?\n\nAny previous slideshow link or active display session will stop working immediately, and the new link will be displayed only once.');"
                    >
                      <?php echo mw_csrf_input(); ?>
                      <input type="hidden" name="action" value="regenerate_slideshow_token">
                      <input type="hidden" name="event_id" value="<?php echo $eid; ?>">
                      <button type="submit" class="sm-btn-secondary">Regenerate Slideshow Link</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </main>
  </div>
</body>
</html>
