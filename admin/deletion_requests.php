<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/photo_actions.php';

$adminId = mw_require_admin('login.php');
$adminUsername = isset($_SESSION['mw_admin_username']) && is_string($_SESSION['mw_admin_username'])
    ? $_SESSION['mw_admin_username']
    : 'Admin';

$errors = [];
$notice = '';
if (!empty($_SESSION['mw_admin_delreq_notice']) && is_string($_SESSION['mw_admin_delreq_notice'])) {
    $notice = $_SESSION['mw_admin_delreq_notice'];
    unset($_SESSION['mw_admin_delreq_notice']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $photoId = mw_parse_positive_int($_POST['photo_id'] ?? null);
        $decision = strtolower(mw_trim_string($_POST['decision'] ?? ''));
        if ($photoId === null || !in_array($decision, ['approve', 'reject'], true)) {
            $errors[] = 'Invalid deletion request parameters.';
        } else {
            try {
                $pdo = mw_get_pdo();
                $res = mw_admin_handle_deletion_request($pdo, $photoId, $decision);
                if ($res['ok']) {
                    $_SESSION['mw_admin_delreq_notice'] = $res['message'];
                    header('Location: deletion_requests.php');
                    exit;
                }
                $errors[] = $res['message'];
            } catch (Throwable $e) {
                error_log('[MemoryWall Admin Deletion Requests] Decision failed.');
                $errors[] = 'Unable to process this deletion request right now.';
            }
        }
    }
}

$pendingRows = [];
$deletedRows = [];
$eventsByPhoto = [];

