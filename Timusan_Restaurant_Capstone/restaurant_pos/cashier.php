<?php
require_once __DIR__.'/includes/db.php'; require_once __DIR__.'/includes/auth.php'; require_once __DIR__.'/includes/table_availability.php'; require_once __DIR__.'/includes/order_batches.php'; require_once __DIR__.'/includes/receipt_printer.php'; require_roles(['admin','cashier']);
ensure_order_batch_schema($pdo);
ensure_order_cancel_schema($pdo);
if(($_GET['action']??'')==='live_fingerprint'){
  header('Content-Type: application/json; charset=utf-8');
  $row=$pdo->query("SELECT COUNT(DISTINCT o.id) AS order_count,COALESCE(MAX(o.id),0) AS max_order_id,COALESCE(SUM(o.total),0) AS sum_total,COALESCE(SUM(o.bill_requested),0) AS bill_req_count,(SELECT COUNT(*) FROM order_batches ob JOIN orders o2 ON o2.id=ob.order_id WHERE o2.status IN ('open','submitted')) AS batch_count,(SELECT COALESCE(SUM(ob.kitchen_printed),0) FROM order_batches ob JOIN orders o2 ON o2.id=ob.order_id WHERE o2.status IN ('open','submitted')) AS printed_count FROM orders o WHERE o.status IN ('open','submitted')")->fetch();
  $fp=implode('|',[$row['order_count'],$row['max_order_id'],$row['sum_total'],$row['bill_req_count'],$row['batch_count'],$row['printed_count']]);
  echo json_encode(['fingerprint'=>$fp]);
  exit;
}
$msg='';
$msgType='info';
$cashierFlash=$_SESSION['cashier_flash']??'';
unset($_SESSION['cashier_flash']);
$requestedView=$_GET['view']??'';
$isAdmin=$_SESSION['user']['role']==='admin';
$availableCashierViews=['tables','pending','paid'];
$cashierView=in_array($requestedView,$availableCashierViews,true)?$requestedView:'pending';
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['pay_order'])){
  verify_csrf_or_fail();
  $oid=filter_var($_POST['pay_order']??null,FILTER_VALIDATE_INT);
  $received=(float)($_POST['amount_received']??0);
  $rawMethod=is_scalar($_POST['payment_method']??null)?(string)$_POST['payment_method']:'cash';
  $method=in_array($rawMethod,['cash','gcash','card','other'],true)?$rawMethod:'cash';
  if($oid===false || $oid<1){
    $msg='Invalid order selected.'; $msgType='danger';
  } else {
    $pdo->beginTransaction();
    try{
      $s=$pdo->prepare("SELECT * FROM orders WHERE id=? AND status='submitted' FOR UPDATE");$s->execute([$oid]);$o=$s->fetch();
      if(!$o)throw new Exception('Order is no longer payable.');
      if($received < (float)$o['total'])throw new Exception('Amount received is less than the bill.');
      $p=$pdo->prepare("INSERT INTO payments(order_id,amount_received,change_amount,payment_method,cashier_id) VALUES(?,?,?,?,?)");
      $p->execute([$oid,$received,$received-$o['total'],$method,$_SESSION['user']['id']]);
      $lines=$pdo->prepare("SELECT oi.product_id,oi.quantity,r.ingredient_id,r.quantity_per_serving FROM order_items oi JOIN recipes r ON r.product_id=oi.product_id WHERE oi.order_id=?");
      $lines->execute([$oid]);$deductions=[];
      foreach($lines as $l){$iid=(int)$l['ingredient_id'];$q=$l['quantity']*$l['quantity_per_serving'];$deductions[$iid]=($deductions[$iid]??0)+$q;}
      foreach($deductions as $iid=>$q){
        $up=$pdo->prepare("UPDATE ingredients SET current_stock=current_stock-? WHERE id=?");$up->execute([$q,$iid]);
        $mv=$pdo->prepare("INSERT INTO inventory_movements(ingredient_id,movement_type,quantity_change,reference_text,recorded_by) VALUES(?,'sale_deduction',?,?,?)");
        $mv->execute([$iid,-$q,"Order #$oid",$_SESSION['user']['id']]);
        $dc=$pdo->prepare("INSERT INTO daily_consumption(ingredient_id,consumption_date,quantity,source) VALUES(?,CURDATE(),?,'paid_order') ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)");
        $dc->execute([$iid,$q]);
      }
      $lowAlerts=[];
      if($deductions){
        $ids=array_keys($deductions);
        $ph=implode(',',array_fill(0,count($ids),'?'));
        $chk=$pdo->prepare("SELECT name,unit,current_stock FROM ingredients WHERE id IN ($ph) AND current_stock<=reorder_level ORDER BY name");
        $chk->execute($ids);
        foreach($chk->fetchAll() as $low){
          $lowAlerts[]=$low['name'].' ('.number_format((float)$low['current_stock'],3).' '.$low['unit'].')';
        }
      }
      $pdo->prepare("UPDATE orders SET status='paid',paid_at=NOW() WHERE id=?")->execute([$oid]);
      if($o['table_id'])$pdo->prepare("UPDATE dining_tables SET status='available' WHERE id=?")->execute([$o['table_id']]);
      log_audit($pdo,'payment_recorded','Order #'.$oid.' · ₱'.number_format((float)$o['total'],2).' · '.$method);
      $pdo->commit();

      $receiptOrderQuery=$pdo->prepare("SELECT o.id,o.total,t.table_name,waiter.full_name AS waiter_name,cashier.full_name AS cashier_name,p.amount_received,p.change_amount,p.payment_method,p.paid_at FROM orders o LEFT JOIN dining_tables t ON t.id=o.table_id JOIN users waiter ON waiter.id=o.waiter_id JOIN payments p ON p.order_id=o.id JOIN users cashier ON cashier.id=p.cashier_id WHERE o.id=?");
      $receiptOrderQuery->execute([$oid]);
      $receiptOrder=$receiptOrderQuery->fetch() ?: ['id'=>$oid,'total'=>$o['total'],'table_name'=>null,'waiter_name'=>'','cashier_name'=>$_SESSION['user']['name'],'amount_received'=>$received,'change_amount'=>$received-$o['total'],'payment_method'=>$method,'paid_at'=>date('Y-m-d H:i:s')];
      $receiptItemsQuery=$pdo->prepare("SELECT p.name,SUM(oi.quantity) AS quantity,SUM(oi.line_total) AS line_total FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=? GROUP BY oi.product_id,p.name,oi.item_note,oi.unit_price ORDER BY MIN(oi.id)");
      $receiptItemsQuery->execute([$oid]);
      $receiptItems=$receiptItemsQuery->fetchAll();

      $openDrawer=($method==='cash');
      $printerStatus=send_receipt_and_open_drawer($receiptOrder,$receiptItems,$openDrawer);
      $_SESSION['cashier_printer_status']=$printerStatus;
      if(!empty($printerStatus['sent']) && $openDrawer){
        log_audit($pdo,'cash_drawer_signal','Order #'.$oid.' · ESC/POS receipt printed & cash drawer opened');
      }

      if($lowAlerts){
        $_SESSION['cashier_flash']='Payment for Order #'.$oid.' recorded. Restock / recount needed: '.implode(', ',$lowAlerts);
      }
      header('Location: print_order.php?type=receipt&order_id='.$oid.'&drawer='.($openDrawer?'1':'0'), true, 303);
      exit;
    }catch(Throwable $e){$pdo->rollBack();$msg=$e->getMessage();$msgType='danger';}
  }
}
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['cancel_order'])){
  verify_csrf_or_fail();
  $oid=filter_var($_POST['cancel_order']??null,FILTER_VALIDATE_INT);
  $reason=is_scalar($_POST['cancel_reason']??null)?trim((string)$_POST['cancel_reason']):'';
  if($oid===false || $oid<1 || preg_match('/\A.{1,255}\z/us',$reason)!==1){
    $msg='Enter a valid cancellation reason (1–255 characters).'; $msgType='danger';
  } else {
    $pdo->beginTransaction();
    try{
      $s=$pdo->prepare("SELECT * FROM orders WHERE id=? AND status IN ('open','submitted') FOR UPDATE");$s->execute([$oid]);$o=$s->fetch();
      if(!$o){ throw new DomainException('Order is no longer cancellable.'); }
      $pdo->prepare("UPDATE orders SET status='cancelled',cancelled_at=NOW(),cancelled_by=?,cancel_reason=?,bill_requested=0 WHERE id=?")->execute([$_SESSION['user']['id'],$reason,$oid]);
      if($o['table_id']){
        $other=$pdo->prepare("SELECT COUNT(*) FROM orders WHERE table_id=? AND status IN ('open','submitted') AND id<>?");
        $other->execute([$o['table_id'],$oid]);
        if((int)$other->fetchColumn()===0){
          $pdo->prepare("UPDATE dining_tables SET status='available' WHERE id=?")->execute([$o['table_id']]);
        }
      }
      log_audit($pdo,'order_cancelled','Order #'.$oid.' cancelled · '.$reason);
      $pdo->commit();
      $msg="Order #$oid was cancelled and its table was freed."; $msgType='success';
    }catch(DomainException $e){
      $pdo->rollBack(); $msg=$e->getMessage(); $msgType='danger';
    }catch(Throwable $e){
      $pdo->rollBack(); $msg='Could not cancel order.'; $msgType='danger';
    }
  }
}
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['void_order'])){
  verify_csrf_or_fail();
  if(!$isAdmin){ http_response_code(403); exit('Only administrators can void paid orders.'); }
  $oid=filter_var($_POST['void_order']??null,FILTER_VALIDATE_INT);
  $reason=is_scalar($_POST['void_reason']??null)?trim((string)$_POST['void_reason']):'';
  if($oid===false || $oid<1 || preg_match('/\A.{1,255}\z/us',$reason)!==1){
    $msg='Enter a valid void reason (1–255 characters).'; $msgType='danger';
  } else {
    $pdo->beginTransaction();
    try{
      $s=$pdo->prepare("SELECT o.*,p.paid_at AS payment_paid_at FROM orders o JOIN payments p ON p.order_id=o.id WHERE o.id=? AND o.status='paid' FOR UPDATE");
      $s->execute([$oid]); $o=$s->fetch();
      if(!$o){ throw new DomainException('Only paid orders can be voided.'); }
      $dedStmt=$pdo->prepare("SELECT ingredient_id,SUM(quantity_change) AS qty FROM inventory_movements WHERE movement_type='sale_deduction' AND reference_text=? GROUP BY ingredient_id");
      $dedStmt->execute(["Order #$oid"]);
      foreach($dedStmt->fetchAll() as $ded){
        $restore=-(float)$ded['qty'];
        if($restore>0){
          $iid=(int)$ded['ingredient_id'];
          $pdo->prepare("UPDATE ingredients SET current_stock=current_stock+? WHERE id=?")->execute([$restore,$iid]);
          $pdo->prepare("INSERT INTO inventory_movements(ingredient_id,movement_type,quantity_change,reference_text,recorded_by) VALUES(?,'reversal',?,?,?)")->execute([$iid,$restore,"Void Order #$oid",$_SESSION['user']['id']]);
          $pdo->prepare("UPDATE daily_consumption SET quantity=GREATEST(0,quantity-?) WHERE ingredient_id=? AND consumption_date=DATE(?)")->execute([$restore,$iid,$o['payment_paid_at']]);
        }
      }
      $voidReason=mb_substr('VOID: '.$reason,0,255);
      $pdo->prepare("UPDATE orders SET status='cancelled',cancelled_at=NOW(),cancelled_by=?,cancel_reason=? WHERE id=?")->execute([$_SESSION['user']['id'],$voidReason,$oid]);
      log_audit($pdo,'order_voided','Order #'.$oid.' voided · '.$reason);
      $pdo->commit();
      $msg="Order #$oid was voided and its ingredient stock and daily consumption were reversed."; $msgType='success';
    }catch(DomainException $e){
      $pdo->rollBack(); $msg=$e->getMessage(); $msgType='danger';
    }catch(Throwable $e){
      $pdo->rollBack(); $msg='Could not void order.'; $msgType='danger';
    }
  }
}
$orders=[];
$paidOrders=[];
$tableAvailability=[];
$databaseClock=$pdo->query("SELECT CURRENT_DATE AS local_date,DATE_FORMAT(CURRENT_TIMESTAMP,'%Y-%m-%dT%H:%i') AS local_now")->fetch();
$defaultPaymentFrom=$databaseClock['local_date'].'T00:00';
$defaultPaymentTo=$databaseClock['local_now'];
$requestedPaymentFrom=$isAdmin?($_GET['from_datetime']??$defaultPaymentFrom):$defaultPaymentFrom;
$requestedPaymentTo=$isAdmin?($_GET['to_datetime']??$defaultPaymentTo):$defaultPaymentTo;
$paymentFromInput=is_string($requestedPaymentFrom)?$requestedPaymentFrom:$defaultPaymentFrom;
$paymentToInput=is_string($requestedPaymentTo)?$requestedPaymentTo:$defaultPaymentTo;
$paymentRangeError='';
if($cashierView==='pending'){
  $orders=$pdo->query("SELECT o.*,t.table_name,u.full_name,EXISTS(SELECT 1 FROM order_batches ob WHERE ob.order_id=o.id AND ob.batch_number>1 AND ob.kitchen_printed=0) AS has_unprinted_addition,(SELECT COUNT(*) FROM order_batches ob WHERE ob.order_id=o.id) AS batch_count FROM orders o LEFT JOIN dining_tables t ON t.id=o.table_id JOIN users u ON u.id=o.waiter_id WHERE o.status='submitted' ORDER BY o.bill_requested DESC,has_unprinted_addition DESC,o.created_at ASC")->fetchAll();
}
if($cashierView==='paid'){
  if(!is_string($requestedPaymentFrom) || !is_string($requestedPaymentTo)){
    $paymentRangeError='Enter a valid start and end date/time.';
  } else {
    $utc=new DateTimeZone('UTC');
    $paymentFrom=DateTime::createFromFormat('!Y-m-d\TH:i',$paymentFromInput,$utc);
    $paymentTo=DateTime::createFromFormat('!Y-m-d\TH:i',$paymentToInput,$utc);
    if(!$paymentFrom || !$paymentTo || $paymentFrom->format('Y-m-d\TH:i')!==$paymentFromInput || $paymentTo->format('Y-m-d\TH:i')!==$paymentToInput){
      $paymentRangeError='Enter valid start and end date/time values.';
    } elseif($paymentFromInput>$paymentToInput){
      $paymentRangeError='The start date/time must be before or equal to the end date/time.';
    } else {
      $paymentQuery=$pdo->prepare("SELECT p.id AS payment_id,p.paid_at,DATE_FORMAT(p.paid_at,'%b %e, %Y %l:%i:%s %p') AS paid_at_display,p.amount_received,p.change_amount,p.payment_method,o.id,o.total,o.status AS order_status,o.cancel_reason,t.table_name,waiter.full_name AS waiter_name,cashier.full_name AS cashier_name FROM payments p JOIN orders o ON o.id=p.order_id LEFT JOIN dining_tables t ON t.id=o.table_id JOIN users waiter ON waiter.id=o.waiter_id JOIN users cashier ON cashier.id=p.cashier_id WHERE p.paid_at>=? AND p.paid_at<DATE_ADD(?,INTERVAL 1 MINUTE) ORDER BY p.paid_at DESC,p.id DESC");
      $paymentQuery->execute([$paymentFrom->format('Y-m-d H:i:s'),$paymentTo->format('Y-m-d H:i:s')]);
      $paidOrders=$paymentQuery->fetchAll();
    }
  }
}
if($cashierView==='tables'){
  $tableAvailability=load_dining_table_availability($pdo);
}
$tableGroups=[];
foreach($tableAvailability as $table){ $tableGroups[$table['table_group']][]=$table; }
$cashierTitles=[
  'tables'=>['Table Availability','Check which restaurant tables are available or occupied.'],
  'pending'=>['Order Awaiting Payment','Review submitted orders, print running bills or kitchen tickets, and record payments.'],
  'paid'=>['Recent Orders','Review today\'s paid orders; administrators can search past transactions by date and time.']
];
$cashierSections=[
  'tables'=>['Table Availability','table-availability'],
  'pending'=>['Order Awaiting Payment','pending-orders'],
  'paid'=>['Recent Orders','paid-orders']
];
[$cashierTitle,$cashierDescription]=$cashierTitles[$cashierView];
require __DIR__.'/includes/header.php';
?>
<div class="app-page-head"><div><span class="app-page-kicker">Payments</span><h1><?=h($cashierTitle)?></h1><p><?=h($cashierDescription)?></p></div><?php if($cashierView==='pending'):?><span class="badge rounded-pill text-bg-warning px-3 py-2"><?=count($orders)?> orders awaiting payment</span><?php endif;?></div>
<?php if($cashierFlash):?><div class="alert alert-warning" role="status"><?=h($cashierFlash)?></div><?php endif;?>
<?php if($msg):?><div class="alert alert-<?=h($msgType)?>" role="status"><?=h($msg)?></div><?php endif;?>
<?php if(in_array($cashierView,['pending','tables'],true)):?>
<div id="cashier-live-banner" class="alert alert-info d-none d-flex flex-wrap align-items-center justify-content-between gap-2" role="status">
  <span>New order, addition, or bill update received.</span>
  <button class="btn btn-sm btn-primary" type="button" onclick="window.location.reload()">Refresh now</button>
