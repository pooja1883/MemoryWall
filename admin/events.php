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

                    if (!isset($_SESSION['mw_admin_last_slideshow_links']) || !is_array($_SESSION['mw_admin_last_slideshow_links'])) {
                        $_SESSION['mw_admin_last_slideshow_links'] = [];
                    }
                    $_SESSION['mw_admin_last_slideshow_links'][$eventId] = $slideshowLink;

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
        'SELECT e.id, e.title, e.status, e.starts_at, e.ends_at, COALESCE(s.slide_duration_seconds, 10) AS slide_duration_seconds,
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

mw_render_html_head('Events — MemoryWall Admin', '../');
mw_render_admin_shell_start('events', $adminUsername, $pendingDeletionCount);
?>
  <div class="mw-page-header">
    <div>
      <h1 class="mw-page-title">Events</h1>
      <p class="mw-subtitle" style="margin-bottom:0;">Manage event lifecycle status (<strong>draft</strong>, <strong>active</strong>, <strong>paused</strong>, <strong>ended</strong>), view QR codes, and open event dashboards. All timestamps are in <strong>UTC</strong>.</p>
    </div>
    <div class="mw-page-actions">
      <a href="create_event.php" class="mw-btn mw-btn-primary">
        <?php echo mw_svg_icon('plus', 'mw-icon-sm'); ?>
        <span>Create Event</span>
      </a>
    </div>
  </div>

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
    <section class="mw-card" aria-label="Regenerated Slideshow Link">
      <div class="mw-alert mw-alert-success" role="status">
        <?php echo mw_svg_icon('tv'); ?>
        <div class="mw-alert-body">
          <strong>New Slideshow Display Link Generated:</strong>
          <?php echo mw_escape((string) ($regeneratedSlideshowFlash['title'] ?? '')); ?>
          (ID #<?php echo (int) ($regeneratedSlideshowFlash['id'] ?? 0); ?>, Status: <strong><?php echo mw_escape((string) ($regeneratedSlideshowFlash['status'] ?? '')); ?></strong>).
          <div style="margin-top:4px;font-size:0.86rem;">
            Any previous slideshow display link or active display session for this event has been invalidated.
          </div>
        </div>
      </div>

      <div class="mw-token-box">
        <strong style="font-size:0.9rem;">Live Slideshow Display Link (Shown Once)</strong>
        <div class="mw-link-row">
          <input
            type="text"
            id="mw-slideshow-link-input"
            class="mw-input"
            value="<?php echo mw_escape((string) ($regeneratedSlideshowFlash['slideshow_link'] ?? '')); ?>"
            readonly
            aria-label="Live Slideshow Display Link"
            onclick="this.select();"
          >
          <button
            type="button"
            class="mw-btn mw-btn-secondary mw-btn-sm"
            data-copy-target="mw-slideshow-link-input"
            data-copy-status="mw-slideshow-copy-status"
          >Copy Link</button>
          <a href="<?php echo mw_escape((string) ($regeneratedSlideshowFlash['slideshow_link'] ?? '')); ?>" target="_blank" rel="noopener" class="mw-btn mw-btn-primary mw-btn-sm">Open Slideshow</a>
        </div>
        <div id="mw-slideshow-copy-status" class="mw-hint" aria-live="polite" style="color:var(--mw-success);font-weight:600;"></div>
        <div style="margin-top:10px;font-size:0.84rem;">
          <strong>Raw Slideshow Token (Shown Once):</strong>
          <code><?php echo mw_escape((string) ($regeneratedSlideshowFlash['raw_slideshow_token'] ?? '')); ?></code>
        </div>
      </div>
    </section>
  <?php endif; ?>

  <section class="mw-card">
    <div class="mw-alert mw-alert-info" role="note">
      <?php echo mw_svg_icon('qr'); ?>
      <div class="mw-alert-body">
        <strong>About Visitor Links &amp; QR Codes:</strong> Visitor access links and QR codes are encrypted at rest and stay available when you reopen an event. Click <strong>View Link &amp; QR</strong> on any event to view or copy its saved visitor link and QR code. Only click <strong>Regenerate Link &amp; QR</strong> if you intentionally want to replace an existing link and invalidate the previous one.
      </div>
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

    <?php if (empty($eventsList)): ?>
      <p class="mw-subtitle">No events found yet. Use <strong>Create Event</strong> to create one.</p>
    <?php else: ?>
      <div class="mw-table-wrap">
        <table class="mw-table">
          <thead>
            <tr>
              <th>Event</th>
              <th>Status</th>
              <th>Schedule (UTC) &amp; Duration</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($eventsList as $ev): ?>
              <?php
                $eid = (int) $ev['id'];
                $curSt = (string) $ev['status'];
                $stBadge = match ($curSt) {
                    'active' => 'mw-badge-success',
                    'paused' => 'mw-badge-warning',
                    'ended' => 'mw-badge-danger',
                    default => 'mw-badge-neutral',
                };
              ?>
              <tr>
                <td>
                  <div style="font-weight:700;font-size:0.96rem;">
                    <a href="event_photos.php?event_id=<?php echo $eid; ?>" style="color:var(--mw-text);"><?php echo mw_escape((string) $ev['title']); ?></a>
                  </div>
                  <div class="mw-muted" style="font-size:0.8rem;margin-top:2px;">
                    ID #<?php echo $eid; ?> &middot;
                    <span class="mw-badge <?php echo $stBadge; ?>"><?php echo mw_escape(ucfirst($curSt)); ?></span>
                  </div>
                </td>
                <td>
                  <form method="post" action="events.php" style="display:flex;gap:8px;align-items:center;">
                    <?php echo mw_csrf_input(); ?>
                    <input type="hidden" name="action" value="change_status">
                    <input type="hidden" name="event_id" value="<?php echo $eid; ?>">
                    <select name="status" class="mw-select mw-input-inline" aria-label="Status for event <?php echo $eid; ?>">
                      <?php foreach (['draft', 'active', 'paused', 'ended'] as $stOpt): ?>
                        <option value="<?php echo mw_escape($stOpt); ?>"<?php echo $curSt === $stOpt ? ' selected' : ''; ?>>
                          <?php echo mw_escape(ucfirst($stOpt)); ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                    <button type="submit" class="mw-btn mw-btn-navy mw-btn-sm">Save</button>
                  </form>
                </td>
                <td>
                  <div style="font-size:0.84rem;">Start: <?php echo mw_escape(mw_format_utc_display(isset($ev['starts_at']) ? (string) $ev['starts_at'] : null)); ?></div>
                  <div style="font-size:0.84rem;">End: <?php echo mw_escape(mw_format_utc_display(isset($ev['ends_at']) ? (string) $ev['ends_at'] : null)); ?></div>
                  <div class="mw-muted" style="font-size:0.8rem;margin-top:2px;">Slide duration: <?php echo (int) ($ev['slide_duration_seconds'] ?? 10); ?>s</div>
                </td>
                <td>
                  <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
                    <a href="event_photos.php?event_id=<?php echo $eid; ?>" class="mw-btn mw-btn-primary mw-btn-sm">Dashboard (<?php echo (int) ($ev['photo_count'] ?? 0); ?>)</a>
                    <a href="edit_event.php?id=<?php echo $eid; ?>#visitor-qr" class="mw-btn mw-btn-secondary mw-btn-sm">View Link &amp; QR</a>
                    <a href="edit_event.php?id=<?php echo $eid; ?>" class="mw-btn mw-btn-secondary mw-btn-sm">Edit</a>
                    <form
                      method="post"
                      action="events.php"
                      onsubmit="return confirm('Generate a new visitor access link and QR code for this event?\n\nThe previous visitor link and QR code will stop working immediately.');"
                    >
                      <?php echo mw_csrf_input(); ?>
                      <input type="hidden" name="action" value="regenerate_qr_token">
                      <input type="hidden" name="event_id" value="<?php echo $eid; ?>">
                      <button type="submit" class="mw-btn mw-btn-secondary mw-btn-sm">Regenerate Link &amp; QR</button>
                    </form>
                    <form
                      method="post"
                      action="events.php"
                      onsubmit="return confirm('Generate a new slideshow display link for this event?\n\nAny previous slideshow link or active display session will stop working immediately, and the new link will be displayed only once.');"
                    >
                      <?php echo mw_csrf_input(); ?>
                      <input type="hidden" name="action" value="regenerate_slideshow_token">
                      <input type="hidden" name="event_id" value="<?php echo $eid; ?>">
                      <button type="submit" class="mw-btn mw-btn-secondary mw-btn-sm">Regenerate Slideshow Link</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
<?php
mw_render_admin_shell_end();
