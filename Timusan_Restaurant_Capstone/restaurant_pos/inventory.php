<?php
require_once __DIR__.'/includes/db.php'; require_once __DIR__.'/includes/auth.php'; require_once __DIR__.'/includes/kitchen_ops.php'; require_roles(['admin','inventory','head_chef']);
ensure_kitchen_ops_schema($pdo);
$role=$_SESSION['user']['role'];
$canRecordMovements=in_array($role,['admin','inventory'],true);
$inventorySections=['stock','movement','converter','movements'];
$sectionInput=$_SERVER['REQUEST_METHOD']==='POST'?($_POST['section']??'stock'):($_GET['section']??'stock');
$activeSection=is_scalar($sectionInput) && in_array((string)$sectionInput,$inventorySections,true)?(string)$sectionInput:'stock';
if($activeSection==='movement' && !$canRecordMovements){ $activeSection='stock'; }
$msg='';
$msgType='info';
if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf_or_fail();
  $action=is_scalar($_POST['action']??null)?(string)$_POST['action']:'movement';
  if($action==='assign_location'){
    $iid=filter_var($_POST['ingredient_id']??null,FILTER_VALIDATE_INT);
    $locRaw=is_scalar($_POST['storage_location_id']??null)?trim((string)$_POST['storage_location_id']):'';
    $locId=null;
    $validLoc=true;
    if($locRaw!==''){
      $parsedLoc=filter_var($locRaw,FILTER_VALIDATE_INT);
      if($parsedLoc===false || $parsedLoc<1){
        $validLoc=false;
      } else {
        $chkLoc=$pdo->prepare("SELECT id,name FROM storage_locations WHERE id=? AND active=1");
        $chkLoc->execute([$parsedLoc]);
        $locRow=$chkLoc->fetch();
        if(!$locRow){ $validLoc=false; }
        else { $locId=(int)$parsedLoc; }
      }
    }
    if($iid===false || $iid<1 || !$validLoc){
      $msg='Choose a valid ingredient and storage container.'; $msgType='danger';
    } else {
      $ingChk=$pdo->prepare("SELECT id,name FROM ingredients WHERE id=? AND active=1");
      $ingChk->execute([$iid]);
      $ingRow=$ingChk->fetch();
      if(!$ingRow){
        $msg='The selected ingredient could not be found.'; $msgType='danger';
      } else {
        $pdo->prepare("UPDATE ingredients SET storage_location_id=? WHERE id=?")->execute([$locId,$iid]);
        $locLabel=$locId!==null?($locRow['name']??'Container #'.$locId):'Unassigned';
        log_audit($pdo,'ingredient_location_updated',$ingRow['name'].' -> '.$locLabel);
        $msg=$ingRow['name'].' assigned to '.$locLabel.'.'; $msgType='success';
      }
    }
  } elseif($action==='update_expiration'){
    $iid=filter_var($_POST['ingredient_id']??null,FILTER_VALIDATE_INT);
    $parsedDate=parse_optional_ymd_date($_POST['expiration_date']??'');
    $validDate=$parsedDate['valid'];
    $expValue=$parsedDate['value'];
    if($iid===false || $iid<1 || !$validDate){
      $msg='Enter a valid expiration date (YYYY-MM-DD) or leave blank to clear.'; $msgType='danger';
    } else {
      $ingChk=$pdo->prepare("SELECT id,name FROM ingredients WHERE id=? AND active=1");
      $ingChk->execute([$iid]);
      $ingRow=$ingChk->fetch();
      if(!$ingRow){
        $msg='The selected ingredient could not be found.'; $msgType='danger';
      } else {
        $pdo->prepare("UPDATE ingredients SET expiration_date=? WHERE id=?")->execute([$expValue,$iid]);
        log_audit($pdo,'ingredient_expiration_updated',$ingRow['name'].' -> '.($expValue??'Cleared'));
        $msg=$expValue!==null?($ingRow['name'].' expiration date set to '.$expValue.'.'):($ingRow['name'].' expiration date cleared.');
        $msgType='success';
      }
    }
  } elseif(!$canRecordMovements){
    http_response_code(403);
    $msg='Only Admin or Inventory staff can record stock movements.'; $msgType='danger';
  } else {
    $iid=filter_var($_POST['ingredient_id']??null,FILTER_VALIDATE_INT);
    $qtyInput=$_POST['quantity']??'';
    $type=is_scalar($_POST['movement_type']??null)?(string)$_POST['movement_type']:'';
    $note=is_scalar($_POST['note']??null)?trim((string)$_POST['note']):'';
    $parsedExp=parse_optional_ymd_date($_POST['expiration_date']??'');
    $expValue=$parsedExp['value'];
    $validExpDate=$parsedExp['valid'];
    $qty=is_numeric($qtyInput)?(float)$qtyInput:0.0;
    if($iid===false || $iid<1){
      $msg='Choose a valid ingredient.'; $msgType='danger';
    } elseif(!$validExpDate){
      $msg='Enter a valid expiration date (YYYY-MM-DD) or leave it blank.'; $msgType='danger';
    } elseif(!is_numeric($qtyInput) || $qty<=0 || $qty>99999999.999 || !in_array($type,['stock_in','adjustment_add','adjustment_subtract','waste'],true)){
      $msg='Enter a positive quantity (up to 99,999,999.999) and valid movement type.'; $msgType='danger';
    } elseif(preg_match('/\A.{0,150}\z/us',$note)!==1){
      $msg='Reference / note must be 150 characters or fewer.'; $msgType='danger';
    } else {
      $isDeduction=in_array($type,['waste','adjustment_subtract'],true);
      $change=$isDeduction?-abs($qty):abs($qty);
      $dbMovementType=$type==='stock_in'?'stock_in':($type==='waste'?'waste':'adjustment');
      $pdo->beginTransaction();
      try{
        $lock=$pdo->prepare("SELECT id,name,unit,current_stock FROM ingredients WHERE id=? AND active=1 FOR UPDATE");
        $lock->execute([$iid]);
        $ingredient=$lock->fetch();
        if(!$ingredient){ throw new DomainException('The ingredient could not be found.'); }
        if($isDeduction && ((float)$ingredient['current_stock']+$change)<-0.0005){
          throw new DomainException('Cannot deduct '.$qty.' '.$ingredient['unit'].' from '.$ingredient['name'].'. Only '.(float)$ingredient['current_stock'].' '.$ingredient['unit'].' is recorded in stock.');
        }
        if($type==='stock_in' && $expValue!==null){
          $pdo->prepare("UPDATE ingredients SET current_stock=current_stock+?, expiration_date=? WHERE id=?")->execute([$change,$expValue,$iid]);
        } else {
          $pdo->prepare("UPDATE ingredients SET current_stock=current_stock+? WHERE id=?")->execute([$change,$iid]);
        }
        $pdo->prepare("INSERT INTO inventory_movements(ingredient_id,movement_type,quantity_change,reference_text,recorded_by) VALUES(?,?,?,?,?)")->execute([$iid,$dbMovementType,$change,$note,$_SESSION['user']['id']]);
        log_audit($pdo,'inventory_'.$type,$ingredient['name'].': '.($change>0?'+':'').$change.' '.$ingredient['unit'].($expValue!==null && $type==='stock_in'?' · Exp: '.$expValue:'').($note!==''?' · '.$note:''));
        $pdo->commit();
        $msg='Inventory movement recorded.'; $msgType='success';
      }catch(DomainException $e){
        $pdo->rollBack(); $msg=$e->getMessage(); $msgType='danger';
      }catch(Throwable $e){
        $pdo->rollBack(); $msg='Could not record movement.'; $msgType='danger';
      }
    }
  }
}
$locations=$pdo->query("SELECT sl.*, COUNT(i.id) AS item_count FROM storage_locations sl LEFT JOIN ingredients i ON i.storage_location_id=sl.id AND i.active=1 WHERE sl.active=1 GROUP BY sl.id ORDER BY sl.sort_order, sl.id")->fetchAll();
$locationFilterInput=is_scalar($_GET['location']??null)?(string)$_GET['location']:'all';
$locationFilter='all';
if($locationFilterInput==='unassigned'){
  $locationFilter='unassigned';
} elseif($locationFilterInput==='expiring'){
  $locationFilter='expiring';
} elseif(filter_var($locationFilterInput,FILTER_VALIDATE_INT)!==false && (int)$locationFilterInput>0){
  $locationFilter=(int)$locationFilterInput;
}
$allIngredients=$pdo->query("SELECT i.*, sl.name AS location_name, sl.station AS location_station FROM ingredients i LEFT JOIN storage_locations sl ON sl.id=i.storage_location_id WHERE i.active=1 ORDER BY i.name")->fetchAll();
$unassignedCount=0;
$expiringCount=0;
$filteredIngredients=[];
$activeLocationTitle='All storage containers';
foreach($allIngredients as &$ing){
  $ing['_expiry']=ingredient_expiry_state($ing['expiration_date']??null,3);
  if(empty($ing['storage_location_id'])){ $unassignedCount++; }
  $isExpiringOrExpired=in_array($ing['_expiry']['state'],['expired','soon'],true);
  if($isExpiringOrExpired){ $expiringCount++; }
  if($locationFilter==='all'
     || ($locationFilter==='unassigned' && empty($ing['storage_location_id']))
     || ($locationFilter==='expiring' && $isExpiringOrExpired)
     || (is_int($locationFilter) && (int)$ing['storage_location_id']===$locationFilter)){
    $filteredIngredients[]=$ing;
  }
}
unset($ing);
if($locationFilter==='unassigned'){
  $activeLocationTitle='Unassigned ingredients';
} elseif($locationFilter==='expiring'){
  $activeLocationTitle='Expiring soon or expired (within 3 days)';
} elseif(is_int($locationFilter)){
  foreach($locations as $loc){
    if((int)$loc['id']===$locationFilter){ $activeLocationTitle=$loc['name']; break; }
  }
}
$movements=$pdo->query("SELECT m.*,i.name,i.unit FROM inventory_movements m JOIN ingredients i ON i.id=m.ingredient_id ORDER BY m.id DESC LIMIT 30")->fetchAll();
require __DIR__.'/includes/header.php';
?>
<div class="app-page-head"><div><span class="app-page-kicker">Stock control</span><h1>Inventory</h1><p>Track stock by storage container (freezers, dry racks, and chillers) and monitor reorder levels.</p></div><span class="badge rounded-pill text-bg-light border px-3 py-2"><?=count($allIngredients)?> active ingredients</span></div>
<nav class="dashboard-tabset mb-4" aria-label="Inventory sections">
  <ul class="nav nav-tabs app-dashboard-tabs">
    <li class="nav-item"><a class="nav-link <?=$activeSection==='stock'?'active':''?>" href="inventory.php?section=stock" <?=$activeSection==='stock'?'aria-current="page"':''?>>Stock &amp; Containers</a></li>
    <?php if($canRecordMovements):?>
    <li class="nav-item"><a class="nav-link <?=$activeSection==='movement'?'active':''?>" href="inventory.php?section=movement" <?=$activeSection==='movement'?'aria-current="page"':''?>>Record Movement</a></li>
    <?php endif;?>
    <li class="nav-item"><a class="nav-link <?=$activeSection==='converter'?'active':''?>" href="inventory.php?section=converter" <?=$activeSection==='converter'?'aria-current="page"':''?>>Unit Converter</a></li>
    <li class="nav-item"><a class="nav-link <?=$activeSection==='movements'?'active':''?>" href="inventory.php?section=movements" <?=$activeSection==='movements'?'aria-current="page"':''?>>Recent Movements</a></li>
  </ul>
