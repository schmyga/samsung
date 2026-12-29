<?php
require_once __DIR__ . '/lib.php';

function log_token($s)
{
    $s = strtolower(trim((string)$s));
    return preg_match('/^[a-f0-9]{24}$/', $s) ? $s : '';
}

function log_dir()
{
    $d = data_dir() . '/logs';
    if (!is_dir($d)) @mkdir($d, 0770, true);
    return $d;
}

function log_cleanup($dir)
{
    $now = time();
    foreach ((array)glob($dir . '/*.txt') as $f) {
        if (is_file($f) && $now - (int)@filemtime($f) > 3600) @unlink($f);
    }
}

$dir = log_dir();
log_cleanup($dir);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || $raw === '' || strlen($raw) > 131072) {
        json_out(array('ok' => false, 'error' => 'bad_log'), 400);
    }
    /* Логи шлёт только ТВ по действию пользователя; лимит от абуза диском. */
    if (!rate_hit('log_upload', 20, 600)) {
        json_out(array('ok' => false, 'error' => 'rate_limited'), 429);
    }
    /* Запрещаем управляющие байты, но сохраняем переносы и UTF-8 текст. */
    $raw = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $raw);
    try { $token = bin2hex(random_bytes(12)); }
    catch (Throwable $e) { $token = substr(hash('sha256', uniqid('', true) . mt_rand()), 0, 24); }
    $file = $dir . '/' . $token . '.txt';
    if (@file_put_contents($file, $raw, LOCK_EX) === false) {
        json_out(array('ok' => false, 'error' => 'write_failed'), 500);
    }
    @chmod($file, 0660);
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $base = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'iptv.androzon.de');
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $url = $base . $path . '/log.php?t=' . $token;
    json_out(array('ok' => true, 'url' => $url, 'download' => $url . '&download=1', 'expires' => time() + 3600));
}

$token = log_token($_GET['t'] ?? '');
$file = $token !== '' ? $dir . '/' . $token . '.txt' : '';
if ($file === '' || !is_file($file) || time() - (int)@filemtime($file) > 3600) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Log not found or expired.";
    exit;
}
if (isset($_GET['download'])) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="AndrozonTV-log-' . $token . '.txt"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}
$url = 'log.php?t=' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '&download=1';
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>AndrozonTV Log</title><style>body{margin:0;background:#11161b;color:#eef3f6;font:18px Arial,sans-serif;display:grid;min-height:100vh;place-items:center}.box{max-width:680px;padding:40px;text-align:center;background:#1d252c;border-radius:18px}a{display:inline-block;padding:16px 26px;background:#18a76b;color:#fff;border-radius:10px;text-decoration:none;font-weight:bold}p{color:#aebbc4;line-height:1.5}</style></head><body><div class="box"><h1>AndrozonTV — журнал</h1><p>Файл временный и будет автоматически удалён через 1 час.</p><a href="<?= $url ?>">Скачать журнал TXT</a></div></body></html>
