<?php

function ensure_ml_prediction_schema(PDO $pdo): void
{
  static $checked = false;
  if ($checked || $pdo->inTransaction()) {
    return;
  }

  $columns = $pdo->query("SHOW COLUMNS FROM ml_predictions")->fetchAll(PDO::FETCH_COLUMN);
  $required = [
    'predicted_week_consumption' => 'ADD COLUMN predicted_week_consumption DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER predicted_consumption',
    'recommended_week_restock' => 'ADD COLUMN recommended_week_restock DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER recommended_restock',
    'restock_by_date' => 'ADD COLUMN restock_by_date DATE NULL AFTER recommended_week_restock',
    'learning_stage' => 'ADD COLUMN learning_stage VARCHAR(80) NULL AFTER restock_by_date',
    'history_days' => 'ADD COLUMN history_days INT NOT NULL DEFAULT 0 AFTER learning_stage',
  ];

  $alters = [];
  foreach ($required as $column => $ddl) {
    if (!in_array($column, $columns, true)) {
      $alters[] = $ddl;
    }
  }
  if ($alters) {
    $pdo->exec('ALTER TABLE ml_predictions ' . implode(', ', $alters));
  }
  $checked = true;
}

/**
 * Loads all active ingredients that currently need restocking—either because
 * current_stock <= reorder_level or because the latest ML prediction recommends restocking.
 */
function load_restock_ingredients(PDO $pdo): array
{
  ensure_ml_prediction_schema($pdo);

  $rows = $pdo->query(
    "SELECT
       i.id,
       i.name,
       i.unit,
       i.current_stock,
       i.reorder_level,
       lp.predicted_consumption,
       lp.predicted_week_consumption,
       lp.recommended_restock,
       lp.recommended_week_restock,
       lp.restock_by_date,
       lp.learning_stage,
       lp.created_at AS prediction_created_at
     FROM ingredients i
     LEFT JOIN (
       SELECT mp1.*
       FROM ml_predictions mp1
       JOIN (
         SELECT ingredient_id, MAX(id) AS max_id
         FROM ml_predictions
         GROUP BY ingredient_id
       ) latest ON latest.max_id = mp1.id
     ) lp ON lp.ingredient_id = i.id
     WHERE i.active = 1
       AND (
         i.current_stock <= i.reorder_level
         OR COALESCE(lp.recommended_week_restock, 0) > 0
         OR COALESCE(lp.recommended_restock, 0) > 0
       )
     ORDER BY
       (i.current_stock <= i.reorder_level) DESC,
       (lp.restock_by_date IS NULL) ASC,
       lp.restock_by_date ASC,
       i.name ASC"
  )->fetchAll();

  $today = date('Y-m-d');
  $twoDays = date('Y-m-d', strtotime('+2 days'));

  foreach ($rows as &$row) {
    $stock = (float)$row['current_stock'];
    $reorder = (float)$row['reorder_level'];
    $weekRestock = (float)($row['recommended_week_restock'] ?? 0);
    $dayRestock = (float)($row['recommended_restock'] ?? 0);
    $predWeek = (float)($row['predicted_week_consumption'] ?? 0);
    $predDay = (float)($row['predicted_consumption'] ?? 0);
    $isLow = $stock <= $reorder;
    $shortfall = max(0.0, $reorder - $stock);

    $row['is_low_stock'] = $isLow;
    $row['shortfall_to_reorder'] = $shortfall;
    $row['tomorrow_min_restock'] = $dayRestock;

    $avgDaily = $predWeek > 0 ? ($predWeek / 7.0) : ($predDay > 0 ? $predDay : 0.0);
    $row['current_days_supply'] = $avgDaily > 0 ? round(max(0.0, $stock) / $avgDaily, 1) : null;

    if ($weekRestock > 0) {
      $row['suggested_restock'] = $weekRestock;
      $row['restock_basis'] = 'ML 7-day forecast';
      $row['coverage_label'] = 'Covers 7 days + buffer';
    } elseif ($dayRestock > 0) {
      $row['suggested_restock'] = $dayRestock;
      $row['restock_basis'] = 'ML next-day forecast';
      $row['coverage_label'] = 'Covers tomorrow + buffer';
    } else {
      $row['suggested_restock'] = $shortfall;
      $row['restock_basis'] = $shortfall > 0 ? 'Below reorder level' : 'At reorder level';
      $row['coverage_label'] = 'Brings stock to reorder level';
    }

    $restockBy = $row['restock_by_date'] ?? null;
    if ($isLow || ($restockBy !== null && $restockBy <= $twoDays)) {
      $row['urgency'] = 'Urgent';
    } else {
      $row['urgency'] = 'Restock soon';
    }

    if ($restockBy !== null) {
      $row['restock_by_display'] = $restockBy <= $today ? 'Today' : date('M j, Y', strtotime($restockBy));
    } elseif ($isLow) {
      $row['restock_by_display'] = 'Today';
    } else {
      $row['restock_by_display'] = 'This week';
    }
  }
  unset($row);

  return $rows;
}