</nav>
<?php if($msg):?><div class="alert alert-<?=h($msgType)?>" role="status"><?=h($msg)?></div><?php endif;?>
<?php if($activeSection==='movement' && $canRecordMovements):?>
<section class="card mb-4"><div class="card-body">
<div class="app-section-head mt-0"><div><h2>Record stock movement</h2><p>Choose an ingredient and enter the quantity to record.</p></div></div>
<form method="post" class="row g-3 align-items-end"><?=csrf_field()?><input type="hidden" name="action" value="movement"><input type="hidden" name="section" value="movement">
<div class="col-lg-3"><label class="form-label" for="movement-ingredient">Ingredient</label><select id="movement-ingredient" class="form-select" name="ingredient_id" required><?php foreach($allIngredients as $i):?><option value="<?=$i['id']?>"><?=h($i['name'])?> (<?=h($i['current_stock'])?> <?=h($i['unit'])?>)</option><?php endforeach;?></select></div>
<div class="col-sm-6 col-lg-2"><label class="form-label" for="movement-type">Movement type</label><select id="movement-type" class="form-select" name="movement_type"><option value="stock_in">Stock In (+)</option><option value="adjustment_add">Adjustment (+)</option><option value="adjustment_subtract">Adjustment (-)</option><option value="waste">Waste (-)</option></select></div>
<div class="col-sm-6 col-lg-2"><label class="form-label" for="movement-quantity">Quantity</label><input id="movement-quantity" class="form-control" type="number" step=".001" min=".001" name="quantity" placeholder="0.000" required></div>
<div class="col-sm-6 col-lg-2"><label class="form-label" for="movement-expiration">Expiration (optional)</label><input id="movement-expiration" class="form-control" type="date" name="expiration_date"></div>
<div class="col-sm-6 col-lg-2"><label class="form-label" for="movement-note">Reference / note</label><input id="movement-note" class="form-control" name="note" maxlength="150" placeholder="Optional note"></div>
<div class="col-lg-1"><button class="btn btn-primary w-100">Save</button></div>
</form></div></section>
<?php endif;?>
<?php if($activeSection==='movement' || $activeSection==='converter'):?>
<section class="card mb-4" aria-labelledby="unit-converter-title"><div class="card-body">
<div class="app-section-head mt-0"><div><h2 id="unit-converter-title">Unit converter</h2><p>Quickly convert supplier quantities (e.g. ml to L, g to kg) before recording stock.</p></div></div>
<div class="row g-3 align-items-end">
  <div class="col-sm-6 col-lg-3"><label class="form-label" for="conv-amount">Amount</label><input id="conv-amount" class="form-control" type="number" step="any" min="0" value="15000" placeholder="Enter value"></div>
  <div class="col-sm-6 col-lg-2"><label class="form-label" for="conv-from">From</label><select id="conv-from" class="form-select"><optgroup label="Volume"><option value="ml" selected>ml</option><option value="L">L</option><option value="tsp">tsp (5 ml)</option><option value="tbsp">tbsp (15 ml)</option><option value="cup">cup (240 ml)</option><option value="fl_oz">fl oz</option></optgroup><optgroup label="Weight"><option value="mg">mg</option><option value="g">g</option><option value="kg">kg</option><option value="oz">oz</option><option value="lb">lb</option></optgroup></select></div>
  <div class="col-sm-4 col-lg-1"><button class="btn btn-outline-secondary w-100" id="conv-swap" type="button" title="Swap units" aria-label="Swap units">⇄</button></div>
  <div class="col-sm-8 col-lg-2"><label class="form-label" for="conv-to">To</label><select id="conv-to" class="form-select"><optgroup label="Volume"><option value="ml">ml</option><option value="L" selected>L</option><option value="tsp">tsp (5 ml)</option><option value="tbsp">tbsp (15 ml)</option><option value="cup">cup (240 ml)</option><option value="fl_oz">fl oz</option></optgroup><optgroup label="Weight"><option value="mg">mg</option><option value="g">g</option><option value="kg">kg</option><option value="oz">oz</option><option value="lb">lb</option></optgroup></select></div>
  <div class="col-sm-8 col-lg-2"><div class="form-label">Converted</div><div id="conv-result" class="form-control fw-bold text-nowrap" aria-live="polite">15 L</div></div>
  <div class="col-sm-4 col-lg-2"><button class="btn btn-outline-primary w-100" id="conv-apply" type="button"<?=$activeSection==='movement'?'':' hidden'?>>Use in quantity</button></div>
