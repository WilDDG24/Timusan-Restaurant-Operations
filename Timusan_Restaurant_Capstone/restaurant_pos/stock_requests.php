<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/auth.php';
require_once __DIR__.'/includes/kitchen_ops.php';
require_roles(['admin','head_chef','kitchen_staff']);
ensure_kitchen_ops_schema($pdo);

$role=$_SESSION['user']['role'];
$userId=(int)$_SESSION['user']['id'];
$msg='';
$msgType='info';

if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf_or_fail();
  $action=is_scalar($_POST['action']??null)?(string)$_POST['action']:'';

  if($action==='create_stock_request'){
    $locInput=is_scalar($_POST['target_location_id']??null)?trim((string)$_POST['target_location_id']):'';
    $targetLocId=null;
    if($locInput!==''){
      $val=filter_var($locInput,FILTER_VALIDATE_INT);
      if($val===false || $val<1){
        $msg='Choose a valid destination container or station.'; $msgType='danger';
      } else {
        $chkLoc=$pdo->prepare("SELECT id FROM storage_locations WHERE id=? AND active=1");
        $chkLoc->execute([$val]);
        if(!$chkLoc->fetchColumn()){
          $msg='The selected storage container could not be found.'; $msgType='danger';
        } else {
          $targetLocId=(int)$val;
        }
      }
    }
    $notes=is_scalar($_POST['notes']??null)?trim((string)$_POST['notes']):'';
    if($msg==='' && preg_match('/\A.{0,500}\z/us',$notes)!==1){
      $msg='Notes must be 500 characters or fewer.'; $msgType='danger';
    }
    if($msg===''){
      $parsed=parse_submitted_ingredient_items($pdo,$_POST['ingredient_id']??[],$_POST['quantity']??[]);
      if($parsed['error']!==''){
        $msg=$parsed['error']; $msgType='danger';
      } else {
        $pdo->beginTransaction();
        try{
          $ins=$pdo->prepare("INSERT INTO stock_requests(target_location_id,status,notes,requested_by) VALUES(?,?,?,?)");
          $ins->execute([$targetLocId,'pending',$notes!==''?$notes:null,$userId]);
          $reqId=(int)$pdo->lastInsertId();
          $itemIns=$pdo->prepare("INSERT INTO stock_request_items(stock_request_id,ingredient_id,quantity) VALUES(?,?,?)");
          foreach($parsed['items'] as $it){
            $itemIns->execute([$reqId,$it['ingredient_id'],$it['quantity']]);
          }
          log_audit($pdo,'stock_request_created','Stock Request #'.$reqId.' · '.count($parsed['items']).' item(s)');
          $pdo->commit();
          $msg="Stock Room Request #$reqId sent to the Manager for approval before release."; $msgType='success';
        }catch(Throwable $e){
          $pdo->rollBack();
          $msg='Could not submit stock room request.'; $msgType='danger';
        }
      }
    }
  } elseif(in_array($action,['approve','reject'],true)){
    if($role!=='admin'){
      http_response_code(403);
      $msg='Only the Manager (Admin) can approve or reject stock room requests.'; $msgType='danger';
    } else {
      $reqId=filter_var($_POST['request_id']??null,FILTER_VALIDATE_INT);
      if($reqId===false || $reqId<1){
        $msg='Invalid stock request ID.'; $msgType='danger';
      } elseif($action==='approve'){
        $upd=$pdo->prepare("UPDATE stock_requests SET status='approved',reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status='pending'");
        $upd->execute([$userId,$reqId]);
        if($upd->rowCount()>0){
          log_audit($pdo,'stock_request_approved','Stock Request #'.$reqId.' approved for release');
          $msg="Stock Room Request #$reqId approved for release from the stock room."; $msgType='success';
        } else {
          $msg="Stock Room Request #$reqId could not be approved in its current state."; $msgType='warning';
        }
      } elseif($action==='reject'){
        $upd=$pdo->prepare("UPDATE stock_requests SET status='rejected',reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status='pending'");
        $upd->execute([$userId,$reqId]);
        if($upd->rowCount()>0){
          log_audit($pdo,'stock_request_rejected','Stock Request #'.$reqId.' rejected');
          $msg="Stock Room Request #$reqId rejected."; $msgType='warning';
        } else {
          $msg="Stock Room Request #$reqId could not be rejected in its current state."; $msgType='warning';
        }
      }
    }
  }
}

$statusFilterInput=is_scalar($_GET['status']??null)?(string)$_GET['status']:'all';
$validFilters=['all','pending','approved','rejected'];
$statusFilter=in_array($statusFilterInput,$validFilters,true)?$statusFilterInput:'all';

$locations=load_storage_locations($pdo);
$ingredients=$pdo->query("SELECT i.*,sl.name AS location_name FROM ingredients i LEFT JOIN storage_locations sl ON sl.id=i.storage_location_id WHERE i.active=1 ORDER BY i.name")->fetchAll();

