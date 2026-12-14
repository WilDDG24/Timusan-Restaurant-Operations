<?php
require_once __DIR__.'/includes/db.php'; require_once __DIR__.'/includes/auth.php'; require_once __DIR__.'/includes/order_batches.php'; require_once __DIR__.'/includes/restock_list.php'; require_once __DIR__.'/includes/kitchen_ops.php'; require_login();
ensure_order_batch_schema($pdo);
ensure_kitchen_ops_schema($pdo);
$role=$_SESSION['user']['role'];
$userId=(int)$_SESSION['user']['id'];
$waiterRecentOrdersView=$role==='waiter' && ($_GET['view']??'')==='recent-orders';
$billRequestMessage='';
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['request_bill_order'])){
  verify_csrf_or_fail();
  if($role!=='waiter'){
    http_response_code(403);
    exit('Access denied for this role.');
  }
  $billOrderInput=$_POST['request_bill_order'];
  $billOrderId=is_scalar($billOrderInput)?filter_var((string)$billOrderInput,FILTER_VALIDATE_INT):false;
  if($billOrderId===false || $billOrderId<1){
    $billRequestMessage='Choose a valid order before requesting a bill.';
  } else {
    $request=$pdo->prepare("UPDATE orders SET bill_requested=1,bill_requested_at=NOW() WHERE id=? AND (waiter_id=? OR EXISTS (SELECT 1 FROM order_batches ob WHERE ob.order_id=orders.id AND ob.waiter_id=?)) AND status='submitted' AND bill_requested=0");
    $request->execute([(int)$billOrderId,$userId,$userId]);
    if($request->rowCount()===1){
      log_audit($pdo,'bill_requested','Bill requested for Order #'.(int)$billOrderId);
      $billRequestMessage="Bill requested for Order #$billOrderId. The cashier can now print its unified running bill.";
    } else {
      $ownedOrder=$pdo->prepare("SELECT status,bill_requested FROM orders WHERE id=? AND (waiter_id=? OR EXISTS (SELECT 1 FROM order_batches ob WHERE ob.order_id=orders.id AND ob.waiter_id=?))");
      $ownedOrder->execute([(int)$billOrderId,$userId,$userId]);
      $existingOrder=$ownedOrder->fetch();
      if(!$existingOrder){
        $billRequestMessage='That order was not found in your account.';
      } elseif($existingOrder['status']!=='submitted'){
        $billRequestMessage='A bill can only be requested for an order awaiting payment.';
      } elseif((int)$existingOrder['bill_requested']===1){
        $billRequestMessage="A bill has already been requested for Order #$billOrderId.";
      } else {
        $billRequestMessage='The bill request could not be saved. Refresh the page and try again.';
      }
    }
  }
}
$stats=[];
$waiterOrders=[]; $stockItems=[]; $recentMovements=[]; $adminLowStock=[]; $kitchenRecentRequests=[]; $teamAccountCount=0;
if($role==='waiter'){
  $stats=[
    'menu'=>(int)$pdo->query("SELECT COUNT(*) FROM products WHERE is_available=1")->fetchColumn()
  ];
  $todayOrders=$pdo->prepare("SELECT COUNT(*) FROM orders o WHERE (o.waiter_id=? OR EXISTS (SELECT 1 FROM order_batches ob WHERE ob.order_id=o.id AND ob.waiter_id=?)) AND DATE(o.created_at)=CURDATE()");
  $todayOrders->execute([$userId,$userId]);
  $openOrders=$pdo->prepare("SELECT COUNT(*) FROM orders o WHERE (o.waiter_id=? OR EXISTS (SELECT 1 FROM order_batches ob WHERE ob.order_id=o.id AND ob.waiter_id=?)) AND o.status='submitted'");
  $openOrders->execute([$userId,$userId]);
  $stats['today']=(int)$todayOrders->fetchColumn();
  $stats['open']=(int)$openOrders->fetchColumn();
  $recent=$pdo->prepare("SELECT o.id,o.status,o.total,o.created_at,o.bill_requested,t.table_name,(SELECT COUNT(*) FROM order_batches ob WHERE ob.order_id=o.id) AS batch_count FROM orders o LEFT JOIN dining_tables t ON t.id=o.table_id WHERE o.waiter_id=? OR EXISTS (SELECT 1 FROM order_batches ob WHERE ob.order_id=o.id AND ob.waiter_id=?) ORDER BY o.id DESC LIMIT 10");
  $recent->execute([$userId,$userId]);
  $waiterOrders=$recent->fetchAll();
} elseif($role==='cashier'){
  $stats['unpaid']=(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='submitted'")->fetchColumn();
  $paidToday=$pdo->query("SELECT COUNT(*),COALESCE(SUM(total),0) FROM orders WHERE status='paid' AND paid_at>=CURDATE()")->fetch(PDO::FETCH_NUM);
  $stats['paidToday']=(int)$paidToday[0];
  $stats['salesToday']=(float)$paidToday[1];
} elseif($role==='inventory'){
  $stats=[
    'ingredients'=>(int)$pdo->query("SELECT COUNT(*) FROM ingredients WHERE active=1")->fetchColumn(),
    'low'=>(int)$pdo->query("SELECT COUNT(*) FROM ingredients WHERE current_stock<=reorder_level AND active=1")->fetchColumn(),
    'movements'=>(int)$pdo->query("SELECT COUNT(*) FROM inventory_movements WHERE DATE(created_at)=CURDATE()")->fetchColumn(),
    'products'=>(int)$pdo->query("SELECT COUNT(*) FROM products WHERE is_available=1")->fetchColumn()
  ];
  $stockItems=$pdo->query("SELECT id,name,unit,current_stock,reorder_level FROM ingredients WHERE active=1 ORDER BY (current_stock<=reorder_level) DESC,name LIMIT 12")->fetchAll();
  $recentMovements=$pdo->query("SELECT m.created_at,m.movement_type,m.quantity_change,m.reference_text,i.name,i.unit FROM inventory_movements m JOIN ingredients i ON i.id=m.ingredient_id ORDER BY m.id DESC LIMIT 10")->fetchAll();
} elseif($role==='head_chef' || $role==='kitchen_staff'){
  $srFilterSql=$role==='kitchen_staff'?' WHERE sr.requested_by=?':'';
  $srParams=$role==='kitchen_staff'?[$userId]:[];
  $srCountsStmt=$pdo->prepare("SELECT
    SUM(CASE WHEN sr.status='pending' THEN 1 ELSE 0 END) AS pending_cnt,
    SUM(CASE WHEN sr.status='approved' THEN 1 ELSE 0 END) AS approved_cnt,
    SUM(CASE WHEN sr.status='rejected' THEN 1 ELSE 0 END) AS rejected_cnt
    FROM stock_requests sr".$srFilterSql);
  $srCountsStmt->execute($srParams);
  $srCounts=$srCountsStmt->fetch() ?: [];
  $stats=[
    'ingredients'=>(int)$pdo->query("SELECT COUNT(*) FROM ingredients WHERE active=1")->fetchColumn(),
    'low'=>(int)$pdo->query("SELECT COUNT(*) FROM ingredients WHERE current_stock<=reorder_level AND active=1")->fetchColumn(),
    'pr_pending'=>$role==='head_chef'?(int)$pdo->query("SELECT COUNT(*) FROM purchase_requests WHERE status='pending'")->fetchColumn():0,
    'sr_pending'=>(int)($srCounts['pending_cnt']??0),
    'sr_approved'=>(int)($srCounts['approved_cnt']??0),
    'sr_rejected'=>(int)($srCounts['rejected_cnt']??0)
  ];
  $krStmt=$pdo->prepare("
    SELECT sr.id, sr.status, sr.created_at, sl.name AS target_location_name, COUNT(sri.id) AS item_count
    FROM stock_requests sr
    LEFT JOIN storage_locations sl ON sl.id=sr.target_location_id
    LEFT JOIN stock_request_items sri ON sri.stock_request_id=sr.id
    $srFilterSql
    GROUP BY sr.id, sr.status, sr.created_at, sl.name
    ORDER BY FIELD(sr.status,'pending','approved','rejected'), sr.id DESC
    LIMIT 10
  ");
  $krStmt->execute($srParams);
  $kitchenRecentRequests=$krStmt->fetchAll();
} else {
  $stats=[
    'products'=>(int)$pdo->query("SELECT COUNT(*) FROM products")->fetchColumn(),
    'ingredients'=>(int)$pdo->query("SELECT COUNT(*) FROM ingredients")->fetchColumn(),
    'unpaid'=>(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='submitted'")->fetchColumn(),
    'low'=>(int)$pdo->query("SELECT COUNT(*) FROM ingredients WHERE current_stock<=reorder_level AND active=1")->fetchColumn()
  ];
  $adminLowStock=load_restock_ingredients($pdo);
  $stats['restock']=count($adminLowStock);
  $teamAccountCount=(int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
}
$dashboardTitles=[
  'admin'=>['Restaurant overview','System-wide performance and shortcuts to your management tools.'],
  'waiter'=>['Waiter POS','Start an order, add one whole-order customization note, and send it to the cashier.'],
  'cashier'=>['Cashier dashboard','Track the payment queue, take payments, and print kitchen tickets or customer receipts.'],
  'inventory'=>['Inventory dashboard','Monitor stock, record movements, and review ingredient demand predictions.'],
  'head_chef'=>['Head Chef workspace','Submit beginning stock purchase requests, manage stock room requisitions, and inspect storage containers.'],
  'kitchen_staff'=>['Kitchen Staff workspace','Request ingredients from the stock room and track Manager approvals.']
];
[$dashboardTitle,$dashboardDescription]=$dashboardTitles[$role]??$dashboardTitles['admin'];
require __DIR__.'/includes/header.php';
?>
<div class="app-page-head"><div><span class="app-page-kicker"><?=h($role)?> workspace</span><h1><?=h($dashboardTitle)?></h1><p><?=h($dashboardDescription)?></p></div><span class="badge rounded-pill text-bg-light border px-3 py-2 text-capitalize"><?=h($_SESSION['user']['name'])?></span></div>

<?php if($role==='waiter'):?>
<?php if($billRequestMessage):?><div class="alert alert-info" role="status"><?=h($billRequestMessage)?></div><?php endif;?>
<div class="row g-3">
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card"><div class="card-body"><div class="app-stat-label">Menu items available</div><div class="app-stat-value"><?=$stats['menu']?></div><div class="app-stat-caption">Ready to add to an order</div></div></div></div>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card app-stat-unpaid"><div class="card-body"><div class="app-stat-label">Your orders today</div><div class="app-stat-value"><?=$stats['today']?></div><div class="app-stat-caption">Orders you submitted today</div></div></div></div>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card app-stat-low"><div class="card-body"><div class="app-stat-label">Awaiting cashier</div><div class="app-stat-value"><?=$stats['open']?></div><div class="app-stat-caption">Your submitted orders not yet paid</div></div></div></div>
</div>
<section class="dashboard-tabset mt-4" aria-label="Waiter dashboard sections">
  <ul class="nav nav-tabs app-dashboard-tabs" role="tablist">
    <li class="nav-item" role="presentation"><button class="nav-link <?=$waiterRecentOrdersView?'':'active'?>" id="waiter-new-tab" data-bs-toggle="tab" data-bs-target="#waiter-new-panel" type="button" role="tab" aria-controls="waiter-new-panel" aria-selected="<?=$waiterRecentOrdersView?'false':'true'?>">New order</button></li>
    <li class="nav-item" role="presentation"><button class="nav-link <?=$waiterRecentOrdersView?'active':''?>" id="waiter-orders-tab" data-bs-toggle="tab" data-bs-target="#waiter-orders-panel" type="button" role="tab" aria-controls="waiter-orders-panel" aria-selected="<?=$waiterRecentOrdersView?'true':'false'?>">My recent orders</button></li>
  </ul>
  <div class="tab-content app-dashboard-tab-content">
    <div class="tab-pane fade <?=$waiterRecentOrdersView?'':'show active'?>" id="waiter-new-panel" role="tabpanel" aria-labelledby="waiter-new-tab" tabindex="0">
      <div class="dashboard-tab-intro"><div><h2>Start a guest order</h2><p>Choose an available table, add menu items, and include one customization note for the whole order.</p></div><a class="btn btn-primary" href="orders.php#new-order">Open waiter POS</a></div>
    </div>
    <div class="tab-pane fade <?=$waiterRecentOrdersView?'show active':''?>" id="waiter-orders-panel" role="tabpanel" aria-labelledby="waiter-orders-tab" tabindex="0">
      <div class="dashboard-tab-intro"><div><h2>My recent orders</h2><p>Only orders created by your waiter account are shown here.</p></div><a class="btn btn-outline-primary" href="orders.php">Start another order</a></div>
      <?php if($waiterOrders):?>
      <div class="table-responsive"><table class="table table-hover"><thead><tr><th>Order</th><th>Table</th><th>Status</th><th>Total</th><th>Created</th><th>Bill</th></tr></thead><tbody>
      <?php foreach($waiterOrders as $order):?><tr><td>#<?=$order['id']?><?php if((int)($order['batch_count']??0)>1):?> <span class="badge text-bg-light border"><?= (int)$order['batch_count']?> rounds</span><?php endif;?></td><td><?=h($order['table_name']??'No table')?></td><td><span class="badge text-bg-secondary"><?=h(ucfirst($order['status']))?></span></td><td>₱<?=number_format((float)$order['total'],2)?></td><td><?=h($order['created_at'])?></td><td><?php if($order['status']==='submitted'):?><?php if((int)$order['bill_requested']===1):?><span class="cashier-bill-flag is-requested">Requested</span><?php else:?><form method="post" action="dashboard.php?view=recent-orders#waiter-orders-panel"><?=csrf_field()?><input type="hidden" name="request_bill_order" value="<?=$order['id']?>"><button class="btn btn-sm btn-outline-primary" type="submit">Request bill</button></form><?php endif;?><?php else:?><span class="text-muted">—</span><?php endif;?></td></tr><?php endforeach;?>
      </tbody></table></div>
      <?php else:?><p class="dashboard-empty-state">You have not created any orders yet.</p><?php endif;?>
    </div>
  </div>
</section>

<?php elseif($role==='cashier'):?>
<div class="row g-3">
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card app-stat-unpaid"><div class="card-body"><div class="app-stat-label">Orders awaiting payment</div><div class="app-stat-value"><?=$stats['unpaid']?></div><div class="app-stat-caption">Submitted by waiters</div></div></div></div>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card"><div class="card-body"><div class="app-stat-label">Paid today</div><div class="app-stat-value"><?=$stats['paidToday']?></div><div class="app-stat-caption">Completed transactions</div></div></div></div>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card"><div class="card-body"><div class="app-stat-label">Sales today</div><div class="app-stat-value">₱<?=number_format($stats['salesToday'],2)?></div><div class="app-stat-caption">Total paid orders today</div></div></div></div>
</div>
<?php elseif($role==='inventory'):?>
<div class="row g-3">
  <div class="col-sm-6 col-xl-3"><div class="card app-stat-card"><div class="card-body"><div class="app-stat-label">Active ingredients</div><div class="app-stat-value"><?=$stats['ingredients']?></div><div class="app-stat-caption">Inventory records</div></div></div></div>
  <div class="col-sm-6 col-xl-3"><div class="card app-stat-card app-stat-low"><div class="card-body"><div class="app-stat-label">Low stock</div><div class="app-stat-value"><?=$stats['low']?></div><div class="app-stat-caption">At or below reorder level</div></div></div></div>
  <div class="col-sm-6 col-xl-3"><div class="card app-stat-card app-stat-unpaid"><div class="card-body"><div class="app-stat-label">Movements today</div><div class="app-stat-value"><?=$stats['movements']?></div><div class="app-stat-caption">Stock changes recorded today</div></div></div></div>
  <div class="col-sm-6 col-xl-3"><div class="card app-stat-card"><div class="card-body"><div class="app-stat-label">Available products</div><div class="app-stat-value"><?=$stats['products']?></div><div class="app-stat-caption">Items on the menu</div></div></div></div>
</div>
<section class="dashboard-tabset mt-4" aria-label="Inventory dashboard sections">
  <ul class="nav nav-tabs app-dashboard-tabs" role="tablist">
    <li class="nav-item" role="presentation"><button class="nav-link active" id="inventory-stock-tab" data-bs-toggle="tab" data-bs-target="#inventory-stock-panel" type="button" role="tab" aria-controls="inventory-stock-panel" aria-selected="true">Stock levels</button></li>
    <li class="nav-item" role="presentation"><button class="nav-link" id="inventory-movements-tab" data-bs-toggle="tab" data-bs-target="#inventory-movements-panel" type="button" role="tab" aria-controls="inventory-movements-panel" aria-selected="false">Recent movements</button></li>
    <li class="nav-item" role="presentation"><button class="nav-link" id="inventory-predictions-tab" data-bs-toggle="tab" data-bs-target="#inventory-predictions-panel" type="button" role="tab" aria-controls="inventory-predictions-panel" aria-selected="false">Predictions</button></li>
  </ul>
  <div class="tab-content app-dashboard-tab-content">
    <div class="tab-pane fade show active" id="inventory-stock-panel" role="tabpanel" aria-labelledby="inventory-stock-tab" tabindex="0">
      <div class="dashboard-tab-intro"><div><h2>Stock levels</h2><p>Low-stock ingredients appear first.</p></div><a class="btn btn-primary" href="inventory.php">Manage inventory</a></div>
      <?php if($stockItems):?><div class="table-responsive"><table class="table table-hover"><thead><tr><th>Ingredient</th><th>On hand</th><th>Reorder level</th><th>Status</th></tr></thead><tbody>
      <?php foreach($stockItems as $item):$isLow=(float)$item['current_stock']<=(float)$item['reorder_level'];?><tr><td><?=h($item['name'])?></td><td><?=number_format((float)$item['current_stock'],2)?> <?=h($item['unit'])?></td><td><?=number_format((float)$item['reorder_level'],2)?> <?=h($item['unit'])?></td><td><span class="badge <?=$isLow?'text-bg-warning':'text-bg-success'?>"><?=$isLow?'Low stock':'In stock'?></span></td></tr><?php endforeach;?>
      </tbody></table></div><?php else:?><p class="dashboard-empty-state">No active ingredients found.</p><?php endif;?>
    </div>
    <div class="tab-pane fade" id="inventory-movements-panel" role="tabpanel" aria-labelledby="inventory-movements-tab" tabindex="0">
      <div class="dashboard-tab-intro"><div><h2>Recent stock movements</h2><p>Latest recorded stock changes.</p></div><a class="btn btn-outline-primary" href="inventory.php">Open inventory</a></div>
      <?php if($recentMovements):?><div class="table-responsive"><table class="table table-hover"><thead><tr><th>Date</th><th>Ingredient</th><th>Movement</th><th>Quantity</th><th>Reference</th></tr></thead><tbody>
      <?php foreach($recentMovements as $movement):?><tr><td><?=h($movement['created_at'])?></td><td><?=h($movement['name'])?></td><td><?=h(ucwords(str_replace('_',' ',$movement['movement_type'])))?></td><td><?=number_format((float)$movement['quantity_change'],2)?> <?=h($movement['unit'])?></td><td><?=h($movement['reference_text']?:'—')?></td></tr><?php endforeach;?>
      </tbody></table></div><?php else:?><p class="dashboard-empty-state">No stock movements have been recorded yet.</p><?php endif;?>
    </div>
    <div class="tab-pane fade" id="inventory-predictions-panel" role="tabpanel" aria-labelledby="inventory-predictions-tab" tabindex="0">
      <div class="dashboard-tab-intro"><div><h2>Ingredient demand predictions</h2><p>Review forecasted demand and suggested restocking.</p></div><a class="btn btn-primary" href="predictions.php">Open predictions</a></div>
    </div>
  </div>
</section>

<?php elseif($role==='head_chef' || $role==='kitchen_staff'):?>
<div class="row g-3">
  <?php if($role==='head_chef'):?>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card app-stat-unpaid"><div class="card-body"><div class="app-stat-label">Pending purchase requests</div><div class="app-stat-value"><?=$stats['pr_pending']?></div><div class="app-stat-caption">Awaiting Manager approval</div></div></div></div>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card app-stat-unpaid"><div class="card-body"><div class="app-stat-label">Pending stock requests</div><div class="app-stat-value"><?=$stats['sr_pending']?></div><div class="app-stat-caption">Awaiting stock room release</div></div></div></div>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card app-stat-low"><div class="card-body"><div class="app-stat-label">Low-stock ingredients</div><div class="app-stat-value"><?=$stats['low']?></div><div class="app-stat-caption">Out of <?=$stats['ingredients']?> active ingredients</div></div></div></div>
  <?php else:?>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card app-stat-unpaid"><div class="card-body"><div class="app-stat-label">Pending approval</div><div class="app-stat-value"><?=$stats['sr_pending']?></div><div class="app-stat-caption">Waiting for Manager sign-off</div></div></div></div>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card"><div class="card-body"><div class="app-stat-label">Approved for release</div><div class="app-stat-value"><?=$stats['sr_approved']?></div><div class="app-stat-caption">Ready to get from stock room</div></div></div></div>
  <div class="col-sm-6 col-xl-4"><div class="card app-stat-card app-stat-low"><div class="card-body"><div class="app-stat-label">Rejected requests</div><div class="app-stat-value"><?=$stats['sr_rejected']?></div><div class="app-stat-caption">Declined stock room requests</div></div></div></div>
  <?php endif;?>
</div>
<div class="row g-3 mt-2">
  <?php if($role==='head_chef'):?>
  <div class="col-sm-6 col-lg-4"><a class="app-module-link" href="purchase_requests.php"><span class="app-module-icon">PO</span><strong>Purchase Requests</strong><span>Submit beginning stock or restock lists to the Manager.</span></a></div>
  <div class="col-sm-6 col-lg-4"><a class="app-module-link" href="inventory.php"><span class="app-module-icon">INV</span><strong>Inventory &amp; Containers</strong><span>Inspect chillers, freezers, and dry pantry racks.</span></a></div>
  <?php endif;?>
  <div class="col-sm-6 col-lg-4"><a class="app-module-link" href="stock_requests.php"><span class="app-module-icon">SR</span><strong>Request Stock Room Items</strong><span>Submit what you need from the stock room for Manager approval.</span></a></div>
</div>
<section class="card mt-4" aria-labelledby="kitchen-recent-requests-heading">
  <div class="card-body">
    <div class="dashboard-tab-intro mb-3">
      <div>
        <h2 id="kitchen-recent-requests-heading"><?=$role==='kitchen_staff'?'My recent stock room requests':'Recent stock room requests'?></h2>
        <p><?=$role==='kitchen_staff'?'Track your submitted stock room requisitions and print approved slips.':'Latest stock room requisitions across stations.'?></p>
      </div>
      <div class="d-flex flex-wrap gap-2">
        <?php if($role==='kitchen_staff'):?><a class="btn btn-outline-secondary" href="stock_requests.php?status=approved">View approved</a><?php endif;?>
        <a class="btn btn-primary" href="stock_requests.php">+ New stock request</a>
      </div>
    </div>
    <?php if(!$kitchenRecentRequests):?>
      <p class="dashboard-empty-state mb-0">No stock room requests submitted yet. Tap <strong>+ New stock request</strong> to request ingredients.</p>
    <?php else:?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead><tr><th>Requisition</th><th>Destination</th><th>Items</th><th>Status</th><th>Requested</th><th class="text-end">Slip</th></tr></thead>
          <tbody>
            <?php foreach($kitchenRecentRequests as $kr):?>
            <tr>
              <td class="fw-semibold">#<?=$kr['id']?></td>
              <td><?=h($kr['target_location_name']?:'General kitchen / station')?></td>
              <td><?=(int)$kr['item_count']?> item<?=(int)$kr['item_count']===1?'':'s'?></td>
              <td><span class="badge rounded-pill <?=kitchen_status_badge_class($kr['status'])?>"><?=h(ucfirst($kr['status']))?></span></td>
              <td class="text-nowrap"><?=h($kr['created_at'])?></td>
              <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="print_stock_request.php?id=<?=$kr['id']?>" target="_blank">Print Slip</a></td>
            </tr>
            <?php endforeach;?>
          </tbody>
        </table>
      </div>
    <?php endif;?>
  </div>
</section>

<?php else:?>
<div class="row g-3">
<?php foreach(['Menu products'=>['products','Active menu catalog','M'],'Ingredients'=>['ingredients','Inventory records','I'],'Unpaid orders'=>['unpaid','Awaiting payment','O'],'Low-stock ingredients'=>['low','At or below reorder level','!']] as $label=>$stat):$key=$stat[0];?>
<div class="col-sm-6 col-xl-3"><div class="card app-stat-card <?=$key==='unpaid'?'app-stat-unpaid':($key==='low'?'app-stat-low':'')?>"><div class="card-body"><div class="d-flex justify-content-between align-items-start"><div class="app-stat-label"><?=$label?></div><span class="app-module-icon"><?=$stat[2]?></span></div><div class="app-stat-value"><?=$stats[$key]?></div><div class="app-stat-caption"><?=$stat[1]?></div></div></div></div>
<?php endforeach;?>
</div>
<section class="dashboard-tabset mt-4" aria-label="Administrator dashboard sections">
  <ul class="nav nav-tabs app-dashboard-tabs" role="tablist">
    <li class="nav-item" role="presentation"><button class="nav-link active" id="admin-operations-tab" data-bs-toggle="tab" data-bs-target="#admin-operations-panel" type="button" role="tab" aria-controls="admin-operations-panel" aria-selected="true">Operations</button></li>
    <li class="nav-item" role="presentation"><button class="nav-link" id="admin-stock-tab" data-bs-toggle="tab" data-bs-target="#admin-stock-panel" type="button" role="tab" aria-controls="admin-stock-panel" aria-selected="false">Restock list <span class="badge rounded-pill text-bg-warning ms-1"><?=$stats['restock']?></span></button></li>
    <li class="nav-item" role="presentation"><button class="nav-link" id="admin-team-tab" data-bs-toggle="tab" data-bs-target="#admin-team-panel" type="button" role="tab" aria-controls="admin-team-panel" aria-selected="false">Team &amp; setup</button></li>
  </ul>
  <div class="tab-content app-dashboard-tab-content">
    <div class="tab-pane fade show active" id="admin-operations-panel" role="tabpanel" aria-labelledby="admin-operations-tab" tabindex="0">
      <div class="dashboard-tab-intro"><div><h2>Restaurant operations</h2><p>Open any operational area from your administrator account.</p></div></div>
      <div class="row g-3">
        <div class="col-sm-6 col-lg-4"><a class="app-module-link" href="orders.php"><span class="app-module-icon">01</span><strong>Orders</strong><span>Create or review restaurant orders.</span></a></div>
        <div class="col-sm-6 col-lg-4"><a class="app-module-link" href="cashier.php"><span class="app-module-icon">02</span><strong>Cashier</strong><span>Take payments and print kitchen tickets or receipts.</span></a></div>
        <div class="col-sm-6 col-lg-4"><a class="app-module-link" href="inventory.php"><span class="app-module-icon">03</span><strong>Inventory</strong><span>Record stock movement and review levels.</span></a></div>
        <div class="col-sm-6 col-lg-4"><a class="app-module-link" href="purchase_requests.php"><span class="app-module-icon">04</span><strong>Purchase Requests</strong><span>Approve Head Chef beginning stock &amp; restock orders.</span></a></div>
        <div class="col-sm-6 col-lg-4"><a class="app-module-link" href="stock_requests.php"><span class="app-module-icon">05</span><strong>Stock Room Requests</strong><span>Approve kitchen &amp; station stock room releases.</span></a></div>
        <div class="col-sm-6 col-lg-4"><a class="app-module-link" href="predictions.php"><span class="app-module-icon">ML</span><strong>Demand predictions</strong><span>Review demand forecasts and restock suggestions.</span></a></div>
      </div>
    </div>
    <div class="tab-pane fade" id="admin-stock-panel" role="tabpanel" aria-labelledby="admin-stock-tab" tabindex="0">
      <div class="dashboard-tab-intro"><div><h2>Ingredients needed to restock</h2><p><?=$stats['restock']?> ingredient<?=$stats['restock']===1?'':'s'?> at or below reorder level or flagged by ML predictions.</p></div><div class="d-flex flex-wrap gap-2"><a class="btn btn-outline-primary" href="print_restock.php" target="_blank" rel="noopener">Print restock list</a><a class="btn btn-primary" href="inventory.php">Review inventory</a></div></div>
      <?php if($adminLowStock):?><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Ingredient</th><th>On hand</th><th>Reorder level</th><th>Suggested restock</th><th>Restock by</th><th>Priority</th></tr></thead><tbody>
      <?php foreach($adminLowStock as $item):$badgeClass=$item['urgency']==='Urgent'?'text-bg-danger':'text-bg-warning';?><tr><td class="fw-semibold"><?=h($item['name'])?></td><td><?=number_format((float)$item['current_stock'],2)?> <?=h($item['unit'])?></td><td><?=number_format((float)$item['reorder_level'],2)?> <?=h($item['unit'])?></td><td><strong><?=number_format((float)$item['suggested_restock'],2)?> <?=h($item['unit'])?></strong><div class="small text-muted"><?=h($item['restock_basis'])?></div></td><td><?=h($item['restock_by_display'])?></td><td><span class="badge rounded-pill <?=$badgeClass?>"><?=h($item['urgency'])?></span></td></tr><?php endforeach;?>
      </tbody></table></div><?php else:?><p class="dashboard-empty-state">All active ingredients are well stocked and have no pending restock recommendations.</p><?php endif;?>
    </div>
    <div class="tab-pane fade" id="admin-team-panel" role="tabpanel" aria-labelledby="admin-team-tab" tabindex="0">
      <div class="dashboard-tab-intro"><div><h2>Team and system setup</h2><p><?=$teamAccountCount?> account<?=($teamAccountCount===1?'':'s')?> currently have access to the system.</p></div><a class="btn btn-primary" href="setup.php?section=team">Open team access</a></div>
      <div class="row g-3"><div class="col-sm-6 col-lg-4"><a class="app-module-link" href="setup.php?section=team"><span class="app-module-icon">TM</span><strong>Team access</strong><span>Create and review staff accounts and roles.</span></a></div><div class="col-sm-6 col-lg-4"><a class="app-module-link" href="setup.php?section=products"><span class="app-module-icon">CFG</span><strong>System setup</strong><span>Set up menu products, ingredients, and recipes.</span></a></div></div>
    </div>
  </div>
</section>
<?php endif;?>
<?php require __DIR__.'/includes/footer.php'; ?>
