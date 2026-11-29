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
$sessionExpired = isset($_GET['expired']) && (string) $_GET['expired'] === '1';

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
        $password = is_string($_POST['password'] ?? null) ? (string) $_POST['password'] : '';

        if ($usernameInput === '' || $password === '') {
            $errors[] = 'Please enter both your username and password.';
        } else {
            try {
                $pdo = mw_get_pdo();
                $stmt = $pdo->prepare(
                    'SELECT id, display_name, password_hash FROM visitors WHERE username = :username LIMIT 1'
                );
                $stmt->execute([':username' => $usernameInput]);
                $visitor = $stmt->fetch();

                if (!is_array($visitor) || !password_verify($password, (string) $visitor['password_hash'])) {
                    $errors[] = 'Invalid username or password.';
                } else {
                    mw_regenerate_session();
                    mw_rotate_csrf_token();

                    $_SESSION['mw_visitor_authenticated'] = true;
                    $_SESSION['mw_visitor_id'] = (int) $visitor['id'];
                    $_SESSION['mw_visitor_display_name'] = (string) $visitor['display_name'];

                    header('Location: dashboard.php');
                    exit;
                }
            } catch (Throwable $e) {
                error_log('[MemoryWall Auth] Login error occurred.');
                $errors[] = 'Unable to log in right now. Please try again.';
            }
        }
    }
}

mw_render_html_head('Visitor Login — MemoryWall', '../');
?>
<body class="mw-visitor-page">
  <div class="mw-visitor-shell">
    <header class="mw-brand-header">
      <a href="../index.php" class="mw-brand-mark">
        <span class="mw-brand-dot"><?php echo mw_svg_icon('camera', 'mw-icon-sm'); ?></span>
        <span>MemoryWall</span>
      </a>
      <a href="register.php" class="mw-btn mw-btn-secondary mw-btn-sm">Register</a>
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
            <h2 class="mw-section-title" style="margin-bottom:4px;">Event Photo Sharing</h2>
            <p class="mw-muted" style="margin:0;font-size:0.9rem;">Sign in to enter the active event via QR code, upload new photos, or manage consent on photos you already uploaded.</p>
          </div>
          <div style="display:flex;align-items:flex-start;gap:10px;font-size:0.88rem;">
            <?php echo mw_svg_icon('check', 'mw-icon-sm'); ?>
            <span>Your consent is always event-specific and can be withdrawn anytime from <strong>My photos</strong>.</span>
          </div>
        </div>
      </aside>

      <main class="mw-card">
        <h1 class="mw-page-title">Visitor Login</h1>
        <p class="mw-subtitle">Sign in with your username and password to enter an event and share photos.</p>

        <?php if ($sessionExpired): ?>
          <div class="mw-alert mw-alert-warning" role="status">
            <?php echo mw_svg_icon('warning'); ?>
            <div class="mw-alert-body">Your visitor session expired. Please sign in again to continue.</div>
          </div>
        <?php endif; ?>

        <?php if (!empty($_SESSION['mw_pending_qr_token'])): ?>
          <div class="mw-alert mw-alert-info" role="status">
            <?php echo mw_svg_icon('qr'); ?>
            <div class="mw-alert-body">Sign in or create an account to continue to your event link.</div>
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

        <form method="post" action="login.php" novalidate>
          <?php echo mw_csrf_input(); ?>

          <div class="mw-field">
            <label for="username" class="mw-label">Username</label>
            <input
              type="text"
              id="username"
              name="username"
              class="mw-input"
              value="<?php echo mw_escape($usernameInput); ?>"
              required
              autocomplete="username"
            >
          </div>

          <div class="mw-field">
            <label for="password" class="mw-label">Password</label>
            <input
              type="password"
              id="password"
              name="password"
              class="mw-input"
              required
              autocomplete="current-password"
            >
          </div>

          <button type="submit" class="mw-btn mw-btn-primary mw-btn-block">Log In</button>
        </form>

        <div class="mw-divider-top" style="text-align:center;font-size:0.9rem;color:var(--mw-muted);">
          New to MemoryWall? <a href="register.php" style="font-weight:600;">Create an account</a>
        </div>
      </main>
    </div>
  </div>
</body>
</html>
