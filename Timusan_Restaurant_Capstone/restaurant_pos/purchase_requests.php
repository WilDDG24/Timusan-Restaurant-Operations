<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/auth.php';
require_once __DIR__.'/includes/kitchen_ops.php';
require_roles(['admin','head_chef']);
ensure_kitchen_ops_schema($pdo);

$role=$_SESSION['user']['role'];
$userId=(int)$_SESSION['user']['id'];
$msg='';
$msgType='info';

if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf_or_fail();
  $action=is_scalar($_POST['action']??null)?(string)$_POST['action']:'';

  if($action==='create_request'){
    $reqTypeInput=is_scalar($_POST['request_type']??null)?(string)$_POST['request_type']:'beginning_stock';
    $reqType=in_array($reqTypeInput,['beginning_stock','restock'],true)?$reqTypeInput:'beginning_stock';
    $notes=is_scalar($_POST['notes']??null)?trim((string)$_POST['notes']):'';
    if(preg_match('/\A.{0,500}\z/us',$notes)!==1){
      $msg='Notes must be 500 characters or fewer.'; $msgType='danger';
    } else {
      $parsed=parse_submitted_ingredient_items($pdo,$_POST['ingredient_id']??[],$_POST['quantity']??[]);
      if($parsed['error']!==''){
        $msg=$parsed['error']; $msgType='danger';
      } else {
        $pdo->beginTransaction();
        try{
          $ins=$pdo->prepare("INSERT INTO purchase_requests(request_type,status,notes,requested_by) VALUES(?,?,?,?)");
          $ins->execute([$reqType,'pending',$notes!==''?$notes:null,$userId]);
          $reqId=(int)$pdo->lastInsertId();
          $itemIns=$pdo->prepare("INSERT INTO purchase_request_items(purchase_request_id,ingredient_id,quantity) VALUES(?,?,?)");
          foreach($parsed['items'] as $it){
            $itemIns->execute([$reqId,$it['ingredient_id'],$it['quantity']]);
          }
          log_audit($pdo,'purchase_request_created','PO #'.$reqId.' ('.$reqType.') · '.count($parsed['items']).' item(s)');
          $pdo->commit();
          $msg="Purchase Request #$reqId sent to the Manager for review."; $msgType='success';
        }catch(Throwable $e){
          $pdo->rollBack();
          $msg='Could not submit purchase request.'; $msgType='danger';
        }
      }
    }
  } elseif(in_array($action,['approve','reject','receive'],true)){
    if($role!=='admin'){
      http_response_code(403);
      $msg='Only the Manager (Admin) can approve, reject, or receive purchase requests.'; $msgType='danger';
    } else {
      $reqId=filter_var($_POST['request_id']??null,FILTER_VALIDATE_INT);
      if($reqId===false || $reqId<1){
        $msg='Invalid purchase request ID.'; $msgType='danger';
      } elseif($action==='approve'){
        $upd=$pdo->prepare("UPDATE purchase_requests SET status='approved',reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status='pending'");
        $upd->execute([$userId,$reqId]);
        if($upd->rowCount()>0){
          log_audit($pdo,'purchase_request_approved','PO #'.$reqId.' approved');
          $msg="Purchase Request #$reqId approved. Print the PO or mark it received once delivered."; $msgType='success';
        } else {
          $msg="Purchase Request #$reqId could not be approved in its current state."; $msgType='warning';
        }
      } elseif($action==='reject'){
        $upd=$pdo->prepare("UPDATE purchase_requests SET status='rejected',reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status IN ('pending','approved')");
        $upd->execute([$userId,$reqId]);
        if($upd->rowCount()>0){
          log_audit($pdo,'purchase_request_rejected','PO #'.$reqId.' rejected');
          $msg="Purchase Request #$reqId rejected."; $msgType='warning';
        } else {
          $msg="Purchase Request #$reqId could not be rejected in its current state."; $msgType='warning';
        }
      } elseif($action==='receive'){
        $pdo->beginTransaction();
        try{
          $lock=$pdo->prepare("SELECT * FROM purchase_requests WHERE id=? FOR UPDATE");
          $lock->execute([$reqId]);
          $pr=$lock->fetch();
          if(!$pr){
            throw new DomainException('Purchase request not found.');
          }
          if(!in_array($pr['status'],['pending','approved'],true)){
            throw new DomainException('Only pending or approved purchase requests can be received.');
          }
          $itemsStmt=$pdo->prepare("SELECT pri.ingredient_id,pri.quantity,i.name,i.unit FROM purchase_request_items pri JOIN ingredients i ON i.id=pri.ingredient_id WHERE pri.purchase_request_id=?");
          $itemsStmt->execute([$reqId]);
          $prItems=$itemsStmt->fetchAll();
          if(!$prItems){
            throw new DomainException('Purchase request has no line items.');
          }
          $ingLock=$pdo->prepare("SELECT id FROM ingredients WHERE id=? FOR UPDATE");
          $stockUpd=$pdo->prepare("UPDATE ingredients SET current_stock=current_stock+? WHERE id=?");
          $movIns=$pdo->prepare("INSERT INTO inventory_movements(ingredient_id,movement_type,quantity_change,reference_text,recorded_by) VALUES(?,?,?,?,?)");
          foreach($prItems as $it){
            $ingLock->execute([$it['ingredient_id']]);
            $qty=(float)$it['quantity'];
            $stockUpd->execute([$qty,$it['ingredient_id']]);
            $movIns->execute([$it['ingredient_id'],'stock_in',$qty,'PO #'.$reqId.' ('.($pr['request_type']==='beginning_stock'?'Beginning stock':'Restock').')',$userId]);
          }
          $pdo->prepare("UPDATE purchase_requests SET status='received',reviewed_by=COALESCE(reviewed_by,?),reviewed_at=COALESCE(reviewed_at,NOW()),received_by=?,received_at=NOW() WHERE id=?")->execute([$userId,$userId,$reqId]);
          log_audit($pdo,'purchase_request_received','PO #'.$reqId.' received · '.count($prItems).' item(s) added to inventory');
          $pdo->commit();
          $msg="Purchase Request #$reqId marked as Received. Inventory stocks have been updated."; $msgType='success';
        }catch(DomainException $e){
          $pdo->rollBack();
          $msg=$e->getMessage(); $msgType='warning';
        }catch(Throwable $e){
          $pdo->rollBack();
          $msg='Could not receive purchase request.'; $msgType='danger';
        }
      }
    }
  }
}