$whereParts=[];
$params=[];
if($role==='kitchen_staff'){
  $whereParts[]='sr.requested_by = ?';
  $params[]=$userId;
}
if($statusFilter!=='all'){
  $whereParts[]='sr.status = ?';
  $params[]=$statusFilter;
}
$whereSql=$whereParts?(' WHERE '.implode(' AND ',$whereParts)):'';

$reqStmt=$pdo->prepare("
  SELECT sr.*,
         req_u.full_name AS requester_name,
         rev_u.full_name AS reviewer_name,
         sl.name AS target_location_name
  FROM stock_requests sr
  JOIN users req_u ON req_u.id=sr.requested_by
  LEFT JOIN users rev_u ON rev_u.id=sr.reviewed_by
  LEFT JOIN storage_locations sl ON sl.id=sr.target_location_id
  $whereSql
  ORDER BY FIELD(sr.status,'pending','approved','rejected'), sr.id DESC
  LIMIT 60
");
$reqStmt->execute($params);
$requests=$reqStmt->fetchAll();

$itemsByRequest=[];
if($requests){
  $ids=array_map(static fn($r)=>(int)$r['id'],$requests);
  $placeholders=implode(',',array_fill(0,count($ids),'?'));
  $itStmt=$pdo->prepare("
    SELECT sri.*, i.name AS ingredient_name, i.unit, i.current_stock, sl.name AS source_location_name
    FROM stock_request_items sri
    JOIN ingredients i ON i.id=sri.ingredient_id
    LEFT JOIN storage_locations sl ON sl.id=i.storage_location_id
    WHERE sri.stock_request_id IN ($placeholders)
    ORDER BY i.name
  ");
  $itStmt->execute($ids);
  foreach($itStmt->fetchAll() as $row){
    $itemsByRequest[(int)$row['stock_request_id']][]=$row;
  }
}

$pendingCountSql=$role==='kitchen_staff'
  ?"SELECT COUNT(*) FROM stock_requests WHERE status='pending' AND requested_by=$userId"
  :"SELECT COUNT(*) FROM stock_requests WHERE status='pending'";
$pendingCount=(int)$pdo->query($pendingCountSql)->fetchColumn();

require __DIR__.'/includes/header.php';
?>
<div class="app-page-head">
  <div>
    <span class="app-page-kicker">Stock room release</span>
    <h1>Stock Room Requests</h1>
    <p>Kitchen, pastry, and bar staff submit a requisition for Manager approval before taking ingredients from the stock room.</p>
  </div>
  <span class="badge rounded-pill text-bg-warning px-3 py-2"><?=$pendingCount?> pending approval</span>
</div>

<?php if($msg):?><div class="alert alert-<?=h($msgType)?>" role="status"><?=h($msg)?></div><?php endif;?>

<section class="card mb-4">
  <div class="card-body">
    <div class="app-section-head mt-0">
      <div>
        <h2>Request Ingredients from Stock Room</h2>
        <p>Select the station or container where the ingredients are needed and enter the requested quantities.</p>
      </div>
    </div>
    <?php if(!$ingredients):?>
      <div class="alert alert-warning mb-0">No active ingredients found. Ask an admin to add ingredients in System Setup.</div>
    <?php else:?>
      <form method="post" id="sr-create-form">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="create_stock_request">
        <div class="row g-3 mb-3">
          <div class="col-md-5">
            <label class="form-label" for="sr-location">Destination station / container</label>
            <select id="sr-location" class="form-select" name="target_location_id">
              <option value="">General kitchen / station use</option>
              <?php foreach($locations as $loc):?>
              <option value="<?=$loc['id']?>"><?=h($loc['name'])?></option>
              <?php endforeach;?>
            </select>
          </div>
          <div class="col-md-7">
            <label class="form-label" for="sr-notes">Reason / shift note</label>
            <input id="sr-notes" class="form-control" name="notes" maxlength="500" placeholder="e.g. Morning prep for Kitchen Chiller 1 or Bar service refill">
          </div>
        </div>
        <div class="table-responsive mb-3">
          <table class="table table-sm align-middle mb-0 kitchen-items-table" id="sr-items-table">
            <thead>
              <tr>
                <th>Ingredient (Current stock · Unit · Stored in)</th>
                <th style="width:180px;">Requested Qty</th>
                <th style="width:90px;" class="text-end">Action</th>
              </tr>
            </thead>
            <tbody id="sr-rows">
              <tr class="sr-row">
                <td>
                  <select class="form-select" name="ingredient_id[]" required>
                    <option value="">Select ingredient...</option>
                    <?php foreach($ingredients as $ing):?>
                    <option value="<?=$ing['id']?>"><?=h($ing['name'])?> (Stock: <?=h($ing['current_stock'])?> <?=h($ing['unit'])?><?=$ing['location_name']?' · '.h($ing['location_name']):''?>)</option>
                    <?php endforeach;?>
                  </select>
                </td>
                <td><input class="form-control" type="number" step=".001" min=".001" name="quantity[]" placeholder="0.000" required></td>
                <td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger sr-remove-row" disabled>Remove</button></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center kitchen-form-footer">
          <button type="button" class="btn btn-outline-secondary" id="sr-add-row">+ Add another ingredient</button>
          <button type="submit" class="btn btn-primary">Send Stock Request to Manager</button>
        </div>
      </form>
    <?php endif;?>
  </div>
</section>

<section>
  <div class="app-section-head">
    <div>
      <h2><?=$role==='kitchen_staff'?'My Stock Room Requests':'All Stock Room Requests'?></h2>
      <p>Approved requisitions authorize stock room release without double-deducting POS recipe sales.</p>
    </div>
    <div class="btn-group btn-group-sm kitchen-filter-bar" role="group" aria-label="Filter by status">
      <?php foreach(['all'=>'All','pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected'] as $key=>$label):?>
        <a class="btn <?=$statusFilter===$key?'btn-primary':'btn-outline-secondary'?>" href="stock_requests.php?status=<?=$key?>"><?=$label?></a>
      <?php endforeach;?>
    </div>
  </div>

  <?php if(!$requests):?>
    <div class="card"><div class="card-body text-center text-muted py-4">No stock room requests found for this filter.</div></div>
  <?php else:?>
    <div class="row g-3">
      <?php foreach($requests as $req):
        $reqItems=$itemsByRequest[(int)$req['id']]??[];
      ?>
      <div class="col-12">
        <article class="card">
          <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
              <div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                  <h3 class="h5 mb-0">Requisition #<?=$req['id']?></h3>
                  <span class="badge rounded-pill <?=kitchen_status_badge_class($req['status'])?>"><?=h(ucfirst($req['status']))?></span>
                  <?php if($req['target_location_name']):?><span class="badge rounded-pill text-bg-secondary"><?=h($req['target_location_name'])?></span><?php endif;?>
                </div>
                <div class="small text-muted mt-1">
                  Requested by <strong><?=h($req['requester_name'])?></strong> on <?=h($req['created_at'])?>
                  <?php if($req['reviewer_name']):?> · Reviewed by <strong><?=h($req['reviewer_name'])?></strong> (<?=h($req['reviewed_at'])?>)<?php endif;?>
                </div>
                <?php if(!empty($req['notes'])):?>
                  <div class="small mt-1"><strong>Note:</strong> <?=h($req['notes'])?></div>
                <?php endif;?>
              </div>
              <div class="d-flex flex-wrap gap-2 kitchen-request-actions">
                <a class="btn btn-sm btn-outline-primary" href="print_stock_request.php?id=<?=$req['id']?>" target="_blank">Print Slip</a>
                <?php if($role==='admin' && $req['status']==='pending'):?>
                  <form method="post" class="d-inline"><?=csrf_field()?><input type="hidden" name="action" value="approve"><input type="hidden" name="request_id" value="<?=$req['id']?>"><button class="btn btn-sm btn-success" type="submit">Approve Release</button></form>
                  <form method="post" class="d-inline" onsubmit="return confirm('Reject Stock Requisition #<?=$req['id']?>?');"><?=csrf_field()?><input type="hidden" name="action" value="reject"><input type="hidden" name="request_id" value="<?=$req['id']?>"><button class="btn btn-sm btn-outline-danger" type="submit">Reject</button></form>
                <?php endif;?>
              </div>
            </div>
            <div class="table-responsive">
              <table class="table table-sm mb-0">
                <thead><tr><th>Ingredient</th><th>Stored in</th><th class="text-end">Current stock</th><th class="text-end">Requested qty</th></tr></thead>
                <tbody>
                  <?php foreach($reqItems as $it):?>
                  <tr>
                    <td class="fw-semibold"><?=h($it['ingredient_name'])?></td>
                    <td><?=h($it['source_location_name']?:'Unassigned')?></td>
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
  const tbody=document.getElementById('sr-rows');
  const addBtn=document.getElementById('sr-add-row');
  if(!tbody || !addBtn){return;}
  function updateRemoveState(){
    const btns=tbody.querySelectorAll('.sr-remove-row');
    btns.forEach(function(b){ b.disabled=btns.length<=1; });
  }
  addBtn.addEventListener('click',function(){
    const first=tbody.querySelector('.sr-row');
    if(!first){return;}
    const clone=first.cloneNode(true);
    clone.querySelector('select').value='';
    clone.querySelector('input').value='';
    tbody.appendChild(clone);
    updateRemoveState();
  });
  tbody.addEventListener('click',function(e){
    const btn=e.target.closest('.sr-remove-row');
    if(!btn || tbody.querySelectorAll('.sr-row').length<=1){return;}
    btn.closest('.sr-row').remove();
    updateRemoveState();
  });
})();
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
