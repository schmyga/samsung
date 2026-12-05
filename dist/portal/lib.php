<?php
/* Общие функции портала AndrozonTV: хранилище устройств, авторизация, TMDB. */

if (!defined('ANDROZON_PORTAL')) {
    define('ANDROZON_PORTAL', 1);
}

function cfg()
{
    static $c = null;
    if ($c === null) {
        $file = __DIR__ . '/config.php';
        $c = is_file($file) ? require $file : array();
        if (!is_array($c)) $c = array();
        $c += array(
            'app_name' => 'AndrozonTV',
            'timezone' => 'Europe/Berlin',
            'data_dir' => __DIR__ . '/data',
            'admin_user' => 'admin',
            'admin_hash' => '',
            'tmdb_key' => '',
            'latest_version' => '1.5.23',
            'update_url' => '',
            'update_notes' => '',
        );
    }
    return $c;
}

function data_dir()
{
    $d = cfg()['data_dir'];
    if (!is_dir($d)) @mkdir($d, 0775, true);
    return $d;
}

function json_out($data, $code = 200)
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_read($file, $default)
{
    if (!is_file($file)) return $default;
    $fp = @fopen($file, 'rb');
    if (!$fp) return $default;
    @flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    @flock($fp, LOCK_UN);
    fclose($fp);
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $default;
}

function json_write($file, $data)
{
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $tmp = $file . '.tmp' . getmypid();
    $raw = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($raw === false) return false;
    if (@file_put_contents($tmp, $raw, LOCK_EX) === false) return false;
    @chmod($tmp, 0664);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/* ---------------- одноразовые коды активации ---------------- */

function activation_codes_file()
{
    return data_dir() . '/activation_codes.json';
}

function activation_code_hash($code)
{
    return hash_hmac('sha256', (string)$code, portal_secret());
}

function activation_codes_read_locked($fp)
{
    rewind($fp);
    $raw = stream_get_contents($fp);
    $rows = json_decode($raw, true);
    return is_array($rows) ? $rows : array();
}

function activation_codes_write_locked($fp, $rows)
{
    $raw = json_encode(array_values($rows), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($raw === false) return false;
    rewind($fp);
    if (!ftruncate($fp, 0)) return false;
    if (fwrite($fp, $raw) === false) return false;
    fflush($fp);
    return true;
}

/* Шесть цифр, 30 минут, только одно успешное применение. В файле хранится
   лишь HMAC кода: после показа в админке сам код восстановить невозможно. */
function activation_code_generate()
{
    $file = activation_codes_file();
    $fp = @fopen($file, 'c+');
    if (!$fp) return '';
    @flock($fp, LOCK_EX);
    $rows = activation_codes_read_locked($fp);
    $now = time();
    $keep = array();
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $at = (int)($row['created_at'] ?? 0);
        $used = (int)($row['used_at'] ?? 0);
        if (($used && $now - $used < 30 * 86400) || (!$used && $now - $at < 86400)) $keep[] = $row;
    }
    $code = '';
    for ($i = 0; $i < 30; $i++) {
        $candidate = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hash = activation_code_hash($candidate);
        $exists = false;
        foreach ($keep as $row) {
            if (hash_equals((string)($row['hash'] ?? ''), $hash)) { $exists = true; break; }
        }
        if (!$exists) { $code = $candidate; break; }
    }
    if ($code !== '') {
        $keep[] = array(
            'hash' => activation_code_hash($code),
            'created_at' => $now,
            'expires_at' => $now + 1800,
            'used_at' => 0,
            'device' => '',
        );
        if (!activation_codes_write_locked($fp, $keep)) $code = '';
    }
    @flock($fp, LOCK_UN);
    fclose($fp);
    if ($code !== '') @chmod($file, 0660);
    return $code;
}

/* Атомарно помечаем код использованным, чтобы два одновременных запроса не
   смогли активировать два телевизора одним шестизначным номером. */
function activation_code_claim($code, $device)
{
    $code = preg_replace('/\D+/', '', (string)$code);
    if (!preg_match('/^\d{6}$/', $code)) return 'invalid';
    $file = activation_codes_file();
    $fp = @fopen($file, 'c+');
    if (!$fp) return 'error';
    @flock($fp, LOCK_EX);
    $rows = activation_codes_read_locked($fp);
    $hash = activation_code_hash($code);
    $now = time();
    $result = 'invalid';
    foreach ($rows as &$row) {
        if (!is_array($row) || !hash_equals((string)($row['hash'] ?? ''), $hash)) continue;
        if (!empty($row['used_at'])) $result = 'used';
        elseif ((int)($row['expires_at'] ?? 0) < $now) $result = 'expired';
        else {
            $row['used_at'] = $now;
            $row['device'] = (string)$device;
            $result = activation_codes_write_locked($fp, $rows) ? 'ok' : 'error';
        }
        break;
    }
    unset($row);
    @flock($fp, LOCK_UN);
    fclose($fp);
    return $result;
}

function activation_code_unclaim($code, $device)
{
    $code = preg_replace('/\D+/', '', (string)$code);
    if (!preg_match('/^\d{6}$/', $code)) return;
    $fp = @fopen(activation_codes_file(), 'c+');
    if (!$fp) return;
    @flock($fp, LOCK_EX);
    $rows = activation_codes_read_locked($fp);
    $hash = activation_code_hash($code);
    foreach ($rows as &$row) {
        if (!is_array($row) || !hash_equals((string)($row['hash'] ?? ''), $hash)) continue;
        if ((string)($row['device'] ?? '') === (string)$device &&
            time() - (int)($row['used_at'] ?? 0) < 60) {
            $row['used_at'] = 0;
            $row['device'] = '';
            activation_codes_write_locked($fp, $rows);
        }
        break;
    }
    unset($row);
    @flock($fp, LOCK_UN);
    fclose($fp);
}

function activation_codes_list()
{
    $rows = json_read(activation_codes_file(), array());
    usort($rows, function ($a, $b) {
        return (int)($b['created_at'] ?? 0) - (int)($a['created_at'] ?? 0);
    });
    return array_slice($rows, 0, 50);
}

/* ---------------- запросы активации через Telegram ---------------- */

function notification_config()
{
    static $cfgN = null;
    if ($cfgN !== null) return $cfgN;
    $file = data_dir() . '/notifications.php';
    $cfgN = is_file($file) ? require $file : array();
    return is_array($cfgN) ? $cfgN : array();
}

function smtp_read_reply($fp)
{
    $reply = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $reply .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') break;
    }
    return (int)substr($reply, 0, 3);
}

