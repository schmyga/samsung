<?php
/* Sharavoz-first cron: один уникальный пакет за запуск, с защитой от зависания. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
$dir = data_dir() . '/epg-snapshots/requests';
if (!is_dir($dir)) { fwrite(STDOUT, "No EPG snapshot requests yet.\n"); exit(0); }

$all = array(); $sharavoz = array();
foreach (glob($dir . '/*.json') ?: array() as $file) {
    $recipe = json_decode((string)@file_get_contents($file), true);
    $channels = is_array($recipe) ? json_decode((string)($recipe['channels'] ?? ''), true) : null;
    if (!is_array($channels) || count($channels) > 500) continue;
    $recipe['_channels'] = $channels;
    $all[$file] = $recipe;
    $source = (string)($recipe['source'] ?? '');
    if (!preg_match('~^https?://(?:[^/]+\.)?link-pile\.ch/iptv/p/~i', $source)) continue;
    /* Старые версии могли зарегистрировать один пакет много раз с другими
       UI-ключами. Для общего файла важен только набор точных tvg-id. */
    $ids = array();
    foreach ($channels as $row) foreach ((array)($row['ids'] ?? array()) as $id) {
        $id = (string)$id;
        if ($id !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id)) $ids[$id] = true;
    }
    $keys = array_keys($ids); sort($keys, SORT_STRING);
    $signature = md5($source . '|' . implode(',', $keys));
    if (!isset($sharavoz[$signature]) || @filemtime($file) > @filemtime($sharavoz[$signature])) {
        $sharavoz[$signature] = $file;
    }
}
if (!$all) { fwrite(STDOUT, "No valid EPG snapshot requests.\n"); exit(0); }

/* Пока существуют Sharavoz-пакеты, старые рецепты других провайдеров не
   могут занять очередь и помешать созданию epg-now. */
$files = $sharavoz ? array_values($sharavoz) : array_keys($all);
$stateFile = data_dir() . '/epg-snapshots/cron-state.json';
$state = json_read($stateFile, array());
$done = isset($state['done']) && is_array($state['done']) ? $state['done'] : array();
$attempt = isset($state['attempt']) && is_array($state['attempt']) ? $state['attempt'] : array();
$now = time(); $freshFor = 20 * 3600; $retryAfter = 15 * 60;
$pick = ''; $oldest = PHP_INT_MAX;
foreach ($files as $file) {
    $name = basename($file);
    $at = (int)($done[$name] ?? 0);
    $tried = (int)($attempt[$name] ?? 0);
    if ($tried > 0 && $now - $tried < $retryAfter) continue;
    if ($at < $oldest) { $oldest = $at; $pick = $file; }
}
if ($pick === '') {
    fwrite(STDOUT, "EPG cron: all pending packages are cooling down after timeout/failure.\n");
    exit(0);
}
if ($oldest > 0 && $now - $oldest < $freshFor) {
    fwrite(STDOUT, 'EPG cron: all ' . count($files) . " Sharavoz packages are fresh.\n");
    exit(0);
}

$position = array_search($pick, $files, true);
$name = basename($pick); $recipe = $all[$pick];
fwrite(STDOUT, 'EPG cron: Sharavoz package ' . (($position === false ? 0 : $position) + 1) .
    '/' . count($files) . ' (' . $name . ")\n");
fflush(STDOUT);

/* Пишем попытку ДО тяжёлого дочернего процесса. Даже если Hostinger убьёт
   весь cron, следующий запуск через 5 минут перейдёт к другому пакету. */
$attempt[$name] = $now;
json_write($stateFile, array('done' => $done, 'attempt' => $attempt, 'updated' => $now));
$runner = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/epg-cron-run.php') .
    ' ' . escapeshellarg($pick) . ' > /dev/null 2>&1';
$cmd = is_executable('/usr/bin/timeout') ? '/usr/bin/timeout 50s ' . $runner : $runner;
$code = 0; exec($cmd, $unused, $code);

$source = (string)($recipe['source'] ?? '');
if ($code === 0 && $sharavoz) {
    $global = data_dir() . '/epg-now/' . md5($source) . '.json';
    $ready = json_read($global, array());
    if (empty($ready['channels']) || $now - (int)($ready['updated'] ?? 0) > 3600) $code = 4;
}
if ($code !== 0) {
    $kind = $code === 124 ? 'TIMEOUT' : 'FAILED';
    fwrite(STDOUT, 'EPG cron: ' . $kind . ', exit=' . $code .
        ". Next run will try another package.\n");
    exit(1);
}
$done[$name] = time(); unset($attempt[$name]);
json_write($stateFile, array('done' => $done, 'attempt' => $attempt, 'updated' => time()));
fwrite(STDOUT, "EPG cron: SUCCESS. Shared epg-now updated; next package runs in 5 minutes.\n");
exit(0);
