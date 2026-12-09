<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/auth.php';
require_once __DIR__.'/includes/restock_list.php';
require_roles(['admin','inventory']);

$items=load_restock_ingredients($pdo);
$generatedAt=date('M j, Y g:i A');
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Ingredient Restock List · Timusan Restaurant</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="app.css?v=20261203-restock-print" rel="stylesheet"></head>
<body class="print-page">
<main class="print-layout">
  <div class="print-actions">
    <a class="btn btn-outline-primary" href="dashboard.php">Back to dashboard</a>
    <a class="btn btn-outline-secondary" href="predictions.php">Open predictions</a>
    <button class="btn btn-primary" type="button" onclick="window.print()">Print restock list</button>
    <p class="print-help">Print this list for purchasing or supplier restocking.</p>
  </div>
  <article class="print-report">
    <header class="print-brand"><strong>Timusan</strong><span>A CLASSIC TASTE</span></header>
    <div class="print-document-title">Ingredient Restock List</div>
    <div class="print-meta mb-3">
      <div><span>Generated</span><strong><?=h($generatedAt)?></strong></div>
      <div><span>Prepared by</span><strong><?=h($_SESSION['user']['name'])?> (<?=h(ucfirst($_SESSION['user']['role']))?>)</strong></div>
      <div><span>Coverage</span><strong>7-day (1-week) forecast + reorder buffer</strong></div>
      <div><span>Items to restock</span><strong><?=count($items)?></strong></div>
    </div>
    <?php if(!$items):?>
      <p class="text-center text-muted py-4 mb-0">All active ingredients are currently above their reorder levels and have no pending restock recommendations.</p>
    <?php else:?>
      <table class="table table-sm table-bordered align-middle print-report-table">
        <thead>
          <tr>
            <th class="text-center" style="width:3rem;">Done</th>
            <th>Ingredient</th>
            <th class="text-end">On hand</th>
            <th class="text-end">Reorder level</th>
            <th class="text-end">Suggested restock</th>
            <th>Restock by</th>
            <th>Priority</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach($items as $item):?>
          <tr>
            <td class="text-center"><span class="print-check-box" aria-hidden="true"></span></td>
            <td>
              <strong><?=h($item['name'])?></strong>
              <div class="print-report-sub"><?=h($item['restock_basis'])?></div>
            </td>
            <td class="text-end text-nowrap"><?=number_format((float)$item['current_stock'],2)?> <?=h($item['unit'])?></td>
            <td class="text-end text-nowrap"><?=number_format((float)$item['reorder_level'],2)?> <?=h($item['unit'])?></td>
            <td class="text-end text-nowrap">
              <strong><?=number_format((float)$item['suggested_restock'],2)?> <?=h($item['unit'])?></strong>
              <div class="print-report-sub"><?=h($item['coverage_label'])?></div>
              <?php if((float)$item['tomorrow_min_restock']>0 && (float)$item['tomorrow_min_restock']<(float)$item['suggested_restock']):?>
              <div class="print-report-sub">Tomorrow min: <?=number_format((float)$item['tomorrow_min_restock'],2)?> <?=h($item['unit'])?></div>
              <?php endif;?>
            </td>
            <td class="text-nowrap">
              <strong><?=h($item['restock_by_display'])?></strong>
              <div class="print-report-sub"><?=$item['current_days_supply']!==null?('~'.h($item['current_days_supply']).' days left'):'No sales history yet'?></div>
            </td>
            <td class="text-nowrap"><?=h($item['urgency'])?></td>
          </tr>
          <?php endforeach;?>
        </tbody>
      </table>
    <?php endif;?>
    <p class="print-thanks">Verify unit measurements and supplier pack sizes before purchasing.</p>
  </article>
</main>
<script>window.addEventListener('load',function(){window.print();});</script>
</body></html>
