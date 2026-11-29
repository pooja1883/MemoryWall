<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit;
}

$csrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
if (!mw_verify_csrf_token($csrfToken)) {
    http_response_code(403);
    echo 'Invalid security token. Please return to the page and try again.';
    exit;
}

mw_logout_admin_session();
header('Location: login.php');
exit;
