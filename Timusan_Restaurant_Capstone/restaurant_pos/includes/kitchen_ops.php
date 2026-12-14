<?php

function ensure_kitchen_ops_schema(PDO $pdo): void
{
  static $done = false;
  if ($done) {
    return;
  }
  $done = true;

  foreach (['head_chef', 'kitchen_staff'] as $roleName) {
    $chk = $pdo->prepare('SELECT id FROM roles WHERE role_name = ? LIMIT 1');
    $chk->execute([$roleName]);
    if (!$chk->fetch()) {
      $ins = $pdo->prepare('INSERT INTO roles (role_name) VALUES (?)');
      $ins->execute([$roleName]);
    }
  }

  $pdo->exec("
    CREATE TABLE IF NOT EXISTS storage_locations (
      id INT AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(120) NOT NULL,
      station VARCHAR(80) NOT NULL,
      container_type VARCHAR(60) NOT NULL,
      sort_order INT NOT NULL DEFAULT 0,
      active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  ");

  $locCount = (int)$pdo->query('SELECT COUNT(*) FROM storage_locations')->fetchColumn();
  if ($locCount === 0) {
    $seed = [
      ['Stock Room - Large Freezer 1', 'Stock Room', 'Freezer', 1],
      ['Stock Room - Large Freezer 2', 'Stock Room', 'Freezer', 2],
      ['Stock Room - Pantry Rack 1 (Dry)', 'Stock Room', 'Pantry Rack', 3],
      ['Stock Room - Pantry Rack 2 (Dry)', 'Stock Room', 'Pantry Rack', 4],
      ['Kitchen - Chiller 1', 'Kitchen', 'Chiller', 5],
      ['Kitchen - Chiller 2', 'Kitchen', 'Chiller', 6],
      ['Pastry Station - Chiller 1', 'Pastry Station', 'Chiller', 7],
      ['Bar Station - Chiller 1', 'Bar Station', 'Chiller', 8],
      ['Bar Station - Chiller 2', 'Bar Station', 'Chiller', 9],
    ];
    $stmt = $pdo->prepare('INSERT INTO storage_locations (name, station, container_type, sort_order) VALUES (?, ?, ?, ?)');
    foreach ($seed as $row) {
      $stmt->execute($row);
    }
  }

  $colChk = $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ingredients' AND COLUMN_NAME = 'storage_location_id'")->fetchColumn();
  if ((int)$colChk === 0) {
    $pdo->exec('ALTER TABLE ingredients ADD COLUMN storage_location_id INT NULL');
  }

  $expChk = $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ingredients' AND COLUMN_NAME = 'expiration_date'")->fetchColumn();
  if ((int)$expChk === 0) {
    $pdo->exec('ALTER TABLE ingredients ADD COLUMN expiration_date DATE NULL');
  }

  $pdo->exec("
    CREATE TABLE IF NOT EXISTS purchase_requests (
      id INT AUTO_INCREMENT PRIMARY KEY,
      request_type VARCHAR(30) NOT NULL DEFAULT 'beginning_stock',
      status VARCHAR(20) NOT NULL DEFAULT 'pending',
      notes VARCHAR(500) NULL,
      requested_by INT NOT NULL,
      reviewed_by INT NULL,
      received_by INT NULL,
      reviewed_at DATETIME NULL,
      received_at DATETIME NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_pr_status (status),
      INDEX idx_pr_requested_by (requested_by)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  ");

  $pdo->exec("
    CREATE TABLE IF NOT EXISTS purchase_request_items (
      id INT AUTO_INCREMENT PRIMARY KEY,
      purchase_request_id INT NOT NULL,
      ingredient_id INT NOT NULL,
      quantity DECIMAL(12,3) NOT NULL,
      INDEX idx_pri_req (purchase_request_id),
      INDEX idx_pri_ing (ingredient_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  ");

  $pdo->exec("
    CREATE TABLE IF NOT EXISTS stock_requests (
      id INT AUTO_INCREMENT PRIMARY KEY,
      target_location_id INT NULL,
      status VARCHAR(20) NOT NULL DEFAULT 'pending',
      notes VARCHAR(500) NULL,
      requested_by INT NOT NULL,
      reviewed_by INT NULL,
      reviewed_at DATETIME NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_sr_status (status),
      INDEX idx_sr_requested_by (requested_by)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  ");

  $pdo->exec("
    CREATE TABLE IF NOT EXISTS stock_request_items (
      id INT AUTO_INCREMENT PRIMARY KEY,
      stock_request_id INT NOT NULL,
      ingredient_id INT NOT NULL,
      quantity DECIMAL(12,3) NOT NULL,
      INDEX idx_sri_req (stock_request_id),
      INDEX idx_sri_ing (ingredient_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  ");
}

function load_storage_locations(PDO $pdo): array
{
  return $pdo->query('SELECT * FROM storage_locations WHERE active = 1 ORDER BY sort_order, id')->fetchAll();
}

function parse_submitted_ingredient_items(PDO $pdo, $ingredientIds, $quantities): array
{
  if (!is_array($ingredientIds) || !is_array($quantities)) {
    return ['items' => [], 'error' => 'Invalid item submission.'];
  }

  $merged = [];
  foreach ($ingredientIds as $idx => $rawId) {
    $rawQty = $quantities[$idx] ?? '';
    if (!is_scalar($rawId) || !is_scalar($rawQty)) {
      return ['items' => [], 'error' => 'Invalid item entry detected.'];
    }
    $idStr = trim((string)$rawId);
    $qtyStr = trim((string)$rawQty);
    if ($idStr === '' && $qtyStr === '') {
      continue;
    }
    $iid = filter_var($idStr, FILTER_VALIDATE_INT);
    if ($iid === false || $iid < 1) {
      return ['items' => [], 'error' => 'Choose a valid ingredient for every row.'];
    }
    if (!is_numeric($qtyStr) || (float)$qtyStr <= 0 || (float)$qtyStr > 99999999.999) {
      return ['items' => [], 'error' => 'Each requested quantity must be greater than 0.'];
    }
    $merged[(int)$iid] = ($merged[(int)$iid] ?? 0.0) + (float)$qtyStr;
  }

  if (!$merged) {
    return ['items' => [], 'error' => 'Add at least one ingredient and quantity.'];
  }

  $items = [];
  $stmt = $pdo->prepare('SELECT id, name, unit FROM ingredients WHERE id = ? AND active = 1');
  foreach ($merged as $iid => $qty) {
    $stmt->execute([$iid]);
    $row = $stmt->fetch();
    if (!$row) {
      return ['items' => [], 'error' => 'One of the selected ingredients is inactive or missing.'];
    }
    $items[] = [
      'ingredient_id' => (int)$row['id'],
      'name' => $row['name'],
      'unit' => $row['unit'],
      'quantity' => round($qty, 3),
    ];
  }

  return ['items' => $items, 'error' => ''];
}

function kitchen_status_badge_class(string $status): string
{
  switch ($status) {
    case 'approved':
      return 'text-bg-primary';
    case 'received':
      return 'text-bg-success';
    case 'rejected':
      return 'text-bg-danger';
    default:
      return 'text-bg-warning';
  }
}

function ingredient_expiry_state(?string $dateStr, int $soonDays = 3): array
{
  $clean = trim((string)$dateStr);
  if ($clean === '') {
    return ['state' => 'none', 'days' => null, 'badge_label' => ''];
  }
  $exp = DateTimeImmutable::createFromFormat('!Y-m-d', $clean);
  if (!$exp) {
    return ['state' => 'none', 'days' => null, 'badge_label' => ''];
  }
  $today = new DateTimeImmutable('today');
  $diff = (int)$today->diff($exp)->format('%r%a');
  if ($diff < 0) {
    return ['state' => 'expired', 'days' => $diff, 'badge_label' => 'Expired'];
  }
  if ($diff === 0) {
    return ['state' => 'soon', 'days' => 0, 'badge_label' => 'Expires today'];
  }
  if ($diff <= $soonDays) {
    return ['state' => 'soon', 'days' => $diff, 'badge_label' => 'Expiring in ' . $diff . 'd'];
  }
  return ['state' => 'ok', 'days' => $diff, 'badge_label' => ''];
}

function parse_optional_ymd_date($raw): array
{
  if (!is_scalar($raw)) {
    return ['valid' => false, 'value' => null];
  }
  $expRaw = trim((string)$raw);
  if ($expRaw === '') {
    return ['valid' => true, 'value' => null];
  }
  $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $expRaw);
  $errs = DateTimeImmutable::getLastErrors();
  if (!$dt || ($errs && ($errs['warning_count'] > 0 || $errs['error_count'] > 0)) || $dt->format('Y-m-d') !== $expRaw) {
    return ['valid' => false, 'value' => null];
  }
  return ['valid' => true, 'value' => $expRaw];
}
