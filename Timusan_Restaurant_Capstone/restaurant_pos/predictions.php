<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/includes/auth.php';
require_once __DIR__.'/includes/restock_list.php';
require_roles(['admin','inventory']);

ensure_ml_prediction_schema($pdo);
$isAdmin=$_SESSION['user']['role']==='admin';

function ml_api_request(string $path, string $method = 'GET', ?array $payload = null, int $timeout = 10): array
{
  $baseUrl = rtrim((string)(getenv('ML_API_URL') ?: 'http://127.0.0.1:5000'), '/');
  $ch = curl_init($baseUrl.$path);
  $opts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => $timeout,
    CURLOPT_CONNECTTIMEOUT => 2,
  ];
  if ($method === 'POST') {
    $opts[CURLOPT_POST] = true;
    $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
    $opts[CURLOPT_POSTFIELDS] = json_encode($payload ?? new stdClass());
  }
  curl_setopt_array($ch, $opts);
  $body = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $curlErr = curl_error($ch);
  curl_close($ch);
  $decoded = is_string($body) && $body !== '' ? json_decode($body, true) : null;
  return ['ok' => $body !== false && $status > 0, 'status' => $status, 'data' => is_array($decoded) ? $decoded : null, 'error' => $curlErr];
}

function reset_ml_offline_fallback(PDO $pdo): array
{
  $deletedModels = 0;
  $modelDir = dirname(__DIR__).DIRECTORY_SEPARATOR.'machine_learning'.DIRECTORY_SEPARATOR.'models';
  if (is_dir($modelDir)) {
    foreach (glob($modelDir.DIRECTORY_SEPARATOR.'*.joblib') ?: [] as $file) {
      if (is_file($file) && @unlink($file)) { $deletedModels++; }
    }
    $report = $modelDir.DIRECTORY_SEPARATOR.'training_report.json';
    if (is_file($report)) { @unlink($report); }
  }
  $deletedRows = (int)$pdo->exec('DELETE FROM ml_predictions');
  return ['status' => 'reset', 'deleted_models' => $deletedModels, 'deleted_predictions' => $deletedRows, 'offline_fallback' => true];
}

function fetch_prediction_history(PDO $pdo): array
{
  return $pdo->query("SELECT p.*,i.name,i.unit FROM ml_predictions p JOIN ingredients i ON i.id=p.ingredient_id ORDER BY p.id DESC LIMIT 30")->fetchAll();
}

