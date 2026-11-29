<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ui_layout.php';

if (!empty($_SESSION['mw_visitor_authenticated']) && !empty($_SESSION['mw_visitor_id'])) {
    if (mw_parse_positive_int($_SESSION['mw_visitor_id']) !== null) {
        header('Location: dashboard.php');
        exit;
    }
    $_SESSION = [];
}

$errors = [];
$usernameInput = '';
$displayNameInput = '';

$pendingEventTitle = null;
if (!empty($_SESSION['mw_pending_qr_token']) && is_string($_SESSION['mw_pending_qr_token'])) {
    $pendingTok = trim($_SESSION['mw_pending_qr_token']);
    if (preg_match('/^[0-9a-fA-F]{64}$/', $pendingTok) === 1) {
        try {
            $pdo = mw_get_pdo();
            $evStmt = $pdo->prepare("SELECT title, status FROM events WHERE qr_token_hash = :qh LIMIT 1");
            $evStmt->execute([':qh' => mw_sha256_hex(strtolower($pendingTok))]);
            $evRow = $evStmt->fetch();
            if (is_array($evRow) && (string) $evRow['status'] === 'active') {
                $pendingEventTitle = (string) $evRow['title'];
            }
        } catch (Throwable $e) {
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $usernameInput = mw_trim_string($_POST['username'] ?? '');
        $displayNameInput = mw_trim_string($_POST['display_name'] ?? '');
        $password = is_string($_POST['password'] ?? null) ? (string) $_POST['password'] : '';
        $passwordConfirm = is_string($_POST['password_confirm'] ?? null) ? (string) $_POST['password_confirm'] : '';

        if (!mw_is_valid_username($usernameInput)) {
            $errors[] = 'Username must be 3–32 characters and use only letters, numbers, underscores, or hyphens.';
        }

        if (!mw_is_valid_display_name($displayNameInput)) {
            $errors[] = 'Display name must be 2–40 characters and use normal name characters (letters, spaces, apostrophes, hyphens, or periods).';
        }

        if (strlen($password) < 8 || strlen($password) > 128) {
            $errors[] = 'Password must be between 8 and 128 characters.';
        }

        if ($password !== $passwordConfirm) {
            $errors[] = 'Password and confirmation password do not match.';
        }

        if (empty($errors)) {
            try {
                $pdo = mw_get_pdo();

                $checkStmt = $pdo->prepare('SELECT id FROM visitors WHERE username = :username LIMIT 1');
                $checkStmt->execute([':username' => $usernameInput]);
                if ($checkStmt->fetch() !== false) {
                    $errors[] = 'That username is already taken. Please choose another username.';
                } else {
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    if ($passwordHash === false) {
                        error_log('[MemoryWall Auth] password_hash() failed during visitor registration.');
                        $errors[] = 'Unable to create your account right now. Please try again.';
                    } else {
                        $insertStmt = $pdo->prepare(
                            'INSERT INTO visitors (username, display_name, password_hash) VALUES (:username, :display_name, :password_hash)'
                        );
                        $insertStmt->execute([
                            ':username' => $usernameInput,
                            ':display_name' => $displayNameInput,
                            ':password_hash' => $passwordHash,
                        ]);

                        $newVisitorId = (int) $pdo->lastInsertId();
                        mw_regenerate_session();
                        mw_rotate_csrf_token();

                        $_SESSION['mw_visitor_authenticated'] = true;
                        $_SESSION['mw_visitor_id'] = $newVisitorId;
                        $_SESSION['mw_visitor_display_name'] = $displayNameInput;

                        header('Location: dashboard.php');
                        exit;
                    }
                }
            } catch (Throwable $e) {
                error_log('[MemoryWall Auth] Registration error occurred.');
                $errors[] = 'Unable to complete registration right now. Please try again.';
            }
        }
    }
}

mw_render_html_head('Create Visitor Account — MemoryWall', '../');
?>
<body class="mw-visitor-page">
  <div class="mw-visitor-shell">
    <header class="mw-brand-header">
      <a href="../index.php" class="mw-brand-mark">
        <span class="mw-brand-dot"><?php echo mw_svg_icon('camera', 'mw-icon-sm'); ?></span>
        <span>MemoryWall</span>
      </a>
      <a href="login.php" class="mw-btn mw-btn-secondary mw-btn-sm">Log In</a>
    </header>

    <div class="mw-visitor-split">
      <aside class="mw-split-aside<?php echo $pendingEventTitle === null ? ' mw-desktop-only' : ''; ?>">
        <?php if ($pendingEventTitle !== null): ?>
          <div class="mw-event-banner">
            <div class="mw-event-banner-kicker">Event QR Detected</div>
            <h2 class="mw-event-banner-title"><?php echo mw_escape($pendingEventTitle); ?></h2>
          </div>
        <?php endif; ?>

        <div class="mw-card mw-card-muted mw-hero-points" style="margin-top:0;gap:12px;">
          <div>
            <h2 class="mw-section-title" style="margin-bottom:4px;">Your Privacy Comes First</h2>
            <p class="mw-muted" style="margin:0;font-size:0.9rem;">Only your Display Name appears on event slideshows. Your login username stays private.</p>
          </div>
          <div style="display:flex;align-items:flex-start;gap:10px;font-size:0.88rem;">
            <?php echo mw_svg_icon('image', 'mw-icon-sm'); ?>
            <span>Photos you share are stored privately outside the public web folder and streamed strictly per event consent.</span>
          </div>
        </div>
      </aside>

      <main class="mw-card">
        <h1 class="mw-page-title">Create Visitor Account</h1>
        <p class="mw-subtitle">Register with a username and password to contribute photos to events.</p>

        <?php if (!empty($_SESSION['mw_pending_qr_token'])): ?>
          <div class="mw-alert mw-alert-info" role="status">
            <?php echo mw_svg_icon('qr'); ?>
            <div class="mw-alert-body">Create your visitor account to continue to your event link.</div>
          </div>
        <?php endif; ?>

        <?php if (!empty($errors)): ?>
          <div class="mw-alert mw-alert-error" role="alert">
            <?php echo mw_svg_icon('alert'); ?>
            <div class="mw-alert-body">
              <ul>
                <?php foreach ($errors as $err): ?>
                  <li><?php echo mw_escape($err); ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          </div>
        <?php endif; ?>

        <form method="post" action="register.php" novalidate>
          <?php echo mw_csrf_input(); ?>

          <div class="mw-field">
            <label for="username" class="mw-label">Username (Login ID)</label>
            <input
              type="text"
              id="username"
              name="username"
              class="mw-input"
              value="<?php echo mw_escape($usernameInput); ?>"
              required
              autocomplete="username"
            >
            <span class="mw-hint">Private login identifier (3–32 chars: letters, numbers, underscores, hyphens).</span>
          </div>

          <div class="mw-field">
            <label for="display_name" class="mw-label">Display Name</label>
            <input
              type="text"
              id="display_name"
              name="display_name"
              class="mw-input"
              value="<?php echo mw_escape($displayNameInput); ?>"
              required
              autocomplete="name"
            >
            <span class="mw-hint">Shown publicly on slideshows (2–40 characters).</span>
          </div>

          <div class="mw-field">
            <label for="password" class="mw-label">Password</label>
            <input
              type="password"
              id="password"
              name="password"
              class="mw-input"
              required
              autocomplete="new-password"
            >
            <span class="mw-hint">At least 8 characters.</span>
          </div>

          <div class="mw-field">
            <label for="password_confirm" class="mw-label">Confirm Password</label>
            <input
              type="password"
              id="password_confirm"
              name="password_confirm"
              class="mw-input"
              required
              autocomplete="new-password"
            >
          </div>

          <button type="submit" class="mw-btn mw-btn-primary mw-btn-block">Register</button>
        </form>

        <div class="mw-divider-top" style="text-align:center;font-size:0.9rem;color:var(--mw-muted);">
          Already have an account? <a href="login.php" style="font-weight:600;">Log in</a>
        </div>
      </main>
    </div>
  </div>
</body>
</html>