function smtp_command($fp, $command, $codes)
{
    if ($command !== '') fwrite($fp, $command . "\r\n");
    $code = smtp_read_reply($fp);
    return in_array($code, (array)$codes, true);
}

/* Минимальный SMTP-клиент без внешних библиотек — подходит Hostinger
   smtp.hostinger.com:465 SSL и не зависит от настройки PHP mail(). */
function notification_send_email($to, $approved, $lang)
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $c = notification_config();
    $host = trim((string)($c['smtp_host'] ?? ''));
    $port = (int)($c['smtp_port'] ?? 465);
    $user = trim((string)($c['smtp_user'] ?? ''));
    $pass = (string)($c['smtp_password'] ?? '');
    $from = trim((string)($c['from_email'] ?? $user));
    $fromName = trim((string)($c['from_name'] ?? 'AndrozonTV'));
    $security = strtolower(trim((string)($c['smtp_security'] ?? 'ssl')));
    if ($host === '' || $user === '' || $pass === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) return false;
    $target = ($security === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $fp = @stream_socket_client($target, $errno, $errstr, 15, STREAM_CLIENT_CONNECT);
    if (!$fp) return false;
    stream_set_timeout($fp, 15);
    $ok = smtp_command($fp, '', array(220)) && smtp_command($fp, 'EHLO iptv.androzon.de', array(250));
    if ($ok && $security === 'tls') {
        $ok = smtp_command($fp, 'STARTTLS', array(220)) && @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($ok) $ok = smtp_command($fp, 'EHLO iptv.androzon.de', array(250));
    }
    if ($ok) $ok = smtp_command($fp, 'AUTH LOGIN', array(334)) &&
        smtp_command($fp, base64_encode($user), array(334)) && smtp_command($fp, base64_encode($pass), array(235));
    if ($ok) $ok = smtp_command($fp, 'MAIL FROM:<' . $from . '>', array(250)) &&
        smtp_command($fp, 'RCPT TO:<' . $to . '>', array(250, 251)) && smtp_command($fp, 'DATA', array(354));
    if ($ok) {
        $texts = array(
            'ru' => array('Активация AndrozonTV', $approved ? 'Ваш телевизор успешно активирован навсегда.' : 'Ваш запрос на активацию отклонён.'),
            'de' => array('AndrozonTV Aktivierung', $approved ? 'Ihr Fernseher wurde dauerhaft aktiviert.' : 'Ihre Aktivierungsanfrage wurde abgelehnt.'),
            'en' => array('AndrozonTV activation', $approved ? 'Your TV has been activated permanently.' : 'Your activation request was rejected.'),
        );
        $t = $texts[isset($texts[$lang]) ? $lang : 'en'];
        $subject = '=?UTF-8?B?' . base64_encode($t[0]) . '?=';
        $name = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $body = str_replace("\n", "\r\n", $t[1] . "\n\nAndrozonTV\nhttps://iptv.androzon.de");
        $headers = 'From: ' . $name . ' <' . $from . ">\r\n" .
            'To: <' . $to . ">\r\nSubject: " . $subject . "\r\n" .
            "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n" .
            'Date: ' . date(DATE_RFC2822) . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . '@iptv.androzon.de>';
        fwrite($fp, $headers . "\r\n\r\n" . preg_replace('/^\./m', '..', $body) . "\r\n.\r\n");
        $ok = smtp_read_reply($fp) === 250;
    }
    @smtp_command($fp, 'QUIT', array(221, 250));
    fclose($fp);
    return $ok;
}

