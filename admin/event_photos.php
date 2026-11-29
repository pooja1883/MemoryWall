<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/photo_actions.php';
require_once __DIR__ . '/../includes/qr_svg.php';
require_once __DIR__ . '/../includes/ui_layout.php';

$adminId = mw_require_admin('login.php');
$adminUsername = isset($_SESSION['mw_admin_username']) && is_string($_SESSION['mw_admin_username'])
    ? $_SESSION['mw_admin_username']
    : 'Admin';

$eventId = mw_parse_positive_int($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['event_id'] ?? null) : ($_GET['event_id'] ?? null));
if ($eventId === null) {
    try {
        $latestId = mw_get_pdo()->query('SELECT id FROM events ORDER BY id DESC LIMIT 1')->fetchColumn();
        if ($latestId !== false && (int) $latestId > 0) {
            $eventId = (int) $latestId;
        }
    } catch (Throwable $e) {
    }
}

$filter = strtolower(mw_trim_string($_GET['filter'] ?? 'all'));
if (!in_array($filter, ['all', 'eligible', 'ineligible'], true)) {
    $filter = 'all';
}

$errors = [];
$notice = '';
if (!empty($_SESSION['mw_admin_event_photos_notice']) && is_string($_SESSION['mw_admin_event_photos_notice'])) {
    $notice = $_SESSION['mw_admin_event_photos_notice'];
    unset($_SESSION['mw_admin_event_photos_notice']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $eventId !== null) {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $action = mw_trim_string($_POST['action'] ?? '');
        try {
            $pdo = mw_get_pdo();
            if ($action === 'update_duration') {
                $durRaw = mw_parse_positive_int($_POST['slide_duration_seconds'] ?? null);
                if ($durRaw === null || $durRaw < 3 || $durRaw > 300) {
                    $errors[] = 'Slide duration must be between 3 and 300 seconds.';
                } else {
                    $pdo->beginTransaction();
                    $evLock = $pdo->prepare('SELECT id FROM events WHERE id = :id LIMIT 1 FOR UPDATE');
                    $evLock->execute([':id' => $eventId]);
                    if ($evLock->fetch() === false) {
                        $pdo->rollBack();
                        $errors[] = 'Event not found.';
                    } else {
                        $upDur = $pdo->prepare(
                            'INSERT INTO slideshow_settings (event_id, slide_duration_seconds)
                             VALUES (:eid, :dur)
                             ON DUPLICATE KEY UPDATE slide_duration_seconds = VALUES(slide_duration_seconds)'
                        );
                        $upDur->execute([':eid' => $eventId, ':dur' => $durRaw]);
                        $pdo->commit();
                        $_SESSION['mw_admin_event_photos_notice'] = 'Slideshow duration updated to ' . $durRaw . ' seconds.';
                        header('Location: event_photos.php?event_id=' . $eventId . '&filter=' . urlencode($filter));
                        exit;
                    }
                }
            } elseif ($action === 'regenerate_slideshow_token') {
                $rawSlideshowToken = mw_generate_random_token();
                $slideshowTokenHash = mw_sha256_hex($rawSlideshowToken);
                $slideshowUrl = mw_build_slideshow_url($rawSlideshowToken);

                $pdo->beginTransaction();
                $evLock = $pdo->prepare('SELECT id FROM events WHERE id = :id LIMIT 1 FOR UPDATE');
                $evLock->execute([':id' => $eventId]);
                if ($evLock->fetch() === false) {
                    $pdo->rollBack();
                    $errors[] = 'Event not found.';
                } else {
                    $upd = $pdo->prepare('UPDATE events SET slideshow_token_hash = :sh WHERE id = :id');
                    $upd->execute([':sh' => $slideshowTokenHash, ':id' => $eventId]);
                    $pdo->commit();

                    if (!isset($_SESSION['mw_admin_last_slideshow_links']) || !is_array($_SESSION['mw_admin_last_slideshow_links'])) {
                        $_SESSION['mw_admin_last_slideshow_links'] = [];
                    }
                    $_SESSION['mw_admin_last_slideshow_links'][$eventId] = $slideshowUrl;
                    $_SESSION['mw_admin_event_photos_notice'] = 'New slideshow link generated. Previous slideshow links are now invalid.';
                    header('Location: event_photos.php?event_id=' . $eventId . '&filter=' . urlencode($filter));
                    exit;
                }
            } elseif (in_array($action, ['remove', 'restore'], true)) {
                $assocId = mw_parse_positive_int($_POST['association_id'] ?? null);
                if ($assocId === null) {
                    $errors[] = 'Invalid photo association ID.';
                } else {
                    $chk = $pdo->prepare('SELECT event_id FROM event_photo_associations WHERE id = :id LIMIT 1');
                    $chk->execute([':id' => $assocId]);
                    $assocRow = $chk->fetch();
                    if (!is_array($assocRow) || (int) $assocRow['event_id'] !== $eventId) {
                        $errors[] = 'Association does not belong to this event.';
                    } else {
                        $res = mw_admin_moderate_association($pdo, $assocId, $action);
                        if ($res['ok']) {
                            $_SESSION['mw_admin_event_photos_notice'] = $res['message'];
                            header('Location: event_photos.php?event_id=' . $eventId . '&filter=' . urlencode($filter));
                            exit;
                        }
                        $errors[] = $res['message'];
                    }
                }
            } else {
                $errors[] = 'Unsupported action.';
            }
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[MemoryWall Admin Event Photos] Action error.');
            $errors[] = 'Unable to complete the requested action right now.';
        }
    }
}