</div>
<?php endif;?>
<nav class="dashboard-tabset mt-4" aria-label="Cashier sections">
  <ul class="nav nav-tabs app-dashboard-tabs">
    <?php foreach($cashierSections as $view=>$section):?>
      <?php $isActive=$cashierView===$view;$sectionUrl='cashier.php?view='.$view.'#'.$section[1];?>
      <li class="nav-item"><a class="nav-link <?=$isActive?'active':''?>" href="<?=h($sectionUrl)?>" <?=$isActive?'aria-current="page"':''?>><?=h($section[0])?></a></li>
    <?php endforeach;?>
  </ul>
</nav>
<?php if($cashierView==='tables'):?>
<section class="table-status-board mb-4" id="table-availability" aria-labelledby="table-status-title">
  <div class="table-status-heading">
    <div><h2 id="table-status-title">Table availability</h2><p>Open and unpaid orders keep a table occupied. Updates automatically every 2 seconds. <span class="badge text-bg-success ms-1">Live sync</span></p></div>
    <div class="table-status-legend" aria-label="Table status legend">
      <span><span class="table-status-dot is-available" aria-hidden="true"></span>Available</span>
      <span><span class="table-status-dot is-partial" aria-hidden="true"></span>Partially occupied</span>
      <span><span class="table-status-dot is-occupied" aria-hidden="true"></span>Occupied</span>
    </div>
  </div>
  <?php foreach($tableGroups as $groupName=>$groupTables):?><div class="table-status-group"><h3><?=h($groupName)?></h3><div class="table-status-grid">
    <?php foreach($groupTables as $table):$statusClass=$table['is_available']?'available':($table['availability_label']==='Partially occupied'?'partial':'occupied');?>
      <article class="table-status-card is-<?=$statusClass?>"><div><strong><?=h($table['display_name'])?></strong><span><?=h($table['capacity_label'])?></span></div><span class="table-status-pill is-<?=$statusClass?>"><span class="table-status-dot is-<?=$statusClass?>" aria-hidden="true"></span><?=h($table['availability_label'])?></span></article>
    <?php endforeach;?>
  </div></div><?php endforeach;?>
