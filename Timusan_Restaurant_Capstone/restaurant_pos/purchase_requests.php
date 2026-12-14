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

$ingredients=$pdo->query("SELECT i.*,sl.name AS location_name FROM ingredients i LEFT JOIN storage_locations sl ON sl.id=i.storage_location_id WHERE i.active=1 ORDER BY i.name")->fetchAll();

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
        <div class="table-responsive mb-3">
          <table class="table table-sm align-middle mb-0 kitchen-items-table" id="pr-items-table">
            <thead>
              <tr>
                <th>Ingredient (Current stock · Unit · Container)</th>
                <th style="width:180px;">Needed Qty</th>
                <th style="width:90px;" class="text-end">Action</th>
              </tr>
            </thead>
            <tbody id="pr-rows">
              <tr class="pr-row">
                <td>
                  <select class="form-select" name="ingredient_id[]" required>
                    <option value="">Select ingredient...</option>
                    <?php foreach($ingredients as $ing):?>
                    <option value="<?=$ing['id']?>"><?=h($ing['name'])?> (Stock: <?=h($ing['current_stock'])?> <?=h($ing['unit'])?><?=$ing['location_name']?' · '.h($ing['location_name']):''?>)</option>
                    <?php endforeach;?>
                  </select>
                </td>
                <td><input class="form-control" type="number" step=".001" min=".001" name="quantity[]" placeholder="0.000" required></td>
                <td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger pr-remove-row" disabled>Remove</button></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center kitchen-form-footer">
          <button type="button" class="btn btn-outline-secondary" id="pr-add-row">+ Add another ingredient</button>
          <button type="submit" class="btn btn-primary">Send Request to Manager</button>
        </div>
      </form>
    <?php endif;?>
  </div>
</section>

<section>
  <div class="app-section-head">
    <div>
      <h2>Submitted Purchase Requests</h2>
      <p>Track approvals, print Purchase Order slips, and mark deliveries received to add stock.</p>
    </div>
    <div class="btn-group btn-group-sm kitchen-filter-bar" role="group" aria-label="Filter by status">
      <?php foreach(['all'=>'All','pending'=>'Pending','approved'=>'Approved','received'=>'Received','rejected'=>'Rejected'] as $key=>$label):?>
        <a class="btn <?=$statusFilter===$key?'btn-primary':'btn-outline-secondary'?>" href="purchase_requests.php?status=<?=$key?>"><?=$label?></a>
      <?php endforeach;?>
    </div>
  </div>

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
  const tbody=document.getElementById('pr-rows');
  const addBtn=document.getElementById('pr-add-row');
  if(!tbody || !addBtn){return;}
  function updateRemoveState(){
    const btns=tbody.querySelectorAll('.pr-remove-row');
    btns.forEach(function(b){ b.disabled=btns.length<=1; });
  }
  addBtn.addEventListener('click',function(){
    const first=tbody.querySelector('.pr-row');
    if(!first){return;}
    const clone=first.cloneNode(true);
    clone.querySelector('select').value='';
    clone.querySelector('input').value='';
    tbody.appendChild(clone);
    updateRemoveState();
  });
  tbody.addEventListener('click',function(e){
    const btn=e.target.closest('.pr-remove-row');
    if(!btn || tbody.querySelectorAll('.pr-row').length<=1){return;}
    btn.closest('.pr-row').remove();
    updateRemoveState();
  });
})();
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