$action = is_scalar($_GET['action'] ?? null) ? (string)$_GET['action'] : '';
if ($action !== '' && in_array($action, ['start', 'status', 'stop', 'reset', 'restart'], true)) {
  header('Content-Type: application/json; charset=utf-8');
  if ($action === 'start' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_fail(true);
    $res = ml_api_request('/predict-all/start', 'POST', ['force_retrain' => false], 10);
    if (!$res['ok']) {
      http_response_code(503);
      echo json_encode(['error' => 'Prediction service unavailable. Start the Flask app (python app.py) in machine_learning/.']);
      exit;
    }
    if ($res['status'] === 202) {
      log_audit($pdo, 'ml_started', 'Started ML training and forecasting');
    }
    http_response_code($res['status']);
    echo json_encode($res['data'] ?? ['error' => 'Invalid response from ML service.']);
    exit;
  }
  if ($action === 'status') {
    $res = ml_api_request('/predict-all/status', 'GET', null, 5);
    if (!$res['ok']) {
      http_response_code(503);
      echo json_encode(['status' => 'offline', 'error' => 'Prediction service unavailable.']);
      exit;
    }
    $payload = $res['data'] ?? [];
    if (in_array($payload['status'] ?? '', ['completed', 'stopped'], true)) {
      $payload['history'] = fetch_prediction_history($pdo);
    }
    http_response_code($res['status']);
    echo json_encode($payload);
    exit;
  }
  if (in_array($action, ['stop', 'reset', 'restart'], true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_fail(true);
    if (!$isAdmin) {
      http_response_code(403);
      echo json_encode(['error' => 'Only administrators can stop, reset, or restart ML training.']);
      exit;
    }
    if ($action === 'stop') {
      $res = ml_api_request('/predict-all/stop', 'POST', [], 5);
      if (!$res['ok']) {
        http_response_code(503);
        echo json_encode(['error' => 'Prediction service unavailable.']);
        exit;
      }
      log_audit($pdo, 'ml_stopped', 'Requested ML training stop');
      http_response_code($res['status']);
      echo json_encode($res['data'] ?? []);
      exit;
    }
    if ($action === 'reset') {
      $res = ml_api_request('/predict-all/reset', 'POST', [], 10);
      if (!$res['ok']) {
        $offline = reset_ml_offline_fallback($pdo);
        log_audit($pdo, 'ml_reset', 'Offline reset: ' . $offline['deleted_models'] . ' model(s), ' . $offline['deleted_predictions'] . ' row(s)');
        echo json_encode($offline);
        exit;
      }
      if ($res['status'] === 200) {
        $d = $res['data'] ?? [];
        log_audit($pdo, 'ml_reset', ($d['deleted_models'] ?? 0) . ' model(s), ' . ($d['deleted_predictions'] ?? 0) . ' row(s)');
      }
      http_response_code($res['status']);
      echo json_encode($res['data'] ?? []);
      exit;
    }
    if ($action === 'restart') {
      $resetRes = ml_api_request('/predict-all/reset', 'POST', [], 10);
      if (!$resetRes['ok']) {
        http_response_code(503);
        echo json_encode(['error' => 'Prediction service unavailable. Start the Flask app (python app.py) in machine_learning/.']);
        exit;
      }
      if ($resetRes['status'] !== 200) {
        http_response_code($resetRes['status']);
        echo json_encode($resetRes['data'] ?? ['error' => 'Could not reset before restarting.']);
        exit;
      }
      $startRes = ml_api_request('/predict-all/start', 'POST', ['force_retrain' => true], 10);
      if ($startRes['status'] === 202) {
        log_audit($pdo, 'ml_restarted', 'Cleared models and restarted full ML retraining');
      }
      http_response_code($startRes['status'] ?: 500);
      echo json_encode($startRes['data'] ?? ['error' => 'Could not restart predictions.']);
      exit;
    }
  }
  http_response_code(405);
  echo json_encode(['error' => 'Method not allowed.']);
  exit;
}

$result=null;$error='';$notice='';
if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf_or_fail();
  $postOp=is_scalar($_POST['ml_op']??null)?(string)$_POST['ml_op']:'run';
  if(in_array($postOp,['reset','restart'],true) && !$isAdmin){
    http_response_code(403);
    exit('Only administrators can reset or restart ML models.');
  }
  if($postOp==='reset'){
    $res=ml_api_request('/predict-all/reset','POST',[],10);
    if($res['ok'] && $res['status']===200){
      $d=$res['data']??[];
      log_audit($pdo,'ml_reset',($d['deleted_models']??0).' model(s), '.($d['deleted_predictions']??0).' row(s)');
      $notice='ML predictions and saved model files were reset. POS sales history is preserved.';
    }
    elseif(!$res['ok']){
      $offline=reset_ml_offline_fallback($pdo);
      log_audit($pdo,'ml_reset','Offline reset: '.$offline['deleted_models'].' model(s), '.$offline['deleted_predictions'].' row(s)');
      $notice='ML predictions and saved model files were reset (Flask offline).';
    }
    else{ $error=$res['data']['error']??'Could not reset predictions.'; }
  } elseif($postOp==='restart'){
    $resetRes=ml_api_request('/predict-all/reset','POST',[],10);
    if(!$resetRes['ok']){ $error='Prediction service unavailable. Start the Flask app (python app.py) in machine_learning/ and try again.'; }
    elseif($resetRes['status']!==200){ $error=$resetRes['data']['error']??'Stop training before restarting.'; }
    else{
      $runRes=ml_api_request('/predict-all','POST',[],45);
      if($runRes['ok'] && $runRes['status']===200 && isset($runRes['data']['predictions'])){
        log_audit($pdo,'ml_restarted','Cleared models and restarted full ML retraining');
        $result=$runRes['data'];
      }
      else{ $error='Prediction service unavailable during restart.'; }
    }
  } else {
    $runRes=ml_api_request('/predict-all','POST',[],45);
    if($runRes['ok'] && $runRes['status']===200 && isset($runRes['data']['predictions'])){
      log_audit($pdo,'ml_started','Ran ML predictions');
      $result=$runRes['data'];
    }
    else{
      $detail=is_array($runRes['data']) && !empty($runRes['data']['error'])?' ('.$runRes['data']['error'].')':'';
      $error='Prediction service unavailable'.$detail.'. Start the Flask app (python app.py) in machine_learning/ and try again.';
    }
  }
}