function telegram_config()
{
    static $cfgT = null;
    if ($cfgT !== null) return $cfgT;
    $file = data_dir() . '/telegram.php';
    $cfgT = is_file($file) ? require $file : array();
    return is_array($cfgT) ? $cfgT : array();
}

function telegram_call($method, $params)
{
    $c = telegram_config();
    $token = trim((string)($c['bot_token'] ?? ''));
    if ($token === '') return false;
    $body = http_build_query($params);
    $ctx = stream_context_create(array('http' => array(
        'method' => 'POST', 'timeout' => 12, 'ignore_errors' => true,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\n",
        'content' => $body,
    )));
    $raw = @file_get_contents('https://api.telegram.org/bot' . $token . '/' . $method, false, $ctx);
    $res = json_decode((string)$raw, true);
    return is_array($res) && !empty($res['ok']) ? ($res['result'] ?? true) : false;
}

function telegram_answer_callback($id, $text)
{
    if ($id !== '') telegram_call('answerCallbackQuery', array('callback_query_id' => $id, 'text' => $text));
}

function telegram_edit_message($chatId, $messageId, $text)
{
    telegram_call('editMessageText', array('chat_id' => $chatId, 'message_id' => $messageId, 'text' => $text));
}

function activation_requests_file() { return data_dir() . '/activation_requests.json'; }
function activation_request_public_sig($id) { return substr(hash_hmac('sha256', 'public|' . $id, portal_secret()), 0, 32); }
function activation_request_action_sig($id, $action) { return substr(hash_hmac('sha256', $action . '|' . $id, portal_secret()), 0, 12); }

function activation_request_create($mac, $contact, $lang = 'en')
{
    $file = activation_requests_file();
    $fp = @fopen($file, 'c+');
    if (!$fp) return null;
    @flock($fp, LOCK_EX);
    $rows = activation_codes_read_locked($fp);
    $now = time();
    foreach ($rows as &$old) {
        if (is_array($old) && (string)($old['mac'] ?? '') === (string)$mac &&
            (string)($old['status'] ?? '') === 'pending' && $now - (int)($old['created_at'] ?? 0) < 86400) {
            $old['contact'] = $contact;
            $old['lang'] = in_array($lang, array('en', 'de', 'ru'), true) ? $lang : 'en';
            activation_codes_write_locked($fp, $rows);
            $row = $old;
            unset($old);
            @flock($fp, LOCK_UN); fclose($fp);
            return $row;
        }
    }
    unset($old);
    $id = bin2hex(random_bytes(8));
    $row = array('id' => $id, 'mac' => (string)$mac, 'contact' => (string)$contact,
        'lang' => in_array($lang, array('en', 'de', 'ru'), true) ? $lang : 'en',
        'created_at' => $now, 'status' => 'pending', 'decided_at' => 0);
    $rows[] = $row;
    if (count($rows) > 500) $rows = array_slice($rows, -500);
    $ok = activation_codes_write_locked($fp, $rows);
    @flock($fp, LOCK_UN); fclose($fp);
    return $ok ? $row : null;
}

