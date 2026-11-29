<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/ui_layout.php';

$adminId = mw_require_admin('login.php');
$adminUsername = isset($_SESSION['mw_admin_username']) && is_string($_SESSION['mw_admin_username'])
    ? $_SESSION['mw_admin_username']
    : 'Admin';

$filterEventId = mw_parse_positive_int($_GET['event_id'] ?? null);
$logs = [];
$eventsList = [];
$pendingDeletionCount = 0;
$errorMsg = '';

try {
    $pdo = mw_get_pdo();
    $pendingDeletionCount = (int) $pdo->query("SELECT COUNT(*) FROM photos WHERE deletion_status = 'pending'")->fetchColumn();
    $eventsList = $pdo->query('SELECT id, title FROM events ORDER BY id DESC')->fetchAll() ?: [];

    $sql = 'SELECT pal.id, pal.actor_type, pal.action_type, pal.created_at,
                   epa.id AS association_id, epa.event_id, epa.photo_id,
                   e.title AS event_title,
                   v.display_name AS visitor_display_name, v.username AS visitor_username
            FROM photo_action_logs pal
            INNER JOIN event_photo_associations epa ON epa.id = pal.event_photo_association_id
            INNER JOIN events e ON e.id = epa.event_id
            INNER JOIN photos p ON p.id = epa.photo_id
            INNER JOIN visitors v ON v.id = p.visitor_id';
    $params = [];
    if ($filterEventId !== null) {
        $sql .= ' WHERE epa.event_id = :eid';
        $params[':eid'] = $filterEventId;
    }
    $sql .= ' ORDER BY pal.id DESC LIMIT 100';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $logs = $stmt->fetchAll() ?: [];
} catch (Throwable $e) {
    error_log('[MemoryWall Admin Action Log] Load failed.');
    $errorMsg = 'Unable to load action log entries right now.';
}

mw_render_html_head('Action Log — MemoryWall Admin', '../');
mw_render_admin_shell_start('logs', $adminUsername, $pendingDeletionCount, $filterEventId);
?>
  <div class="mw-page-header">
    <div>
      <h1 class="mw-page-title">Action Log</h1>
      <p class="mw-subtitle" style="margin-bottom:0;">Audit history from <code>photo_action_logs</code> across visitor consent, admin moderation, and deletion actions (UTC).</p>
    </div>
    <div class="mw-page-actions">
      <form method="get" action="action_log.php" style="display:flex;gap:8px;align-items:center;">
        <select name="event_id" class="mw-select mw-input-inline" aria-label="Filter action log by event" onchange="this.form.submit()">
          <option value="">All events</option>
          <?php foreach ($eventsList as $ev): ?>
            <option value="<?php echo (int) $ev['id']; ?>"<?php echo $filterEventId === (int) $ev['id'] ? ' selected' : ''; ?>>
              #<?php echo (int) $ev['id']; ?> — <?php echo mw_escape((string) $ev['title']); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </form>
    </div>
  </div>

  <?php if ($errorMsg !== ''): ?>
    <div class="mw-alert mw-alert-error" role="alert">
      <?php echo mw_svg_icon('alert'); ?>
      <div class="mw-alert-body"><?php echo mw_escape($errorMsg); ?></div>
    </div>
  <?php endif; ?>

  <section class="mw-card">
    <?php if (empty($logs)): ?>
      <p class="mw-subtitle" style="margin-bottom:0;">No action log records found for this selection.</p>
    <?php else: ?>
      <div class="mw-table-wrap">
        <table class="mw-table">
          <thead>
            <tr>
              <th>Timestamp (UTC)</th>
              <th>Actor</th>
              <th>Action</th>
              <th>Event</th>
              <th>Photo &amp; Visitor</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($logs as $lg): ?>
              <?php
                $actor = (string) $lg['actor_type'];
                $actorBadge = $actor === 'admin' ? 'mw-badge-coral' : ($actor === 'visitor' ? 'mw-badge-success' : 'mw-badge-neutral');
              ?>
              <tr>
                <td style="font-size:0.84rem;"><?php echo mw_escape(mw_format_utc_display((string) $lg['created_at'])); ?></td>
                <td><span class="mw-badge <?php echo $actorBadge; ?>"><?php echo mw_escape(ucfirst($actor)); ?></span></td>
                <td><code><?php echo mw_escape((string) $lg['action_type']); ?></code></td>
                <td>
                  <a href="event_photos.php?event_id=<?php echo (int) $lg['event_id']; ?>" style="font-weight:600;">
                    #<?php echo (int) $lg['event_id']; ?> — <?php echo mw_escape((string) $lg['event_title']); ?>
                  </a>
                </td>
                <td style="font-size:0.86rem;">
                  Photo #<?php echo (int) $lg['photo_id']; ?> (Assoc #<?php echo (int) $lg['association_id']; ?>)
                  &middot; <?php echo mw_escape((string) $lg['visitor_display_name']); ?>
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
