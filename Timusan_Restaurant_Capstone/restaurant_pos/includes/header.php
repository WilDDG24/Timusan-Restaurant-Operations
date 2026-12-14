<?php require_once __DIR__.'/auth.php'; ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Timusan Restaurant System</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="app.css?v=20261210-pos-tablet" rel="stylesheet">
</head><body class="<?=!empty($_SESSION['user'])?'app-shell':''?>">
<?php if(!empty($_SESSION['user'])):$currentPage=basename($_SERVER['PHP_SELF']);$role=$_SESSION['user']['role'];$waiterRecentOrdersPage=$role==='waiter' && $currentPage==='dashboard.php' && ($_GET['view']??'')==='recent-orders';?>
<aside class="offcanvas-lg offcanvas-start app-sidebar" tabindex="-1" id="appSidebar" aria-labelledby="appSidebarTitle">
  <div class="app-sidebar-header">
    <a class="app-brand" href="dashboard.php"><span class="app-brand-mark" aria-hidden="true">TS</span><span id="appSidebarTitle">Timusan<small>RESTAURANT SYSTEM</small></span></a>
    <button class="btn-close btn-close-white d-lg-none" type="button" data-bs-dismiss="offcanvas" aria-label="Close navigation"></button>
  </div>
  <div class="offcanvas-body app-sidebar-body">
    <span class="app-sidebar-label">Workspace</span>
    <nav class="navbar-nav app-sidebar-nav" aria-label="Main navigation">
      <a class="nav-link <?=$currentPage==='dashboard.php' && !$waiterRecentOrdersPage?'active':''?>" href="dashboard.php" <?=$currentPage==='dashboard.php' && !$waiterRecentOrdersPage?'aria-current="page"':''?>>Dashboard</a>
      <?php if(in_array($role,['admin','waiter'],true)):?><a class="nav-link <?=$currentPage==='orders.php'?'active':''?>" href="orders.php" <?=$currentPage==='orders.php'?'aria-current="page"':''?>>Orders</a><?php endif;?>
      <?php if($role==='waiter'):?><a class="nav-link <?=$waiterRecentOrdersPage?'active':''?>" href="dashboard.php?view=recent-orders#waiter-orders-panel" <?=$waiterRecentOrdersPage?'aria-current="page"':''?>>Recent Orders</a><?php endif;?>
      <?php if($role==='admin'):?><a class="nav-link <?=$currentPage==='cashier.php'?'active':''?>" href="cashier.php?view=pending#pending-orders" <?=$currentPage==='cashier.php'?'aria-current="page"':''?>>Cashier</a><?php endif;?>
      <?php if($role==='cashier'):?>
      <a class="nav-link <?=$currentPage==='cashier.php'?'active':''?>" href="cashier.php?view=pending#pending-orders" <?=$currentPage==='cashier.php'?'aria-current="page"':''?>>Cashier</a>
      <?php endif;?>
      <?php if(in_array($role,['admin','inventory','head_chef'],true)):?><a class="nav-link <?=$currentPage==='inventory.php'?'active':''?>" href="inventory.php" <?=$currentPage==='inventory.php'?'aria-current="page"':''?>>Inventory</a><?php endif;?>
      <?php if(in_array($role,['admin','head_chef'],true)):?><a class="nav-link <?=$currentPage==='purchase_requests.php'?'active':''?>" href="purchase_requests.php" <?=$currentPage==='purchase_requests.php'?'aria-current="page"':''?>>Purchase Requests</a><?php endif;?>
      <?php if(in_array($role,['admin','head_chef','kitchen_staff'],true)):?><a class="nav-link <?=$currentPage==='stock_requests.php'?'active':''?>" href="stock_requests.php" <?=$currentPage==='stock_requests.php'?'aria-current="page"':''?>>Stock Requests</a><?php endif;?>
      <?php if(in_array($role,['admin','inventory'],true)):?><a class="nav-link <?=$currentPage==='predictions.php'?'active':''?>" href="predictions.php" <?=$currentPage==='predictions.php'?'aria-current="page"':''?>>Predictions</a><?php endif;?>
      <?php if($role==='admin'):?><a class="nav-link <?=$currentPage==='setup.php'?'active':''?>" href="setup.php?section=products" <?=$currentPage==='setup.php'?'aria-current="page"':''?>>System Setup</a><?php endif;?>
    </nav>
    <div class="app-sidebar-footer">
      <span class="app-user-label"><?=h($_SESSION['user']['name'])?><span class="app-user-role"><?=h($role)?></span></span>
      <form method="post" action="logout.php" class="m-0"><?=csrf_field()?><button class="nav-link app-logout w-100 text-start border-0" type="submit">Sign out</button></form>
    </div>
  </div>
</aside>
<div class="app-mobile-header">
  <button class="app-mobile-menu-button" type="button" data-bs-toggle="offcanvas" data-bs-target="#appSidebar" aria-controls="appSidebar" aria-label="Open navigation"><span aria-hidden="true"><i></i><i></i><i></i></span></button>
  <a class="app-brand" href="dashboard.php"><span class="app-brand-mark" aria-hidden="true">TS</span><span>Timusan<small>RESTAURANT SYSTEM</small></span></a>
</div>
<?php endif;?>
<main class="container-fluid app-main py-4">
