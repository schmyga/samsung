<?php
/*
 * Пошаговое обновление EPG: один recipe за один запуск. Hostinger не успевает
 * обработать все большие пакеты одним процессом и обрывает его без вывода.
 * Рекомендуемый cron: каждые 5 минут.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
$dir = data_dir() . '/epg-snapshots/requests';
if (!is_dir($dir)) { fwrite(STDOUT, "No EPG snapshot requests yet.\n"); exit(0); }
$files = glob($dir . '/*.json') ?: array();
$valid = array();
foreach ($files as $file) {
    $recipe = json_decode((string)@file_get_contents($file), true);
    $channels = is_array($recipe) ? json_decode((string)($recipe['channels'] ?? ''), true) : null;
    if (!is_array($channels) || count($channels) > 500) {
        @unlink(dirname($dir) . '/' . basename($file));
        @unlink($file);
        continue;
    }
    $valid[$file] = $recipe;
}
if (!$valid) { fwrite(STDOUT, "No valid EPG snapshot requests.\n"); exit(0); }

$stateFile = data_dir() . '/epg-snapshots/cron-state.json';
$state = json_read($stateFile, array());
$done = isset($state['done']) && is_array($state['done']) ? $state['done'] : array();
$now = time(); $freshFor = 20 * 3600;
$pick = ''; $oldest = PHP_INT_MAX;
foreach ($valid as $file => $recipe) {
    $at = (int)($done[basename($file)] ?? 0);
    if ($at < $oldest) { $oldest = $at; $pick = $file; }
}
if ($pick === '' || ($oldest > 0 && $now - $oldest < $freshFor)) {
    fwrite(STDOUT, 'EPG cron: all ' . count($valid) . " recipes are fresh.\n");
    exit(0);
}

$names = array_keys($valid); $position = array_search($pick, $names, true);
$recipe = $valid[$pick];
fwrite(STDOUT, 'EPG cron: processing ' . (($position === false ? 0 : $position) + 1) .
    '/' . count($valid) . ' (' . basename($pick) . ")\n");
fflush(STDOUT);
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/epg-cron-run.php') .
    ' ' . escapeshellarg($pick) . ' > /dev/null 2>&1';
$code = 0; exec($cmd, $unused, $code);

/* Для Sharavoz успех означает, что реально появился общий статический файл. */
$source = (string)($recipe['source'] ?? '');
if ($code === 0 && preg_match('~^https?://(?:[^/]+\.)?link-pile\.ch/iptv/p/~i', $source)) {
    $global = data_dir() . '/epg-now/' . md5($source) . '.json';
    $ready = json_read($global, array());
    if (empty($ready['channels']) || $now - (int)($ready['updated'] ?? 0) > 3600) $code = 4;
}
if ($code !== 0) {
    fwrite(STDOUT, 'EPG cron: FAILED, exit=' . $code . "\n");
    exit(1);
}
$done[basename($pick)] = time();
json_write($stateFile, array('done' => $done, 'updated' => time()));
fwrite(STDOUT, "EPG cron: updated successfully. Next recipe will run in 5 minutes.\n");
exit(0);
