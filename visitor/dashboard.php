<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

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

$displayName = '';
$errorMessage = '';
$enteredEvent = null;
$qrInput = '';

/**
 * Extracts a raw QR token from either a plain token string or a URL/query string.
 */
function mw_extract_qr_token(string $rawInput): string
{
    $trimmed = trim($rawInput);
    if ($trimmed === '') {
        return '';
    }

    if (str_contains($trimmed, '://') || str_starts_with($trimmed, '/') || str_contains($trimmed, '?')) {
        $queryPart = parse_url($trimmed, PHP_URL_QUERY);
        if (is_string($queryPart) && $queryPart !== '') {
            parse_str($queryPart, $params);
            foreach (['qr_token', 'token', 'qr'] as $key) {
                if (!empty($params[$key]) && is_string($params[$key])) {
                    return trim($params[$key]);
                }
            }
        }
    }

    return $trimmed;
}

try {
    $pdo = mw_get_pdo();
    $visitorStmt = $pdo->prepare('SELECT display_name FROM visitors WHERE id = :id LIMIT 1');
    $visitorStmt->execute([':id' => $visitorId]);
    $visitorRow = $visitorStmt->fetch();

    if (!is_array($visitorRow)) {
        $_SESSION = [];
        header('Location: login.php');
        exit;
    }

    $displayName = (string) $visitorRow['display_name'];
    $_SESSION['mw_visitor_display_name'] = $displayName;
} catch (Throwable $e) {
    error_log('[MemoryWall Dashboard] Failed to load visitor profile.');
    $displayName = isset($_SESSION['mw_visitor_display_name']) && is_string($_SESSION['mw_visitor_display_name'])
        ? $_SESSION['mw_visitor_display_name']
        : 'Visitor';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!mw_verify_csrf_token($csrfToken)) {
        $errorMessage = 'Your session expired or the security token was invalid. Please try again.';
    } else {
        $qrInput = mw_trim_string($_POST['qr_input'] ?? '');
        $extractedToken = mw_extract_qr_token($qrInput);

        if ($extractedToken === '' || preg_match('/^[0-9a-fA-F]{64}$/', $extractedToken) !== 1) {
            $errorMessage = 'Please enter a valid event QR link or 64-character access token.';
        } else {
            try {
                $pdo = mw_get_pdo();
                $tokenHash = mw_sha256_hex(strtolower($extractedToken));

                $eventStmt = $pdo->prepare(
                    'SELECT id, title, status FROM events WHERE qr_token_hash = :qr_token_hash LIMIT 1'
                );
                $eventStmt->execute([':qr_token_hash' => $tokenHash]);
                $eventRow = $eventStmt->fetch();

                if (!is_array($eventRow)) {
                    $errorMessage = 'This event QR code or token is invalid or has been replaced.';
                } else {
                    $status = (string) $eventRow['status'];
                    if ($status === 'active') {
                        $enteredEvent = [
                            'id' => (int) $eventRow['id'],
                            'title' => (string) $eventRow['title'],
                            'status' => $status,
                        ];
                        $_SESSION['mw_active_qr_event_id'] = (int) $eventRow['id'];
                    } elseif ($status === 'draft') {
                        $errorMessage = 'This event is currently in draft mode and not open for visitor entry.';
                    } elseif ($status === 'paused') {
                        $errorMessage = 'This event is currently paused. Visitor entry and new submissions are temporarily unavailable.';
                    } else {
                        $errorMessage = 'This event has ended. Visitor entry and new submissions are closed.';
                    }
                }
            } catch (Throwable $e) {
                error_log('[MemoryWall QR] Event QR validation error occurred.');
                $errorMessage = 'Unable to validate the event QR code right now. Please try again.';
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
  <title>Visitor Dashboard — MemoryWall</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f4f6f9;
      color: #1f2937;
      padding: 24px 16px;
    }
    .container {
      max-width: 600px;
      margin: 0 auto;
    }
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
    .greeting {
      margin: 0;
      font-size: 1.15rem;
      font-weight: 700;
    }
    .card {
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      padding: 22px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
    }
    h2 {
      margin: 0 0 8px;
      font-size: 1.25rem;
    }
    .desc {
      margin: 0 0 18px;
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
    .alert-success {
      background: #f0fdf4;
      border: 1px solid #bbf7d0;
      color: #166534;
      border-radius: 8px;
      padding: 14px 16px;
      margin-bottom: 16px;
      font-size: 0.92rem;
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
    input[type="text"] {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      font-size: 0.95rem;
    }
    input[type="text"]:focus {
      outline: none;
      border-color: #2563eb;
    }
    .hint {
      display: block;
      font-size: 0.78rem;
      color: #6b7280;
      margin-top: 4px;
    }
    .btn-primary {
      padding: 10px 16px;
      background: #2563eb;
      color: #ffffff;
      border: none;
      border-radius: 7px;
      font-size: 0.95rem;
      font-weight: 600;
      cursor: pointer;
    }
    .btn-primary:hover {
      background: #1d4ed8;
    }
    .btn-logout {
      padding: 8px 14px;
      background: #ffffff;
      color: #374151;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      font-size: 0.88rem;
      font-weight: 600;
      cursor: pointer;
    }
    .btn-logout:hover {
      background: #f9fafb;
    }
  </style>
</head>
<body>
  <div class="container">
    <header class="topbar">
      <p class="greeting">Welcome, <?php echo mw_escape($displayName); ?></p>
      <form method="post" action="logout.php">
        <?php echo mw_csrf_input(); ?>
        <button type="submit" class="btn-logout">Log Out</button>
      </form>
    </header>

    <main class="card">
      <h2>Enter Event via QR Token or Link</h2>
      <p class="desc">Paste an event QR URL or enter the event QR access token to verify event entry.</p>

      <?php if ($errorMessage !== ''): ?>
        <div class="alert-error" role="alert">
          <?php echo mw_escape($errorMessage); ?>
        </div>
      <?php endif; ?>

      <?php if (is_array($enteredEvent)): ?>
        <div class="alert-success" role="status">
          <strong>Event Verified:</strong> <?php echo mw_escape($enteredEvent['title']); ?> (Status: <?php echo mw_escape($enteredEvent['status']); ?>). Event entry is active.
        </div>
      <?php endif; ?>

      <form method="post" action="dashboard.php" novalidate>
        <?php echo mw_csrf_input(); ?>

        <div class="field">
          <label for="qr_input">Event QR URL or Access Token</label>
          <input
            type="text"
            id="qr_input"
            name="qr_input"
            value="<?php echo mw_escape($qrInput); ?>"
            placeholder="Paste QR URL or enter 64-character QR token"
            required
          >
          <span class="hint">Accepts a full QR URL containing a token parameter or a direct 64-character hex token.</span>
        </div>

        <button type="submit" class="btn-primary">Verify Event Access</button>
      </form>
    </main>
  </div>
</body>
</html>
