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
$displayNameInput = '';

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
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Visitor Registration — MemoryWall</title>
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
      max-width: 440px;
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
    .hint {
      display: block;
      font-size: 0.78rem;
      color: #6b7280;
      margin-top: 4px;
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
    <h1>Create Visitor Account</h1>
    <p class="subtitle">Register to contribute photos to events on MemoryWall.</p>

    <?php if (!empty($_SESSION['mw_pending_qr_token'])): ?>
      <div style="background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;border-radius:8px;padding:10px 12px;margin-bottom:16px;font-size:0.88rem;">
        Create your visitor account to continue to your event link.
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

    <form method="post" action="register.php" novalidate>
      <?php echo mw_csrf_input(); ?>

      <div class="field">
        <label for="username">Username (Login ID)</label>
        <input
          type="text"
          id="username"
          name="username"
          value="<?php echo mw_escape($usernameInput); ?>"
          required
          autocomplete="username"
        >
        <span class="hint">Private login identifier (3–32 characters: letters, numbers, underscores, hyphens).</span>
      </div>

      <div class="field">
        <label for="display_name">Display Name</label>
        <input
          type="text"
          id="display_name"
          name="display_name"
          value="<?php echo mw_escape($displayNameInput); ?>"
          required
          autocomplete="name"
        >
        <span class="hint">Shown publicly on slideshows (2–40 characters).</span>
      </div>

      <div class="field">
        <label for="password">Password</label>
        <input
          type="password"
          id="password"
          name="password"
          required
          autocomplete="new-password"
        >
        <span class="hint">At least 8 characters.</span>
      </div>

      <div class="field">
        <label for="password_confirm">Confirm Password</label>
        <input
          type="password"
          id="password_confirm"
          name="password_confirm"
          required
          autocomplete="new-password"
        >
      </div>

      <button type="submit" class="btn-primary">Register</button>
    </form>

    <div class="footer-links">
      Already have an account? <a href="login.php">Log in</a>
      &middot; <a href="../index.php">Home</a>
    </div>
  </main>
</body>
</html>