</div>
</div></section>
<?php endif;?>
<?php if($activeSection==='stock'):?>
<section class="mb-4" aria-labelledby="containers-heading">
  <div class="app-section-head">
    <div>
      <h2 id="containers-heading">Storage containers</h2>
      <p>Select a freezer, pantry rack, or chiller to inspect what ingredients are stored inside.</p>
    </div>
  </div>
  <div class="row g-2">
    <div class="col-6 col-md-4 col-lg-3 col-xl-2">
      <a class="card storage-container-card text-decoration-none h-100 <?=$locationFilter==='all'?'border-primary':''?>" href="inventory.php?section=stock&amp;location=all">
        <div class="card-body py-2 px-3">
          <div class="small text-muted">Overview</div>
          <div class="fw-semibold">All containers</div>
          <div class="small mt-1"><span class="badge rounded-pill text-bg-primary"><?=count($allIngredients)?> items</span></div>
        </div>
      </a>
    </div>
    <?php foreach($locations as $loc):$isActiveLoc=is_int($locationFilter)&&$locationFilter===(int)$loc['id'];?>
    <div class="col-6 col-md-4 col-lg-3 col-xl-2">
      <a class="card storage-container-card text-decoration-none h-100 <?=$isActiveLoc?'border-primary':''?>" data-station="<?=h($loc['station'])?>" href="inventory.php?section=stock&amp;location=<?=$loc['id']?>">
        <div class="card-body py-2 px-3">
          <div class="small text-muted"><?=h($loc['station'])?> · <?=h($loc['container_type'])?></div>
          <div class="fw-semibold"><?=h($loc['name'])?></div>
          <div class="small mt-1"><span class="badge rounded-pill <?=$isActiveLoc?'text-bg-primary':'text-bg-secondary'?>"><?=(int)$loc['item_count']?> items</span></div>
        </div>
      </a>
    </div>
    <?php endforeach;?>
    <div class="col-6 col-md-4 col-lg-3 col-xl-2">
      <a class="card storage-container-card text-decoration-none h-100 <?=$locationFilter==='unassigned'?'border-primary':''?>" href="inventory.php?section=stock&amp;location=unassigned">
        <div class="card-body py-2 px-3">
          <div class="small text-muted">Needs assignment</div>
          <div class="fw-semibold">Unassigned</div>
          <div class="small mt-1"><span class="badge rounded-pill <?=$locationFilter==='unassigned'?'text-bg-primary':'text-bg-warning'?>"><?=$unassignedCount?> items</span></div>
        </div>
      </a>
    </div>
    <div class="col-6 col-md-4 col-lg-3 col-xl-2">
      <a class="card storage-container-card text-decoration-none h-100 <?=$locationFilter==='expiring'?'border-primary':''?>" href="inventory.php?section=stock&amp;location=expiring">
        <div class="card-body py-2 px-3">
          <div class="small text-muted">FEFO alert</div>
          <div class="fw-semibold">Expiring / Expired</div>
          <div class="small mt-1"><span class="badge rounded-pill <?=$expiringCount>0?'text-bg-danger':'text-bg-success'?>"><?=$expiringCount?> items</span></div>
        </div>
      </a>
    </div>
  </div>
