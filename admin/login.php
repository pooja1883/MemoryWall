<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/ui_layout.php';

if (mw_is_admin_authenticated()) {
    header('Location: events.php');
    exit;
}

$errors = [];
$usernameInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errors[] = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $usernameInput = mw_trim_string($_POST['username'] ?? '');
        $password = is_string($_POST['password'] ?? null) ? (string) $_POST['password'] : '';

        if ($usernameInput === '' || $password === '') {
            $errors[] = 'Please enter both your administrator username and password.';
        } else {
            try {
                $pdo = mw_get_pdo();
                $stmt = $pdo->prepare(
                    'SELECT id, username, password_hash FROM admins WHERE username = :username LIMIT 1'
                );
                $stmt->execute([':username' => $usernameInput]);
                $adminRow = $stmt->fetch();

                if (!is_array($adminRow) || !password_verify($password, (string) $adminRow['password_hash'])) {
                    $errors[] = 'Invalid administrator username or password.';
                } else {
                    mw_login_admin_session((int) $adminRow['id'], (string) $adminRow['username']);
                    header('Location: events.php');
                    exit;
                }
            } catch (Throwable $e) {
                error_log('[MemoryWall Admin Login] Authentication error occurred.');
                $errors[] = 'Unable to sign in right now. Please try again.';
            }
        }
    }
}

mw_render_html_head('Administrator Login — MemoryWall', '../');
?>
<body class="mw-admin-login-page">
  <div class="mw-admin-login-wrap">
    <section class="mw-admin-login-intro">
      <div style="display:inline-flex;align-items:center;gap:10px;margin-bottom:18px;">
        <span class="mw-brand-dot" style="width:40px;height:40px;border-radius:12px;">
          <?php echo mw_svg_icon('camera'); ?>
        </span>
        <span style="font-family:var(--mw-font-heading);font-weight:700;font-size:1.35rem;">MemoryWall</span>
      </div>
      <h1 class="mw-page-title" style="font-size:2.1rem;margin-bottom:12px;">Event &amp; Slideshow Administration</h1>
      <p class="mw-subtitle" style="font-size:1rem;margin-bottom:20px;">Create events, manage visitor QR access and slideshow links, review shared photos, and handle deletion requests securely.</p>
      <div class="mw-card" style="padding:16px 18px;background:var(--mw-surface-alt);">
        <div style="font-size:0.88rem;color:var(--mw-muted);">
          Separate administrator authentication is enforced. Administrator accounts are provisioned via CLI (`bin/provision_admin.php`).
        </div>
      </div>
    </section>

    <main class="mw-card">
      <h2 class="mw-section-title" style="font-size:1.45rem;">Administrator Login</h2>
      <p class="mw-subtitle">Sign in with your administrator credentials.</p>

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

      <form method="post" action="login.php" novalidate>
        <?php echo mw_csrf_input(); ?>

        <div class="mw-field">
          <label for="username" class="mw-label">Admin Username</label>
          <input type="text" id="username" name="username" class="mw-input" value="<?php echo mw_escape($usernameInput); ?>" required autocomplete="username">
        </div>

        <div class="mw-field">
          <label for="password" class="mw-label">Password</label>
          <input type="password" id="password" name="password" class="mw-input" required autocomplete="current-password">
        </div>

        <button type="submit" class="mw-btn mw-btn-primary mw-btn-block">Log In as Admin</button>
      </form>

      <div style="margin-top:20px;padding-top:16px;border-top:1px solid var(--mw-border);display:flex;justify-content:space-between;font-size:0.88rem;">
        <a href="../index.php" style="font-weight:600;">Home</a>
        <a href="../visitor/login.php" style="font-weight:600;">Visitor Login</a>
      </div>
    </main>
  </div>
</body>
</html>