function activation_request_get($id)
{
    foreach (json_read(activation_requests_file(), array()) as $row) {
        if (is_array($row) && (string)($row['id'] ?? '') === (string)$id) return $row;
    }
    return null;
}

function activation_request_notify($row)
{
    $c = telegram_config();
    $chat = trim((string)($c['chat_id'] ?? ''));
    if ($chat === '') return false;
    $id = (string)$row['id'];
    $text = "Новый запрос активации\n\nMAC/ID: " . (string)$row['mac'] .
        "\nEmail: " . ((string)$row['contact'] !== '' ? (string)$row['contact'] : 'не указан') .
        "\nВремя: " . date('d.m.Y H:i:s', (int)$row['created_at']) . "\n\nСтатус: ⏳ ОЖИДАЕТ";
    $keys = array('inline_keyboard' => array(array(
        array('text' => '✅ Активировать', 'callback_data' => 'ar:approve:' . $id . ':' . activation_request_action_sig($id, 'approve')),
        array('text' => '❌ Отклонить', 'callback_data' => 'ar:reject:' . $id . ':' . activation_request_action_sig($id, 'reject')),
    )));
    return telegram_call('sendMessage', array('chat_id' => $chat, 'text' => $text,
        'reply_markup' => json_encode($keys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))) !== false;
}

function activation_request_decide($id, $action)
{
    $file = activation_requests_file();
    $fp = @fopen($file, 'c+');
    if (!$fp) return 'error';
    @flock($fp, LOCK_EX);
    $rows = activation_codes_read_locked($fp);
    $result = 'done';
    foreach ($rows as &$row) {
        if (!is_array($row) || (string)($row['id'] ?? '') !== (string)$id) continue;
        if ((string)($row['status'] ?? '') !== 'pending') { $result = (string)$row['status']; break; }
        if ($action === 'approve') {
            $dev = device_find((string)$row['mac']);
            if (!$dev) { $result = 'error'; break; }
            $dev['activated'] = true;
            $dev['activated_at'] = time();
            $dev['activation_requested'] = 0;
            $dev['activation_method'] = 'telegram';
            if (!device_put($dev)) { $result = 'error'; break; }
            $row['status'] = 'approved';
            $result = 'approved';
        } else {
            $row['status'] = 'rejected';
            $result = 'rejected';
        }
        $row['decided_at'] = time();
        activation_codes_write_locked($fp, $rows);
        break;
    }
    unset($row);
    @flock($fp, LOCK_UN); fclose($fp);
    return $result;
}

function activation_request_send_result_email($id)
{
    $row = activation_request_get($id);
    if (!$row) return false;
    $status = (string)($row['status'] ?? '');
    if ($status !== 'approved' && $status !== 'rejected') return false;
    return notification_send_email((string)($row['contact'] ?? ''), $status === 'approved',
        (string)($row['lang'] ?? 'en'));
}

function telegram_setup_webhook($baseUrl)
{
    $c = telegram_config();
    $secret = trim((string)($c['webhook_secret'] ?? ''));
    if ($secret === '') return false;
    return telegram_call('setWebhook', array('url' => rtrim($baseUrl, '/') . '/activation.php',
        'secret_token' => $secret, 'allowed_updates' => json_encode(array('callback_query')))) !== false;
}

/* ---------------- MAC ---------------- */

function norm_mac($value)
{
    $s = strtoupper(trim((string)$value));
    if (preg_match('/^ID[-:][A-Z0-9]{4,40}$/', $s)) {
        return 'ID-' . substr($s, 3);
    }
    $s = str_replace(array('-', ' ', '.'), ':', $s);
    if (preg_match('/^ID:[A-Z0-9]{4,40}$/', $s)) {
        return 'ID-' . substr($s, 3);
    }
    $hex = preg_replace('/[^0-9A-F]/', '', $s);
    if (strlen($hex) === 12) {
        return implode(':', str_split($hex, 2));
    }
    return '';
}

/* Список MAC/ID, разделённых запятой, точкой с запятой или пробелом. */
function parse_aliases($raw, $primary = '')
{
    $primary = norm_mac($primary);
    $out = array();
    $parts = preg_split('/[,;\s]+/', (string)$raw);
    foreach ($parts as $part) {
        $a = norm_mac($part);
        if ($a === '' || $a === $primary || in_array($a, $out, true)) continue;
        $out[] = $a;
        if (count($out) >= 10) break;
    }
    return $out;
}