</section>
<?php endif;?>
<?php if($cashierView==='pending'):?>
<section class="cashier-queue-section" id="pending-orders" aria-labelledby="pending-orders-title">
  <div class="cashier-queue-heading">
    <div><span class="cashier-queue-kicker">Payment queue</span><h2 id="pending-orders-title">Order Awaiting Payment</h2><p>Requested bills are prioritized. Updates automatically every 2 seconds. <span class="badge text-bg-success ms-1">Live sync</span></p></div>
    <span class="cashier-queue-count"><?=count($orders)?> <?=count($orders)===1?'order':'orders'?></span>
  </div>
  <?php if(!$orders):?><div class="cashier-queue-empty">No orders are waiting for payment.</div><?php else:?>
  <div class="cashier-order-list">
    <?php foreach($orders as $o):?>
    <?php
      $batchQuery=$pdo->prepare("SELECT ob.*,u.full_name AS waiter_name FROM order_batches ob JOIN users u ON u.id=ob.waiter_id WHERE ob.order_id=? ORDER BY ob.batch_number ASC");
      $batchQuery->execute([$o['id']]);
      $orderBatches=$batchQuery->fetchAll();

      $itemQuery=$pdo->prepare("SELECT p.name,oi.batch_id,oi.quantity,oi.item_note FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=? ORDER BY oi.id");
      $itemQuery->execute([$o['id']]);
      $orderItems=$itemQuery->fetchAll();

      $itemsByBatch=[];
      $unbatchedItems=[];
      foreach($orderItems as $item){
        if($item['batch_id']!==null){ $itemsByBatch[(int)$item['batch_id']][]=$item; }
        else { $unbatchedItems[]=$item; }
      }
      if($unbatchedItems && $orderBatches){
        $firstBatchId=(int)$orderBatches[0]['id'];
        $itemsByBatch[$firstBatchId]=array_merge($unbatchedItems,$itemsByBatch[$firstBatchId]??[]);
      }
      $unprintedAdditions=array_values(array_filter($orderBatches,static function(array $batch): bool {
        return (int)$batch['batch_number']>1 && (int)$batch['kitchen_printed']===0;
      }));
      $hasMultipleBatches=count($orderBatches)>1;
    ?>
    <article class="cashier-order-card<?=!empty($o['has_unprinted_addition'])?' is-has-addition':''?>">
      <header class="cashier-order-card-header">
        <div>
          <div class="cashier-order-badges"><span class="cashier-order-number">Order #<?=$o['id']?></span><?php if((int)$o['bill_requested']===1):?><span class="cashier-bill-flag is-requested">Bill requested</span><?php else:?><span class="cashier-bill-flag">Awaiting bill request</span><?php endif;?><?php if(!empty($o['has_unprinted_addition'])):?><span class="cashier-bill-flag is-addition">Additional order · Print to kitchen</span><?php elseif($hasMultipleBatches):?><span class="cashier-bill-flag"><?=count($orderBatches)?> rounds combined</span><?php endif;?></div>
          <p><?=h($o['table_name']??'Takeout')?> <span aria-hidden="true">·</span> <?=h($o['full_name'])?> <span aria-hidden="true">·</span> <?=h(date('M j, Y g:i A',strtotime($o['created_at'])))?></p>
        </div>
        <div class="cashier-order-total"><span>Running total</span><strong>₱<?=number_format((float)$o['total'],2)?></strong></div>
      </header>
      <div class="cashier-order-card-body">
        <div class="cashier-order-details">
          <h3>Order details</h3>
          <?php if($hasMultipleBatches):?>
            <div class="cashier-batch-list">
              <?php foreach($orderBatches as $batch):
                $batchItems=$itemsByBatch[(int)$batch['id']]??[];
                $isAddition=(int)$batch['batch_number']>1;
                $isKitchenPrinted=(int)$batch['kitchen_printed']===1;
              ?>
              <div class="cashier-batch-group<?=($isAddition && !$isKitchenPrinted)?' is-unprinted':''?>">
                <div class="cashier-batch-head">
                  <div>
                    <strong><?=$isAddition?'Additional order #'.(int)$batch['batch_number']:'Initial order'?></strong>
                    <span class="cashier-batch-meta"><?=h(date('g:i A',strtotime($batch['created_at'])))?> · <?=h($batch['waiter_name'])?></span>
                  </div>
                  <div class="cashier-batch-actions">
                    <span class="cashier-kitchen-status <?=$isKitchenPrinted?'is-printed':'is-pending'?>"><?=$isKitchenPrinted?'Sent to kitchen':'New · Kitchen pending'?></span>
                    <a class="btn btn-sm <?=(!$isKitchenPrinted && $isAddition)?'btn-warning':'btn-outline-secondary'?>" href="print_order.php?type=kitchen&amp;order_id=<?=$o['id']?>&amp;batch_id=<?=$batch['id']?>" target="_blank" rel="noopener"><?=$isAddition?'Print addition':'Kitchen ticket'?></a>
                  </div>
                </div>
                <?php if(trim((string)$batch['batch_note'])!==''):?><div class="cashier-order-note"><strong>Instructions:</strong> <?=h($batch['batch_note'])?></div><?php endif;?>
                <div class="cashier-order-items">
                  <?php foreach($batchItems as $item):?>
                  <div class="cashier-order-line"><div><strong><?= (int)$item['quantity']?> × <?=h($item['name'])?></strong><?php if(trim((string)$item['item_note'])!==''):?><span class="cashier-item-note">Older item note: <?=h($item['item_note'])?></span><?php endif;?></div></div>
                  <?php endforeach;?>
                </div>
              </div>
              <?php endforeach;?>
            </div>
          <?php else:?>
            <?php if(trim((string)$o['order_note'])!==''):?><div class="cashier-order-note"><strong>Whole-order instructions:</strong> <?=h($o['order_note'])?></div><?php endif;?>
            <div class="cashier-order-items">
              <?php foreach($orderItems as $item):?>
              <div class="cashier-order-line"><div><strong><?= (int)$item['quantity']?> × <?=h($item['name'])?></strong><?php if(trim((string)$item['item_note'])!==''):?><span class="cashier-item-note">Older item note: <?=h($item['item_note'])?></span><?php endif;?></div></div>
              <?php endforeach;?>
            </div>
          <?php endif;?>
        </div>
        <div class="cashier-order-payment">
          <h3>Payment</h3>
          <?php $isBillReq=(int)$o['bill_requested']===1;?>
          <button
            class="btn <?=$isBillReq?'btn-success':'btn-outline-success'?> w-100 mb-2 js-open-pay-modal"
            type="button"
            data-bs-toggle="modal"
            data-bs-target="#cashierPayModal"
            data-order-id="<?=$o['id']?>"
            data-order-table="<?=h($o['table_name']??'Takeout')?>"
            data-order-total="<?=h(number_format((float)$o['total'],2,'.',''))?>"
          ><?=$isBillReq?'Pay (Bill Requested)':'Pay'?></button>
          <p class="small text-muted mb-2">Confirming payment prints the receipt and triggers the cash drawer for cash sales.</p>
          <div class="cashier-order-print-actions">
            <?php foreach($unprintedAdditions as $pendingAddition):?>
            <a class="btn btn-warning" href="print_order.php?type=kitchen&amp;order_id=<?=$o['id']?>&amp;batch_id=<?=$pendingAddition['id']?>" target="_blank" rel="noopener">Print addition #<?=(int)$pendingAddition['batch_number']?> to kitchen</a>
            <?php endforeach;?>
            <a class="btn btn-outline-primary" href="print_order.php?type=bill&amp;order_id=<?=$o['id']?>" target="_blank" rel="noopener"><?=((int)$o['bill_requested']===1)?'Print requested bill':'Print running bill'?></a>
            <a class="btn btn-outline-secondary" href="print_order.php?type=kitchen&amp;order_id=<?=$o['id']?>" target="_blank" rel="noopener"><?=$hasMultipleBatches?'Full kitchen ticket':'Kitchen ticket'?></a>
          </div>
          <form method="post" class="mt-3 pt-2 border-top d-flex gap-2 align-items-center">
            <?=csrf_field()?>
            <input type="hidden" name="cancel_order" value="<?=$o['id']?>">
            <label class="visually-hidden" for="cancel-reason-<?=$o['id']?>">Cancellation reason</label>
            <input id="cancel-reason-<?=$o['id']?>" class="form-control form-control-sm" name="cancel_reason" maxlength="255" placeholder="Reason for cancellation" required>
            <button class="btn btn-outline-danger btn-sm text-nowrap" type="submit" onclick="return confirm('Cancel this unpaid order? The table will be freed.')">Cancel order</button>
          </form>
        </div>
      </div>
    </article>
    <?php endforeach;?>
  </div>
  <?php endif;?>
