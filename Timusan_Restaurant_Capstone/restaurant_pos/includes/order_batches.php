<?php

/**
 * Ensures the order_batches table and order_items.batch_id column exist
 * on databases created before the multi-round order update.
 */
function ensure_order_batch_schema(PDO $pdo): void
{
  static $checked = false;
  if ($checked || $pdo->inTransaction()) {
    return;
  }

  $tableExists = $pdo->query("SHOW TABLES LIKE 'order_batches'")->fetchColumn();
  if (!$tableExists) {
    $pdo->exec(
      "CREATE TABLE IF NOT EXISTS order_batches (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        batch_number INT NOT NULL DEFAULT 1,
        waiter_id INT NOT NULL,
        batch_note VARCHAR(500) NOT NULL DEFAULT '',
        kitchen_printed TINYINT(1) NOT NULL DEFAULT 0,
        kitchen_printed_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_order_batch_num (order_id, batch_number),
        FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
        FOREIGN KEY (waiter_id) REFERENCES users(id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
  }

  $columnExists = $pdo->query("SHOW COLUMNS FROM order_items LIKE 'batch_id'")->fetchColumn();
  if (!$columnExists) {
    $pdo->exec(
      "ALTER TABLE order_items
        ADD COLUMN batch_id INT NULL AFTER order_id,
        ADD INDEX idx_order_items_batch (batch_id),
        ADD CONSTRAINT fk_order_items_batch
          FOREIGN KEY (batch_id) REFERENCES order_batches(id) ON DELETE SET NULL"
    );
  }

  $checked = true;
}

/**
 * Ensures orders has cancellation/void metadata columns on older databases.
 */
function ensure_order_cancel_schema(PDO $pdo): void
{
  static $checked = false;
  if ($checked || $pdo->inTransaction()) {
    return;
  }

  $columns = [
    'cancelled_at' => 'ADD COLUMN cancelled_at DATETIME NULL AFTER paid_at',
    'cancelled_by' => 'ADD COLUMN cancelled_by INT NULL AFTER cancelled_at',
    'cancel_reason' => "ADD COLUMN cancel_reason VARCHAR(255) NOT NULL DEFAULT '' AFTER cancelled_by",
  ];
  foreach ($columns as $column => $ddl) {
    $exists = $pdo->query("SHOW COLUMNS FROM orders LIKE '$column'")->fetchColumn();
    if (!$exists) {
      $pdo->exec('ALTER TABLE orders ' . $ddl);
    }
  }

  $checked = true;
}

/**
 * Loads single active order summaries keyed by dining_table.id so the POS
 * can display which occupied tables accept additional orders.
 */
function load_active_table_orders_map(PDO $pdo): array
{
  $rows = $pdo->query(
    "SELECT o.id, o.table_id, o.total
     FROM orders o
     WHERE o.table_id IS NOT NULL AND o.status IN ('open', 'submitted')
     ORDER BY o.id"
  )->fetchAll();

  $grouped = [];
  foreach ($rows as $row) {
    $tableId = (int)$row['table_id'];
    $grouped[$tableId][] = $row;
  }

  $map = [];
  foreach ($grouped as $tableId => $tableOrders) {
    if (count($tableOrders) === 1) {
      $map[$tableId] = [
        'id' => (int)$tableOrders[0]['id'],
        'total' => (float)$tableOrders[0]['total'],
      ];
    }
  }
  return $map;
}

/**
 * Creates a new batch on an order, backfilling Batch #1 for any legacy
 * order items created before order_batches existed.
 */
function create_order_batch(PDO $pdo, int $orderId, int $waiterId, string $batchNote, array $fallbackOrder = []): array
{
  $maxBatchStmt = $pdo->prepare("SELECT COALESCE(MAX(batch_number), 0) FROM order_batches WHERE order_id = ?");
  $maxBatchStmt->execute([$orderId]);
  $maxBatch = (int)$maxBatchStmt->fetchColumn();

  if ($maxBatch === 0) {
    $existingItemsStmt = $pdo->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ?");
    $existingItemsStmt->execute([$orderId]);
    $existingItemCount = (int)$existingItemsStmt->fetchColumn();

    if ($existingItemCount > 0) {
      $legacyWaiterId = (int)($fallbackOrder['waiter_id'] ?? $waiterId);
      $legacyNote = (string)($fallbackOrder['order_note'] ?? '');
      $legacyCreatedAt = (string)($fallbackOrder['created_at'] ?? date('Y-m-d H:i:s'));
      $backfillStmt = $pdo->prepare(
        "INSERT INTO order_batches (order_id, batch_number, waiter_id, batch_note, kitchen_printed, kitchen_printed_at, created_at)
         VALUES (?, 1, ?, ?, 1, ?, ?)"
      );
      $backfillStmt->execute([$orderId, $legacyWaiterId, $legacyNote, $legacyCreatedAt, $legacyCreatedAt]);
      $legacyBatchId = (int)$pdo->lastInsertId();
      $pdo->prepare("UPDATE order_items SET batch_id = ? WHERE order_id = ? AND batch_id IS NULL")
          ->execute([$legacyBatchId, $orderId]);
      $maxBatch = 1;
    }
  }

  $nextBatchNumber = $maxBatch + 1;
  $insertBatch = $pdo->prepare(
    "INSERT INTO order_batches (order_id, batch_number, waiter_id, batch_note, kitchen_printed)
     VALUES (?, ?, ?, ?, 0)"
  );
  $insertBatch->execute([$orderId, $nextBatchNumber, $waiterId, $batchNote]);

  return [
    'id' => (int)$pdo->lastInsertId(),
    'batch_number' => $nextBatchNumber,
  ];
}
