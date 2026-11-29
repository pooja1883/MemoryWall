<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/qr_svg.php';
require_once __DIR__ . '/../includes/admin_qr_panel.php';

$adminId = mw_require_admin('login.php');
$adminUsername = isset($_SESSION['mw_admin_username']) && is_string($_SESSION['mw_admin_username'])
    ? $_SESSION['mw_admin_username']
    : 'Admin';

const MW_DEFAULT_SLIDE_DURATION_SECONDS = 10;

$errors = [];
$titleInput = '';
$statusInput = 'active';
$startsAtInput = '';
$endsAtInput = '';
$createdEventFlash = null;

// Consume one-time flash result from PRG redirect (never persisted to DB or logs)
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_SESSION['mw_admin_created_event_flash']) && is_array($_SESSION['mw_admin_created_event_flash'])) {
    $createdEventFlash = $_SESSION['mw_admin_created_event_flash'];
    unset($_SESSION['mw_admin_created_event_flash']);
}

$qrRenderError = '';
$qrSvgHtml = null;
if (is_array($createdEventFlash) && !empty($createdEventFlash['visitor_qr_link']) && is_string($createdEventFlash['visitor_qr_link'])) {
    try {
        $qrSvgHtml = mw_render_qr_svg($createdEventFlash['visitor_qr_link']);
    } catch (Throwable $qrErr) {
        error_log('[MemoryWall Admin Event] QR SVG rendering failed after event commit.');
        $qrRenderError = 'Event was saved, but QR code image rendering failed. You can copy the visitor QR link below or retry QR rendering.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $titleInput = mw_trim_string($_POST['title'] ?? '');
        $statusInput = strtolower(mw_trim_string($_POST['status'] ?? 'active'));
        $startsAtInput = mw_trim_string($_POST['starts_at'] ?? '');
        $endsAtInput = mw_trim_string($_POST['ends_at'] ?? '');

        $titleLen = mw_str_length($titleInput);
        if ($titleLen < 2 || $titleLen > 150) {
            $errors[] = 'Event name must be between 2 and 150 characters.';
        }

        if (!mw_is_valid_event_status($statusInput)) {
            $errors[] = 'Please select a valid initial event status (draft, active, paused, or ended).';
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
            $rawQrToken = mw_generate_random_token();
            $qrTokenHash = mw_sha256_hex($rawQrToken);

            $rawSlideshowToken = mw_generate_random_token();
            $slideshowTokenHash = mw_sha256_hex($rawSlideshowToken);

            $committedEventId = null;
            $visitorQrLink = null;

            try {
                $visitorQrLink = mw_build_visitor_qr_url($rawQrToken);
                $qrTokenEncrypted = mw_encrypt_event_token($rawQrToken, $qrTokenHash);

                $pdo = mw_get_pdo();
                $pdo->beginTransaction();

                $insEventStmt = $pdo->prepare(
                    'INSERT INTO events (title, status, starts_at, ends_at, qr_token_hash, qr_token_encrypted, slideshow_token_hash)
                     VALUES (:title, :status, :starts_at, :ends_at, :qr_token_hash, :qr_token_encrypted, :slideshow_token_hash)'
                );
                $insEventStmt->execute([
                    ':title' => $titleInput,
                    ':status' => $statusInput,
                    ':starts_at' => is_string($parsedStartsAt) ? $parsedStartsAt : null,
                    ':ends_at' => is_string($parsedEndsAt) ? $parsedEndsAt : null,
                    ':qr_token_hash' => $qrTokenHash,
                    ':qr_token_encrypted' => $qrTokenEncrypted,
                    ':slideshow_token_hash' => $slideshowTokenHash,
                ]);

                $committedEventId = (int) $pdo->lastInsertId();

                $insSettingsStmt = $pdo->prepare(
                    'INSERT INTO slideshow_settings (event_id, slide_duration_seconds)
                     VALUES (:event_id, :slide_duration_seconds)'
                );
                $insSettingsStmt->execute([
                    ':event_id' => $committedEventId,
                    ':slide_duration_seconds' => MW_DEFAULT_SLIDE_DURATION_SECONDS,
                ]);

                $pdo->commit();
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[MemoryWall Admin Event] Transaction failed creating event.');
                $errors[] = 'Unable to create event right now. Please try again.';
                $committedEventId = null;
            }

            if ($committedEventId !== null && $visitorQrLink !== null) {
                // Transaction already committed; store transient PRG display payload and redirect
                $_SESSION['mw_admin_created_event_flash'] = [
                    'id' => $committedEventId,
                    'title' => $titleInput,
                    'status' => $statusInput,
                    'starts_at_display' => mw_format_utc_display(is_string($parsedStartsAt) ? $parsedStartsAt : null),
                    'ends_at_display' => mw_format_utc_display(is_string($parsedEndsAt) ? $parsedEndsAt : null),
                    'slide_duration_seconds' => MW_DEFAULT_SLIDE_DURATION_SECONDS,
                    'raw_qr_token' => $rawQrToken,
                    'raw_slideshow_token' => $rawSlideshowToken,
                    'visitor_qr_link' => $visitorQrLink,
                    'slideshow_link' => mw_build_slideshow_url($rawSlideshowToken),
                ];

                header('Location: create_event.php?created=1');
                exit;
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
  <title>Create Event — MemoryWall Admin</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 24px 16px;
    }
    .container { max-width: 680px; margin: 0 auto; }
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
      padding: 14px 16px;
      margin-bottom: 16px;
      font-size: 0.92rem;
    }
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
  </style>
</head>
<body>
  <div class="container">
    <header class="topbar">
      <p class="topbar-title">Admin: <?php echo mw_escape($adminUsername); ?></p>
      <div class="topbar-actions">
        <a href="events.php" class="link-btn">Manage Events</a>
        <a href="../index.php" class="link-btn">Home</a>
        <form method="post" action="logout.php">
          <?php echo mw_csrf_input(); ?>
          <button type="submit" class="btn-logout">Log Out</button>
        </form>
      </div>
    </header>

    <?php if (is_array($createdEventFlash)): ?>
      <?php
      echo mw_render_visitor_access_panel(
          $createdEventFlash,
          $qrSvgHtml,
          $qrRenderError,
          [
              'banner_heading' => 'Event Created',
              'show_schedule' => true,
              'show_slideshow_token' => true,
              'fallback_details_url' => 'edit_event.php?id=' . (int) ($createdEventFlash['id'] ?? 0),
          ]
      );
      ?>
    <?php endif; ?>

    <main class="card">
      <h1>Create Event</h1>
      <p class="subtitle">Create a new event with default slideshow settings (10 seconds) and generated access tokens. All date/time inputs are interpreted in <strong>UTC</strong>.</p>

      <?php if (!empty($errors)): ?>
        <div class="alert-error" role="alert">
          <ul>
            <?php foreach ($errors as $err): ?>
              <li><?php echo mw_escape($err); ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" action="create_event.php" novalidate>
        <?php echo mw_csrf_input(); ?>

        <div class="field">
          <label for="title">Event Name</label>
          <input type="text" id="title" name="title" value="<?php echo mw_escape($titleInput); ?>" required maxlength="150">
          <span class="hint">2–150 characters.</span>
        </div>

        <div class="field">
          <label for="status">Initial Event Status</label>
          <select id="status" name="status">
            <?php foreach (['draft', 'active', 'paused', 'ended'] as $st): ?>
              <option value="<?php echo mw_escape($st); ?>"<?php echo $statusInput === $st ? ' selected' : ''; ?>>
                <?php echo mw_escape(ucfirst($st)); ?>
              </option>
            <?php endforeach; ?>
          </select>
          <span class="hint">Only active events allow visitor QR entry and photo uploads.</span>
        </div>

        <div class="field">
          <label for="starts_at">Start Date/Time (Optional, UTC)</label>
          <input type="datetime-local" id="starts_at" name="starts_at" value="<?php echo mw_escape($startsAtInput); ?>">
          <span class="hint">Enter in UTC (YYYY-MM-DDTHH:MM).</span>
        </div>

        <div class="field">
          <label for="ends_at">End Date/Time (Optional, UTC)</label>
          <input type="datetime-local" id="ends_at" name="ends_at" value="<?php echo mw_escape($endsAtInput); ?>">
          <span class="hint">Enter in UTC (YYYY-MM-DDTHH:MM); must not be earlier than start date/time.</span>
        </div>

        <button type="submit" class="btn-primary">Create Event &amp; Generate QR Access</button>
      </form>
    </main>
  </div>
</body>
</html>
