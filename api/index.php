<?php
$posDir = dirname(__DIR__) . '/Timusan_Restaurant_Capstone/restaurant_pos';
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$uriPath = is_string($uriPath) ? $uriPath : '/';

if ($uriPath === '/app.css' || str_ends_with($uriPath, '/app.css')) {
    $cssPath = $posDir . '/app.css';
    if (is_file($cssPath)) {
        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: public, max-age=300');
        readfile($cssPath);
        exit;
    }
}

$trimmed = trim($uriPath, '/');
$script = $trimmed === '' ? 'index.php' : basename($trimmed);

$allowed = array_map('basename', glob($posDir . '/*.php') ?: []);
$target = $posDir . '/' . $script;

if (in_array($script, $allowed, true) && is_file($target)) {
    $_SERVER['SCRIPT_NAME'] = '/' . $script;
    $_SERVER['PHP_SELF'] = '/' . $script;
    chdir($posDir);
    require $target;
    exit;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Not Found';
