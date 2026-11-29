<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/photo_actions.php';

if (empty($_SESSION['mw_visitor_authenticated']) || empty($_SESSION['mw_visitor_id'])) {
    header('Location: login.php');
    exit;
}

$visitorId = mw_parse_positive_int($_SESSION['mw_visitor_id']);
if ($visitorId === null) {
    $_SESSION = [];
    header('Location: login.php');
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $action = mw_trim_string($_POST['action'] ?? '');
        try {
            $pdo = mw_get_pdo();
            if ($action === 'withdraw_consent' || $action === 'grant_consent') {
                $assocId = mw_parse_positive_int($_POST['association_id'] ?? null);
                if ($assocId === null) {
                    $errors[] = 'Invalid photo association.';
                } else {
                    $res = mw_visitor_set_consent($pdo, $visitorId, $assocId, $action === 'grant_consent');
                    if ($res['ok']) {
                        $_SESSION['mw_visitor_photos_notice'] = $res['message'];
                        header('Location: my_photos.php');
                        exit;
                    }
                    $errors[] = $res['message'];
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
                            header('Location: my_photos.php');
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
                        header('Location: my_photos.php');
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

try {
    $pdo = mw_get_pdo();
    $vStmt = $pdo->prepare('SELECT display_name FROM visitors WHERE id = :id LIMIT 1');
    $vStmt->execute([':id' => $visitorId]);
    $vRow = $vStmt->fetch();
    if (!is_array($vRow)) {
        $_SESSION = [];
        header('Location: login.php');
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
                    $authorizedActiveEvents[] = ['id' => $eid, 'title' => (string) $er['title']];
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log('[MemoryWall Visitor My Photos] Load error.');
    $errors[] = 'Unable to load your photos right now.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>My Photos &amp; Consent — MemoryWall</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 24px 16px;
    }
    .container { max-width: 900px; margin: 0 auto; }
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
    .alert-success {
      background: #f0fdf4;
      border: 1px solid #bbf7d0;
      color: #166534;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.9rem;
    }
    .photo-item {
      display: grid;
      grid-template-columns: 140px 1fr;
      gap: 16px;
      padding: 16px;
      border: 1px solid #e5e7eb;
      border-radius: 8px;
      margin-bottom: 14px;
      background: #fafafa;
    }
    @media (max-width: 640px) {
      .photo-item { grid-template-columns: 1fr; }
    }
    .thumb {
      width: 140px;
      height: 105px;
      object-fit: cover;
      border-radius: 6px;
      border: 1px solid #d1d5db;
      background: #ffffff;
    }
    .thumb-placeholder {
      width: 140px;
      height: 105px;
      border-radius: 6px;
      border: 1px dashed #d1d5db;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 0.8rem;
      color: #6b7280;
      text-align: center;
    }
    .assoc-row {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      padding: 8px 10px;
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 6px;
      margin-top: 8px;
      font-size: 0.85rem;
    }
    .sm-btn {
      padding: 6px 10px;
      background: #2563eb;
      color: #ffffff;
      border: 1px solid #2563eb;
      border-radius: 6px;
      font-size: 0.82rem;
      font-weight: 600;
      cursor: pointer;
    }
    .sm-btn-secondary {
      padding: 6px 10px;
      background: #ffffff;
      color: #1f2937;
      border: 1px solid #d1d5db;
      border-radius: 6px;
      font-size: 0.82rem;
      font-weight: 600;
      cursor: pointer;
    }
    .sm-btn-danger {
      padding: 6px 10px;
      background: #dc2626;
      color: #ffffff;
      border: 1px solid #dc2626;
      border-radius: 6px;
      font-size: 0.82rem;
      font-weight: 600;
      cursor: pointer;
    }
    select {
      padding: 6px 8px;
      border: 1px solid #d1d5db;
      border-radius: 6px;
      font-size: 0.84rem;
    }
  </style>
</head>
<body>
  <div class="container">
    <header class="topbar">
      <p class="topbar-title">Visitor: <?php echo mw_escape($displayName); ?></p>
      <div class="topbar-actions">
        <a href="dashboard.php" class="link-btn">Dashboard</a>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="btn-logout">Log Out</button>
        </form>
      </div>
    </header>

    <main class="card">
      <h1>My Photos, Event Consent &amp; Deletion Requests</h1>
      <p class="subtitle">Manage per-event slideshow consent, reuse your existing photos in another active event you have entered with fresh consent, or submit a global deletion request.</p>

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

      <?php if (empty($photosList)): ?>
        <p class="subtitle">You have not uploaded any photos yet. Enter an active event from your dashboard to upload photos.</p>
      <?php else: ?>
        <?php foreach ($photosList as $p): ?>
          <?php
            $pid = (int) $p['id'];
            $delStatus = (string) $p['deletion_status'];
            $assocs = $assocsByPhoto[$pid] ?? [];
          ?>
          <article class="photo-item">
            <div>
              <?php if ($delStatus === 'deleted'): ?>
                <div class="thumb-placeholder">Deleted</div>
              <?php else: ?>
                <img src="media.php?photo_id=<?php echo $pid; ?>" alt="Uploaded photo #<?php echo $pid; ?>" class="thumb">
              <?php endif; ?>
            </div>
            <div>
              <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;align-items:center;">
                <div>
                  <strong>Photo #<?php echo $pid; ?></strong>
                  &middot; <?php echo mw_escape((string) $p['mime_type']); ?>
                  &middot; <?php echo mw_escape((string) round(((int) $p['file_size_bytes']) / 1024, 1)); ?> KB
                  &middot; Status: <strong><?php echo mw_escape($delStatus); ?></strong>
                </div>
                <?php if ($delStatus === 'none'): ?>
                  <form
                    method="post"
                    action="my_photos.php"
                    onsubmit="return confirm('Request global deletion for Photo #<?php echo $pid; ?>?\n\nThis will immediately hide the photo from all event slideshows while an administrator reviews your request.');"
                  >
                    <?php echo mw_csrf_input(); ?>
                    <input type="hidden" name="action" value="request_deletion">
                    <input type="hidden" name="photo_id" value="<?php echo $pid; ?>">
                    <button type="submit" class="sm-btn-danger">Request Deletion</button>
                  </form>
                <?php elseif ($delStatus === 'pending'): ?>
                  <span style="font-size:0.82rem;color:#92400e;font-weight:600;">Deletion Pending (Hidden Globally)</span>
                <?php else: ?>
                  <span style="font-size:0.82rem;color:#991b1b;font-weight:600;">Globally Deleted</span>
                <?php endif; ?>
              </div>

              <?php foreach ($assocs as $ar): ?>
                <?php
                  $aid = (int) $ar['association_id'];
                  $cSt = (string) $ar['consent_status'];
                  $mSt = (string) $ar['moderation_status'];
                  $eSt = (string) $ar['event_status'];
                ?>
                <div class="assoc-row">
                  <div>
                    <strong><?php echo mw_escape((string) $ar['event_title']); ?></strong>
                    (Event #<?php echo (int) $ar['event_id']; ?>, <?php echo mw_escape($eSt); ?>)
                    &mdash; Consent: <strong><?php echo mw_escape($cSt); ?></strong>,
                    Moderation: <strong><?php echo mw_escape($mSt); ?></strong>
                  </div>
                  <?php if ($delStatus !== 'deleted'): ?>
                    <div>
                      <?php if ($cSt === 'granted'): ?>
                        <form method="post" action="my_photos.php">
                          <?php echo mw_csrf_input(); ?>
                          <input type="hidden" name="action" value="withdraw_consent">
                          <input type="hidden" name="association_id" value="<?php echo $aid; ?>">
                          <button type="submit" class="sm-btn-secondary">Withdraw Consent</button>
                        </form>
                      <?php elseif ($eSt === 'active'): ?>
                        <form method="post" action="my_photos.php">
                          <?php echo mw_csrf_input(); ?>
                          <input type="hidden" name="action" value="grant_consent">
                          <input type="hidden" name="association_id" value="<?php echo $aid; ?>">
                          <button type="submit" class="sm-btn">Grant Consent</button>
                        </form>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>

              <?php if ($delStatus === 'none' && !empty($authorizedActiveEvents)): ?>
                <form method="post" action="my_photos.php" style="margin-top:10px;padding:10px;background:#ffffff;border:1px solid #e5e7eb;border-radius:6px;font-size:0.84rem;">
                  <?php echo mw_csrf_input(); ?>
                  <input type="hidden" name="action" value="reuse_photo">
                  <input type="hidden" name="photo_id" value="<?php echo $pid; ?>">
                  <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
                    <label for="reuse-ev-<?php echo $pid; ?>"><strong>Reuse in event:</strong></label>
                    <select id="reuse-ev-<?php echo $pid; ?>" name="target_event_id" required>
                      <?php foreach ($authorizedActiveEvents as $aev): ?>
                        <option value="<?php echo (int) $aev['id']; ?>"><?php echo mw_escape((string) $aev['title']); ?> (#<?php echo (int) $aev['id']; ?>)</option>
                      <?php endforeach; ?>
                    </select>
                    <label style="display:inline-flex;align-items:center;gap:6px;">
                      <input type="checkbox" name="fresh_consent" value="1" required>
                      I consent for this photo to appear in the selected event's slideshow.
                    </label>
                    <button type="submit" class="sm-btn">Reuse with Fresh Consent</button>
                  </div>
                </form>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>
    </main>
  </div>
</body>
</html>