</section>
<div class="modal fade" id="cashierPayModal" tabindex="-1" aria-labelledby="cashierPayModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content bg-white text-dark">
      <form method="post" id="cashier-pay-modal-form">
        <?=csrf_field()?>
        <input type="hidden" name="pay_order" id="pay-modal-order-id" value="">
        <div class="modal-header">
          <h3 class="modal-title h5 mb-0" id="cashierPayModalTitle">Confirm Payment</h3>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <div class="d-flex justify-content-between align-items-center p-3 rounded border bg-light mb-3">
            <div>
              <div class="small text-muted" id="pay-modal-meta">Order #—</div>
              <div class="fw-semibold">Calculated Total</div>
            </div>
            <strong class="fs-4 text-success" id="pay-modal-total-display">₱0.00</strong>
          </div>
          <div class="mb-3">
            <label class="form-label text-dark" for="pay-modal-method">Payment Method</label>
            <select id="pay-modal-method" class="form-select bg-white text-dark border-secondary-subtle" name="payment_method">
              <option value="cash">Cash (opens cash drawer)</option>
              <option value="gcash">GCash</option>
              <option value="card">Card</option>
              <option value="other">Other</option>
            </select>
          </div>
          <div class="mb-3">
            <div class="d-flex justify-content-between align-items-center mb-1">
              <label class="form-label text-dark mb-0" for="pay-modal-received">Amount Received (₱)</label>
              <button type="button" class="btn btn-link btn-sm p-0" id="pay-modal-exact-btn">Exact amount</button>
            </div>
            <input id="pay-modal-received" class="form-control bg-white text-dark border-secondary-subtle" type="number" name="amount_received" step=".01" min="0" required>
          </div>
          <div class="d-flex justify-content-between align-items-center p-2 px-3 rounded border bg-light">
            <span>Change</span>
            <strong id="pay-modal-change-display">₱0.00</strong>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-success" id="pay-modal-submit-btn">Confirm Payment &amp; Open Drawer</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif;?>
