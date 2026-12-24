<?php
/* Быстрый общий now/next Sharavoz: только чтение готового cron JSON. */
require __DIR__ . '/lib.php';

function now_error($code, $error)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    echo json_encode(array('ok' => false, 'error' => $error));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    header('Access-Control-Allow-Origin: *');
    http_response_code(204); exit;
}
$mac = norm_mac($_POST['mac'] ?? $_GET['mac'] ?? '');
$id = norm_mac($_POST['id'] ?? $_GET['id'] ?? '');
if ($mac === '' && $id === '') now_error(400, 'bad_device');
$dev = device_resolve($mac, $id);
if (!$dev || (string)($dev['status'] ?? 'active') !== 'active') now_error(403, 'denied');
$source = trim((string)($_POST['source'] ?? $_GET['source'] ?? ''));
if (!preg_match('~^https?://(?:[^/]+\.)?link-pile\.ch/iptv/p/~i', $source)) now_error(400, 'bad_source');
$profile = isset($dev['profile']) && is_array($dev['profile']) ? $dev['profile'] : array();
$allowed = array();
foreach ((array)($profile['playlists'] ?? array()) as $pl) {
    $u = is_array($pl) ? trim((string)($pl['url'] ?? '')) : trim((string)$pl);
    if ($u !== '') $allowed[$u] = true;
}
if (!$allowed && !empty($profile['liveUrl'])) $allowed[trim((string)$profile['liveUrl'])] = true;
if (!isset($allowed[$source])) now_error(403, 'source_denied');
$file = data_dir() . '/epg-now/' . md5($source) . '.json';
$saved = json_read($file, array());
if (empty($saved['channels']) || time() - (int)($saved['updated'] ?? 0) > 40 * 3600) {
    now_error(503, 'not_ready');
}
$now = time(); $out = array();
foreach ($saved['channels'] as $ch => $list) {
    $keep = array();
    foreach ((array)$list as $p) {
        if ((int)($p['stop'] ?? 0) <= $now) continue;
        $keep[] = $p;
        if (count($keep) >= 2) break;
    }
    if ($keep) $out[(string)$ch] = $keep;
}
$data = array('ok' => true, 'updated' => $now, 'storage' => 'sharavoz-static', 'channels' => $out);
$raw = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=60');
header('Content-Length: ' . strlen($raw));
echo $raw;
