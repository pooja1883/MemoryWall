<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

if (!empty($_SESSION['mw_visitor_authenticated']) && !empty($_SESSION['mw_visitor_id'])) {
    if (mw_parse_positive_int($_SESSION['mw_visitor_id']) !== null) {
        header('Location: dashboard.php');
        exit;
    }
    $_SESSION = [];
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Visitor Login — MemoryWall</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 24px 16px;
    }
    .card {
      max-width: 420px;
      margin: 0 auto;
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      padding: 24px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
    }
    h1 {
      margin: 0 0 6px;
      font-size: 1.45rem;
    }
    .subtitle {
      margin: 0 0 20px;
      color: #4b5563;
      font-size: 0.92rem;
    }
    .alert-error {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 16px;
      font-size: 0.9rem;
    }
    .alert-error ul {
      margin: 0;
      padding-left: 18px;
    }
    .field {
      margin-bottom: 14px;
    }
    label {
      display: block;
      font-weight: 600;
      font-size: 0.9rem;
      margin-bottom: 6px;
    }
    input[type="text"],
    input[type="password"] {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      font-size: 0.95rem;
    }
    input[type="text"]:focus,
    input[type="password"]:focus {
      outline: none;
      border-color: #2563eb;
    }
    .btn-primary {
      width: 100%;
      padding: 11px 14px;
      background: #2563eb;
      color: #ffffff;
      border: none;
      border-radius: 7px;
      font-size: 0.95rem;
      font-weight: 600;
      cursor: pointer;
      margin-top: 6px;
    }
    .btn-primary:hover {
      background: #1d4ed8;
    }
    .footer-links {
      margin-top: 18px;
      text-align: center;
      font-size: 0.88rem;
      color: #4b5563;
    }
    .footer-links a {
      color: #2563eb;
      text-decoration: none;
      font-weight: 600;
    }
    .footer-links a:hover {
      text-decoration: underline;
    }
  </style>
</head>
<body>
  <main class="card">
    <h1>Visitor Login</h1>
    <p class="subtitle">Sign in with your username and password.</p>

    <?php if (!empty($_SESSION['mw_pending_qr_token'])): ?>
      <div style="background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;border-radius:8px;padding:10px 12px;margin-bottom:16px;font-size:0.88rem;">
        Sign in or create an account to continue to your event link.
      </div>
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

    <form method="post" action="login.php" novalidate>
      <?php echo mw_csrf_input(); ?>

      <div class="field">
        <label for="username">Username</label>
        <input
          type="text"
          id="username"
          name="username"
          value="<?php echo mw_escape($usernameInput); ?>"
          required
          autocomplete="username"
        >
      </div>

      <div class="field">
        <label for="password">Password</label>
        <input
          type="password"
          id="password"
          name="password"
          required
          autocomplete="current-password"
        >
      </div>

      <button type="submit" class="btn-primary">Log In</button>
    </form>

    <div class="footer-links">
      New to MemoryWall? <a href="register.php">Create an account</a>
      &middot; <a href="../index.php">Home</a>
    </div>
  </main>
</body>
</html>