$eventInfo = null;
$allEvents = [];
$associations = [];
$logsByAssoc = [];
$totalCount = 0;
$eligibleCount = 0;
$withdrawnCount = 0;
$pendingEventDeletionCount = 0;
$globalPendingDeletionCount = 0;

$savedVisitorLink = null;
$savedQrDataUri = '';

try {
    $pdo = mw_get_pdo();
    $globalPendingDeletionCount = (int) $pdo->query("SELECT COUNT(*) FROM photos WHERE deletion_status = 'pending'")->fetchColumn();
    $allEvents = $pdo->query('SELECT id, title, status FROM events ORDER BY id DESC')->fetchAll() ?: [];

    if ($eventId !== null) {
        $evStmt = $pdo->prepare(
            'SELECT e.id, e.title, e.status, e.starts_at, e.ends_at, e.qr_token_hash, e.qr_token_encrypted,
                    COALESCE(s.slide_duration_seconds, 10) AS slide_duration_seconds
             FROM events e
             LEFT JOIN slideshow_settings s ON s.event_id = e.id
             WHERE e.id = :id
             LIMIT 1'
        );
        $evStmt->execute([':id' => $eventId]);
        $evFetched = $evStmt->fetch();
        if (is_array($evFetched)) {
            $eventInfo = $evFetched;
            if (!empty($eventInfo['qr_token_encrypted']) && is_string($eventInfo['qr_token_encrypted'])) {
                try {
                    $rawQr = mw_decrypt_event_token((string) $eventInfo['qr_token_encrypted'], (string) $eventInfo['qr_token_hash']);
                    $savedVisitorLink = mw_build_visitor_qr_url($rawQr);
                    $savedQrDataUri = mw_qr_svg_to_data_uri(mw_render_qr_svg($savedVisitorLink));
                } catch (Throwable $qrErr) {
                    $savedQrDataUri = '';
                }
            }

            $assocStmt = $pdo->prepare(
                'SELECT
                   epa.id AS association_id,
                   epa.event_id,
                   epa.photo_id,
                   epa.album_id,
                   epa.consent_status,
                   epa.moderation_status,
                   epa.consented_at,
                   epa.withdrawn_at,
                   epa.eligible_at,
                   epa.created_at AS assoc_created_at,
                   p.mime_type,
                   p.file_size_bytes,
                   p.deletion_status,
                   p.deletion_requested_at,
                   p.deleted_at,
                   v.id AS visitor_id,
                   v.username AS visitor_username,
                   v.display_name AS visitor_display_name,
                   a.title AS album_title
                 FROM event_photo_associations epa
                 INNER JOIN photos p ON p.id = epa.photo_id
                 INNER JOIN visitors v ON v.id = p.visitor_id
                 LEFT JOIN albums a ON a.id = epa.album_id AND a.event_id = epa.event_id
                 WHERE epa.event_id = :event_id
                 ORDER BY epa.id DESC'
            );
            $assocStmt->execute([':event_id' => $eventId]);
            $allRows = $assocStmt->fetchAll() ?: [];

            $assocIds = [];
            foreach ($allRows as $r) {
                $totalCount++;
                $isElig = mw_is_association_eligible($r);
                if ($isElig) {
                    $eligibleCount++;
                }
                if ((string) $r['consent_status'] === 'withdrawn') {
                    $withdrawnCount++;
                }
                if ((string) $r['deletion_status'] === 'pending') {
                    $pendingEventDeletionCount++;
                }
                if ($filter === 'eligible' && !$isElig) {
                    continue;
                }
                if ($filter === 'ineligible' && $isElig) {
                    continue;
                }
                $associations[] = $r;
                $assocIds[] = (int) $r['association_id'];
            }

            if (!empty($assocIds)) {
                $placeholders = implode(',', array_fill(0, count($assocIds), '?'));
                $logStmt = $pdo->prepare(
                    "SELECT event_photo_association_id, actor_type, action_type, created_at
                     FROM photo_action_logs
                     WHERE event_photo_association_id IN ({$placeholders})
                     ORDER BY id DESC"
                );
                $logStmt->execute($assocIds);
                foreach ($logStmt->fetchAll() ?: [] as $lr) {
                    $aid = (int) $lr['event_photo_association_id'];
                    if (!isset($logsByAssoc[$aid])) {
                        $logsByAssoc[$aid] = [];
                    }
                    if (count($logsByAssoc[$aid]) < 10) {
                        $logsByAssoc[$aid][] = $lr;
                    }
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log('[MemoryWall Admin Event Photos] Load failed.');
    $errors[] = 'Unable to load event dashboard right now.';
}

$sessionSlideshowLink = ($eventId !== null && !empty($_SESSION['mw_admin_last_slideshow_links'][$eventId]) && is_string($_SESSION['mw_admin_last_slideshow_links'][$eventId]))
    ? $_SESSION['mw_admin_last_slideshow_links'][$eventId]
    : null;

mw_render_html_head('Event Dashboard — MemoryWall Admin', '../');
mw_render_admin_shell_start('photos', $adminUsername, $globalPendingDeletionCount, $eventId);
?>
  <?php if (!is_array($eventInfo)): ?>
    <div class="mw-page-header">
      <div>
        <h1 class="mw-page-title">Event Photos</h1>
        <p class="mw-subtitle">No events exist yet. Create your first event to manage photos and live slideshows.</p>
      </div>
      <div class="mw-page-actions">
        <a href="create_event.php" class="mw-btn mw-btn-primary">Create Event</a>
      </div>
    </div>
  <?php else: ?>
    <?php
      $evStatus = (string) $eventInfo['status'];
      $evBadgeClass = match ($evStatus) {
          'active' => 'mw-badge-success',
          'paused' => 'mw-badge-warning',
          'ended' => 'mw-badge-danger',
          default => 'mw-badge-neutral',
      };
    ?>
    <div class="mw-page-header">
      <div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:4px;">
          <h1 class="mw-page-title" style="margin-bottom:0;"><?php echo mw_escape((string) $eventInfo['title']); ?></h1>
          <span class="mw-badge <?php echo $evBadgeClass; ?>"><?php echo mw_escape(ucfirst($evStatus)); ?></span>
        </div>
        <p class="mw-subtitle" style="margin-bottom:0;">Event #<?php echo (int) $eventInfo['id']; ?> &middot; <?php echo $totalCount; ?> shared photo(s)</p>
      </div>

      <div class="mw-page-actions">
        <?php if (count($allEvents) > 1): ?>
          <form method="get" action="event_photos.php">
            <select name="event_id" class="mw-select mw-input-inline" aria-label="Switch event" onchange="this.form.submit()">
              <?php foreach ($allEvents as $optEv): ?>
                <option value="<?php echo (int) $optEv['id']; ?>"<?php echo (int) $optEv['id'] === $eventId ? ' selected' : ''; ?>>
                  #<?php echo (int) $optEv['id']; ?> — <?php echo mw_escape((string) $optEv['title']); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </form>
        <?php endif; ?>

        <?php if ($sessionSlideshowLink !== null): ?>
          <a href="<?php echo mw_escape($sessionSlideshowLink); ?>" target="_blank" rel="noopener" class="mw-btn mw-btn-primary">
            <?php echo mw_svg_icon('tv', 'mw-icon-sm'); ?>
            <span>Open slideshow</span>
          </a>
        <?php else: ?>
          <form
            method="post"
            action="event_photos.php?event_id=<?php echo $eventId; ?>&filter=<?php echo mw_escape($filter); ?>"
            onsubmit="return confirm('Generate a new slideshow display link for this event?\n\nAny previously opened slideshow link for this event will be replaced.');"
          >
            <?php echo mw_csrf_input(); ?>
            <input type="hidden" name="action" value="regenerate_slideshow_token">
            <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
            <button type="submit" class="mw-btn mw-btn-primary">
              <?php echo mw_svg_icon('tv', 'mw-icon-sm'); ?>
              <span>Open slideshow</span>
            </button>
          </form>
        <?php endif; ?>

        <?php if ($savedQrDataUri !== ''): ?>
          <a href="<?php echo mw_escape($savedQrDataUri); ?>" download="<?php echo mw_escape('memorywall-event-' . $eventId . '-qr.svg'); ?>" class="mw-btn mw-btn-navy">
            <?php echo mw_svg_icon('download', 'mw-icon-sm'); ?>
            <span>Download QR</span>
          </a>
        <?php endif; ?>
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

    <!-- Statistics cards -->
    <section class="mw-stats-grid" aria-label="Event Photo Statistics">
      <div class="mw-stat-card">
        <div class="mw-stat-label">Eligible on slideshow</div>
        <div class="mw-stat-value" style="color:var(--mw-success);"><?php echo $eligibleCount; ?></div>
      </div>
      <div class="mw-stat-card">
        <div class="mw-stat-label">Consent withdrawn</div>
        <div class="mw-stat-value" style="color:var(--mw-warning);"><?php echo $withdrawnCount; ?></div>
      </div>
      <div class="mw-stat-card">
        <div class="mw-stat-label">Deletion requests pending</div>
        <div class="mw-stat-value" style="color:var(--mw-danger);"><?php echo $pendingEventDeletionCount; ?></div>
      </div>
    </section>

    <!-- QR card & display duration -->
    <section class="mw-admin-two-col">
      <div class="mw-card" style="margin-bottom:0;">
        <h2 class="mw-section-title">Visitor QR &amp; Access Link</h2>
        <?php if ($savedVisitorLink !== null && $savedQrDataUri !== ''): ?>
          <div style="display:flex;gap:16px;align-items:center;flex-wrap:wrap;margin-top:10px;">
            <img src="<?php echo mw_escape($savedQrDataUri); ?>" alt="Event QR code" width="120" height="120" style="border:1px solid var(--mw-border);border-radius:10px;background:#FFFFFF;">
            <div style="flex:1 1 220px;min-width:0;">
              <input type="text" id="mwDashQrLink" class="mw-input" value="<?php echo mw_escape($savedVisitorLink); ?>" readonly aria-label="Saved visitor link" onclick="this.select();" style="margin-bottom:8px;">
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="button" class="mw-btn mw-btn-secondary mw-btn-sm" data-copy-target="mwDashQrLink" data-copy-status="mwDashCopyStatus">Copy Link</button>
                <a href="edit_event.php?id=<?php echo $eventId; ?>#visitor-qr" class="mw-btn mw-btn-secondary mw-btn-sm">Manage QR</a>
              </div>
              <div id="mwDashCopyStatus" class="mw-hint" style="color:var(--mw-success);font-weight:600;"></div>
            </div>
          </div>
        <?php else: ?>
          <p class="mw-subtitle" style="margin-bottom:10px;">This legacy event uses a pre-migration hashed QR token. Existing QR links continue working.</p>
          <a href="edit_event.php?id=<?php echo $eventId; ?>#visitor-qr" class="mw-btn mw-btn-secondary mw-btn-sm">Manage QR &amp; Link</a>
        <?php endif; ?>
      </div>

      <div class="mw-card" style="margin-bottom:0;">
        <h2 class="mw-section-title">Slideshow Display Duration</h2>
        <p class="mw-subtitle" style="margin-bottom:12px;">Default is 10 seconds per slide. Updates take effect on the next AJAX poll.</p>
        <form method="post" action="event_photos.php?event_id=<?php echo $eventId; ?>&filter=<?php echo mw_escape($filter); ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
          <?php echo mw_csrf_input(); ?>
          <input type="hidden" name="action" value="update_duration">
          <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
          <label for="slideDuration" class="mw-label" style="margin-bottom:0;">Seconds per slide:</label>
          <input type="number" id="slideDuration" name="slide_duration_seconds" class="mw-input mw-input-inline" min="3" max="300" value="<?php echo (int) $eventInfo['slide_duration_seconds']; ?>" required>
          <button type="submit" class="mw-btn mw-btn-navy mw-btn-sm">Save Duration</button>
        </form>
        <?php if ($sessionSlideshowLink !== null): ?>
          <div class="mw-token-box" style="margin-top:12px;padding:10px 12px;">
            <div style="font-size:0.8rem;font-weight:600;margin-bottom:4px;">Active session slideshow link:</div>
            <a href="<?php echo mw_escape($sessionSlideshowLink); ?>" target="_blank" rel="noopener" style="font-size:0.82rem;"><?php echo mw_escape($sessionSlideshowLink); ?></a>
          </div>
        <?php endif; ?>
      </div>
    </section>

    <!-- Event photo association table -->
    <section class="mw-card">
      <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:16px;">
        <div>
          <h2 class="mw-section-title" style="margin-bottom:2px;">Event Photo Associations</h2>
          <p class="mw-muted" style="margin:0;font-size:0.86rem;">Review visitor consent, slideshow eligibility, and moderation actions.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <a href="event_photos.php?event_id=<?php echo $eventId; ?>&filter=all" class="mw-btn mw-btn-sm <?php echo $filter === 'all' ? 'mw-btn-primary' : 'mw-btn-secondary'; ?>">All (<?php echo $totalCount; ?>)</a>
          <a href="event_photos.php?event_id=<?php echo $eventId; ?>&filter=eligible" class="mw-btn mw-btn-sm <?php echo $filter === 'eligible' ? 'mw-btn-primary' : 'mw-btn-secondary'; ?>">Eligible (<?php echo $eligibleCount; ?>)</a>
          <a href="event_photos.php?event_id=<?php echo $eventId; ?>&filter=ineligible" class="mw-btn mw-btn-sm <?php echo $filter === 'ineligible' ? 'mw-btn-primary' : 'mw-btn-secondary'; ?>">Ineligible (<?php echo max(0, $totalCount - $eligibleCount); ?>)</a>
        </div>
      </div>

      <?php if (empty($associations)): ?>
        <p class="mw-subtitle" style="margin-bottom:0;">No photo associations match this filter for the event.</p>
      <?php else: ?>
        <div class="mw-table-wrap">
          <table class="mw-table">
            <thead>
              <tr>
                <th>Thumbnail</th>
                <th>Visitor</th>
                <th>Eligible since (UTC)</th>
                <th>Status</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($associations as $row): ?>
                <?php
                  $aid = (int) $row['association_id'];
                  $pid = (int) $row['photo_id'];
                  $delSt = (string) $row['deletion_status'];
                  $modSt = (string) $row['moderation_status'];
                  $conSt = (string) $row['consent_status'];
                  $sizeKb = round(((int) $row['file_size_bytes']) / 1024, 1);

                  if ($delSt === 'pending') {
                      $statusText = 'Hidden – deletion pending';
                      $statusClass = 'mw-badge-warning';
                  } elseif ($delSt === 'deleted' || $modSt === 'removed') {
                      $statusText = 'Rejected';
                      $statusClass = 'mw-badge-danger';
                  } elseif ($conSt !== 'granted') {
                      $statusText = 'Withdrawn';
                      $statusClass = 'mw-badge-warning';
                  } else {
                      $statusText = 'Eligible';
                      $statusClass = 'mw-badge-success';
                  }

                  $imgUrl = $delSt !== 'deleted' ? ('media.php?photo_id=' . $pid) : '';
                  $assocLogs = $logsByAssoc[$aid] ?? [];
                  $metaSummary = 'Photo #' . $pid . ' (Assoc #' . $aid . ') · ' . (string) $row['visitor_display_name']
                      . ' (@' . (string) $row['visitor_username'] . ') · ' . (string) $row['mime_type'] . ' (' . $sizeKb . ' KB)';
                ?>
                <tr>
                  <td>
                    <?php if ($delSt === 'deleted'): ?>
                      <div class="mw-thumb-empty">Deleted</div>
                    <?php else: ?>
                      <img src="<?php echo mw_escape($imgUrl); ?>" alt="Photo #<?php echo $pid; ?>" class="mw-thumb">
                    <?php endif; ?>
                  </td>
                  <td>
                    <div style="font-weight:700;"><?php echo mw_escape((string) $row['visitor_display_name']); ?></div>
                    <div class="mw-muted" style="font-size:0.8rem;">
                      <code>@<?php echo mw_escape((string) $row['visitor_username']); ?></code>
                      &middot; Photo #<?php echo $pid; ?> &middot; <?php echo mw_escape((string) $sizeKb); ?> KB
                    </div>
                    <?php if (!empty($assocLogs)): ?>
                      <div class="mw-muted" style="font-size:0.76rem;margin-top:4px;">
                        Last log: <?php echo mw_escape((string) $assocLogs[0]['actor_type']); ?> / <?php echo mw_escape((string) $assocLogs[0]['action_type']); ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td style="font-size:0.84rem;">
                    <?php echo !empty($row['eligible_at']) ? mw_escape(mw_format_utc_display((string) $row['eligible_at'])) : '—'; ?>
                  </td>
                  <td>
                    <span class="mw-badge <?php echo $statusClass; ?>"><?php echo mw_escape($statusText); ?></span>
                    <?php if ($delSt === 'none' && mw_is_association_eligible($row)): ?>
                      <span class="mw-muted" style="display:none;">Eligible for Slideshow</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                      <button
                        type="button"
                        class="mw-btn mw-btn-secondary mw-btn-sm"
                        data-mw-view-photo
                        data-img-src="<?php echo mw_escape($imgUrl); ?>"
                        data-title="<?php echo mw_escape('Photo #' . $pid . ' — ' . (string) $row['visitor_display_name']); ?>"
                        data-meta="<?php echo mw_escape($metaSummary); ?>"
                        data-logs="<?php echo mw_escape((string) json_encode($assocLogs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?>"
                      >View</button>

                      <?php if ($delSt === 'pending'): ?>
                        <a href="deletion_requests.php#photo-<?php echo $pid; ?>" class="mw-btn mw-btn-primary mw-btn-sm">Review</a>
                      <?php endif; ?>

                      <?php if ($delSt !== 'deleted'): ?>
                        <?php if ($modSt === 'active'): ?>
                          <form method="post" action="event_photos.php?event_id=<?php echo $eventId; ?>&filter=<?php echo mw_escape($filter); ?>">
                            <?php echo mw_csrf_input(); ?>
                            <input type="hidden" name="action" value="remove">
                            <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
                            <input type="hidden" name="association_id" value="<?php echo $aid; ?>">
                            <button type="submit" class="mw-btn mw-btn-outline-danger mw-btn-sm">Remove</button>
                          </form>
                        <?php else: ?>
                          <form method="post" action="event_photos.php?event_id=<?php echo $eventId; ?>&filter=<?php echo mw_escape($filter); ?>">
                            <?php echo mw_csrf_input(); ?>
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
                            <input type="hidden" name="association_id" value="<?php echo $aid; ?>">
                            <button type="submit" class="mw-btn mw-btn-secondary mw-btn-sm">Restore</button>
                          </form>
                        <?php endif; ?>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <!-- Photo detail modal -->
    <div class="mw-modal-backdrop" id="mwPhotoDetailModal" role="dialog" aria-modal="true" aria-labelledby="mwModalTitle">
      <div class="mw-modal">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;">
          <h3 id="mwModalTitle" class="mw-section-title" style="margin-bottom:0;">Photo Details</h3>
          <button type="button" id="mwModalCloseBtn" class="mw-btn mw-btn-secondary mw-btn-sm" aria-label="Close photo details">Close</button>
        </div>
        <img id="mwModalImg" src="" alt="Full photo preview" style="width:100%;max-height:380px;object-fit:contain;border-radius:10px;background:var(--mw-bg);border:1px solid var(--mw-border);margin-bottom:12px;">
        <p id="mwModalMeta" class="mw-muted" style="font-size:0.88rem;margin:0 0 12px;"></p>
        <h4 style="font-size:0.9rem;margin:0 0 6px;">Action Log History</h4>
        <ul id="mwModalLogs" style="margin:0;padding-left:18px;font-size:0.84rem;color:var(--mw-muted);"></ul>
      </div>
    </div>
  <?php endif; ?>
<?php
mw_render_admin_shell_end();