$statusFilterInput=is_scalar($_GET['status']??null)?(string)$_GET['status']:'all';
$validFilters=['all','pending','approved','received','rejected'];
$statusFilter=in_array($statusFilterInput,$validFilters,true)?$statusFilterInput:'all';

$ingredients=$pdo->query("SELECT i.*,sl.name AS location_name,sl.station AS location_station FROM ingredients i LEFT JOIN storage_locations sl ON sl.id=i.storage_location_id WHERE i.active=1 ORDER BY (i.current_stock<=i.reorder_level) DESC, i.name")->fetchAll();
$prStations=[];
$prLowStockCount=0;
foreach($ingredients as $ing){
  if((float)$ing['current_stock']<=(float)$ing['reorder_level']){ $prLowStockCount++; }
  $st=trim((string)($ing['location_station']??''));
  if($st!=='' && !in_array($st,$prStations,true)){ $prStations[]=$st; }
}

$whereSql=$statusFilter==='all'?'':' WHERE pr.status='.$pdo->quote($statusFilter);
$requests=$pdo->query("
  SELECT pr.*,
         req_u.full_name AS requester_name,
         rev_u.full_name AS reviewer_name,
         rec_u.full_name AS receiver_name
  FROM purchase_requests pr
  JOIN users req_u ON req_u.id=pr.requested_by
  LEFT JOIN users rev_u ON rev_u.id=pr.reviewed_by
  LEFT JOIN users rec_u ON rec_u.id=pr.received_by
  $whereSql
  ORDER BY FIELD(pr.status,'pending','approved','received','rejected'), pr.id DESC
  LIMIT 60
")->fetchAll();

$itemsByRequest=[];
if($requests){
  $ids=array_map(static fn($r)=>(int)$r['id'],$requests);
  $placeholders=implode(',',array_fill(0,count($ids),'?'));
  $itStmt=$pdo->prepare("
    SELECT pri.*, i.name AS ingredient_name, i.unit, i.current_stock, sl.name AS location_name
    FROM purchase_request_items pri
    JOIN ingredients i ON i.id=pri.ingredient_id
    LEFT JOIN storage_locations sl ON sl.id=i.storage_location_id
    WHERE pri.purchase_request_id IN ($placeholders)
    ORDER BY i.name
  ");
  $itStmt->execute($ids);
  foreach($itStmt->fetchAll() as $row){
    $itemsByRequest[(int)$row['purchase_request_id']][]=$row;
  }
}

$pendingCount=(int)$pdo->query("SELECT COUNT(*) FROM purchase_requests WHERE status='pending'")->fetchColumn();
require __DIR__.'/includes/header.php';
?>
<div class="app-page-head">
  <div>
    <span class="app-page-kicker">Procurement &amp; beginning stock</span>
    <h1>Purchase Requests</h1>
    <p>Head Chef prepares beginning stock or restock purchase lists for Manager approval and receiving into Inventory.</p>
  </div>
  <span class="badge rounded-pill text-bg-warning px-3 py-2"><?=$pendingCount?> pending approval</span>
</div>

<?php if($msg):?><div class="alert alert-<?=h($msgType)?>" role="status"><?=h($msg)?></div><?php endif;?>

<section class="card mb-4">
  <div class="card-body">
    <div class="app-section-head mt-0">
      <div>
        <h2>Create Beginning Stock / Purchase Request</h2>
        <p>List the ingredients and quantities needed to start production or restock, then submit to the Manager.</p>
      </div>
    </div>
    <?php if(!$ingredients):?>
      <div class="alert alert-warning mb-0">No active ingredients found. Add ingredients in System Setup first.</div>
    <?php else:?>
      <form method="post" id="pr-create-form">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="create_request">
        <div class="row g-3 mb-3">
          <div class="col-md-4">
            <label class="form-label" for="pr-type">Request type</label>
            <select id="pr-type" class="form-select" name="request_type">
              <option value="beginning_stock">Beginning Stock (Start Production)</option>
              <option value="restock">Restock Purchase</option>
            </select>
          </div>
          <div class="col-md-8">
            <label class="form-label" for="pr-notes">Notes / supplier instructions</label>
            <input id="pr-notes" class="form-control" name="notes" maxlength="500" placeholder="e.g. Opening kitchen/bar/pastry beginning inventory">
          </div>
        </div>
        <div class="pr-picker-toolbar mb-3">
          <div class="pr-picker-search-wrap">
            <input type="search" id="pr-search" class="form-control" placeholder="Search ingredient or container..." aria-label="Search ingredients" autocomplete="off">
          </div>
          <div class="pr-picker-actions">
            <button type="button" class="btn btn-sm btn-outline-warning" id="pr-fill-low"<?=$prLowStockCount<1?' disabled':''?>>Fill Low-Stock (<?=$prLowStockCount?>)</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="pr-clear-all">Clear</button>
          </div>
        </div>
        <div class="pr-picker-pills mb-3" role="group" aria-label="Filter ingredients">
          <button type="button" class="btn btn-sm btn-primary pr-filter-pill is-active" data-filter="all">All (<?=count($ingredients)?>)</button>
          <button type="button" class="btn btn-sm btn-outline-secondary pr-filter-pill" data-filter="low">Low Stock (<?=$prLowStockCount?>)</button>
          <button type="button" class="btn btn-sm btn-outline-secondary pr-filter-pill" data-filter="selected">Selected (<span id="pr-pill-selected-count">0</span>)</button>
          <?php foreach($prStations as $stName):?>
            <button type="button" class="btn btn-sm btn-outline-secondary pr-filter-pill" data-filter="station:<?=h($stName)?>"><?=h($stName)?></button>
          <?php endforeach;?>
        </div>
        <div id="pr-picker-error" class="alert alert-warning py-2 px-3 small mb-3" role="alert" hidden>Enter a quantity for at least one ingredient before sending.</div>
        <div class="pr-picker-list mb-3" id="pr-picker-list">
          <?php foreach($ingredients as $ing):
            $cur=(float)$ing['current_stock'];
            $reord=(float)$ing['reorder_level'];
            $isLow=$cur<=$reord;
            $suggestedQty=$isLow?max(1.0,round(($reord-$cur)>0?($reord-$cur):max($reord,1.0),3)):0.0;
          ?>
          <div class="pr-picker-row<?=$isLow?' is-low':''?>" data-id="<?=$ing['id']?>" data-name="<?=h(strtolower($ing['name'].' '.($ing['location_name']??'')))?>" data-low="<?=$isLow?'1':'0'?>" data-station="<?=h($ing['location_station']??'')?>" data-suggested="<?=h((string)$suggestedQty)?>">
            <div class="pr-picker-info">
              <div class="pr-picker-title-line">
                <strong class="pr-picker-name"><?=h($ing['name'])?></strong>
                <?php if($isLow):?><span class="badge rounded-pill text-bg-warning">Low</span><?php endif;?>
              </div>
              <div class="pr-picker-meta">
                <span>Stock: <?=h($ing['current_stock'])?> <?=h($ing['unit'])?></span>
                <span>· Reorder: <?=h($ing['reorder_level'])?> <?=h($ing['unit'])?></span>
                <?php if(!empty($ing['location_name'])):?><span>· <?=h($ing['location_name'])?></span><?php endif;?>
              </div>
            </div>
            <div class="pr-picker-qty-box">
              <button type="button" class="btn btn-outline-secondary pr-qty-dec" aria-label="Decrease <?=h($ing['name'])?>">−</button>
              <input type="number" class="form-control pr-qty-input" step="any" min="0" value="" placeholder="0" aria-label="Quantity for <?=h($ing['name'])?> (<?=h($ing['unit'])?>)">
              <span class="pr-qty-unit"><?=h($ing['unit'])?></span>
              <button type="button" class="btn btn-outline-secondary pr-qty-inc" aria-label="Increase <?=h($ing['name'])?>">+</button>
            </div>
          </div>
          <?php endforeach;?>
          <div id="pr-no-match" class="text-center text-muted py-3 small" hidden>No ingredients match this filter.</div>
        </div>
        <div id="pr-hidden-fields"></div>
        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center kitchen-form-footer pr-picker-footer">
          <div class="pr-selected-summary" id="pr-selected-summary">0 ingredients selected</div>
          <button type="submit" class="btn btn-primary">Send Request to Manager</button>
        </div>
      </form>
    <?php endif;?>
  </div>
</section>

<section id="submitted-purchase-requests">
  <div class="app-section-head">
    <div>
      <h2>Submitted Purchase Requests</h2>
      <p>Track approvals, print Purchase Order slips, and mark deliveries received to add stock.</p>
    </div>
  </div>
  <nav class="dashboard-tabset mb-3" aria-label="Filter purchase requests by status">
    <ul class="nav nav-tabs app-dashboard-tabs">
      <?php foreach(['all'=>'All','pending'=>'Pending','approved'=>'Approved','received'=>'Received','rejected'=>'Rejected'] as $key=>$label):?>
        <li class="nav-item"><a class="nav-link <?=$statusFilter===$key?'active':''?>" href="purchase_requests.php?status=<?=$key?>#submitted-purchase-requests" <?=$statusFilter===$key?'aria-current="page"':''?>><?=$label?></a></li>
      <?php endforeach;?>
    </ul>
  </nav>

  <?php if(!$requests):?>
    <div class="card"><div class="card-body text-center text-muted py-4">No purchase requests match this filter yet.</div></div>
  <?php else:?>
    <div class="row g-3">
      <?php foreach($requests as $req):
        $reqItems=$itemsByRequest[(int)$req['id']]??[];
        $typeLabel=$req['request_type']==='beginning_stock'?'Beginning Stock':'Restock';
      ?>
      <div class="col-12">
        <article class="card">
          <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
              <div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                  <h3 class="h5 mb-0">PO #<?=$req['id']?></h3>
                  <span class="badge rounded-pill text-bg-secondary"><?=$typeLabel?></span>
                  <span class="badge rounded-pill <?=kitchen_status_badge_class($req['status'])?>"><?=h(ucfirst($req['status']))?></span>
                </div>
                <div class="small text-muted mt-1">
                  Requested by <strong><?=h($req['requester_name'])?></strong> on <?=h($req['created_at'])?>
                  <?php if($req['reviewer_name']):?> · Reviewed by <strong><?=h($req['reviewer_name'])?></strong><?php endif;?>
                  <?php if($req['receiver_name']):?> · Received by <strong><?=h($req['receiver_name'])?></strong> (<?=h($req['received_at'])?>)<?php endif;?>
                </div>
                <?php if(!empty($req['notes'])):?>
                  <div class="small mt-1"><strong>Note:</strong> <?=h($req['notes'])?></div>
                <?php endif;?>
              </div>
              <div class="d-flex flex-wrap gap-2 kitchen-request-actions">
                <a class="btn btn-sm btn-outline-primary" href="print_purchase_request.php?id=<?=$req['id']?>" target="_blank">Print PO</a>
                <?php if($role==='admin' && $req['status']==='pending'):?>
                  <form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="approve"><input type="hidden" name="request_id" value="<?=$req['id']?>"><button class="btn btn-sm btn-success" type="submit">Approve</button></form>
                <?php endif;?>
                <?php if($role==='admin' && in_array($req['status'],['pending','approved'],true)):?>
                  <form method="post" class="d-inline" onsubmit="return confirm('Mark PO #<?=$req['id']?> as received and add all quantities into Inventory?');"><?=csrf_field()?><input type="hidden" name="action" value="receive"><input type="hidden" name="request_id" value="<?=$req['id']?>"><button class="btn btn-sm btn-primary" type="submit">Mark Received (+ Stock)</button></form>
                  <form method="post" class="d-inline" onsubmit="return confirm('Reject PO #<?=$req['id']?>?');"><?=csrf_field()?><input type="hidden" name="action" value="reject"><input type="hidden" name="request_id" value="<?=$req['id']?>"><button class="btn btn-sm btn-outline-danger" type="submit">Reject</button></form>
                <?php endif;?>
              </div>
            </div>
            <div class="table-responsive">
              <table class="table table-sm mb-0">
                <thead><tr><th>Ingredient</th><th>Storage container</th><th class="text-end">Current stock</th><th class="text-end">Requested qty</th></tr></thead>
                <tbody>
                  <?php foreach($reqItems as $it):?>
                  <tr>
                    <td class="fw-semibold"><?=h($it['ingredient_name'])?></td>
                    <td><?=h($it['location_name']?:'Unassigned')?></td>
                    <td class="text-end"><?=h($it['current_stock'])?> <?=h($it['unit'])?></td>
                    <td class="text-end fw-bold"><?=h($it['quantity'])?> <?=h($it['unit'])?></td>
                  </tr>
                  <?php endforeach;?>
                </tbody>
              </table>
            </div>
          </div>
        </article>
      </div>
      <?php endforeach;?>
    </div>
  <?php endif;?>
</section>

<script>
(function(){
  const form=document.getElementById('pr-create-form');
  const list=document.getElementById('pr-picker-list');
  if(!form || !list){return;}
  const rows=Array.from(list.querySelectorAll('.pr-picker-row'));
  const searchInput=document.getElementById('pr-search');
  const filterPills=Array.from(document.querySelectorAll('.pr-filter-pill'));
  const fillLowBtn=document.getElementById('pr-fill-low');
  const clearAllBtn=document.getElementById('pr-clear-all');
  const summaryEl=document.getElementById('pr-selected-summary');
  const pillCountEl=document.getElementById('pr-pill-selected-count');
  const noMatchEl=document.getElementById('pr-no-match');
  const hiddenFields=document.getElementById('pr-hidden-fields');
  const errorEl=document.getElementById('pr-picker-error');
  let activeFilter='all';

  function getQty(row){
    const val=parseFloat(row.querySelector('.pr-qty-input').value);
    return Number.isFinite(val) && val>0 ? val : 0;
  }

  function applyFilters(){
    const q=(searchInput?searchInput.value:'').trim().toLowerCase();
    let visible=0;
    rows.forEach(function(row){
      const qty=getQty(row);
      const matchesQuery=!q || row.dataset.name.indexOf(q)!==-1;
      let matchesFilter=true;
      if(activeFilter==='low'){ matchesFilter=row.dataset.low==='1'; }
      else if(activeFilter==='selected'){ matchesFilter=qty>0; }
      else if(activeFilter.indexOf('station:')===0){ matchesFilter=row.dataset.station===activeFilter.slice(8); }
      const show=matchesQuery && matchesFilter;
      row.hidden=!show;
      if(show){ visible++; }
    });
    if(noMatchEl){ noMatchEl.hidden=visible>0; }
  }

  function updateSummary(){
    let selected=0;
    rows.forEach(function(row){
      const qty=getQty(row);
      row.classList.toggle('is-selected',qty>0);
      if(qty>0){ selected++; }
    });
    if(summaryEl){
      summaryEl.textContent=selected===0?'0 ingredients selected':(selected+(selected===1?' ingredient selected':' ingredients selected'));
    }
    if(pillCountEl){ pillCountEl.textContent=String(selected); }
    if(selected>0 && errorEl){ errorEl.hidden=true; }
    if(activeFilter==='selected'){ applyFilters(); }
  }

  list.addEventListener('click',function(e){
    const dec=e.target.closest('.pr-qty-dec');
    const inc=e.target.closest('.pr-qty-inc');
    if(!dec && !inc){return;}
    const row=e.target.closest('.pr-picker-row');
    const input=row.querySelector('.pr-qty-input');
    const cur=getQty(row);
    if(inc){
      input.value=String(Number((cur+1).toFixed(3)));
    } else if(dec){
      const next=Math.max(0,Number((cur-1).toFixed(3)));
      input.value=next>0?String(next):'';
    }
    updateSummary();
  });

  list.addEventListener('input',function(e){
    if(e.target.classList.contains('pr-qty-input')){ updateSummary(); }
  });

  filterPills.forEach(function(pill){
    pill.addEventListener('click',function(){
      activeFilter=pill.dataset.filter;
      filterPills.forEach(function(p){
        const active=p===pill;
        p.classList.toggle('is-active',active);
        p.classList.toggle('btn-primary',active);
        p.classList.toggle('btn-outline-secondary',!active);
      });
      applyFilters();
    });
  });

  if(searchInput){ searchInput.addEventListener('input',applyFilters); }

  if(fillLowBtn){
    fillLowBtn.addEventListener('click',function(){
      rows.forEach(function(row){
        if(row.dataset.low==='1' && getQty(row)===0){
          const sug=parseFloat(row.dataset.suggested)||1;
          row.querySelector('.pr-qty-input').value=String(sug);
        }
      });
      updateSummary();
    });
  }

  if(clearAllBtn){
    clearAllBtn.addEventListener('click',function(){
      rows.forEach(function(row){ row.querySelector('.pr-qty-input').value=''; });
      updateSummary();
    });
  }

  form.addEventListener('submit',function(e){
    hiddenFields.replaceChildren();
    let count=0;
    rows.forEach(function(row){
      const qty=getQty(row);
      if(qty<=0){return;}
      const idIn=document.createElement('input');
      idIn.type='hidden'; idIn.name='ingredient_id[]'; idIn.value=row.dataset.id;
      const qtyIn=document.createElement('input');
      qtyIn.type='hidden'; qtyIn.name='quantity[]'; qtyIn.value=String(qty);
      hiddenFields.append(idIn,qtyIn);
      count++;
    });
    if(count<1){
      e.preventDefault();
      if(errorEl){ errorEl.hidden=false; }
      if(searchInput){ searchInput.focus(); }
    }
  });

  updateSummary();
  applyFilters();
})();
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
