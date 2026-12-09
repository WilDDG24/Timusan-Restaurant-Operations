<?php
// Auto-disables once at least one administrator account exists in the database.
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';

$adminCount = (int)$pdo->query(
  "SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.role_name = 'admin'"
)->fetchColumn();

if ($adminCount > 0) {
  http_response_code(403);
  exit('Initial admin setup is disabled because an administrator account already exists.');
}

$name = 'System Administrator';
$username = 'admin';
$password = 'Admin123!';
$role = $pdo->query("SELECT id FROM roles WHERE role_name='admin'")->fetchColumn();
if (!$role) {
  http_response_code(500);
  exit('Admin role not found. Import database/schema.sql first.');
}

$stmt = $pdo->prepare("INSERT INTO users(full_name,username,password_hash,role_id) VALUES(?,?,?,?)");
$stmt->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT), $role]);
$newAdminId = (int)$pdo->lastInsertId();
log_audit($pdo, 'bootstrap_admin_created', 'Initial admin account created via setup script', $newAdminId);
echo "Admin created. Username: admin | Password: Admin123! Sign in and change this password immediately in System Setup -> Team Access.";
