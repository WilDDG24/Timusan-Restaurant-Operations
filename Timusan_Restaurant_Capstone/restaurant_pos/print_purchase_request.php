<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/auth.php';
require_once __DIR__.'/includes/kitchen_ops.php';
require_roles(['admin','head_chef']);
ensure_kitchen_ops_schema($pdo);

$reqId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT);
if($reqId===false || $reqId<1){
  http_response_code(404);
  exit('Purchase request not found.');
}

$stmt=$pdo->prepare("
  SELECT pr.*,
         req_u.full_name AS requester_name,
         rev_u.full_name AS reviewer_name,
         rec_u.full_name AS receiver_name
  FROM purchase_requests pr
  JOIN users req_u ON req_u.id=pr.requested_by
  LEFT JOIN users rev_u ON rev_u.id=pr.reviewed_by
  LEFT JOIN users rec_u ON rec_u.id=pr.received_by
  WHERE pr.id=?
");
$stmt->execute([$reqId]);
$pr=$stmt->fetch();
if(!$pr){
  http_response_code(404);
  exit('Purchase request not found.');
}

$itemsStmt=$pdo->prepare("
  SELECT pri.*, i.name AS ingredient_name, i.unit, i.current_stock, sl.name AS location_name
  FROM purchase_request_items pri
  JOIN ingredients i ON i.id=pri.ingredient_id
  LEFT JOIN storage_locations sl ON sl.id=i.storage_location_id
  WHERE pri.purchase_request_id=?
  ORDER BY i.name
");
$itemsStmt->execute([$reqId]);
$items=$itemsStmt->fetchAll();
$typeLabel=$pr['request_type']==='beginning_stock'?'Beginning Stock (Start Production)':'Restock Purchase Order';
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Purchase Order #<?=$pr['id']?> · Timusan Restaurant</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="app.css?v=20261215-kitchen" rel="stylesheet"></head>
<body class="print-page">
<main class="print-layout">
  <div class="print-actions">
    <a class="btn btn-outline-primary" href="purchase_requests.php">Back to Purchase Requests</a>
    <button class="btn btn-primary" type="button" onclick="window.print()">Print Purchase Order</button>
    <p class="print-help">Printable beginning stock / supplier purchase slip with sign-off lines.</p>
  </div>
  <article class="print-report">
    <header class="print-brand"><strong>Timusan</strong><span>A CLASSIC TASTE</span></header>
    <div class="print-document-title">Purchase Request / Order #<?=$pr['id']?></div>
    <div class="print-meta mb-3">
      <div><span>Request Type</span><strong><?=h($typeLabel)?></strong></div>
      <div><span>Status</span><strong><?=h(ucfirst($pr['status']))?></strong></div>
      <div><span>Requested By</span><strong><?=h($pr['requester_name'])?></strong></div>
      <div><span>Date Created</span><strong><?=h($pr['created_at'])?></strong></div>
      <?php if($pr['reviewer_name']):?><div><span>Approved / Reviewed By</span><strong><?=h($pr['reviewer_name'])?></strong></div><?php endif;?>
      <?php if($pr['receiver_name']):?><div><span>Received By</span><strong><?=h($pr['receiver_name'])?> (<?=h($pr['received_at'])?>)</strong></div><?php endif;?>
    </div>
    <?php if(!empty($pr['notes'])):?>
      <div class="print-order-note"><strong>Notes / Supplier Instructions:</strong><p><?=h($pr['notes'])?></p></div>
    <?php endif;?>
    <table class="table table-sm table-bordered align-middle print-report-table">
      <thead>
        <tr>
          <th class="text-center" style="width:3rem;">Chk</th>
          <th>Ingredient</th>
          <th>Storage Container</th>
          <th class="text-end">Current Stock</th>
          <th class="text-end">Order Qty</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach($items as $it):?>
        <tr>
          <td class="text-center"><span class="print-check-box" aria-hidden="true"></span></td>
          <td><strong><?=h($it['ingredient_name'])?></strong></td>
          <td><?=h($it['location_name']?:'Unassigned')?></td>
          <td class="text-end text-nowrap"><?=number_format((float)$it['current_stock'],2)?> <?=h($it['unit'])?></td>
          <td class="text-end text-nowrap"><strong><?=number_format((float)$it['quantity'],2)?> <?=h($it['unit'])?></strong></td>
        </tr>
        <?php endforeach;?>
      </tbody>
    </table>
    <div class="row g-4 mt-4 pt-2">
      <div class="col-4 text-center"><div style="border-top:1px solid #333;padding-top:4px;font-size:.82rem;">Requested by (Head Chef)</div></div>
      <div class="col-4 text-center"><div style="border-top:1px solid #333;padding-top:4px;font-size:.82rem;">Approved by (Manager)</div></div>
      <div class="col-4 text-center"><div style="border-top:1px solid #333;padding-top:4px;font-size:.82rem;">Received by (Stock Room)</div></div>
    </div>
  </article>
</main>
</body></html>