function clean_str($value, $max = 500)
{
    $s = trim((string)$value);
    $s = str_replace(array("\r", "\0"), '', $s);
    if (function_exists('mb_substr')) return mb_substr($s, 0, $max, 'UTF-8');
    return substr($s, 0, $max);
}

/* ---------------- устройства ---------------- */

function devices_file()
{
    return data_dir() . '/devices.json';
}

function devices_load()
{
    $list = json_read(devices_file(), array());
    $out = array();
    foreach ($list as $mac => $d) {
        if (!is_array($d)) continue;
        $n = norm_mac($mac);
        if ($n === '') continue;
        $d['mac'] = $n;
        $out[$n] = $d;
    }
    ksort($out);
    return $out;
}

function devices_save($list)
{
    ksort($list);
    return json_write(devices_file(), $list);
}

function device_get($mac)
{
    $mac = norm_mac($mac);
    if ($mac === '') return null;
    $all = devices_load();
    return isset($all[$mac]) ? $all[$mac] : null;
}

/* Поиск по основному MAC/ID и по дополнительным адресам (Wi-Fi/кабель). */
function device_find($mac)
{
    $mac = norm_mac($mac);
    if ($mac === '') return null;
    $all = devices_load();
    if (isset($all[$mac])) return $all[$mac];
    foreach ($all as $dev) {
        if (empty($dev['aliases']) || !is_array($dev['aliases'])) continue;
        foreach ($dev['aliases'] as $alias) {
            if (norm_mac($alias) === $mac) return $dev;
        }
    }
    return null;
}

function device_put($device)
{
    $mac = norm_mac($device['mac'] ?? '');
    if ($mac === '') return false;
    $device['mac'] = $mac;
    $all = devices_load();
    $old = isset($all[$mac]) ? $all[$mac] : array();
    if (empty($device['created'])) {
        $device['created'] = !empty($old['created']) ? $old['created'] : time();
    }
    $device['updated'] = time();
    $all[$mac] = $device;
    return devices_save($all);
}

/* Первый запуск телевизора: фиксируем один раз, не трогая дату обновления. */
function device_mark_seen($device)
{
    $mac = norm_mac($device['mac'] ?? '');
    if ($mac === '' || !empty($device['first_seen'])) return;
    $all = devices_load();
    if (!isset($all[$mac]) || !empty($all[$mac]['first_seen'])) return;
    $all[$mac]['first_seen'] = time();
    devices_save($all);
}

function device_delete($mac)
{
    $mac = norm_mac($mac);
    $all = devices_load();
    if (!isset($all[$mac])) return false;
    unset($all[$mac]);
    return devices_save($all);
}

/* Не оплачено за 7 дней с первого запуска либо устройство на паузе/удалено. */
function device_blocked($device)
{
    if (!$device) return '';
    if ((string)($device['status'] ?? 'active') !== 'active') return 'status';
    $activated = array_key_exists('activated', $device) ? (bool)$device['activated'] : true;
    $since = (int)($device['first_seen'] ?? 0);
    if (!$since) $since = (int)($device['created'] ?? 0);
    if (!$activated && $since > 0 && time() - $since > 7 * 86400) return 'expired';
    return '';
}

/* ---------------- антибот-защита формы ----------------

   Форма получает скрытый подписанный токен: время выдачи, одноразовый
   номер и ответ на простой вопрос. Подпись HMAC не даёт подделать токен,
   одноразовый номер запрещает повторное использование, а лимит по IP
   гасит перебор. Проверка «я не робот» поэтому не декоративная: без
   правильного ответа и свежего токена запрос не выполняется. */

function portal_secret()
{
    static $key = null;
    if ($key !== null) return $key;
    $file = data_dir() . '/secret.key';
    $raw = is_file($file) ? trim((string)@file_get_contents($file)) : '';
    if (!preg_match('/^[a-f0-9]{64}$/i', $raw)) {
        $raw = bin2hex(random_bytes(32));
        if (@file_put_contents($file, $raw, LOCK_EX) !== false) @chmod($file, 0600);
    }
    $key = $raw;
    return $key;
}

