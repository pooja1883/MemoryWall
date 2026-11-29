<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/qr_svg.php';
require_once __DIR__ . '/../includes/admin_qr_panel.php';

$adminId = mw_require_admin('login.php');
$adminUsername = isset($_SESSION['mw_admin_username']) && is_string($_SESSION['mw_admin_username'])
    ? $_SESSION['mw_admin_username']
    : 'Admin';

$eventId = mw_parse_positive_int($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['event_id'] ?? null) : ($_GET['id'] ?? null));
if ($eventId === null) {
    header('Location: events.php');
    exit;
}

$errors = [];
$notice = '';
if (!empty($_SESSION['mw_admin_edit_event_notice']) && is_string($_SESSION['mw_admin_edit_event_notice'])) {
    $notice = $_SESSION['mw_admin_edit_event_notice'];
    unset($_SESSION['mw_admin_edit_event_notice']);
}

$eventRow = null;
try {
    $pdo = mw_get_pdo();
    $selStmt = $pdo->prepare('SELECT id, title, status, starts_at, ends_at, qr_token_hash, qr_token_encrypted FROM events WHERE id = :id LIMIT 1');
    $selStmt->execute([':id' => $eventId]);
    $fetched = $selStmt->fetch();
    if (is_array($fetched)) {
        $eventRow = $fetched;
    }
} catch (Throwable $e) {
    error_log('[MemoryWall Admin Edit Event] Failed loading event.');
    $errors[] = 'Unable to load event details right now.';
}

if (!is_array($eventRow) && empty($errors)) {
    header('Location: events.php');
    exit;
}

