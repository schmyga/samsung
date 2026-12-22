<?php
/* Внутренний CLI-runner одного сохранённого compact EPG запроса. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc < 2 || !is_file($argv[1])) exit(2);
$req = json_decode((string)file_get_contents($argv[1]), true);
if (!is_array($req)) exit(3);
define('ANDROZON_EPG_CRON', true);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array(
    'mode' => 'now',
    'mac' => (string)($req['mac'] ?? ''),
    'id' => (string)($req['id'] ?? ''),
    'source' => (string)($req['source'] ?? ''),
    'ids' => (string)($req['ids'] ?? ''),
    'channels' => (string)($req['channels'] ?? '')
);
ob_start();
require __DIR__ . '/epg.php';
