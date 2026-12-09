<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/auth.php';
require_once __DIR__.'/includes/order_batches.php';
require_roles(['admin','cashier']);
ensure_order_batch_schema($pdo);

$orderId=filter_var($_GET['order_id']??null,FILTER_VALIDATE_INT);
$printType=is_scalar($_GET['type']??null)?(string)$_GET['type']:'';
$hasBatchParam=isset($_GET['batch_id']) && $_GET['batch_id']!=='';
$batchId=$hasBatchParam?filter_var($_GET['batch_id'],FILTER_VALIDATE_INT):null;
if($orderId===false || $orderId<1 || !in_array($printType,['kitchen','receipt','bill'],true) || ($hasBatchParam && ($batchId===false || $batchId<1 || $printType!=='kitchen'))){
  http_response_code(400);
  exit('Invalid print request.');
}

$orderQuery=$pdo->prepare("SELECT o.*,t.table_name,waiter.full_name AS waiter_name, cashier.full_name AS cashier_name,p.amount_received,p.change_amount,p.payment_method,p.paid_at AS payment_time FROM orders o LEFT JOIN dining_tables t ON t.id=o.table_id JOIN users waiter ON waiter.id=o.waiter_id LEFT JOIN payments p ON p.order_id=o.id LEFT JOIN users cashier ON cashier.id=p.cashier_id WHERE o.id=?");
$orderQuery->execute([$orderId]);
$order=$orderQuery->fetch();
if(!$order || ($printType==='receipt' && $order['status']!=='paid') || ($printType==='kitchen' && $order['status']==='cancelled') || ($printType==='bill' && $order['status']!=='submitted')){
  http_response_code(404);
  exit('This order is not available for printing.');
}

$selectedBatch=null;
$orderBatches=[];
$items=[];
$noteLines=[];

if($printType==='kitchen' && $batchId!==null){
  $batchQuery=$pdo->prepare("SELECT ob.*,u.full_name AS waiter_name FROM order_batches ob JOIN users u ON u.id=ob.waiter_id WHERE ob.id=? AND ob.order_id=?");
  $batchQuery->execute([$batchId,$orderId]);
  $selectedBatch=$batchQuery->fetch();
  if(!$selectedBatch){
    http_response_code(404);
    exit('This additional order is not available for printing.');
  }
  $pdo->prepare("UPDATE order_batches SET kitchen_printed=1,kitchen_printed_at=COALESCE(kitchen_printed_at,NOW()) WHERE id=?")->execute([$batchId]);

  $itemQuery=$pdo->prepare("SELECT p.name,oi.quantity,oi.item_note,oi.unit_price,oi.line_total FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=? AND oi.batch_id=? ORDER BY oi.id");
  $itemQuery->execute([$orderId,$batchId]);
  $items=$itemQuery->fetchAll();

  $batchNumber=(int)$selectedBatch['batch_number'];
  $pageTitle=$batchNumber>1?'Kitchen ticket · Addition #'.$batchNumber:'Kitchen ticket';
  $printedAt=$selectedBatch['created_at']?:$order['created_at'];
  $waiterDisplay=$selectedBatch['waiter_name'];
  if(trim((string)$selectedBatch['batch_note'])!==''){ $noteLines[]=trim((string)$selectedBatch['batch_note']); }
} elseif($printType==='kitchen'){
  $pdo->prepare("UPDATE order_batches SET kitchen_printed=1,kitchen_printed_at=COALESCE(kitchen_printed_at,NOW()) WHERE order_id=? AND kitchen_printed=0")->execute([$orderId]);
  $batchQuery=$pdo->prepare("SELECT ob.*,u.full_name AS waiter_name FROM order_batches ob JOIN users u ON u.id=ob.waiter_id WHERE ob.order_id=? ORDER BY ob.batch_number ASC");
  $batchQuery->execute([$orderId]);
  $orderBatches=$batchQuery->fetchAll();

  $itemQuery=$pdo->prepare("SELECT p.name,oi.batch_id,oi.quantity,oi.item_note,oi.unit_price,oi.line_total FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=? ORDER BY oi.id");
  $itemQuery->execute([$orderId]);
  $items=$itemQuery->fetchAll();

  $pageTitle='Kitchen ticket';
  $printedAt=$order['created_at'];
  $waiterDisplay=$order['waiter_name'];
  if($orderBatches){
    foreach($orderBatches as $batch){
      $note=trim((string)$batch['batch_note']);
      if($note!==''){
        $prefix=count($orderBatches)>1?(((int)$batch['batch_number']>1?'Addition #'.(int)$batch['batch_number']:'Initial').': '):'';
        $noteLines[]=$prefix.$note;
      }
    }
  } elseif(trim((string)$order['order_note'])!==''){
    $noteLines[]=trim((string)$order['order_note']);
  }
} else {
  // Unified bill or paid receipt across all rounds of the table's order.
  $itemQuery=$pdo->prepare("SELECT p.name,oi.item_note,oi.unit_price,SUM(oi.quantity) AS quantity,SUM(oi.line_total) AS line_total FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=? GROUP BY oi.product_id,p.name,oi.item_note,oi.unit_price ORDER BY MIN(oi.id)");
  $itemQuery->execute([$orderId]);
  $items=$itemQuery->fetchAll();

  $pageTitle=$printType==='bill'?'Running bill':'Customer receipt';
  $printedAt=$printType==='receipt' && $order['payment_time']
    ? $order['payment_time']
    : ($printType==='bill' && $order['bill_requested_at']?$order['bill_requested_at']:$order['created_at']);
  $waiterDisplay=$order['waiter_name'];
  if(trim((string)$order['order_note'])!==''){ $noteLines[]=trim((string)$order['order_note']); }
  $extraNotes=$pdo->prepare("SELECT batch_note FROM order_batches WHERE order_id=? AND batch_note<>'' ORDER BY batch_number ASC");
  $extraNotes->execute([$orderId]);
  foreach($extraNotes->fetchAll() as $extra){
    $note=trim((string)$extra['batch_note']);
    if($note!=='' && !in_array($note,$noteLines,true)){ $noteLines[]=$note; }
  }
}

