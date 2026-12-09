<?php
require_once __DIR__.'/includes/db.php'; require_once __DIR__.'/includes/auth.php'; require_roles(['admin','inventory']);
$msg='';
$msgType='info';
if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf_or_fail();
  $iid=filter_var($_POST['ingredient_id']??null,FILTER_VALIDATE_INT);
  $qtyInput=$_POST['quantity']??'';
  $type=is_scalar($_POST['movement_type']??null)?(string)$_POST['movement_type']:'';
  $note=is_scalar($_POST['note']??null)?trim((string)$_POST['note']):'';
  $qty=is_numeric($qtyInput)?(float)$qtyInput:0.0;
  if($iid===false || $iid<1){
    $msg='Choose a valid ingredient.'; $msgType='danger';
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
      $pdo->prepare("UPDATE ingredients SET current_stock=current_stock+? WHERE id=?")->execute([$change,$iid]);
      $pdo->prepare("INSERT INTO inventory_movements(ingredient_id,movement_type,quantity_change,reference_text,recorded_by) VALUES(?,?,?,?,?)")->execute([$iid,$dbMovementType,$change,$note,$_SESSION['user']['id']]);
      log_audit($pdo,'inventory_'.$type,$ingredient['name'].': '.($change>0?'+':'').$change.' '.$ingredient['unit'].($note!==''?' · '.$note:''));
      $pdo->commit();
      $msg='Inventory movement recorded.'; $msgType='success';
    }catch(DomainException $e){
      $pdo->rollBack(); $msg=$e->getMessage(); $msgType='danger';
    }catch(Throwable $e){
      $pdo->rollBack(); $msg='Could not record movement.'; $msgType='danger';
    }
  }
}
$ingredients=$pdo->query("SELECT * FROM ingredients WHERE active=1 ORDER BY name")->fetchAll();
$movements=$pdo->query("SELECT m.*,i.name,i.unit FROM inventory_movements m JOIN ingredients i ON i.id=m.ingredient_id ORDER BY m.id DESC LIMIT 30")->fetchAll();
require __DIR__.'/includes/header.php';
?>
<div class="app-page-head"><div><span class="app-page-kicker">Stock control</span><h1>Inventory</h1><p>Record incoming stock, adjustments, and waste; keep an eye on reorder levels.</p></div><span class="badge rounded-pill text-bg-light border px-3 py-2"><?=count($ingredients)?> active ingredients</span></div>
<?php if($msg):?><div class="alert alert-<?=h($msgType)?>" role="status"><?=h($msg)?></div><?php endif;?>
<section class="card mb-4"><div class="card-body">
<div class="app-section-head mt-0"><div><h2>Record stock movement</h2><p>Choose an ingredient and enter the quantity to record.</p></div></div>
<form method="post" class="row g-3 align-items-end"><?=csrf_field()?>
<div class="col-lg-4"><label class="form-label" for="movement-ingredient">Ingredient</label><select id="movement-ingredient" class="form-select" name="ingredient_id" required><?php foreach($ingredients as $i):?><option value="<?=$i['id']?>"><?=h($i['name'])?> (<?=h($i['current_stock'])?> <?=h($i['unit'])?>)</option><?php endforeach;?></select></div>
<div class="col-sm-6 col-lg-2"><label class="form-label" for="movement-type">Movement type</label><select id="movement-type" class="form-select" name="movement_type"><option value="stock_in">Stock In (+)</option><option value="adjustment_add">Adjustment (+)</option><option value="adjustment_subtract">Adjustment (-)</option><option value="waste">Waste (-)</option></select></div>
<div class="col-sm-6 col-lg-2"><label class="form-label" for="movement-quantity">Quantity</label><input id="movement-quantity" class="form-control" type="number" step=".001" min=".001" name="quantity" placeholder="0.000" required></div>
<div class="col-lg-3"><label class="form-label" for="movement-note">Reference / note</label><input id="movement-note" class="form-control" name="note" maxlength="150" placeholder="Optional note"></div>
<div class="col-lg-1"><button class="btn btn-primary w-100">Save</button></div>
</form></div></section>
<section class="card mb-4" aria-labelledby="unit-converter-title"><div class="card-body">
<div class="app-section-head mt-0"><div><h2 id="unit-converter-title">Unit converter</h2><p>Quickly convert supplier quantities (e.g. ml to L, g to kg) before recording stock.</p></div></div>
<div class="row g-3 align-items-end">
  <div class="col-sm-6 col-lg-3"><label class="form-label" for="conv-amount">Amount</label><input id="conv-amount" class="form-control" type="number" step="any" min="0" value="15000" placeholder="Enter value"></div>
  <div class="col-sm-6 col-lg-2"><label class="form-label" for="conv-from">From</label><select id="conv-from" class="form-select"><optgroup label="Volume"><option value="ml" selected>ml</option><option value="L">L</option><option value="tsp">tsp (5 ml)</option><option value="tbsp">tbsp (15 ml)</option><option value="cup">cup (240 ml)</option><option value="fl_oz">fl oz</option></optgroup><optgroup label="Weight"><option value="mg">mg</option><option value="g">g</option><option value="kg">kg</option><option value="oz">oz</option><option value="lb">lb</option></optgroup></select></div>
  <div class="col-sm-4 col-lg-1"><button class="btn btn-outline-secondary w-100" id="conv-swap" type="button" title="Swap units" aria-label="Swap units">⇄</button></div>
  <div class="col-sm-8 col-lg-2"><label class="form-label" for="conv-to">To</label><select id="conv-to" class="form-select"><optgroup label="Volume"><option value="ml">ml</option><option value="L" selected>L</option><option value="tsp">tsp (5 ml)</option><option value="tbsp">tbsp (15 ml)</option><option value="cup">cup (240 ml)</option><option value="fl_oz">fl oz</option></optgroup><optgroup label="Weight"><option value="mg">mg</option><option value="g">g</option><option value="kg">kg</option><option value="oz">oz</option><option value="lb">lb</option></optgroup></select></div>
  <div class="col-sm-8 col-lg-2"><div class="form-label">Converted</div><div id="conv-result" class="form-control fw-bold text-nowrap" aria-live="polite">15 L</div></div>
  <div class="col-sm-4 col-lg-2"><button class="btn btn-outline-primary w-100" id="conv-apply" type="button">Use in quantity</button></div>
