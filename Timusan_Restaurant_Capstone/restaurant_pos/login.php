<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/auth.php';
$error=($_GET['disabled']??'')==='1'?'Your account is inactive. Contact an administrator.':'';
if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!csrf_is_valid()){
    $error='Your session expired. Please sign in again.';
  } else {
    $stmt=$pdo->prepare("SELECT u.*,r.role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE username=? AND is_active=1");
    $stmt->execute([trim((string)($_POST['username']??''))]); $u=$stmt->fetch();
    if($u && password_verify((string)($_POST['password']??''), $u['password_hash'])){
      session_regenerate_id(true);
      $_SESSION['csrf_token']=bin2hex(random_bytes(32));
      $_SESSION['user']=['id'=>(int)$u['id'],'name'=>$u['full_name'],'role'=>$u['role_name']];
      log_audit($pdo,'user_login','Signed in as '.$u['role_name'],(int)$u['id']);
      $landing='dashboard.php';
      if($u['role_name']==='waiter'){ $landing='orders.php'; }
      elseif($u['role_name']==='head_chef'){ $landing='purchase_requests.php'; }
      elseif($u['role_name']==='kitchen_staff'){ $landing='stock_requests.php'; }
      header('Location: '.$landing); exit;
    } else {
      $error='Invalid username or password.';
    }
  }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sign in · Timusan Restaurant</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="app.css?v=20261207-dark" rel="stylesheet"></head>
<body><main class="login-shell">
<section class="login-showcase"><div class="login-brand"><span class="login-brand-mark" aria-hidden="true">TS</span><span>Timusan<small>RESTAURANT SYSTEM</small></span></div><div class="login-message"><span class="eyebrow">Restaurant operations</span><h1>Everything in sync.<br>Service in motion.</h1><p>Manage orders, inventory, recipes, and daily operations from one place.</p></div><div class="login-footnote">Timusan Restaurant · Staff management portal</div></section>
<section class="login-panel"><div class="login-card"><h2>Welcome back</h2><p class="intro">Sign in to continue to your workspace.</p>
<?php if($error):?><div class="alert alert-danger" role="alert"><?=h($error)?></div><?php endif;?>
<form method="post"><?=csrf_field()?><label class="form-label" for="login-username">Username</label><input id="login-username" class="form-control mb-3" name="username" autocomplete="username" required><label class="form-label" for="login-password">Password</label><input id="login-password" class="form-control mb-4" type="password" name="password" autocomplete="current-password" required><button class="btn btn-primary w-100">Sign in</button></form>
</div></section></main></body></html>