$historyStats=$pdo->query("SELECT COUNT(DISTINCT consumption_date) AS recorded_days,MIN(consumption_date) AS start_date FROM daily_consumption")->fetch();
$recordedDays=(int)($historyStats['recorded_days']??0);
$rows=fetch_prediction_history($pdo);
require __DIR__.'/includes/header.php';
?>
<div class="app-page-head"><div><span class="app-page-kicker">Planning tools</span><h1>Inventory predictions</h1><p>Progressive daily learning from Day 1 that upgrades to Random Forest and forecasts when to restock over the next 7 days.</p></div><span class="badge rounded-pill text-bg-light border px-3 py-2">Machine learning</span></div>

<section class="card mb-4"><div class="card-body">
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
    <div>
      <h2 class="h5 mb-1">Generate daily &amp; 7-day forecast</h2>
      <p class="text-muted mb-1">Automatically adapts each day from paid POS sales: Day 1–6 daily average → Day 7–13 weekly pattern → Day 14+ Random Forest.</p>
      <p class="small text-muted mb-0">Sales history recorded: <strong><?=$recordedDays?> <?=$recordedDays===1?'day':'days'?></strong><?php if(!empty($historyStats['start_date'])):?> (since <?=h($historyStats['start_date'])?>)<?php endif;?> · Models auto-retrain when new daily sales arrive.</p>
    </div>
    <form method="post" id="ml-controls-form" class="d-flex flex-wrap gap-2">
      <?=csrf_field()?>
      <a class="btn btn-outline-secondary" href="print_restock.php" target="_blank" rel="noopener">Print restock list</a>
      <button class="btn btn-primary" id="ml-run-btn" type="submit" name="ml_op" value="run">Run predictions</button>
      <?php if($isAdmin):?>
      <button class="btn btn-danger" id="ml-stop-btn" type="button" disabled>Stop training</button>
      <button class="btn btn-outline-primary" id="ml-restart-btn" type="submit" name="ml_op" value="restart">Restart</button>
      <button class="btn btn-outline-danger" id="ml-reset-btn" type="submit" name="ml_op" value="reset">Reset</button>
      <?php endif;?>
    </form>
  </div>
  <div id="ml-progress-box" class="mt-3 d-none" aria-live="polite">
    <div class="d-flex justify-content-between small mb-1">
      <span id="ml-progress-text">Starting ML training and forecasting...</span>
      <strong id="ml-progress-count">0 / 0</strong>
    </div>
    <div class="progress" style="height: .55rem;">
      <div id="ml-progress-bar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 0%" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
    </div>
  </div>
</div></section>

<div id="ml-status-alert" class="<?=($error||$notice)?'':'d-none'?>">
  <?php if($error):?><div class="alert alert-warning" role="alert"><?=h($error)?></div><?php endif;?>
  <?php if($notice):?><div class="alert alert-info" role="status"><?=h($notice)?></div><?php endif;?>
</div>

<div id="ml-live-results">
<?php if($result):
  $predictions=$result['predictions']??[];
  $summary=$result['summary']??[];
  $dayColumns=$predictions && !empty($predictions[0]['daily_forecast'])?$predictions[0]['daily_forecast']:[];
?>
<div class="alert alert-success" role="status">Forecast updated for <?=count($predictions)?> active ingredients. Random Forest active for <?=(int)($summary['trained_rf_count']??0)?> ingredient(s); <?=(int)($summary['learning_count']??0)?> in early daily/weekly learning.</div>