function captcha_issue()
{
    $a = random_int(2, 9);
    $b = random_int(2, 9);
    $payload = array('ts' => time(), 'n' => bin2hex(random_bytes(8)), 'a' => $a, 'b' => $b);
    $body = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
    return array(
        'token' => $body . '.' . hash_hmac('sha256', $body, portal_secret()),
        'a' => $a,
        'b' => $b,
    );
}

function captcha_check($token, $answer)
{
    $token = (string)$token;
    if (!preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/', $token, $m)) return false;
    if (!hash_equals(hash_hmac('sha256', $m[1], portal_secret()), $m[2])) return false;
    $raw = base64_decode(strtr($m[1], '-_', '+/'), true);
    $j = $raw === false ? null : json_decode($raw, true);
    if (!is_array($j) || empty($j['ts']) || empty($j['n']) || !isset($j['a'], $j['b'])) return false;
    $age = time() - (int)$j['ts'];
    if ($age < 3 || $age > 1800) return false;
    $ans = preg_replace('/[^0-9]/', '', (string)$answer);
    if ($ans === '' || (int)$ans !== ((int)$j['a'] + (int)$j['b'])) return false;

    $file = data_dir() . '/captcha_used.json';
    $used = json_read($file, array());
    if (isset($used[(string)$j['n']])) return false;
    $now = time();
    foreach ($used as $n => $at) {
        if ($now - (int)$at > 3600) unset($used[$n]);
    }
    $used[(string)$j['n']] = $now;
    if (count($used) > 2000) {
        asort($used);
        $used = array_slice($used, -1500, null, true);
    }
    json_write($file, $used);
    return true;
}

function rate_hit($action, $limit = 10, $window = 600)
{
    $file = data_dir() . '/ratelimit.json';
    $all = json_read($file, array());
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '0.0.0.0';
    $key = substr(hash('sha256', $ip . '|' . (string)$action), 0, 16);
    $now = time();
    $list = isset($all[$key]) && is_array($all[$key]) ? $all[$key] : array();
    $keep = array();
    foreach ($list as $t) {
        if ($now - (int)$t < $window) $keep[] = (int)$t;
    }
    $blocked = count($keep) >= $limit;
    if (!$blocked) $keep[] = $now;
    $all[$key] = $keep;
    if (count($all) > 400) {
        foreach ($all as $k => $v) {
            if (!is_array($v) || !$v || $now - max($v) > $window) unset($all[$k]);
        }
    }
    json_write($file, $all);
    return !$blocked;
}

/* ---------------- провайдеры (шаблоны ссылок) ----------------
   Адреса провайдеров задаёт админ на портале. В шаблонах {key} заменяется
   ключом клиента, {mac} — его MAC без двоеточий. */

function providers_default()
{
    /* Клиентам предлагается только Sharavoz. Новые провайдеры добавляются
       сюда же; чужие записи в settings.json не подхватываются. */
    return array(
        'sharavoz' => array(
            'name' => 'Sharavoz',
            'live' => 'https://link-pile.ch/iptv/p/{key}/Playlist.siptvEPG.m3u',
            'vod' => 'https://app.media24.cc/json/c',
            'epg' => '',
        ),
    );
}

function providers_load()
{
    $s = settings_load();
    $saved = (isset($s['providers']) && is_array($s['providers'])) ? $s['providers'] : array();
    $out = providers_default();
    foreach ($saved as $id => $row) {
        $id = preg_replace('/[^a-z0-9_-]/i', '', (string)$id);
        /* в списке только провайдеры из providers_default(): убранные
           провайдеры (например, Edem) не должны возвращаться из settings */
        if ($id === '' || !is_array($row) || !isset($out[$id])) continue;
        $base = isset($out[$id]) ? $out[$id] : array('name' => ucfirst($id), 'live' => '', 'vod' => '', 'epg' => '');
        /* пустые поля не отключают провайдера: остаётся шаблон по умолчанию */
        $out[$id] = array(
            'name' => clean_str($row['name'] ?? $base['name'], 60),
            'live' => clean_str(($row['live'] ?? '') !== '' ? $row['live'] : $base['live'], 1000),
            'vod' => clean_str(($row['vod'] ?? '') !== '' ? $row['vod'] : $base['vod'], 1000),
            'epg' => clean_str(($row['epg'] ?? '') !== '' ? $row['epg'] : $base['epg'], 1000),
        );
    }
    return $out;
}

function provider_apply($tpl, $key, $mac, $vodKey = '')
{
    $plain = str_replace(':', '', norm_mac($mac));
    $k = rawurlencode(trim((string)$key));
    $v = rawurlencode(trim((string)$vodKey));
    return trim(str_replace(
        array('{key}', '{KEY}', '{vodkey}', '{VODKEY}', '{mac}'),
        array($k, $k, $v, $v, $plain),
        (string)$tpl
    ));
}

/* Нужен ли клиенту отдельный ключ видеотеки: шаблон провайдера
   содержит {vodkey}. */
function provider_needs_vod_key($tpl)
{
    return preg_match('/\{(?:vodkey|VODKEY)\}/', (string)$tpl) === 1;
}

/* ---------------- сессия и авторизация ---------------- */

function session_start_secure()
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params(array(
            'lifetime' => 0,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    } else {
        session_set_cookie_params(0, '/', '', $https, true);
    }
    session_name('androzonsid');
    session_start();
}

function admin_file()
{
    return data_dir() . '/admin.json';
}

function admin_settings()
{
    return json_read(admin_file(), array());
}

function admin_ready()
{
    $a = admin_settings();
    if (!empty($a['hash'])) return true;
    return trim((string)cfg()['admin_hash']) !== '';
}

function admin_verify($user, $pass)
{
    $a = admin_settings();
    if (!empty($a['hash'])) {
        $u = isset($a['user']) ? (string)$a['user'] : 'admin';
        return strcasecmp($u, (string)$user) === 0 && password_verify((string)$pass, $a['hash']);
    }
    $hash = trim((string)cfg()['admin_hash']);
    if ($hash !== '') {
        $u = trim((string)cfg()['admin_user']);
        return strcasecmp($u, (string)$user) === 0 && password_verify((string)$pass, $hash);
    }
    return false;
}

function admin_set_password($user, $pass)
{
    $a = admin_settings();
    $a['user'] = clean_str($user, 60);
    $a['hash'] = password_hash((string)$pass, PASSWORD_DEFAULT);
    $a['updated'] = time();
    return json_write(admin_file(), $a);
}

function is_admin()
{
    session_start_secure();
    return !empty($_SESSION['admin']);
}

function is_setup()
{
    return !admin_ready();
}

function csrf_token()
{
    session_start_secure();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_ok()
{
    session_start_secure();
    return isset($_POST['csrf'], $_SESSION['csrf']) &&
        hash_equals((string)$_SESSION['csrf'], (string)$_POST['csrf']);
}

function flash_set($msg)
{
    session_start_secure();
    $_SESSION['flash'] = (string)$msg;
}

function flash_get()
{
    session_start_secure();
    if (empty($_SESSION['flash'])) return '';
    $m = (string)$_SESSION['flash'];
    unset($_SESSION['flash']);
    return $m;
}

function redirect($url)
{
    header('Location: ' . $url);
    exit;
}

function e($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/* ---------------- TMDB ---------------- */

function settings_load()
{
    return json_read(data_dir() . '/settings.json', array());
}

function settings_save($s)
{
    return json_write(data_dir() . '/settings.json', $s);
}

/* Сведения о последней версии приложения — их виджет показывает в настройках. */
function update_info()
{
    $s = settings_load();
    $version = isset($s['latest_version']) ? trim((string)$s['latest_version']) : '';
    if ($version === '') $version = trim((string)cfg()['latest_version']);
    $url = isset($s['update_url']) ? trim((string)$s['update_url']) : '';
    if ($url === '') $url = trim((string)cfg()['update_url']);
    $notes = isset($s['update_notes']) ? trim((string)$s['update_notes']) : '';
    if ($notes === '') $notes = trim((string)cfg()['update_notes']);
    return array(
        'app' => 'AndrozonTV',
        'version' => $version,
        'url' => $url,
        'notes' => $notes,
    );
}

function tmdb_key()
{
    $s = settings_load();
    $k = isset($s['tmdb_key']) ? trim((string)$s['tmdb_key']) : '';
    if ($k !== '') return $k;
    return trim((string)cfg()['tmdb_key']);
}

function tmdb_lang($lang)
{
    $lang = strtolower(substr((string)$lang, 0, 2));
    if ($lang === 'de') return 'de-DE';
    if ($lang === 'en') return 'en-US';
    return 'ru-RU';
}

function http_get_json($url, $timeout = 8)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'AndrozonTV-Portal/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
        ));
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code < 200 || $code >= 300) return null;
        $j = json_decode($raw, true);
        return is_array($j) ? $j : null;
    }

    $ctx = stream_context_create(array(
        'http' => array(
            'timeout' => $timeout,
            'header' => "Accept: application/json\r\n",
            'user_agent' => 'AndrozonTV-Portal/1.0',
        ),
        'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
    ));
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) return null;
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}

