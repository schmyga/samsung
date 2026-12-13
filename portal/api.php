<?php
/*
 * API выдачи настроек по MAC-адресу и/или ID устройства.
 * GET /api.php?mac=AA:BB:CC:DD:EE:FF&id=ID-1LPTSY3
 *
 * Телевизор присылает оба адреса: реальный MAC и ID приставки.
 * Достаточно совпадения по любому из них (или по алиасу в админке).
 *
 * Ответ при успехе:
 * {"ok":true,"device":{"mac":"...","name":"...","status":"active",
 *   "updated":1690000000,"profile":{"kind":"xtream","host":"...","user":"...","pass":"..."}}}
 * Если адрес неизвестен: {"ok":false,"error":"not_found"}
 */

require __DIR__ . '/lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    json_out(array('ok' => true), 204);
}

$mac = norm_mac($_GET['mac'] ?? '');
$devId = norm_mac($_GET['id'] ?? '');
if ($mac === '' && $devId === '') {
    json_out(array('ok' => false, 'error' => 'bad_mac'), 400);
}

/* MAC и стабильный ID могут исторически оказаться двумя карточками.
   Резолвер объединит их, чтобы активация и плейлисты всегда были едины. */
$dev = device_resolve($mac, $devId);
if (!$dev) {
    json_out(array('ok' => false, 'error' => 'not_found', 'update' => update_info()));
}

device_mark_seen($dev);

$activated = array_key_exists('activated', $dev) ? (bool)$dev['activated'] : true;

$status = isset($dev['status']) ? (string)$dev['status'] : 'active';
if ($status !== 'active') {
    json_out(array('ok' => true, 'device' => array(
        'mac' => (string)$dev['mac'],
        'name' => (string)($dev['name'] ?? ''),
        'status' => $status,
        'activated' => $activated,
        'updated' => (int)($dev['updated'] ?? 0),
    ), 'update' => update_info()));
}

/* Пробный период: 7 дней с первого запуска. Если устройство так и не
   активировали, настройки больше не отдаём — телевизор сам очистит
   списки и вернётся на экран активации, а портал перестанет принимать
   новые плейлисты для этого MAC. */
if (device_blocked($dev) === 'expired') {
    json_out(array('ok' => true, 'device' => array(
        'mac' => (string)$dev['mac'],
        'name' => (string)($dev['name'] ?? ''),
        'status' => 'active',
        'activated' => false,
        'trialExpired' => true,
        'updated' => (int)($dev['updated'] ?? 0),
    ), 'update' => update_info()));
}

$p = isset($dev['profile']) && is_array($dev['profile']) ? $dev['profile'] : array();
$settingsAll = settings_load();

$playlists = array();
if (!empty($p['playlists']) && is_array($p['playlists'])) {
    foreach ($p['playlists'] as $pl) {
        $url = is_array($pl) ? trim((string)($pl['url'] ?? '')) : trim((string)$pl);
        if ($url === '') continue;
        $playlists[] = array(
            'name' => is_array($pl) ? (string)($pl['name'] ?? '') : '',
            'url' => $url,
        );
    }
}
if (!$playlists && trim((string)($p['liveUrl'] ?? '')) !== '') {
    $playlists[] = array('name' => '', 'url' => trim((string)$p['liveUrl']));
}

$profile = array(
    'kind' => ($p['kind'] ?? 'xtream') === 'm3u' ? 'm3u' : 'xtream',
    'host' => (string)($p['host'] ?? ''),
    'user' => (string)($p['user'] ?? ''),
    'pass' => (string)($p['pass'] ?? ''),
    'playlists' => $playlists,
    'liveUrl' => $playlists ? $playlists[0]['url'] : '',
    'vodKind' => in_array(($p['vodKind'] ?? ''), array('m3u', 'media24'), true) ? (string)$p['vodKind'] : '',
    'vodUrl' => (string)($p['vodUrl'] ?? ''),
    'vodUser' => (string)($p['vodUser'] ?? ''),
    'vodPass' => (string)($p['vodPass'] ?? ''),
    'vodKey' => (string)($p['vodKey'] ?? ''),
    'vodAuth' => in_array(($p['vodAuth'] ?? 'basic'), array('basic', 'query', 'none'), true)
        ? (string)($p['vodAuth'] ?? 'basic') : 'basic',
    /* EPG задаётся на портале и отдаётся через epg.php: адрес гайда
       телевизору не передаём, чтобы настройкой нельзя было управлять с ТВ. */
    'epgUrl' => '',
    'catchupTemplate' => (string)($p['catchupTemplate'] ?? ''),
    'posterBase' => trim((string)($settingsAll['poster_base'] ?? '')),
);

/* Если устройство заведено по ID, реальный MAC могли вписать в доп. адреса.
   Отдаём его отдельным полем: телевизор покажет MAC даже там, где web API
   не отдаёт его приложению. */
$realMac = '';
if (strpos((string)$dev['mac'], 'ID-') !== 0) {
    $realMac = (string)$dev['mac'];
} else {
    $aliases = isset($dev['aliases']) && is_array($dev['aliases']) ? $dev['aliases'] : array();
    foreach ($aliases as $alias) {
        if (strpos((string)$alias, 'ID-') !== 0) { $realMac = (string)$alias; break; }
    }
}

json_out(array('ok' => true, 'device' => array(
    'mac' => (string)$dev['mac'],
    'macAddress' => $realMac,
    'name' => (string)($dev['name'] ?? ''),
    'status' => 'active',
    'activated' => $activated,
    'updated' => (int)($dev['updated'] ?? 0),
    'aliases' => isset($dev['aliases']) && is_array($dev['aliases']) ? array_values($dev['aliases']) : array(),
    'profile' => $profile,
), 'update' => update_info()));

