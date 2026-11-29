<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (!empty($_SESSION['mw_visitor_authenticated']) && !empty($_SESSION['mw_visitor_id'])) {
    $visitorId = mw_parse_positive_int($_SESSION['mw_visitor_id']);
    if ($visitorId !== null) {
        header('Location: visitor/dashboard.php');
        exit;
    }
    $_SESSION = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>MemoryWall — Event Photo Sharing &amp; Live Slideshow</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 40px 16px;
    }
    .card {
      max-width: 480px;
      margin: 0 auto;
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      padding: 28px 24px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
      text-align: center;
    }
    h1 {
      margin: 0 0 8px;
      font-size: 1.6rem;
    }
    .subtitle {
      margin: 0 0 24px;
      color: #4b5563;
      font-size: 0.95rem;
      line-height: 1.5;
    }
    .actions {
      display: flex;
      flex-direction: column;
      gap: 12px;
    }
    .btn-primary {
      display: block;
      width: 100%;
      padding: 11px 16px;
      background: #2563eb;
      color: #ffffff;
      border-radius: 7px;
      text-decoration: none;
      font-size: 0.95rem;
      font-weight: 600;
    }
    .btn-primary:hover {
      background: #1d4ed8;
    }
    .btn-secondary {
      display: block;
      width: 100%;
      padding: 11px 16px;
      background: #ffffff;
      color: #2563eb;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      text-decoration: none;
      font-size: 0.95rem;
      font-weight: 600;
    }
    .btn-secondary:hover {
      background: #f9fafb;
    }
  </style>
</head>
<body>
  <main class="card">
    <h1>MemoryWall</h1>
    <p class="subtitle">Sign in or create a visitor account to enter an active event via QR link or token and contribute photos to the live slideshow.</p>
    <div class="actions">
      <a href="visitor/login.php" class="btn-primary">Visitor Login</a>
      <a href="visitor/register.php" class="btn-secondary">Create Visitor Account</a>
      <a href="admin/login.php" class="btn-secondary">Administrator Login</a>
    </div>
  </main>
</body>
</html>
