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
                $slideshowUrl = mw_build_slideshow_url($rawSlideshowToken);
                if (!isset($_SESSION['mw_admin_last_slideshow_links']) || !is_array($_SESSION['mw_admin_last_slideshow_links'])) {
                    $_SESSION['mw_admin_last_slideshow_links'] = [];
                }
                $_SESSION['mw_admin_last_slideshow_links'][$committedEventId] = $slideshowUrl;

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
                    'slideshow_link' => $slideshowUrl,
                ];

                header('Location: create_event.php?created=1');
                exit;
            }
        }
    }
}

$pendingDeletionCount = 0;
try {
    $pendingDeletionCount = (int) mw_get_pdo()->query("SELECT COUNT(*) FROM photos WHERE deletion_status = 'pending'")->fetchColumn();
} catch (Throwable $e) {
}

mw_render_html_head('Create Event — MemoryWall Admin', '../');
mw_render_admin_shell_start('events', $adminUsername, $pendingDeletionCount);
?>
  <div class="mw-page-header">
    <div>
      <h1 class="mw-page-title">Create Event</h1>
      <p class="mw-subtitle" style="margin-bottom:0;">Create a new event with default 10-second slideshow duration and encrypted visitor QR persistence. Dates are in <strong>UTC</strong>.</p>
    </div>
    <div class="mw-page-actions">
      <a href="events.php" class="mw-btn mw-btn-secondary">Back to Events</a>
    </div>
  </div>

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

  <section class="mw-card mw-admin-form-card">
    <h2 class="mw-section-title">Event Details</h2>
    <p class="mw-subtitle">Only <strong>Active</strong> events allow visitor QR entry and photo uploads.</p>

    <?php if (!empty($errors)): ?>
      <div class="mw-alert mw-alert-error" role="alert">
        <?php echo mw_svg_icon('alert'); ?>
        <div class="mw-alert-body">
          <ul style="margin:0;">
            <?php foreach ($errors as $err): ?>
              <li><?php echo mw_escape($err); ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
    <?php endif; ?>

    <form method="post" action="create_event.php" novalidate>
      <?php echo mw_csrf_input(); ?>

      <div class="mw-field">
        <label for="title" class="mw-label">Event Name</label>
        <input type="text" id="title" name="title" class="mw-input" value="<?php echo mw_escape($titleInput); ?>" required maxlength="150">
        <span class="mw-hint">2–150 characters.</span>
      </div>

      <div class="mw-field">
        <label for="status" class="mw-label">Initial Event Status</label>
        <select id="status" name="status" class="mw-select">
          <?php foreach (['draft', 'active', 'paused', 'ended'] as $st): ?>
            <option value="<?php echo mw_escape($st); ?>"<?php echo $statusInput === $st ? ' selected' : ''; ?>>
              <?php echo mw_escape(ucfirst($st)); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mw-form-grid-2">
        <div class="mw-field">
          <label for="starts_at" class="mw-label">Start Date/Time (Optional, UTC)</label>
          <input type="datetime-local" id="starts_at" name="starts_at" class="mw-input" value="<?php echo mw_escape($startsAtInput); ?>">
        </div>

        <div class="mw-field">
          <label for="ends_at" class="mw-label">End Date/Time (Optional, UTC)</label>
          <input type="datetime-local" id="ends_at" name="ends_at" class="mw-input" value="<?php echo mw_escape($endsAtInput); ?>">
        </div>
      </div>

      <button type="submit" class="mw-btn mw-btn-primary">Create Event &amp; Generate QR Access</button>
    </form>
  </section>
<?php
mw_render_admin_shell_end();
