<?php
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$db   = getenv('DB_NAME') ?: 'timusan_pos';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASSWORD');
if ($pass === false) {
  $pass = ''; // XAMPP default. Set DB_PASSWORD in cloud environments.
}
$charset = 'utf8mb4';
$dsn = "mysql:host=$host;port=$port;dbname=$db;charset=$charset";
$options = [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  PDO::ATTR_EMULATE_PREPARES => false,
];
if (getenv('DB_SSL') === '1') {
  $ca = getenv('DB_SSL_CA');
  if ($ca === false || $ca === '') {
    foreach (['/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/cert.pem'] as $candidate) {
      if (is_file($candidate)) {
        $ca = $candidate;
        break;
      }
    }
  }
  if ($ca !== false && $ca !== '') {
    $options[PDO::MYSQL_ATTR_SSL_CA] = $ca;
  } else {
    $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
  }
}
try {
  $pdo = new PDO($dsn, $user, $pass, $options);
} catch (PDOException $e) {
  error_log('DB connection error: ' . $e->getMessage());
  exit('Database connection failed. Check includes/db.php or environment variables and import database/schema.sql.');
}