<section class="mb-4">
  <div class="app-section-head"><div><h2>Weekly restock forecast</h2><p>Next-day demand, 7-day total usage, when stock reaches reorder level, and recommended restock quantity.</p></div></div>
  <?php if(!$predictions):?><div class="card"><div class="card-body text-muted">No active ingredients found. Add ingredients in System Setup or Inventory first.</div></div>
  <?php else:?>
  <div class="table-responsive"><table class="table table-striped align-middle">
    <thead><tr><th>Ingredient</th><th>Learning stage</th><th>Tomorrow</th><th>7-Day total</th><th>Current stock</th><th>When to restock</th><th>Restock qty (Week)</th><th>Priority</th></tr></thead>
    <tbody>
      <?php foreach($predictions as $p):
        $badgeClass=$p['priority']==='Urgent'?'text-bg-danger':($p['priority']==='Restock soon'?'text-bg-warning':'text-bg-success');
      ?>
      <tr>
        <td class="fw-semibold"><?=h($p['ingredient'])?></td>
        <td><span class="badge rounded-pill text-bg-light border"><?=h($p['learning_stage']??'Baseline')?></span></td>
        <td><?=h($p['predicted_consumption'])?> <?=h($p['unit'])?></td>
        <td><?=h($p['predicted_week_consumption']??0)?> <?=h($p['unit'])?></td>
        <td><?=h($p['current_stock'])?> <?=h($p['unit'])?><div class="small text-muted">Reorder at <?=h($p['reorder_level']??0)?> <?=h($p['unit'])?></div></td>
        <td><strong><?=h($p['restock_timing_label']??'—')?></strong><?php if(isset($p['days_of_supply']) && $p['days_of_supply']!==null):?><div class="small text-muted">~<?=h($p['days_of_supply'])?> days supply</div><?php endif;?></td>
        <td><strong><?=h($p['recommended_week_restock']??$p['recommended_restock'])?> <?=h($p['unit'])?></strong><?php if((float)($p['recommended_restock']??0)>0):?><div class="small text-muted">Tomorrow min: <?=h($p['recommended_restock'])?> <?=h($p['unit'])?></div><?php endif;?></td>
        <td><span class="badge rounded-pill <?=$badgeClass?>"><?=h($p['priority'])?></span></td>
      </tr>
      <?php endforeach;?>
    </tbody>
  </table></div>
  <?php endif;?>
</section>

<?php if($dayColumns):?>
<section class="mb-4">
  <div class="app-section-head"><div><h2>7-Day daily stock projection</h2><p>Projected remaining stock (and expected daily usage) from tomorrow through Day 7.</p></div></div>
  <div class="table-responsive"><table class="table table-sm table-bordered align-middle">
    <thead><tr><th>Ingredient</th><?php foreach($dayColumns as $day):?><th class="text-nowrap"><?=h($day['day_label'])?></th><?php endforeach;?></tr></thead>
    <tbody>
      <?php foreach($predictions as $p):$reorder=(float)($p['reorder_level']??0);?>
      <tr>
        <td class="fw-semibold text-nowrap"><?=h($p['ingredient'])?> <span class="text-muted fw-normal">(<?=h($p['unit'])?>)</span></td>
        <?php foreach(($p['daily_forecast']??[]) as $day):$isLow=(float)$day['projected_stock']<=$reorder;?>
        <td class="<?=$isLow?'table-warning':''?>">
          <div class="fw-semibold"><?=h($day['projected_stock'])?> left</div>
          <div class="small text-muted">-<?=h($day['predicted_consumption'])?> use</div>
        </td>
        <?php endforeach;?>
      </tr>
      <?php endforeach;?>
    </tbody>
  </table></div>
</section>
<?php endif;?>
<?php endif;?>
</div>

<section><div class="app-section-head"><div><h2>Saved prediction history</h2><p>The 30 most recent saved ingredient forecasts.</p></div></div>
<div class="table-responsive"><table class="table table-striped"><thead><tr><th>Generated</th><th>Ingredient</th><th>Stage</th><th>Tomorrow</th><th>7-Day</th><th>Stock</th><th>Restock by</th><th>Week restock</th></tr></thead><tbody id="ml-history-body"><?php if(!$rows):?><tr><td colspan="8" class="text-muted">No saved predictions yet.</td></tr><?php else:?><?php foreach($rows as $r):?><tr><td class="text-nowrap"><?=h($r['created_at'])?></td><td class="fw-semibold"><?=h($r['name'])?></td><td><?=h($r['learning_stage']?:($r['model_version']?:'—'))?></td><td><?=h($r['predicted_consumption'])?> <?=h($r['unit'])?></td><td><?=h($r['predicted_week_consumption']??0)?> <?=h($r['unit'])?></td><td><?=h($r['current_stock'])?> <?=h($r['unit'])?></td><td><?=h($r['restock_by_date']?:'7+ days')?></td><td><?=h($r['recommended_week_restock']??$r['recommended_restock'])?> <?=h($r['unit'])?></td></tr><?php endforeach;?><?php endif;?></tbody></table></div></section>