$backUrl='cashier.php'.($order['status']==='paid'?'?view=paid#paid-orders':'?view=pending#pending-orders');
$printerStatus=$_SESSION['cashier_printer_status']??null;
unset($_SESSION['cashier_printer_status']);
$skipBrowserAutoPrint=($printType==='receipt' && is_array($printerStatus) && !empty($printerStatus['sent']));
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?=h($pageTitle)?> · Order #<?=$orderId?></title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="app.css?v=20261203-running-bill" rel="stylesheet"></head>
<body class="print-page">
<main class="print-layout">
  <div class="print-actions">
    <a class="btn btn-outline-primary" href="<?=h($backUrl)?>">Back to cashier</a>
    <button class="btn btn-primary" type="button" onclick="window.print()">Print <?=h($pageTitle)?></button>
    <p class="print-help"><?=is_array($printerStatus) && !empty($printerStatus['message'])?h($printerStatus['message']):'Choose the appropriate printer in the browser print dialog.'?></p>
  </div>
  <article class="print-ticket">
    <header class="print-brand"><strong>Timusan</strong><span>A CLASSIC TASTE</span></header>
    <div class="print-document-title"><?=h($pageTitle)?></div>
    <div class="print-order-number">ORDER #<?=$orderId?><?php if($selectedBatch!==null && (int)$selectedBatch['batch_number']>1):?> · ADDITION #<?=(int)$selectedBatch['batch_number']?><?php endif;?></div>
    <div class="print-meta">
      <div><span>Date</span><strong><?=h(date('M j, Y g:i A',strtotime($printedAt)))?></strong></div>
      <div><span>Table</span><strong><?=h($order['table_name']??'Takeout')?></strong></div>
      <div><span>Waiter</span><strong><?=h($waiterDisplay)?></strong></div>
      <?php if($printType==='receipt'):?><div><span>Cashier</span><strong><?=h($order['cashier_name']??'—')?></strong></div><?php endif;?>
    </div>
    <?php if($noteLines):?><div class="print-order-note"><strong>Order instructions</strong><?php foreach($noteLines as $noteLine):?><p><?=h($noteLine)?></p><?php endforeach;?></div><?php endif;?>
    <div class="print-items">
      <?php foreach($items as $item):?>
      <div class="print-item">
        <div class="print-item-line"><strong><?= (int)$item['quantity']?> × <?=h($item['name'])?></strong><?php if(in_array($printType,['receipt','bill'],true)):?><span>₱<?=number_format((float)$item['line_total'],2)?></span><?php endif;?></div>
        <?php if(trim((string)$item['item_note'])!==''):?><div class="print-item-note"><strong>Note:</strong> <?=h($item['item_note'])?></div><?php endif;?>
      </div>
      <?php endforeach;?>
    </div>
    <?php if(in_array($printType,['receipt','bill'],true)):?>
    <div class="print-totals">
      <div><span><?=$printType==='bill'?'Running total':'Total'?></span><strong>₱<?=number_format((float)$order['total'],2)?></strong></div>
      <?php if($printType==='receipt'):?>
      <div><span>Received</span><span>₱<?=number_format((float)$order['amount_received'],2)?></span></div>
      <div><span>Change</span><span>₱<?=number_format((float)$order['change_amount'],2)?></span></div>
      <div><span>Payment</span><span><?=h(strtoupper((string)$order['payment_method']))?></span></div>
      <?php endif;?>
    </div>
    <?php if($printType==='bill'):?><p class="print-bill-note">Running bill only — payment has not been recorded.</p><?php else:?>
    <p class="print-thanks">Thank you for dining with us!</p>
    <?php endif;?>
    <?php else:?>
    <p class="print-kitchen-footer"><?=($selectedBatch!==null && (int)$selectedBatch['batch_number']>1)?'Please prepare this additional order.':'Please prepare this order.'?></p>
    <?php endif;?>
  </article>
</main>
<?php if(!$skipBrowserAutoPrint):?><script>window.addEventListener('load',function(){window.print();});</script><?php endif;?>
</body></html>
