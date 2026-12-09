<?php
if (session_status() === PHP_SESSION_NONE) {
  global $pdo;
  if ((getenv('VERCEL') || getenv('DB_SESSIONS') === '1') && isset($pdo) && $pdo instanceof PDO) {
    require_once __DIR__ . '/db_session.php';
    session_set_save_handler(new DbSessionHandler($pdo), true);
  }
  session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
  ]);
  session_start();
}

function h($value): string
{
  return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function csrf_token(): string
{
  if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
  }
  return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
  return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

function csrf_is_valid(): bool
{
  $submitted = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
  if (!is_string($submitted) || $submitted === '') {
    return false;
  }
  return hash_equals(csrf_token(), $submitted);
}

function verify_csrf_or_fail(bool $json = false): void
{
  if (csrf_is_valid()) {
    return;
  }
  http_response_code(403);
  if ($json) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Invalid or expired security token. Refresh the page and try again.']);
    exit;
  }
  exit('Invalid or expired security token. Go back, refresh the page, and try again.');
}

function log_audit(PDO $pdo, string $action, string $details = '', ?int $userId = null): void
{
  $actorId = $userId ?? (isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null);
  $stmt = $pdo->prepare('INSERT INTO audit_logs (user_id, action, details) VALUES (?, ?, ?)');
  $stmt->execute([$actorId, substr($action, 0, 100), $details !== '' ? $details : null]);
}

function require_login(): void
{
  if (empty($_SESSION['user']['id'])) {
    header('Location: login.php');
    exit;
  }

  global $pdo;
  if (isset($pdo) && $pdo instanceof PDO) {
    static $verifiedInRequest = false;
    if (!$verifiedInRequest) {
      $stmt = $pdo->prepare(
        'SELECT u.id, u.full_name, u.is_active, r.role_name
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE u.id = ?'
      );
      $stmt->execute([(int)$_SESSION['user']['id']]);
      $fresh = $stmt->fetch();
      if (!$fresh || (int)$fresh['is_active'] !== 1) {
        $_SESSION = [];
        session_destroy();
        header('Location: login.php?disabled=1');
        exit;
      }
      $_SESSION['user']['name'] = $fresh['full_name'];
      $_SESSION['user']['role'] = $fresh['role_name'];
      $verifiedInRequest = true;
    }
  }
}

function require_roles(array $roles): void
{
  require_login();
  if (!in_array($_SESSION['user']['role'], $roles, true)) {
    http_response_code(403);
    exit('Access denied for this role.');
  }
}