</section>
<section class="mb-4"><div class="app-section-head"><div><h2>Current stock · <?=h($activeLocationTitle)?></h2><p>Stock quantities, reorder levels, expiration dates, and assigned storage containers.</p></div><div style="min-width:240px;max-width:340px;width:100%;"><input type="search" id="stock-search" class="form-control" placeholder="Search ingredient, container, or unit..." aria-label="Search current stock" autocomplete="off"></div></div>
<div class="table-responsive"><table class="table table-striped align-middle"><thead><tr><th>Ingredient</th><th>Stock</th><th>Reorder level</th><th>Storage container</th><th>Expiration date</th><th>Status</th></tr></thead><tbody id="stock-table-body"><?php if(!$filteredIngredients):?><tr><td colspan="6" class="text-center text-muted py-4">No ingredients match this container or filter.</td></tr><?php endif;?><?php foreach($filteredIngredients as $i):$expiry=$i['_expiry']??ingredient_expiry_state($i['expiration_date']??null,3);?><tr class="stock-row" data-search="<?=h(strtolower($i['name'].' '.($i['location_name']??'unassigned').' '.$i['unit']))?>"><td class="fw-semibold"><?=h($i['name'])?></td><td><?php $stockValue=(float)$i['current_stock'];?><span class="<?=$stockValue<0?'text-danger fw-bold':''?>"><?=h($i['current_stock'])?> <?=h($i['unit'])?></span></td><td><?=h($i['reorder_level'])?> <?=h($i['unit'])?></td><td><form method="post" action="inventory.php?section=stock&amp;location=<?=h((string)$locationFilter)?>" class="container-assign-form d-flex gap-1 align-items-center"><?=csrf_field()?><input type="hidden" name="action" value="assign_location"><input type="hidden" name="section" value="stock"><input type="hidden" name="ingredient_id" value="<?=$i['id']?>"><select class="form-select form-select-sm" name="storage_location_id" aria-label="Storage container for <?=h($i['name'])?>"><option value="">Unassigned</option><?php foreach($locations as $loc):?><option value="<?=$loc['id']?>" <?=(int)($i['storage_location_id']??0)===(int)$loc['id']?'selected':''?>><?=h($loc['name'])?></option><?php endforeach;?></select><button class="btn btn-sm btn-outline-secondary" type="submit">Save</button></form></td><td><form method="post" action="inventory.php?section=stock&amp;location=<?=h((string)$locationFilter)?>" class="container-assign-form d-flex gap-1 align-items-center"><?=csrf_field()?><input type="hidden" name="action" value="update_expiration"><input type="hidden" name="section" value="stock"><input type="hidden" name="ingredient_id" value="<?=$i['id']?>"><input class="form-control form-control-sm" type="date" name="expiration_date" value="<?=h((string)($i['expiration_date']??''))?>" aria-label="Expiration date for <?=h($i['name'])?>"><button class="btn btn-sm btn-outline-secondary" type="submit">Save</button></form></td><td><?php if($stockValue<0):?><span class="badge rounded-pill text-bg-danger">Negative · Recount</span><?php elseif($stockValue<=(float)$i['reorder_level']):?><span class="badge rounded-pill text-bg-warning">Low stock</span><?php else:?><span class="badge rounded-pill text-bg-success">In stock</span><?php endif;?><?php if($expiry['state']==='expired'):?> <span class="badge rounded-pill text-bg-danger"><?=h($expiry['badge_label'])?></span><?php elseif($expiry['state']==='soon'):?> <span class="badge rounded-pill text-bg-warning"><?=h($expiry['badge_label'])?></span><?php endif;?></td></tr><?php endforeach;?><tr id="stock-no-match" hidden><td colspan="6" class="text-center text-muted py-4">No matching ingredients found.</td></tr></tbody></table></div></section>
<?php endif;?>
<?php if($activeSection==='movements'):?>
<section><div class="app-section-head"><div><h2>Recent movements</h2><p>The latest 30 recorded inventory changes.</p></div></div>
<div class="table-responsive"><table class="table table-striped"><thead><tr><th>Date</th><th>Ingredient</th><th>Type</th><th>Change</th><th>Reference</th></tr></thead><tbody><?php foreach($movements as $m):?><tr><td class="text-nowrap"><?=h($m['created_at'])?></td><td class="fw-semibold"><?=h($m['name'])?></td><td><?=h($m['movement_type'])?></td><td><?=h($m['quantity_change'])?> <?=h($m['unit'])?></td><td><?=h($m['reference_text'])?></td></tr><?php endforeach;?></tbody></table></div></section>
<?php endif;?>
<script>
(function(){
  const units={
    ml:{group:'volume',factor:1,label:'ml',defaultTo:'L'},
    L:{group:'volume',factor:1000,label:'L',defaultTo:'ml'},
    tsp:{group:'volume',factor:5,label:'tsp'},
    tbsp:{group:'volume',factor:15,label:'tbsp'},
    cup:{group:'volume',factor:240,label:'cup'},
    fl_oz:{group:'volume',factor:29.5735,label:'fl oz'},
    mg:{group:'weight',factor:0.001,label:'mg',defaultTo:'g'},
    g:{group:'weight',factor:1,label:'g',defaultTo:'kg'},
    kg:{group:'weight',factor:1000,label:'kg',defaultTo:'g'},
    oz:{group:'weight',factor:28.3495,label:'oz',defaultTo:'g'},
    lb:{group:'weight',factor:453.592,label:'lb',defaultTo:'kg'}
  };
  const amountEl=document.getElementById('conv-amount');
  const fromEl=document.getElementById('conv-from');
  const toEl=document.getElementById('conv-to');
  const resultEl=document.getElementById('conv-result');
  const swapEl=document.getElementById('conv-swap');
  const applyEl=document.getElementById('conv-apply');
  const qtyEl=document.getElementById('movement-quantity');
  let lastConverted=15;

  function syncTargetOptions(){
    const group=units[fromEl.value].group;
    Array.from(toEl.options).forEach(function(opt){
      opt.disabled=units[opt.value].group!==group;
    });
    if(units[toEl.value].group!==group){
      toEl.value=units[fromEl.value].defaultTo||(group==='volume'?'L':'kg');
    }
  }

  function formatNumber(n){
    return Number(n.toFixed(6)).toString();
  }

  function convert(){
    const raw=parseFloat(amountEl.value);
    if(Number.isNaN(raw) || raw<0){
      lastConverted=null;
      resultEl.textContent='—';
      return;
    }
    const from=units[fromEl.value];
    const to=units[toEl.value];
    const converted=(raw*from.factor)/to.factor;
    lastConverted=converted;
    resultEl.textContent=formatNumber(converted)+' '+to.label;
  }

  if(amountEl && fromEl && toEl){
    fromEl.addEventListener('change',function(){ syncTargetOptions(); convert(); });
    toEl.addEventListener('change',convert);
    amountEl.addEventListener('input',convert);
    swapEl.addEventListener('click',function(){
      const oldFrom=fromEl.value;
      fromEl.value=toEl.value;
      syncTargetOptions();
      toEl.value=oldFrom;
      convert();
    });
    if(applyEl){
      applyEl.addEventListener('click',function(){
        if(lastConverted!==null && qtyEl){
          qtyEl.value=Number(lastConverted.toFixed(3));
          qtyEl.focus();
        }
      });
    }
    syncTargetOptions();
    convert();
  }

  const stockSearch=document.getElementById('stock-search');
  const stockRows=Array.from(document.querySelectorAll('.stock-row'));
  const stockNoMatch=document.getElementById('stock-no-match');
  if(stockSearch && stockRows.length>0){
    stockSearch.addEventListener('input',function(){
      const q=stockSearch.value.trim().toLowerCase();
      let visible=0;
      stockRows.forEach(function(row){
        const show=!q || (row.dataset.search||'').indexOf(q)!==-1;
        row.hidden=!show;
        if(show){ visible++; }
      });
      if(stockNoMatch){ stockNoMatch.hidden=visible>0; }
    });
  }
})();
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
