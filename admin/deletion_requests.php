<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/photo_actions.php';
require_once __DIR__ . '/../includes/ui_layout.php';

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
        } elseif (count($deletedRows) < 25) {
            $deletedRows[] = $r;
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

mw_render_html_head('Deletion Requests — MemoryWall Admin', '../');
mw_render_admin_shell_start('deletions', $adminUsername, count($pendingRows));
?>
  <div class="mw-page-header">
    <div>
      <h1 class="mw-page-title">Deletion Requests</h1>
      <p class="mw-subtitle" style="margin-bottom:0;">Review visitor-submitted global deletion requests.</p>
    </div>
    <div class="mw-page-actions">
      <a href="events.php" class="mw-btn mw-btn-secondary">Back to Events</a>
    </div>
  </div>

  <div class="mw-alert mw-alert-warning" role="note">
    <?php echo mw_svg_icon('warning'); ?>
    <div class="mw-alert-body">
      <strong>Global Visibility Rule:</strong> Any photo with a pending deletion request is <strong>hidden globally from all event slideshows while pending</strong>. Approving removes the private photo file when reference checks allow it while preserving consent, moderation, and action-log history; rejecting preserves existing per-event consent and moderation states.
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

  <section class="mw-card">
    <h2 class="mw-section-title">Pending Requests (<?php echo count($pendingRows); ?>)</h2>
    <?php if (empty($pendingRows)): ?>
      <p class="mw-subtitle" style="margin-bottom:0;">No pending deletion requests.</p>
    <?php else: ?>
      <div class="mw-table-wrap">
        <table class="mw-table">
          <thead>
            <tr>
              <th>Preview</th>
              <th>Photo &amp; Visitor</th>
              <th>Affected Events</th>
              <th>Requested (UTC)</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pendingRows as $row): ?>
              <?php $pid = (int) $row['id']; ?>
              <tr id="photo-<?php echo $pid; ?>">
                <td><img src="media.php?photo_id=<?php echo $pid; ?>" alt="Photo #<?php echo $pid; ?>" class="mw-thumb"></td>
                <td>
                  <div style="font-weight:700;">Photo #<?php echo $pid; ?></div>
                  <div><?php echo mw_escape((string) $row['visitor_display_name']); ?> (<code>@<?php echo mw_escape((string) $row['visitor_username']); ?></code>)</div>
                  <div class="mw-muted" style="font-size:0.8rem;"><?php echo mw_escape((string) $row['mime_type']); ?> &middot; <?php echo mw_escape((string) round(((int) $row['file_size_bytes']) / 1024, 1)); ?> KB</div>
                </td>
                <td>
                  <?php if (!empty($eventsByPhoto[$pid])): ?>
                    <ul style="margin:0;padding-left:16px;font-size:0.84rem;">
                      <?php foreach ($eventsByPhoto[$pid] as $ev): ?>
                        <li>
                          Event #<?php echo (int) $ev['event_id']; ?> (<?php echo mw_escape((string) $ev['event_title']); ?>):
                          consent=<?php echo mw_escape((string) $ev['consent_status']); ?>,
                          moderation=<?php echo mw_escape((string) $ev['moderation_status']); ?>
                        </li>
                      <?php endforeach; ?>
                    </ul>
                  <?php else: ?>
                    <span class="mw-muted">None</span>
                  <?php endif; ?>
                </td>
                <td style="font-size:0.84rem;"><?php echo mw_escape(mw_format_utc_display(isset($row['deletion_requested_at']) ? (string) $row['deletion_requested_at'] : null)); ?></td>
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
                      <button type="submit" class="mw-btn mw-btn-danger mw-btn-sm">Approve</button>
                    </form>
                    <form method="post" action="deletion_requests.php">
                      <?php echo mw_csrf_input(); ?>
                      <input type="hidden" name="photo_id" value="<?php echo $pid; ?>">
                      <input type="hidden" name="decision" value="reject">
                      <button type="submit" class="mw-btn mw-btn-secondary mw-btn-sm">Reject</button>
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

  <?php if (!empty($deletedRows)): ?>
    <section class="mw-card">
      <h2 class="mw-section-title">Recently Approved Global Deletions</h2>
      <div class="mw-table-wrap">
        <table class="mw-table">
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
      </div>
    </section>
  <?php endif; ?>
<?php
mw_render_admin_shell_end();