$titleInput = is_array($eventRow) ? (string) $eventRow['title'] : '';
$statusInput = is_array($eventRow) ? (string) $eventRow['status'] : 'draft';
$startsAtInput = is_array($eventRow) ? mw_format_utc_for_datetime_local(isset($eventRow['starts_at']) ? (string) $eventRow['starts_at'] : null) : '';
$endsAtInput = is_array($eventRow) ? mw_format_utc_for_datetime_local(isset($eventRow['ends_at']) ? (string) $eventRow['ends_at'] : null) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_array($eventRow)) {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } elseif (($_POST['action'] ?? 'save_details') === 'regenerate_qr_token') {
        try {
            $rawQrToken = mw_generate_random_token();
            $qrTokenHash = mw_sha256_hex($rawQrToken);
            $qrTokenEncrypted = mw_encrypt_event_token($rawQrToken, $qrTokenHash);

            $pdo = mw_get_pdo();
            $pdo->beginTransaction();

            $lockEv = $pdo->prepare('SELECT id FROM events WHERE id = :id LIMIT 1 FOR UPDATE');
            $lockEv->execute([':id' => $eventId]);
            if ($lockEv->fetch() === false) {
                $pdo->rollBack();
                $errors[] = 'Event no longer exists.';
            } else {
                $updQr = $pdo->prepare(
                    'UPDATE events
                     SET qr_token_hash = :qr_token_hash,
                         qr_token_encrypted = :qr_token_encrypted
                     WHERE id = :id'
                );
                $updQr->execute([
                    ':qr_token_hash' => $qrTokenHash,
                    ':qr_token_encrypted' => $qrTokenEncrypted,
                    ':id' => $eventId,
                ]);
                $pdo->commit();

                $_SESSION['mw_admin_edit_event_notice'] = 'A new visitor link and QR code have been generated and saved. Any previous visitor link and QR code for this event are now invalid.';
                header('Location: edit_event.php?id=' . $eventId . '#visitor-qr');
                exit;
            }
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[MemoryWall Admin Edit Event] QR regeneration failed.');
            $errors[] = 'Unable to regenerate the visitor link and QR code right now.';
        }
    } else {
        $titleInput = mw_trim_string($_POST['title'] ?? '');
        $statusInput = strtolower(mw_trim_string($_POST['status'] ?? ''));
        $startsAtInput = mw_trim_string($_POST['starts_at'] ?? '');
        $endsAtInput = mw_trim_string($_POST['ends_at'] ?? '');

        $titleLen = mw_str_length($titleInput);
        if ($titleLen < 2 || $titleLen > 150) {
            $errors[] = 'Event name must be between 2 and 150 characters.';
        }

        if (!mw_is_valid_event_status($statusInput)) {
            $errors[] = 'Please select a valid status (draft, active, paused, or ended).';
        }

        $parsedStartsAt = mw_parse_strict_utc_datetime($startsAtInput);
        if ($parsedStartsAt === false) {
            $errors[] = 'Start date/time must be a valid UTC date and time (YYYY-MM-DDTHH:MM).';
        }

        $parsedEndsAt = mw_parse_strict_utc_datetime($endsAtInput);
        if ($parsedEndsAt === false) {
            $errors[] = 'End date/time must be a valid UTC date and time (YYYY-MM-DDTHH:MM).';
        }

        if (is_string($parsedStartsAt) && is_string($parsedEndsAt)) {
            $utc = new DateTimeZone('UTC');
            $dtStart = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $parsedStartsAt, $utc);
            $dtEnd = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $parsedEndsAt, $utc);
            if ($dtStart instanceof DateTimeImmutable && $dtEnd instanceof DateTimeImmutable && $dtEnd < $dtStart) {
                $errors[] = 'End date/time (UTC) cannot be earlier than start date/time (UTC).';
            }
        }

        if (empty($errors)) {
            try {
                $pdo = mw_get_pdo();
                $pdo->beginTransaction();

                $lockEv = $pdo->prepare('SELECT id FROM events WHERE id = :id LIMIT 1 FOR UPDATE');
                $lockEv->execute([':id' => $eventId]);
                if ($lockEv->fetch() === false) {
                    $pdo->rollBack();
                    $errors[] = 'Event no longer exists.';
                } else {
                    $updEv = $pdo->prepare(
                        'UPDATE events
                         SET title = :title,
                             status = :status,
                             starts_at = :starts_at,
                             ends_at = :ends_at
                         WHERE id = :id'
                    );
                    $updEv->execute([
                        ':title' => $titleInput,
                        ':status' => $statusInput,
                        ':starts_at' => is_string($parsedStartsAt) ? $parsedStartsAt : null,
                        ':ends_at' => is_string($parsedEndsAt) ? $parsedEndsAt : null,
                        ':id' => $eventId,
                    ]);
                    $pdo->commit();

                    $_SESSION['mw_admin_edit_event_notice'] = 'Event details updated.';
                    header('Location: edit_event.php?id=' . $eventId);
                    exit;
                }
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[MemoryWall Admin Edit Event] Update failed.');
                $errors[] = 'Unable to save event changes right now.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Edit Event — MemoryWall Admin</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 24px 16px;
    }
    .container { max-width: 640px; margin: 0 auto; }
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
    .alert-error ul { margin: 0; padding-left: 18px; }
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
    .sm-btn:hover { background: #1d4ed8; }
    .btn-secondary {
      padding: 9px 14px;
      background: #ffffff;
      color: #1f2937;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      font-size: 0.88rem;
      font-weight: 600;
      cursor: pointer;
    }
    .btn-secondary:hover { background: #f9fafb; border-color: #9ca3af; }
    .field { margin-bottom: 14px; }
    label { display: block; font-weight: 600; font-size: 0.9rem; margin-bottom: 6px; }
    .hint { display: block; font-size: 0.78rem; color: #6b7280; margin-top: 4px; }
    input[type="text"], input[type="datetime-local"], select {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      font-size: 0.95rem;
      background: #ffffff;
    }
    .btn-primary {
      width: 100%;
      padding: 11px 16px;
      background: #2563eb;
      color: #ffffff;
      border: none;
      border-radius: 7px;
      font-size: 0.95rem;
      font-weight: 600;
      cursor: pointer;
      margin-top: 6px;
    }
    .btn-primary:hover { background: #1d4ed8; }
  </style>
</head>
<body>
  <div class="container">
    <header class="topbar">
      <p class="topbar-title">Admin: <?php echo mw_escape($adminUsername); ?></p>
      <div class="topbar-actions">
        <a href="events.php" class="link-btn">Back to Events</a>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="btn-logout">Log Out</button>
        </form>
      </div>
    </header>

    <main class="card">
      <h1>Edit Event #<?php echo (int) $eventId; ?></h1>
      <p class="subtitle">Update event name, status, or optional UTC schedule.</p>

      <?php if ($notice !== ''): ?>
        <div class="alert-success" role="status"><?php echo mw_escape($notice); ?></div>
      <?php endif; ?>

      <?php if (!empty($errors)): ?>
        <div class="alert-error" role="alert">
          <ul>
            <?php foreach ($errors as $err): ?>
              <li><?php echo mw_escape($err); ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" action="edit_event.php?id=<?php echo (int) $eventId; ?>" novalidate>
        <?php echo mw_csrf_input(); ?>
        <input type="hidden" name="event_id" value="<?php echo (int) $eventId; ?>">

        <div class="field">
          <label for="title">Event Name</label>
          <input type="text" id="title" name="title" value="<?php echo mw_escape($titleInput); ?>" required maxlength="150">
        </div>

        <div class="field">
          <label for="status">Event Status</label>
          <select id="status" name="status">
            <?php foreach (['draft', 'active', 'paused', 'ended'] as $st): ?>
              <option value="<?php echo mw_escape($st); ?>"<?php echo $statusInput === $st ? ' selected' : ''; ?>>
                <?php echo mw_escape(ucfirst($st)); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="field">
          <label for="starts_at">Start Date/Time (Optional, UTC)</label>
          <input type="datetime-local" id="starts_at" name="starts_at" value="<?php echo mw_escape($startsAtInput); ?>">
        </div>

        <div class="field">
          <label for="ends_at">End Date/Time (Optional, UTC)</label>
          <input type="datetime-local" id="ends_at" name="ends_at" value="<?php echo mw_escape($endsAtInput); ?>">
        </div>

        <button type="submit" class="btn-primary">Save Event Changes</button>
      </form>
    </main>

    <?php if (is_array($eventRow)): ?>
      <?php
        $savedRawToken = null;
        $savedVisitorLink = null;
        $savedQrSvg = null;
        $savedQrError = '';
        $hasEncryptedToken = !empty($eventRow['qr_token_encrypted']) && is_string($eventRow['qr_token_encrypted']);

        if ($hasEncryptedToken) {
            try {
                $savedRawToken = mw_decrypt_event_token(
                    (string) $eventRow['qr_token_encrypted'],
                    (string) $eventRow['qr_token_hash']
                );
                $savedVisitorLink = mw_build_visitor_qr_url($savedRawToken);
                try {
                    $savedQrSvg = mw_render_qr_svg($savedVisitorLink);
                } catch (Throwable $qrErr) {
                    error_log('[MemoryWall Admin Edit Event] Saved QR SVG rendering failed.');
                    $savedQrError = 'Visitor link was loaded, but QR code image rendering failed.';
                }
            } catch (Throwable $decErr) {
                error_log('[MemoryWall Admin Edit Event] Failed decrypting saved event QR token.');
                $savedQrError = 'Saved visitor QR token could not be decrypted with the active key. Existing visitor links remain valid; only regenerate if you want to issue a new link and QR code.';
            }
        }
      ?>

      <?php if ($hasEncryptedToken && is_string($savedVisitorLink) && $savedVisitorLink !== ''): ?>
        <?php
        echo mw_render_visitor_access_panel(
            [
                'id' => (int) $eventRow['id'],
                'title' => (string) $eventRow['title'],
                'status' => (string) $eventRow['status'],
                'visitor_qr_link' => $savedVisitorLink,
                'raw_qr_token' => (string) $savedRawToken,
            ],
            $savedQrSvg,
            $savedQrError,
            [
                'show_banner' => false,
                'show_raw_qr_token' => false,
                'show_slideshow_token' => false,
            ]
        );
        ?>
      <?php else: ?>
        <section class="card" id="visitor-qr" aria-label="Visitor Access Link and QR Code">
          <h2 style="margin:0 0 8px;font-size:1.18rem;">Visitor Access Link &amp; QR Code</h2>
          <?php if ($savedQrError !== ''): ?>
            <div class="alert-warn" role="alert"><?php echo mw_escape($savedQrError); ?></div>
          <?php else: ?>
            <div class="alert-info" role="note">
              This event was created before persistent QR storage was enabled, so its original visitor link cannot be displayed here. <strong>Your existing QR code and visitor link continue to work.</strong> Only regenerate below if you want to replace the old link with a new persistent QR code.
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <section class="card" aria-label="Regenerate Visitor Link and QR">
        <h2 style="margin:0 0 6px;font-size:1.05rem;">Regenerate Visitor Link &amp; QR</h2>
        <p class="subtitle" style="margin-bottom:12px;">Use this only if you want to replace the current visitor link and QR code. Generating a new one will immediately invalidate the previous visitor link and QR code.</p>
        <form
          method="post"
          action="edit_event.php?id=<?php echo (int) $eventId; ?>"
          onsubmit="return confirm('Generate a new visitor access link and QR code for this event?\n\nThe previous visitor link and QR code will stop working immediately.');"
        >
          <?php echo mw_csrf_input(); ?>
          <input type="hidden" name="event_id" value="<?php echo (int) $eventId; ?>">
          <input type="hidden" name="action" value="regenerate_qr_token">
          <button type="submit" class="btn-secondary">Regenerate Visitor Link &amp; QR</button>
        </form>
      </section>
    <?php endif; ?>
  </div>
</body>
</html>