<script>
(function(){
  const CSRF_TOKEN=<?=json_encode(csrf_token())?>;
  const form=document.getElementById('ml-controls-form');
  const runBtn=document.getElementById('ml-run-btn');
  const stopBtn=document.getElementById('ml-stop-btn');
  const restartBtn=document.getElementById('ml-restart-btn');
  const resetBtn=document.getElementById('ml-reset-btn');
  const progressBox=document.getElementById('ml-progress-box');
  const progressText=document.getElementById('ml-progress-text');
  const progressCount=document.getElementById('ml-progress-count');
  const progressBar=document.getElementById('ml-progress-bar');
  const statusAlert=document.getElementById('ml-status-alert');
  const liveResults=document.getElementById('ml-live-results');
  const historyBody=document.getElementById('ml-history-body');
  let pollTimer=null;

  function setRunningState(isRunning){
    runBtn.disabled=isRunning;
    if(restartBtn){ restartBtn.disabled=isRunning; }
    if(resetBtn){ resetBtn.disabled=isRunning; }
    if(stopBtn){ stopBtn.disabled=!isRunning; }
    progressBox.classList.toggle('d-none',!isRunning);
  }

  function showAlert(type,message){
    statusAlert.replaceChildren();
    if(!message){
      statusAlert.classList.add('d-none');
      return;
    }
    const alertDiv=document.createElement('div');
    alertDiv.className='alert alert-'+type;
    alertDiv.setAttribute('role',type==='warning'||type==='danger'?'alert':'status');
    alertDiv.textContent=message;
    statusAlert.appendChild(alertDiv);
    statusAlert.classList.remove('d-none');
  }

  function el(tag,className,text){
    const node=document.createElement(tag);
    if(className){ node.className=className; }
    if(text!==undefined && text!==null){ node.textContent=String(text); }
    return node;
  }

  function renderHistory(rows){
    historyBody.replaceChildren();
    if(!rows || !rows.length){
      const tr=document.createElement('tr');
      const td=el('td','text-muted','No saved predictions yet.');
      td.colSpan=8;
      tr.appendChild(td);
      historyBody.appendChild(tr);
      return;
    }
    rows.forEach(function(r){
      const tr=document.createElement('tr');
      tr.append(
        el('td','text-nowrap',r.created_at),
        el('td','fw-semibold',r.name),
        el('td','',r.learning_stage||r.model_version||'—'),
        el('td','',r.predicted_consumption+' '+r.unit),
        el('td','',(r.predicted_week_consumption??0)+' '+r.unit),
        el('td','',r.current_stock+' '+r.unit),
        el('td','',r.restock_by_date||'7+ days'),
        el('td','',(r.recommended_week_restock??r.recommended_restock)+' '+r.unit)
      );
      historyBody.appendChild(tr);
    });
  }

  function renderForecast(data){
    liveResults.replaceChildren();
    const predictions=data.predictions||[];
    const summary=data.summary||{};
    const isStopped=data.status==='stopped';

    const banner=el(
      'div',
      'alert '+(isStopped?'alert-warning':'alert-success'),
      isStopped
        ? ('Training stopped after '+predictions.length+' ingredient(s). Completed forecasts were saved.')
        : ('Forecast updated for '+predictions.length+' active ingredients. Random Forest active for '+(summary.trained_rf_count||0)+' ingredient(s); '+(summary.learning_count||0)+' in early daily/weekly learning.')
    );
    banner.setAttribute('role','status');
    liveResults.appendChild(banner);

    const sec1=el('section','mb-4');
    const head1=el('div','app-section-head');
    const head1Inner=document.createElement('div');
    head1Inner.append(el('h2','','Weekly restock forecast'),el('p','','Next-day demand, 7-day total usage, when stock reaches reorder level, and recommended restock quantity.'));
    head1.appendChild(head1Inner);
    sec1.appendChild(head1);

    if(!predictions.length){
      const card=el('div','card');
      card.appendChild(el('div','card-body text-muted','No forecasts generated.'));
      sec1.appendChild(card);
      liveResults.appendChild(sec1);
      return;
    }

    const wrap1=el('div','table-responsive');
    const table1=el('table','table table-striped align-middle');
    const thead1=document.createElement('thead');
    const hrow1=document.createElement('tr');
    ['Ingredient','Learning stage','Tomorrow','7-Day total','Current stock','When to restock','Restock qty (Week)','Priority'].forEach(function(h){
      hrow1.appendChild(el('th','',h));
    });
    thead1.appendChild(hrow1);
    const tbody1=document.createElement('tbody');

    predictions.forEach(function(p){
      const tr=document.createElement('tr');
      const tdStage=document.createElement('td');
      tdStage.appendChild(el('span','badge rounded-pill text-bg-light border',p.learning_stage||'Baseline'));

      const tdStock=el('td','',p.current_stock+' '+p.unit);
      tdStock.appendChild(el('div','small text-muted','Reorder at '+(p.reorder_level??0)+' '+p.unit));

      const tdWhen=document.createElement('td');
      tdWhen.appendChild(el('strong','',p.restock_timing_label||'—'));
      if(p.days_of_supply!==null && p.days_of_supply!==undefined){
        tdWhen.appendChild(el('div','small text-muted','~'+p.days_of_supply+' days supply'));
      }

      const tdQty=document.createElement('td');
      tdQty.appendChild(el('strong','',(p.recommended_week_restock??p.recommended_restock)+' '+p.unit));
      if(Number(p.recommended_restock||0)>0){
        tdQty.appendChild(el('div','small text-muted','Tomorrow min: '+p.recommended_restock+' '+p.unit));
      }

      const badgeClass=p.priority==='Urgent'?'text-bg-danger':(p.priority==='Restock soon'?'text-bg-warning':'text-bg-success');
      const tdPriority=document.createElement('td');
      tdPriority.appendChild(el('span','badge rounded-pill '+badgeClass,p.priority));

      tr.append(
        el('td','fw-semibold',p.ingredient),
        tdStage,
        el('td','',p.predicted_consumption+' '+p.unit),
        el('td','',(p.predicted_week_consumption??0)+' '+p.unit),
        tdStock,
        tdWhen,
        tdQty,
        tdPriority
      );
      tbody1.appendChild(tr);
    });
    table1.append(thead1,tbody1);
    wrap1.appendChild(table1);
    sec1.appendChild(wrap1);
    liveResults.appendChild(sec1);

    const dayColumns=predictions[0].daily_forecast||[];
    if(dayColumns.length){
      const sec2=el('section','mb-4');
      const head2=el('div','app-section-head');
      const head2Inner=document.createElement('div');
      head2Inner.append(el('h2','','7-Day daily stock projection'),el('p','','Projected remaining stock (and expected daily usage) from tomorrow through Day 7.'));
      head2.appendChild(head2Inner);
      sec2.appendChild(head2);

      const wrap2=el('div','table-responsive');
      const table2=el('table','table table-sm table-bordered align-middle');
      const thead2=document.createElement('thead');
      const hrow2=document.createElement('tr');
      hrow2.appendChild(el('th','','Ingredient'));
      dayColumns.forEach(function(d){ hrow2.appendChild(el('th','text-nowrap',d.day_label)); });
      thead2.appendChild(hrow2);
      const tbody2=document.createElement('tbody');

      predictions.forEach(function(p){
        const reorder=Number(p.reorder_level||0);
        const tr=document.createElement('tr');
        const tdName=el('td','fw-semibold text-nowrap',p.ingredient+' ');
        tdName.appendChild(el('span','text-muted fw-normal','('+p.unit+')'));
        tr.appendChild(tdName);
        (p.daily_forecast||[]).forEach(function(day){
          const td=el('td',Number(day.projected_stock)<=reorder?'table-warning':'');
          td.append(
            el('div','fw-semibold',day.projected_stock+' left'),
            el('div','small text-muted','-'+day.predicted_consumption+' use')
          );
          tr.appendChild(td);
        });
        tbody2.appendChild(tr);
      });
      table2.append(thead2,tbody2);
      wrap2.appendChild(table2);
      sec2.appendChild(wrap2);
      liveResults.appendChild(sec2);
    }
  }

  function updateProgress(data){
    const total=Number(data.total||0);
    const processed=Number(data.processed||0);
    const pct=total>0?Math.round((processed/total)*100):0;
    progressBar.style.width=pct+'%';
    progressBar.setAttribute('aria-valuenow',String(pct));
    progressCount.textContent=total>0?(processed+' / '+total):'...';
    progressText.textContent=data.status==='stopping'
      ? 'Stopping after current ingredient...'
      : ('Training & forecasting'+(data.current_ingredient?': '+data.current_ingredient:'...'));
  }

  function stopPolling(){
    if(pollTimer){ clearInterval(pollTimer); pollTimer=null; }
  }

  async function pollStatus(){
    try{
      const resp=await fetch('predictions.php?action=status',{cache:'no-store'});
      const data=await resp.json();
      if(!resp.ok){
        stopPolling();
        setRunningState(false);
        showAlert('warning',data.error||'Prediction service unavailable.');
        return;
      }
      if(data.status==='running' || data.status==='stopping'){
        setRunningState(true);
        updateProgress(data);
        return;
      }
      stopPolling();
      setRunningState(false);
      if(data.status==='error'){
        showAlert('warning',data.error||'Prediction failed.');
        return;
      }
      if(data.status==='completed' || data.status==='stopped'){
        showAlert('','');
        renderForecast(data);
        if(data.history){ renderHistory(data.history); }
      }
    }catch(err){
      stopPolling();
      setRunningState(false);
      showAlert('warning','Lost connection to prediction status.');
    }
  }

  function startPolling(){
    stopPolling();
    pollTimer=setInterval(pollStatus,400);
    pollStatus();
  }

  async function triggerAction(action){
    showAlert('','');
    if(action==='restart'){
      if(!window.confirm('Restart will delete saved ML models and prediction history, then retrain from POS sales history. Continue?')){ return; }
    }
    if(action==='reset'){
      const typed=window.prompt('Type RESET to clear saved ML models and prediction history (POS sales history is kept).');
      if(typed===null || typed.trim()!=='RESET'){
        if(typed!==null){ showAlert('info','Reset cancelled. You must type RESET exactly to confirm.'); }
        return;
      }
    }
    try{
      const resp=await fetch('predictions.php?action='+encodeURIComponent(action),{
        method:'POST',
        headers:{'X-CSRF-Token':CSRF_TOKEN}
      });
      const data=await resp.json();
      if(!resp.ok){
        showAlert('warning',data.error||'Request could not be completed.');
        return;
      }
      if(action==='stop'){
        updateProgress(data);
        return;
      }
      if(action==='reset'){
        setRunningState(false);
        liveResults.replaceChildren();
        renderHistory([]);
        showAlert('info','ML predictions and saved models were reset ('+(data.deleted_models||0)+' model file(s), '+(data.deleted_predictions||0)+' prediction row(s) cleared). POS sales history is preserved.');
        return;
      }
      if(action==='start' || action==='restart'){
        if(action==='restart'){
          liveResults.replaceChildren();
          renderHistory([]);
        }
        setRunningState(true);
        updateProgress(data);
        startPolling();
      }
    }catch(err){
      setRunningState(false);
      showAlert('warning','Could not reach the prediction service. Make sure Flask (python app.py) is running.');
    }
  }

  runBtn.addEventListener('click',function(e){ e.preventDefault(); triggerAction('start'); });
  if(restartBtn){ restartBtn.addEventListener('click',function(e){ e.preventDefault(); triggerAction('restart'); }); }
  if(resetBtn){ resetBtn.addEventListener('click',function(e){ e.preventDefault(); triggerAction('reset'); }); }
  if(stopBtn){ stopBtn.addEventListener('click',function(){ stopBtn.disabled=true; triggerAction('stop'); }); }

  // Resume progress display if a training job is already active on Flask.
  fetch('predictions.php?action=status',{cache:'no-store'})
    .then(function(r){ return r.ok?r.json():null; })
    .then(function(data){
      if(data && (data.status==='running' || data.status==='stopping')){
        setRunningState(true);
        updateProgress(data);
        startPolling();
      }
    })
    .catch(function(){});
})();
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