try {
    $pdo = mw_get_pdo();
    $pStmt = $pdo->query(
        "SELECT p.id, p.visitor_id, p.mime_type, p.file_size_bytes, p.deletion_status, p.deletion_requested_at, p.deleted_at,
                v.username AS visitor_username, v.display_name AS visitor_display_name
         FROM photos p
         INNER JOIN visitors v ON v.id = p.visitor_id
         WHERE p.deletion_status IN ('pending', 'deleted')
         ORDER BY FIELD(p.deletion_status, 'pending', 'deleted'), p.deletion_requested_at DESC, p.id DESC"
    );
    $all = $pStmt->fetchAll() ?: [];

    $photoIds = [];
    foreach ($all as $r) {
        $photoIds[] = (int) $r['id'];
        if ((string) $r['deletion_status'] === 'pending') {
            $pendingRows[] = $r;
        } else {
            if (count($deletedRows) < 25) {
                $deletedRows[] = $r;
            }
        }
    }

    if (!empty($photoIds)) {
        $placeholders = implode(',', array_fill(0, count($photoIds), '?'));
        $evStmt = $pdo->prepare(
            "SELECT epa.photo_id, epa.event_id, e.title AS event_title, epa.consent_status, epa.moderation_status
             FROM event_photo_associations epa
             INNER JOIN events e ON e.id = epa.event_id
             WHERE epa.photo_id IN ({$placeholders})
             ORDER BY epa.event_id ASC"
        );
        $evStmt->execute($photoIds);
        foreach ($evStmt->fetchAll() ?: [] as $er) {
            $pid = (int) $er['photo_id'];
            if (!isset($eventsByPhoto[$pid])) {
                $eventsByPhoto[$pid] = [];
            }
            $eventsByPhoto[$pid][] = $er;
        }
    }
} catch (Throwable $e) {
    error_log('[MemoryWall Admin Deletion Requests] Load failed.');
    $errors[] = 'Unable to load deletion requests right now.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Deletion Requests — MemoryWall Admin</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 24px 16px;
    }
    .container { max-width: 980px; margin: 0 auto; }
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
    h1, h2 { margin: 0 0 8px; }
    h1 { font-size: 1.35rem; }
    h2 { font-size: 1.1rem; }
    .subtitle { margin: 0 0 16px; color: #4b5563; font-size: 0.9rem; }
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
    table { width: 100%; border-collapse: collapse; font-size: 0.86rem; }
    th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    th { font-weight: 700; color: #374151; }
    .thumb {
      width: 96px;
      height: 72px;
      object-fit: cover;
      border-radius: 6px;
      border: 1px solid #d1d5db;
      display: block;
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
    .ev-list { margin: 0; padding-left: 16px; font-size: 0.82rem; color: #374151; }
  </style>
</head>
<body>
  <div class="container">
    <header class="topbar">
      <p class="topbar-title">Admin: <?php echo mw_escape($adminUsername); ?></p>
      <div class="topbar-actions">
        <a href="events.php" class="link-btn">Events</a>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="btn-logout">Log Out</button>
        </form>
      </div>
    </header>

    <main class="card">
      <h1>Pending Global Deletion Requests</h1>
      <p class="subtitle">Photos with a pending deletion request are hidden globally from all event slideshows. Approving deletes the private photo file when reference checks allow it while preserving consent, moderation, and action-log history; rejecting preserves existing consent and moderation states.</p>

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

      <?php if (empty($pendingRows)): ?>
        <p class="subtitle">No pending deletion requests.</p>
      <?php else: ?>
        <table>
          <thead>
            <tr>
              <th>Preview</th>
              <th>Photo &amp; Visitor</th>
              <th>Event Associations</th>
              <th>Requested (UTC)</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pendingRows as $row): ?>
              <?php $pid = (int) $row['id']; ?>
              <tr>
                <td><img src="media.php?photo_id=<?php echo $pid; ?>" alt="Photo #<?php echo $pid; ?>" class="thumb"></td>
                <td>
                  <div><strong>Photo #<?php echo $pid; ?></strong></div>
                  <div>Visitor: <strong><?php echo mw_escape((string) $row['visitor_display_name']); ?></strong> (<code>@<?php echo mw_escape((string) $row['visitor_username']); ?></code>)</div>
                  <div><?php echo mw_escape((string) $row['mime_type']); ?> &middot; <?php echo mw_escape((string) round(((int) $row['file_size_bytes']) / 1024, 1)); ?> KB</div>
                </td>
                <td>
                  <?php if (!empty($eventsByPhoto[$pid])): ?>
                    <ul class="ev-list">
                      <?php foreach ($eventsByPhoto[$pid] as $ev): ?>
                        <li>
                          Event #<?php echo (int) $ev['event_id']; ?> (<?php echo mw_escape((string) $ev['event_title']); ?>):
                          consent=<?php echo mw_escape((string) $ev['consent_status']); ?>,
                          moderation=<?php echo mw_escape((string) $ev['moderation_status']); ?>
                        </li>
                      <?php endforeach; ?>
                    </ul>
                  <?php else: ?>
                    <span>None</span>
                  <?php endif; ?>
                </td>
                <td><?php echo mw_escape(mw_format_utc_display(isset($row['deletion_requested_at']) ? (string) $row['deletion_requested_at'] : null)); ?></td>
                <td>
                  <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <form
                      method="post"
                      action="deletion_requests.php"
                      onsubmit="return confirm('Approve permanent deletion of Photo #<?php echo $pid; ?>?\n\nThe physical image file will be removed when safe and the photo will remain globally hidden.');"
                    >
                      <?php echo mw_csrf_input(); ?>
                      <input type="hidden" name="photo_id" value="<?php echo $pid; ?>">
                      <input type="hidden" name="decision" value="approve">
                      <button type="submit" class="sm-btn-danger">Approve</button>
                    </form>
                    <form method="post" action="deletion_requests.php">
                      <?php echo mw_csrf_input(); ?>
                      <input type="hidden" name="photo_id" value="<?php echo $pid; ?>">
                      <input type="hidden" name="decision" value="reject">
                      <button type="submit" class="sm-btn-secondary">Reject</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </main>

    <?php if (!empty($deletedRows)): ?>
      <section class="card">
        <h2>Recently Approved Global Deletions</h2>
        <table>
          <thead>
            <tr>
              <th>Photo ID</th>
              <th>Visitor</th>
              <th>Requested (UTC)</th>
              <th>Deleted (UTC)</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($deletedRows as $dr): ?>
              <tr>
                <td>#<?php echo (int) $dr['id']; ?></td>
                <td><?php echo mw_escape((string) $dr['visitor_display_name']); ?> (<code>@<?php echo mw_escape((string) $dr['visitor_username']); ?></code>)</td>
                <td><?php echo mw_escape(mw_format_utc_display(isset($dr['deletion_requested_at']) ? (string) $dr['deletion_requested_at'] : null)); ?></td>
                <td><?php echo mw_escape(mw_format_utc_display(isset($dr['deleted_at']) ? (string) $dr['deleted_at'] : null)); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </section>
    <?php endif; ?>
  </div>
</body>
</html>
