<?php
require_once __DIR__.'/includes/db.php'; require_once __DIR__.'/includes/auth.php'; require_once __DIR__.'/includes/table_availability.php'; require_once __DIR__.'/includes/order_batches.php'; require_roles(['admin','waiter']);
ensure_order_batch_schema($pdo);
$msg=''; $submittedQuantities=[]; $submittedOrderNote=''; $selectedTableId=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf_or_fail();
  $items=$_POST['qty']??[]; $chosen=[]; $total=0; $orderError='';
  $submittedQuantities=is_array($items)?$items:[];
  $orderNoteInput=$_POST['order_note']??'';
  if(!is_scalar($orderNoteInput)){
    $orderError='The order customization note was invalid.';
  } else {
    $submittedOrderNote=trim((string)$orderNoteInput);
    if(preg_match('/\A.{0,500}\z/us',$submittedOrderNote)!==1){ $orderError='The order customization note must be 500 characters or fewer.'; }
  }
  $tableInput=$_POST['table_id']??'';
  if($orderError==='' && !is_scalar($tableInput)){
    $orderError='The selected table was invalid. Please choose an available table.';
  } elseif($orderError==='' && (string)$tableInput!==''){
    $tableValue=filter_var((string)$tableInput,FILTER_VALIDATE_INT);
    if($tableValue===false || $tableValue<1){ $orderError='The selected table was invalid. Please choose an available table.'; }
    else { $selectedTableId=(int)$tableValue; }
  }
  if(!is_array($items)){
    $orderError='The order form was invalid. Please try again.';
  } else {
    foreach($items as $productKey=>$quantityValue){
      if($orderError!==''){ break; }
      if(!is_scalar($quantityValue)){
        $orderError='A product quantity was invalid.';
        break;
      }
      $qty=(int)$quantityValue;
      if($qty<1){ continue; }
      if($qty>999){
        $orderError='Quantity per menu item cannot exceed 999.';
        break;
      }
      $productId=filter_var((string)$productKey,FILTER_VALIDATE_INT);
      if($productId===false || $productId<1){
        $orderError='A selected menu item was invalid.';
        break;
      }
      $s=$pdo->prepare("SELECT id,price FROM products WHERE id=? AND is_available=1");
      $s->execute([$productId]);
      if($p=$s->fetch()){
        $chosen[]=['id'=>$p['id'],'price'=>$p['price'],'qty'=>$qty];
        $total+=$p['price']*$qty;
      }
    }
  }
  if($orderError!==''){
    $msg=$orderError;
  } elseif($chosen){
    $pdo->beginTransaction();
    try{
      $table=$selectedTableId;
      $existingOrderId=null;
      if($table!==null){ $existingOrderId=lock_dining_table_for_order($pdo,$table); }
      $waiterId=(int)$_SESSION['user']['id'];
      if($existingOrderId!==null){
        $existingOrderQuery=$pdo->prepare("SELECT id,waiter_id,order_note,created_at FROM orders WHERE id=? FOR UPDATE");
        $existingOrderQuery->execute([$existingOrderId]);
        $existingOrder=$existingOrderQuery->fetch();
        if(!$existingOrder){ throw new DomainException('The active order for this table could not be found.'); }
        $batch=create_order_batch($pdo,$existingOrderId,$waiterId,$submittedOrderNote,$existingOrder);
        $it=$pdo->prepare("INSERT INTO order_items(order_id,batch_id,product_id,quantity,unit_price,line_total) VALUES(?,?,?,?,?,?)");
        foreach($chosen as $c){ $it->execute([$existingOrderId,$batch['id'],$c['id'],$c['qty'],$c['price'],$c['qty']*$c['price']]); }
        $pdo->prepare("UPDATE orders SET total=total+?,status='submitted',bill_requested=0,bill_requested_at=NULL WHERE id=?")->execute([$total,$existingOrderId]);
        log_audit($pdo,'order_round_added','Order #'.$existingOrderId.' round #'.$batch['batch_number'].' added · ₱'.number_format($total,2));
        $pdo->commit();
        $msg="Additional order (Round #{$batch['batch_number']}) was added to Order #$existingOrderId and sent to the cashier for kitchen printing.";
      } else {
        $s=$pdo->prepare("INSERT INTO orders(table_id,waiter_id,total,order_note,status) VALUES(?,?,?,?,'submitted')");$s->execute([$table,$waiterId,$total,$submittedOrderNote]);$oid=(int)$pdo->lastInsertId();
        $batch=create_order_batch($pdo,$oid,$waiterId,$submittedOrderNote);
        $it=$pdo->prepare("INSERT INTO order_items(order_id,batch_id,product_id,quantity,unit_price,line_total) VALUES(?,?,?,?,?,?)");
        foreach($chosen as $c){ $it->execute([$oid,$batch['id'],$c['id'],$c['qty'],$c['price'],$c['qty']*$c['price']]); }
        if($table){$pdo->prepare("UPDATE dining_tables SET status='occupied' WHERE id=?")->execute([$table]);}
        log_audit($pdo,'order_created','Order #'.$oid.' created · ₱'.number_format($total,2));
        $pdo->commit();
        $msg="Order #$oid was sent to the cashier. Waiters stay on this page; cashier staff can view it on the Cashier page.";
      }
      $submittedQuantities=[]; $submittedOrderNote=''; $selectedTableId=null;
    }catch(DomainException $e){$pdo->rollBack();$msg=$e->getMessage();}
    catch(Throwable $e){$pdo->rollBack();$msg='Could not create order. Check setup and try again.';}
  } else $msg='Select at least one menu item quantity.';
}
$products=$pdo->query("SELECT p.*,c.name AS category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE p.is_available=1 ORDER BY c.id,p.name")->fetchAll();
$productGroups=[];
foreach($products as $p){ $productGroups[$p['category_name']??'Uncategorized'][]=$p; }
$tables=load_dining_table_availability($pdo);
$activeTableOrders=load_active_table_orders_map($pdo);
$tableGroups=[];
foreach($tables as $table){ $tableGroups[$table['table_group']][]=$table; }
$role=$_SESSION['user']['role'];
require __DIR__.'/includes/header.php';
?>
<?php if($role==='waiter'):?><div class="waiter-station"><?php endif;?>
<div class="app-page-head"><div><span class="app-page-kicker"><?= $role==='waiter'?'Waiter station':'Order entry'?></span><h1>Point of Sale</h1><p>Select menu items, customize them, and send the order to the cashier.</p></div><span class="badge rounded-pill text-bg-light border px-3 py-2"><?=count($products)?> menu items</span></div>
<?php if($msg):?><div class="alert alert-info" role="status"><?=h($msg)?></div><?php endif;?>
<form method="post" class="waiter-pos" id="new-order"><?=csrf_field()?>
<div class="pos-workspace">
  <section class="pos-menu-panel" aria-label="Menu items">
    <div class="pos-menu-heading"><div><span class="pos-overline">Menu</span><h2>Choose items</h2></div><span class="pos-live-count"><span></span> <?=count($products)?> available</span></div>
    <div class="pos-category-tabs" role="group" aria-label="Filter menu by category"><button class="pos-category-button is-active" type="button" data-category-filter="*" aria-pressed="true">All items</button><?php foreach($productGroups as $categoryName=>$categoryProducts):?><button class="pos-category-button" type="button" data-category-filter="<?=h($categoryName)?>" aria-pressed="false"><?=h($categoryName)?></button><?php endforeach;?></div>
    <div class="pos-product-grid" id="pos-products">
      <?php if(!$products):?><div class="pos-menu-empty">No available products. Ask an admin to check the menu setup.</div><?php endif;?>
      <?php foreach($products as $p):
        $initialQty=is_scalar($submittedQuantities[$p['id']]??null)?max(0,(int)$submittedQuantities[$p['id']]):0;
      ?>
      <button class="pos-product" type="button" data-product-id="<?=$p['id']?>" data-product-name="<?=h($p['name'])?>" data-product-price="<?=h(number_format((float)$p['price'],2,'.',''))?>" data-category="<?=h($p['category_name']??'Uncategorized')?>" aria-label="Add <?=h($p['name'])?> to order">
        <span class="pos-product-topline"><span class="pos-product-dot"></span><span class="pos-add-hint">Add +</span></span>
        <span class="pos-product-name"><?=h($p['name'])?></span>
        <span class="pos-product-price">₱<?=number_format($p['price'],2)?></span>
      </button>
      <input type="hidden" name="qty[<?=$p['id']?>]" value="<?=$initialQty?>" data-qty-field="<?=$p['id']?>">
      <?php endforeach;?>
    </div>
  </section>
  <aside class="pos-summary-panel" aria-label="Current order">
    <div class="pos-summary-heading"><div><span class="pos-overline">Current ticket</span><h2>Order summary</h2></div><span class="pos-ticket-badge">POS</span></div>
    <label class="form-label" for="order-table">Table / service type</label>
    <select id="order-table" class="form-select pos-table-select" name="table_id"><option class="pos-table-option is-takeout" value="" data-availability="takeout" data-status-label="Takeout / no table selected" data-submit-label="Send order to cashier">Takeout / no table</option><?php foreach($tableGroups as $groupName=>$groupTables):?><optgroup label="<?=h($groupName)?>"><?php foreach($groupTables as $t):$selected=$selectedTableId===(int)$t['id']?' selected':'';$canSelect=$t['is_available'] || $t['can_add_order'];$disabled=$canSelect?'':' disabled';$activeOrder=$t['can_add_order']?($activeTableOrders[(int)$t['id']]??null):null;if($t['is_available']){$availabilityClass='available';$optionLabel=$t['display_name'].' · '.$t['capacity_label'].' · '.$t['availability_label'];$statusLabel='Available — starts a new order';$submitLabel='Send order to cashier';}elseif($t['can_add_order']){$availabilityClass='add-order';$orderTag=$activeOrder?('Order #'.$activeOrder['id'].' · ₱'.number_format($activeOrder['total'],2)):'Active order';$optionLabel=$t['display_name'].' · '.$t['capacity_label'].' · Occupied — add to '.$orderTag;$statusLabel='Occupied ('.$orderTag.') — new items will be added to this bill';$submitLabel=$activeOrder?('Add items to Order #'.$activeOrder['id']):'Add items to table order';}else{$availabilityClass=$t['availability_label']==='Partially occupied'?'partial':'occupied';$optionLabel=$t['display_name'].' · '.$t['capacity_label'].' · '.$t['availability_label'];$statusLabel=$t['availability_label'];$submitLabel='Send order to cashier';}?><option class="pos-table-option is-<?=$availabilityClass?>" data-availability="<?=$availabilityClass?>" data-status-label="<?=h($statusLabel)?>" data-submit-label="<?=h($submitLabel)?>" value="<?=$t['id']?>"<?=$selected?><?=$disabled?>>● <?=h($optionLabel)?></option><?php endforeach;?></optgroup><?php endforeach;?></select>
    <div class="pos-table-selected-status is-takeout" id="pos-table-selected-status" role="status" aria-live="polite"><span class="pos-table-selected-dot" aria-hidden="true"></span><span id="pos-table-selected-label">Takeout / no table selected</span></div>
    <p class="pos-table-availability-help">Choose an available table for a new order, or select an occupied table to add items to its existing bill.</p>
    <div class="pos-cart-title"><strong>Order items</strong><span id="pos-item-count">0 items</span></div>
    <div id="pos-empty-cart" class="pos-empty-cart"><span class="pos-empty-icon">+</span><span>Tap a menu item to add it to this order.</span></div>
    <div id="pos-cart-lines" class="pos-cart-lines" aria-live="polite"></div>
    <label class="form-label mt-3" for="order-note">Order customization note</label>
    <textarea id="order-note" class="form-control pos-order-note" name="order_note" rows="2" maxlength="500" placeholder="Instructions for this order or addition, e.g. well done or less spicy"><?=h($submittedOrderNote)?></textarea>
    <p class="pos-table-availability-help">This note applies to the items you are sending now and appears on the kitchen ticket.</p>
    <div class="pos-totals"><div><span>Subtotal</span><strong id="pos-subtotal">₱0.00</strong></div><div class="pos-grand-total"><span>Total</span><strong id="pos-total">₱0.00</strong></div></div>
    <button class="btn btn-primary pos-submit-button" id="pos-submit-button" type="submit"><span id="pos-submit-label">Send order to cashier</span> <span aria-hidden="true">→</span></button>
    <p class="pos-summary-footnote">The cashier reviews and prints the order, then records payment.</p>
  </aside>
