<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/auth.php';
require_once __DIR__.'/includes/kitchen_ops.php';
require_roles(['admin','head_chef','kitchen_staff']);
ensure_kitchen_ops_schema($pdo);

$role=$_SESSION['user']['role'];
$userId=(int)$_SESSION['user']['id'];
$reqId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT);
if($reqId===false || $reqId<1){
  http_response_code(404);
  exit('Stock request not found.');
}

$stmt=$pdo->prepare("
  SELECT sr.*,
         req_u.full_name AS requester_name,
         rev_u.full_name AS reviewer_name,
         sl.name AS target_location_name
  FROM stock_requests sr
  JOIN users req_u ON req_u.id=sr.requested_by
  LEFT JOIN users rev_u ON rev_u.id=sr.reviewed_by
  LEFT JOIN storage_locations sl ON sl.id=sr.target_location_id
  WHERE sr.id=?
");
$stmt->execute([$reqId]);
$sr=$stmt->fetch();
if(!$sr || ($role==='kitchen_staff' && (int)$sr['requested_by']!==$userId)){
  http_response_code(404);
  exit('Stock request not found.');
}

$itemsStmt=$pdo->prepare("
  SELECT sri.*, i.name AS ingredient_name, i.unit, i.current_stock, sl.name AS source_location_name
  FROM stock_request_items sri
  JOIN ingredients i ON i.id=sri.ingredient_id
  LEFT JOIN storage_locations sl ON sl.id=i.storage_location_id
  WHERE sri.stock_request_id=?
  ORDER BY i.name
");
$itemsStmt->execute([$reqId]);
$items=$itemsStmt->fetchAll();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Stock Requisition #<?=$sr['id']?> · Timusan Restaurant</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="app.css?v=20261215-kitchen" rel="stylesheet"></head>
<body class="print-page">
<main class="print-layout">
  <div class="print-actions">
    <a class="btn btn-outline-primary" href="stock_requests.php">Back to Stock Requests</a>
    <button class="btn btn-primary" type="button" onclick="window.print()">Print Requisition Slip</button>
    <p class="print-help">Printable stock room release slip with approval signature lines.</p>
  </div>
  <article class="print-report">
    <header class="print-brand"><strong>Timusan</strong><span>A CLASSIC TASTE</span></header>
    <div class="print-document-title">Stock Room Requisition Slip #<?=$sr['id']?></div>
    <div class="print-meta mb-3">
      <div><span>Status</span><strong><?=h(ucfirst($sr['status']))?></strong></div>
      <div><span>Destination</span><strong><?=h($sr['target_location_name']?:'General Kitchen / Station')?></strong></div>
      <div><span>Requested By</span><strong><?=h($sr['requester_name'])?></strong></div>
      <div><span>Date Requested</span><strong><?=h($sr['created_at'])?></strong></div>
      <?php if($sr['reviewer_name']):?><div><span>Approved / Reviewed By</span><strong><?=h($sr['reviewer_name'])?> (<?=h($sr['reviewed_at'])?>)</strong></div><?php endif;?>
    </div>
    <?php if(!empty($sr['notes'])):?>
      <div class="print-order-note"><strong>Reason / Shift Note:</strong><p><?=h($sr['notes'])?></p></div>
    <?php endif;?>
    <table class="table table-sm table-bordered align-middle print-report-table">
      <thead>
        <tr>
          <th class="text-center" style="width:3rem;">Chk</th>
          <th>Ingredient</th>
          <th>Stored In</th>
          <th class="text-end">Current Stock</th>
          <th class="text-end">Requested Qty</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach($items as $it):?>
        <tr>
          <td class="text-center"><span class="print-check-box" aria-hidden="true"></span></td>
          <td><strong><?=h($it['ingredient_name'])?></strong></td>
          <td><?=h($it['source_location_name']?:'Unassigned')?></td>
          <td class="text-end text-nowrap"><?=number_format((float)$it['current_stock'],2)?> <?=h($it['unit'])?></td>
          <td class="text-end text-nowrap"><strong><?=number_format((float)$it['quantity'],2)?> <?=h($it['unit'])?></strong></td>
        </tr>
        <?php endforeach;?>
      </tbody>
    </table>
    <div class="row g-4 mt-4 pt-2">
      <div class="col-4 text-center"><div style="border-top:1px solid #333;padding-top:4px;font-size:.82rem;">Requested by (Staff)</div></div>
      <div class="col-4 text-center"><div style="border-top:1px solid #333;padding-top:4px;font-size:.82rem;">Approved by (Manager)</div></div>
      <div class="col-4 text-center"><div style="border-top:1px solid #333;padding-top:4px;font-size:.82rem;">Released by (Stock Room)</div></div>
    </div>
  </article>
</main>
</body></html>