</div>
</div></section>
<section class="mb-4"><div class="app-section-head"><div><h2>Current stock</h2><p>Stock quantities compared with each ingredient's reorder point.</p></div></div>
<div class="table-responsive"><table class="table table-striped"><thead><tr><th>Ingredient</th><th>Stock</th><th>Reorder level</th><th>Status</th></tr></thead><tbody><?php foreach($ingredients as $i):?><tr><td class="fw-semibold"><?=h($i['name'])?></td><td><?php $stockValue=(float)$i['current_stock'];?><span class="<?=$stockValue<0?'text-danger fw-bold':''?>"><?=h($i['current_stock'])?> <?=h($i['unit'])?></span></td><td><?=h($i['reorder_level'])?> <?=h($i['unit'])?></td><td><?php if($stockValue<0):?><span class="badge rounded-pill text-bg-danger">Negative · Recount</span><?php elseif($stockValue<=(float)$i['reorder_level']):?><span class="badge rounded-pill text-bg-warning">Low stock</span><?php else:?><span class="badge rounded-pill text-bg-success">In stock</span><?php endif;?></td></tr><?php endforeach;?></tbody></table></div></section>
<section><div class="app-section-head"><div><h2>Recent movements</h2><p>The latest 30 recorded inventory changes.</p></div></div>
<div class="table-responsive"><table class="table table-striped"><thead><tr><th>Date</th><th>Ingredient</th><th>Type</th><th>Change</th><th>Reference</th></tr></thead><tbody><?php foreach($movements as $m):?><tr><td class="text-nowrap"><?=h($m['created_at'])?></td><td class="fw-semibold"><?=h($m['name'])?></td><td><?=h($m['movement_type'])?></td><td><?=h($m['quantity_change'])?> <?=h($m['unit'])?></td><td><?=h($m['reference_text'])?></td></tr><?php endforeach;?></tbody></table></div></section>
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
  applyEl.addEventListener('click',function(){
    if(lastConverted!==null && qtyEl){
      qtyEl.value=Number(lastConverted.toFixed(3));
      qtyEl.focus();
    }
  });

  syncTargetOptions();
  convert();
})();
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