</div>
</form>
<script>
(function(){
  var cart=new Map();
  var productButtons=Array.from(document.querySelectorAll('.pos-product'));
  var cartLines=document.getElementById('pos-cart-lines');
  var emptyCart=document.getElementById('pos-empty-cart');
  var countLabel=document.getElementById('pos-item-count');
  var subtotalLabel=document.getElementById('pos-subtotal');
  var totalLabel=document.getElementById('pos-total');
  var tableSelect=document.getElementById('order-table');
  var tableStatus=document.getElementById('pos-table-selected-status');
  var tableStatusLabel=document.getElementById('pos-table-selected-label');
  var submitLabel=document.getElementById('pos-submit-label');
  if(tableSelect && tableStatus && tableStatusLabel){
    function updateTableStatus(){
      var selectedOption=tableSelect.options[tableSelect.selectedIndex];
      var status=selectedOption.dataset.availability||'takeout';
      tableStatus.classList.remove('is-available','is-add-order','is-partial','is-occupied','is-takeout');
      tableStatus.classList.add('is-'+status);
      tableStatusLabel.textContent=selectedOption.dataset.statusLabel||'Takeout / no table selected';
      if(submitLabel){
        submitLabel.textContent=selectedOption.dataset.submitLabel||'Send order to cashier';
      }
    }
    tableSelect.addEventListener('change',updateTableStatus);
    updateTableStatus();
  }
  if(!cartLines){return;}

  productButtons.forEach(function(button){
    var id=button.dataset.productId;
    var qtyField=document.querySelector('[data-qty-field="'+id+'"]');
    cart.set(id,{
      button:button,
      name:button.dataset.productName,
      price:parseFloat(button.dataset.productPrice),
      quantity:parseInt(qtyField.value,10)||0,
      qtyField:qtyField
    });
    button.addEventListener('click',function(){
      var item=cart.get(id);
      item.quantity++;
      renderCart();
    });
  });

  function makeButton(text,label,action){
    var button=document.createElement('button');
    button.type='button';
    button.className='pos-quantity-button';
    button.textContent=text;
    button.setAttribute('aria-label',label);
    button.addEventListener('click',action);
    return button;
  }

  function renderCart(){
    var total=0;
    var count=0;
    var lineCount=0;
    cartLines.replaceChildren();
    cart.forEach(function(item,id){
      item.qtyField.value=item.quantity;
      item.button.classList.toggle('is-selected',item.quantity>0);
      if(item.quantity<1){return;}
      lineCount++;
      count+=item.quantity;
      total+=item.price*item.quantity;

      var line=document.createElement('article');
      line.className='pos-cart-line';
      var top=document.createElement('div');
      top.className='pos-cart-line-top';
      var name=document.createElement('strong');
      name.textContent=item.name;
      var price=document.createElement('span');
      price.textContent='₱'+(item.price*item.quantity).toFixed(2);
      top.append(name,price);

      var controls=document.createElement('div');
      controls.className='pos-cart-controls';
      controls.appendChild(makeButton('−','Remove one '+item.name,function(){
        item.quantity=Math.max(0,item.quantity-1);
        renderCart();
      }));
      var quantity=document.createElement('span');
      quantity.className='pos-quantity-value';
      quantity.textContent=String(item.quantity);
      controls.append(quantity);
      controls.appendChild(makeButton('+','Add one '+item.name,function(){
        item.quantity++;
        renderCart();
      }));
      line.append(top,controls);
      cartLines.appendChild(line);
    });
    emptyCart.hidden=lineCount>0;
    countLabel.textContent=count+' '+(count===1?'item':'items');
    subtotalLabel.textContent='₱'+total.toFixed(2);
    totalLabel.textContent='₱'+total.toFixed(2);
  }

  document.querySelectorAll('.pos-category-button').forEach(function(categoryButton){
    categoryButton.addEventListener('click',function(){
      var category=categoryButton.dataset.categoryFilter;
      document.querySelectorAll('.pos-category-button').forEach(function(button){
        var active=button===categoryButton;
        button.classList.toggle('is-active',active);
        button.setAttribute('aria-pressed',active?'true':'false');
      });
      productButtons.forEach(function(productButton){
        productButton.hidden=category!=='*' && productButton.dataset.category!==category;
      });
    });
  });

  renderCart();
})();
</script>
<?php if($role==='waiter'):?></div><?php endif;?>
<?php require __DIR__.'/includes/footer.php'; ?>
