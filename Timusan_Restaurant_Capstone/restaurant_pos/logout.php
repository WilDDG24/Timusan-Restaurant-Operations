<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  header('Location: ' . (!empty($_SESSION['user']) ? 'dashboard.php' : 'login.php'));
  exit;
}

verify_csrf_or_fail();
if (!empty($_SESSION['user']['id'])) {
  log_audit($pdo, 'user_logout', 'Signed out', (int)$_SESSION['user']['id']);
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
  $params = session_get_cookie_params();
  setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();
header('Location: login.php');
exit;
