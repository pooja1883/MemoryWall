<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/photo_actions.php';

$adminId = mw_require_admin('login.php');
$adminUsername = isset($_SESSION['mw_admin_username']) && is_string($_SESSION['mw_admin_username'])
    ? $_SESSION['mw_admin_username']
    : 'Admin';

$eventId = mw_parse_positive_int($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['event_id'] ?? null) : ($_GET['event_id'] ?? null));
if ($eventId === null) {
    header('Location: events.php');
    exit;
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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
$associations = [];
$logsByAssoc = [];
$totalCount = 0;
$eligibleCount = 0;

try {
    $pdo = mw_get_pdo();
    $evStmt = $pdo->prepare(
        'SELECT e.id, e.title, e.status, e.starts_at, e.ends_at,
                COALESCE(s.slide_duration_seconds, 10) AS slide_duration_seconds
         FROM events e
         LEFT JOIN slideshow_settings s ON s.event_id = e.id
         WHERE e.id = :id
         LIMIT 1'
    );
    $evStmt->execute([':id' => $eventId]);
    $evFetched = $evStmt->fetch();
    if (!is_array($evFetched)) {
        header('Location: events.php');
        exit;
    }
    $eventInfo = $evFetched;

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
            if (count($logsByAssoc[$aid]) < 5) {
                $logsByAssoc[$aid][] = $lr;
            }
        }
    }
} catch (Throwable $e) {
    error_log('[MemoryWall Admin Event Photos] Load failed.');
    $errors[] = 'Unable to load event photos right now.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Event Photos — MemoryWall Admin</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 24px 16px;
    }
    .container { max-width: 1080px; margin: 0 auto; }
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
    .subtitle { margin: 0 0 14px; color: #4b5563; font-size: 0.92rem; }
    .alert-error {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.9rem;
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
    .toolbar {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
      margin-bottom: 16px;
      padding: 12px 14px;
      background: #f9fafb;
      border: 1px solid #e5e7eb;
      border-radius: 8px;
    }
    .filter-tabs { display: flex; gap: 8px; flex-wrap: wrap; }
    .tab-link {
      padding: 6px 10px;
      border-radius: 6px;
      border: 1px solid #d1d5db;
      background: #ffffff;
      color: #374151;
      text-decoration: none;
      font-size: 0.84rem;
      font-weight: 600;
    }
    .tab-link.active { background: #2563eb; color: #ffffff; border-color: #2563eb; }
    input[type="number"] {
      width: 84px;
      padding: 6px 8px;
      border: 1px solid #d1d5db;
      border-radius: 6px;
      font-size: 0.86rem;
    }
    .sm-btn {
      padding: 6px 10px;
      background: #2563eb;
      color: #ffffff;
      border: 1px solid #2563eb;
      border-radius: 6px;
      font-size: 0.84rem;
      font-weight: 600;
      cursor: pointer;
    }
    .sm-btn-danger {
      padding: 6px 10px;
      background: #dc2626;
      color: #ffffff;
      border: 1px solid #dc2626;
      border-radius: 6px;
      font-size: 0.84rem;
      font-weight: 600;
      cursor: pointer;
    }
    .sm-btn-secondary {
      padding: 6px 10px;
      background: #ffffff;
      color: #1f2937;
      border: 1px solid #d1d5db;
      border-radius: 6px;
      font-size: 0.84rem;
      font-weight: 600;
      cursor: pointer;
    }
    table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
    th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    th { font-weight: 700; color: #374151; }
    .thumb {
      width: 96px;
      height: 72px;
      object-fit: cover;
      border-radius: 6px;
      border: 1px solid #d1d5db;
      background: #f3f4f6;
      display: block;
    }
    .thumb-placeholder {
      width: 96px;
      height: 72px;
      border-radius: 6px;
      border: 1px dashed #d1d5db;
      background: #f9fafb;
      color: #6b7280;
      font-size: 0.74rem;
      display: flex;
      align-items: center;
      justify-content: center;
      text-align: center;
      padding: 4px;
    }
    .badge {
      display: inline-block;
      padding: 2px 7px;
      border-radius: 999px;
      font-size: 0.75rem;
      font-weight: 600;
      margin-bottom: 4px;
    }
    .badge-ok { background: #dcfce7; color: #166534; }
    .badge-warn { background: #fef3c7; color: #92400e; }
    .badge-bad { background: #fee2e2; color: #991b1b; }
    .logs-list { margin: 4px 0 0; padding-left: 16px; color: #4b5563; font-size: 0.78rem; }
  </style>
</head>
<body>
  <div class="container">
    <header class="topbar">
      <p class="topbar-title">Admin: <?php echo mw_escape($adminUsername); ?></p>
      <div class="topbar-actions">
        <a href="events.php" class="link-btn">Back to Events</a>
        <a href="deletion_requests.php" class="link-btn">Deletion Requests</a>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="btn-logout">Log Out</button>
        </form>
      </div>
    </header>

    <main class="card">
      <?php if (is_array($eventInfo)): ?>
        <h1>Event #<?php echo (int) $eventInfo['id']; ?>: <?php echo mw_escape((string) $eventInfo['title']); ?></h1>
        <p class="subtitle">
          Status: <strong><?php echo mw_escape((string) $eventInfo['status']); ?></strong> &middot;
          Total Photos: <strong><?php echo $totalCount; ?></strong> &middot;
          Currently Eligible: <strong><?php echo $eligibleCount; ?></strong>
        </p>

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

        <div class="toolbar">
          <div class="filter-tabs">
            <a href="event_photos.php?event_id=<?php echo $eventId; ?>&filter=all" class="tab-link <?php echo $filter === 'all' ? 'active' : ''; ?>">All (<?php echo $totalCount; ?>)</a>
            <a href="event_photos.php?event_id=<?php echo $eventId; ?>&filter=eligible" class="tab-link <?php echo $filter === 'eligible' ? 'active' : ''; ?>">Eligible (<?php echo $eligibleCount; ?>)</a>
            <a href="event_photos.php?event_id=<?php echo $eventId; ?>&filter=ineligible" class="tab-link <?php echo $filter === 'ineligible' ? 'active' : ''; ?>">Ineligible (<?php echo max(0, $totalCount - $eligibleCount); ?>)</a>
          </div>

          <form method="post" action="event_photos.php?event_id=<?php echo $eventId; ?>&filter=<?php echo mw_escape($filter); ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <?php echo mw_csrf_input(); ?>
            <input type="hidden" name="action" value="update_duration">
            <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
            <label for="slideDuration" style="font-size:0.84rem;font-weight:600;">Slide Duration (sec):</label>
            <input type="number" id="slideDuration" name="slide_duration_seconds" min="3" max="300" value="<?php echo (int) $eventInfo['slide_duration_seconds']; ?>" required>
            <button type="submit" class="sm-btn">Save Duration</button>
          </form>
        </div>

        <?php if (empty($associations)): ?>
          <p class="subtitle">No photo associations match this filter for the event.</p>
        <?php else: ?>
          <table>
            <thead>
              <tr>
                <th>Preview</th>
                <th>Photo &amp; Visitor</th>
                <th>Consent &amp; Moderation</th>
                <th>Slideshow Eligibility &amp; Logs</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($associations as $row): ?>
                <?php
                  $aid = (int) $row['association_id'];
                  $pid = (int) $row['photo_id'];
                  $isEligible = mw_is_association_eligible($row);
                  $delSt = (string) $row['deletion_status'];
                  $modSt = (string) $row['moderation_status'];
                  $conSt = (string) $row['consent_status'];
                  $sizeKb = round(((int) $row['file_size_bytes']) / 1024, 1);
                ?>
                <tr>
                  <td>
                    <?php if ($delSt === 'deleted'): ?>
                      <div class="thumb-placeholder">Globally Deleted</div>
                    <?php else: ?>
                      <img src="media.php?photo_id=<?php echo $pid; ?>" alt="Photo #<?php echo $pid; ?>" class="thumb">
                    <?php endif; ?>
                  </td>
                  <td>
                    <div><strong>Photo #<?php echo $pid; ?></strong> (Assoc #<?php echo $aid; ?>)</div>
                    <div>Visitor: <strong><?php echo mw_escape((string) $row['visitor_display_name']); ?></strong> (<code>@<?php echo mw_escape((string) $row['visitor_username']); ?></code>)</div>
                    <div>File: <?php echo mw_escape((string) $row['mime_type']); ?> &middot; <?php echo mw_escape((string) $sizeKb); ?> KB</div>
                    <?php if (!empty($row['album_title'])): ?>
                      <div>Album: <?php echo mw_escape((string) $row['album_title']); ?></div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div>Consent: <span class="badge <?php echo $conSt === 'granted' ? 'badge-ok' : 'badge-warn'; ?>"><?php echo mw_escape($conSt); ?></span></div>
                    <div>Moderation: <span class="badge <?php echo $modSt === 'active' ? 'badge-ok' : 'badge-bad'; ?>"><?php echo mw_escape($modSt); ?></span></div>
                    <div>Global Deletion: <span class="badge <?php echo $delSt === 'none' ? 'badge-ok' : 'badge-bad'; ?>"><?php echo mw_escape($delSt); ?></span></div>
                  </td>
                  <td>
                    <div>
                      <span class="badge <?php echo $isEligible ? 'badge-ok' : 'badge-warn'; ?>">
                        <?php echo mw_escape(mw_describe_association_eligibility($row)); ?>
                      </span>
                    </div>
                    <div style="font-size:0.78rem;color:#4b5563;">
                      Eligible At: <?php echo mw_escape(mw_format_utc_display(isset($row['eligible_at']) ? (string) $row['eligible_at'] : null)); ?>
                    </div>
                    <?php if (!empty($logsByAssoc[$aid])): ?>
                      <ul class="logs-list">
                        <?php foreach ($logsByAssoc[$aid] as $lg): ?>
                          <li><?php echo mw_escape((string) $lg['actor_type']); ?>: <?php echo mw_escape((string) $lg['action_type']); ?> (<?php echo mw_escape(mw_format_utc_display((string) $lg['created_at'])); ?>)</li>
                        <?php endforeach; ?>
                      </ul>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ($delSt === 'deleted'): ?>
                      <span style="font-size:0.8rem;color:#6b7280;">Deleted globally</span>
                    <?php elseif ($modSt === 'active'): ?>
                      <form method="post" action="event_photos.php?event_id=<?php echo $eventId; ?>&filter=<?php echo mw_escape($filter); ?>">
                        <?php echo mw_csrf_input(); ?>
                        <input type="hidden" name="action" value="remove">
                        <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
                        <input type="hidden" name="association_id" value="<?php echo $aid; ?>">
                        <button type="submit" class="sm-btn-danger">Reject / Remove</button>
                      </form>
                    <?php else: ?>
                      <form method="post" action="event_photos.php?event_id=<?php echo $eventId; ?>&filter=<?php echo mw_escape($filter); ?>">
                        <?php echo mw_csrf_input(); ?>
                        <input type="hidden" name="action" value="restore">
                        <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
                        <input type="hidden" name="association_id" value="<?php echo $aid; ?>">
                        <button type="submit" class="sm-btn-secondary">Restore Active</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      <?php endif; ?>
    </main>
  </div>
</body>
</html>