<?php if($cashierView==='paid'):?>
<section class="mt-4" id="paid-orders">
  <div class="app-section-head"><div><h2>Recent orders</h2><p><?=h($isAdmin?'Completed orders and their payments for the selected date and time range.':'Completed orders and payments recorded today. Past transaction history is available to administrators.')?></p></div></div>
  <?php if($isAdmin):?>
  <form method="get" action="cashier.php" class="row g-3 align-items-end mb-3 payment-history-filter">
    <input type="hidden" name="view" value="paid">
    <div class="col-sm-6 col-xl-4"><label class="form-label" for="payment-from">From</label><input class="form-control" id="payment-from" name="from_datetime" type="datetime-local" value="<?=h($paymentFromInput)?>" required></div>
    <div class="col-sm-6 col-xl-4"><label class="form-label" for="payment-to">To</label><input class="form-control" id="payment-to" name="to_datetime" type="datetime-local" value="<?=h($paymentToInput)?>" required></div>
    <div class="col-sm-6 col-xl-2"><button class="btn btn-primary w-100" type="submit">Show transactions</button></div>
    <div class="col-sm-6 col-xl-2"><a class="btn btn-outline-secondary w-100" href="cashier.php?view=paid#paid-orders">Today</a></div>
  </form>
  <?php endif;?>
  <?php if($paymentRangeError):?><div class="alert alert-danger" role="alert"><?=h($paymentRangeError)?></div>
  <?php elseif(!$paidOrders):?><div class="card"><div class="card-body text-muted">No completed orders were found in this date and time range.</div></div>
  <?php else:?>
  <div class="table-responsive"><table class="table table-striped align-middle"><thead><tr><th>Transaction</th><th>Paid at</th><th>Order</th><th>Table</th><th>Waiter</th><th>Cashier</th><th>Total</th><th>Received</th><th>Change</th><th>Method</th><th>Actions</th></tr></thead><tbody><?php foreach($paidOrders as $paid):$isVoided=$paid['order_status']==='cancelled';?><tr><td class="fw-semibold">#<?=$paid['payment_id']?></td><td><?=h($paid['paid_at_display'])?></td><td>#<?=$paid['id']?><?php if($isVoided):?> <span class="badge text-bg-danger">Voided</span><?php endif;?></td><td><?=h($paid['table_name']??'Takeout')?></td><td><?=h($paid['waiter_name'])?></td><td><?=h($paid['cashier_name'])?></td><td>₱<?=number_format((float)$paid['total'],2)?></td><td>₱<?=number_format((float)$paid['amount_received'],2)?></td><td>₱<?=number_format((float)$paid['change_amount'],2)?></td><td><?=h($paid['payment_method'])?></td><td><?php if($isVoided):?><div class="small text-muted"><?=h($paid['cancel_reason'])?></div><?php else:?><div class="d-flex flex-wrap gap-2 align-items-center"><a class="btn btn-outline-primary btn-sm" href="print_order.php?type=receipt&amp;order_id=<?=$paid['id']?>" target="_blank" rel="noopener">Print receipt</a><?php if($isAdmin):?><form method="post" class="d-flex gap-1 align-items-center"><?=csrf_field()?><input type="hidden" name="void_order" value="<?=$paid['id']?>"><input class="form-control form-control-sm" name="void_reason" maxlength="255" placeholder="Void reason" style="min-width:130px;" required><button class="btn btn-outline-danger btn-sm text-nowrap" type="submit" onclick="return confirm('Void this paid order? Stock and daily consumption for this order will be reversed.')">Void</button></form><?php endif;?></div><?php endif;?></td></tr><?php endforeach;?></tbody></table></div>
  <?php endif;?>