function tmdb_genres($type, $lang)
{
    $type = $type === 'tv' ? 'tv' : 'movie';
    $cacheFile = data_dir() . '/genres.json';
    $all = json_read($cacheFile, array());
    $key = $type . '|' . $lang;
    if (isset($all[$key]) && time() - (int)$all[$key]['at'] < 2592000) {
        return $all[$key]['map'];
    }
    $url = 'https://api.themoviedb.org/3/genre/' . $type . '/list?' . http_build_query(array(
        'api_key' => tmdb_key(),
        'language' => $lang,
    ));
    $j = http_get_json($url);
    $map = array();
    if (!empty($j['genres']) && is_array($j['genres'])) {
        foreach ($j['genres'] as $g) {
            if (isset($g['id'], $g['name'])) $map[(string)$g['id']] = (string)$g['name'];
        }
    }
    $all[$key] = array('at' => time(), 'map' => $map);
    json_write($cacheFile, $all);
    return $map;
}

function tmdb_lookup($q, $year, $type, $lang)
{
    $q = trim((string)$q);
    if ($q === '') return array('found' => false);
    $type = $type === 'tv' ? 'tv' : 'movie';
    $lang = tmdb_lang($lang);
    $year = preg_replace('/[^0-9]/', '', (string)$year);
    if (strlen($year) > 4) $year = substr($year, 0, 4);

    $key = md5(strtolower($type . '|' . $lang . '|' . $q . '|' . $year));
    $cacheFile = data_dir() . '/tmdb.json';
    $cache = json_read($cacheFile, array());
    if (isset($cache[$key]) && time() - (int)$cache[$key]['at'] < 2592000) {
        return $cache[$key]['data'];
    }

    $apiKey = tmdb_key();
    if ($apiKey === '') return array('found' => false);

    $params = array(
        'api_key' => $apiKey,
        'query' => $q,
        'language' => $lang,
        'include_adult' => 'false',
        'page' => '1',
    );
    if ($year !== '') {
        $params[$type === 'movie' ? 'year' : 'first_air_date_year'] = $year;
    }
    $url = 'https://api.themoviedb.org/3/search/' . $type . '?' . http_build_query($params);
    $j = http_get_json($url);
    if (empty($j['results']) || !is_array($j['results'])) {
        return array('found' => false);
    }

    $pick = $j['results'][0];
    if ($year !== '') {
        foreach ($j['results'] as $cand) {
            $date = $type === 'movie' ? ($cand['release_date'] ?? '') : ($cand['first_air_date'] ?? '');
            if (substr((string)$date, 0, 4) === $year) { $pick = $cand; break; }
        }
    }

    $date = $type === 'movie' ? ($pick['release_date'] ?? '') : ($pick['first_air_date'] ?? '');
    $genres = array();
    if (!empty($pick['genre_ids']) && is_array($pick['genre_ids'])) {
        $map = tmdb_genres($type, $lang);
        foreach (array_slice($pick['genre_ids'], 0, 3) as $id) {
            if (isset($map[(string)$id])) $genres[] = $map[(string)$id];
        }
    }

    $rating = isset($pick['vote_average']) ? round((float)$pick['vote_average'], 1) : 0;
    $data = array(
        'found' => true,
        'title' => (string)($pick['title'] ?? $pick['name'] ?? $q),
        'year' => substr((string)$date, 0, 4),
        'rating' => $rating > 0 ? (string)$rating : '',
        'overview' => (string)($pick['overview'] ?? ''),
        'poster' => !empty($pick['poster_path'])
            ? 'https://image.tmdb.org/t/p/w500' . $pick['poster_path']
            : '',
        'genres' => $genres,
    );

    $cache[$key] = array('at' => time(), 'data' => $data);
    if (count($cache) > 2000) {
        uasort($cache, function ($a, $b) {
            return (int)$a['at'] - (int)$b['at'];
        });
        $cache = array_slice($cache, -1500, null, true);
    }
    json_write($cacheFile, $cache);
    return $data;
}
