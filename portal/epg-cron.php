<?php
/*
 * Ежедневное обновление готовых EPG-снимков.
 * Hostinger cron: /usr/bin/php /home/USER/domains/DOMAIN/public_html/epg-cron.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
$dir = data_dir() . '/epg-snapshots/requests';
if (!is_dir($dir)) { fwrite(STDOUT, "No EPG snapshot requests yet.\n"); exit(0); }
$files = glob($dir . '/*.json') ?: array();
$ok = 0; $bad = 0;
foreach ($files as $file) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/epg-cron-run.php') . ' ' . escapeshellarg($file);
    $out = array(); $code = 0;
    exec($cmd, $out, $code);
    if ($code === 0) $ok++; else $bad++;
}
fwrite(STDOUT, 'EPG snapshots: ' . $ok . ' updated, ' . $bad . " failed.\n");
exit($bad ? 1 : 0);