</section>
<?php endif;?>
<?php if(in_array($cashierView,['pending','tables'],true)):?>
<script>
(function(){
  let baseline=null;
  const banner=document.getElementById('cashier-live-banner');

  const payModal=document.getElementById('cashierPayModal');
  const payOrderIdInput=document.getElementById('pay-modal-order-id');
  const payMetaEl=document.getElementById('pay-modal-meta');
  const payTotalEl=document.getElementById('pay-modal-total-display');
  const payMethodEl=document.getElementById('pay-modal-method');
  const payReceivedEl=document.getElementById('pay-modal-received');
  const payChangeEl=document.getElementById('pay-modal-change-display');
  const payExactBtn=document.getElementById('pay-modal-exact-btn');
  const paySubmitBtn=document.getElementById('pay-modal-submit-btn');
  let activeOrderTotal=0;

  function updatePayCalculations(){
    const rec=parseFloat(payReceivedEl?payReceivedEl.value:'0');
    const change=!Number.isNaN(rec) && rec>=activeOrderTotal?(rec-activeOrderTotal):0;
    if(payChangeEl){ payChangeEl.textContent='₱'+change.toFixed(2); }
    if(paySubmitBtn && payMethodEl){
      paySubmitBtn.textContent=payMethodEl.value==='cash'?'Confirm Payment & Open Drawer':'Confirm Payment & Print Receipt';
    }
  }

  document.querySelectorAll('.js-open-pay-modal').forEach(function(btn){
    btn.addEventListener('click',function(){
      activeOrderTotal=parseFloat(btn.dataset.orderTotal||'0')||0;
      if(payOrderIdInput){ payOrderIdInput.value=btn.dataset.orderId||''; }
      if(payMetaEl){ payMetaEl.textContent='Order #'+(btn.dataset.orderId||'')+' · '+(btn.dataset.orderTable||'Takeout'); }
      if(payTotalEl){ payTotalEl.textContent='₱'+activeOrderTotal.toFixed(2); }
      if(payMethodEl){ payMethodEl.value='cash'; }
      if(payReceivedEl){
        payReceivedEl.min=activeOrderTotal.toFixed(2);
        payReceivedEl.value='';
      }
      updatePayCalculations();
    });
  });

  if(payMethodEl){
    payMethodEl.addEventListener('change',function(){
      if(payMethodEl.value!=='cash' && payReceivedEl && activeOrderTotal>0){
        payReceivedEl.value=activeOrderTotal.toFixed(2);
      }
      updatePayCalculations();
    });
  }
  if(payReceivedEl){ payReceivedEl.addEventListener('input',updatePayCalculations); }
  if(payExactBtn){
    payExactBtn.addEventListener('click',function(){
      if(payReceivedEl){ payReceivedEl.value=activeOrderTotal.toFixed(2); payReceivedEl.focus(); }
      updatePayCalculations();
    });
  }

  function isCashierTyping(){
    if(payModal && payModal.classList.contains('show')){ return true; }
    const inputs=document.querySelectorAll('.cashier-order-payment input, .cashier-order-payment textarea');
    for(let i=0;i<inputs.length;i++){
      const el=inputs[i];
      if(document.activeElement===el || (el.value && el.value.trim()!=='')){
        return true;
      }
    }
    return false;
  }

  async function checkUpdates(){
    try{
      const resp=await fetch('cashier.php?action=live_fingerprint',{cache:'no-store'});
      if(!resp.ok){ return; }
      const data=await resp.json();
      if(baseline===null){
        baseline=data.fingerprint;
        return;
      }
      if(data.fingerprint!==baseline){
        if(isCashierTyping()){
          if(banner){ banner.classList.remove('d-none'); }
        } else {
          window.location.reload();
        }
      }
    }catch(e){}
  }

  checkUpdates();
  setInterval(checkUpdates,2000);
})();
</script>
<?php endif;?>
<?php require __DIR__.'/includes/footer.php'; ?>
