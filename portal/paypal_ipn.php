<?php
require __DIR__ . '/lib.php';
date_default_timezone_set(cfg()['timezone'] ?: 'UTC');

/* IPN-listener личного PayPal (Payments Standard).
 *
 * Кнопка на странице активации (_xclick в paypal_payment_url()) задаёт
 * notify_url=paypal_ipn.php и custom=<id платёжной заявки>. После
 * оплаты PayPal сам POST'ит сюда IPN: payment_status, mc_gross,
 * mc_currency, payer_email, receiver_email, txn_id и наш custom.
 * Сообщение нельзя принимать на веру: тело запроса целиком отправляется
 * обратно PayPal с cmd=_notify-validate, и обрабатывается только
 * ответ VERIFIED. Дальше проверяются статус Completed, получатель,
 * валюта и сумма не ниже минимальной из заявки; при успехе устройство
 * активируется автоматически (activation_request_decide), а владелец
 * получает в Telegram сообщение «Зачислено: сумма, от кого, MAC».
 * Одна транзакция (txn_id) обрабатывается один раз. Всегда отвечаем
 * пустым HTTP 200 — иначе PayPal считает доставку неуспешной и шлёт
 * повтор; повторы отсекаем по txn_id. Журнал — data/paypal_ipn.log. */

function paypal_ipn_log($line)
{
    $line = preg_replace('/\s+/', ' ', (string)$line);
    @file_put_contents(data_dir() . '/paypal_ipn.log',
        date('d.m.Y H:i:s') . ' ' . $line . "\n", FILE_APPEND);
}

/* Все попытки обратной проверки к PayPal одним телом запроса.
   Возвращает список array(via, verify, host, answer, err); останавливается
   на первом окончательном ответе VERIFIED/INVALID. */
function paypal_ipn_postback_attempts($body)
{
    $path = '/cgi-bin/webscr';
    $results = array();
    /* Ответ VERIFIED/INVALID окончательный. Пустой ответ/ошибка —
       пробуем следующий способ: на shared-хостингах обычно закрыто
       что-то одно (нет расширения curl, запрещён allow_url_fopen,
       битый CA-bundle для TLS), а прямой TLS-сокет работает и без
       allow_url_fopen. Каждая попытка пишется в лог. */
    /* www.paypal.com первым: на ряде хостингов ipnpal.paypal.com не
       резолвится в DNS, а www.paypal.com тот же _notify-validate
       принимает; ipnpal остаётся запасным. */
    foreach (array('www.paypal.com', 'ipnpal.paypal.com') as $host) {
        $url = 'https://' . $host . $path;
        $attempts = array();
        if (function_exists('curl_init')) {
            $attempts[] = array('curl', true);
            $attempts[] = array('curl', false);
        }
        $attempts[] = array('socket', true);
        $attempts[] = array('socket', false);
        if (ini_get('allow_url_fopen')) {
            $attempts[] = array('stream', true);
            $attempts[] = array('stream', false);
        }
        foreach ($attempts as $attempt) {
            list($via, $verify) = $attempt;
            $resp = '';
            $err = '';
            if ($via === 'curl') {
                $ch = @curl_init($url);
                if ($ch) {
                    curl_setopt_array($ch, array(
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => $body,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 15,
                        CURLOPT_CONNECTTIMEOUT => 10,
                        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                        CURLOPT_USERAGENT => 'AndrozonTV-Portal IPN Validator',
                        CURLOPT_HTTPHEADER => array('Content-Type: application/x-www-form-urlencoded'),
                        CURLOPT_SSL_VERIFYPEER => $verify,
                        CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                    ));
                    $resp = (string)curl_exec($ch);
                    if ((int)curl_errno($ch) !== 0) {
                        $err = 'curl ' . (int)curl_errno($ch) . ': ' . curl_error($ch);
                    }
                    curl_close($ch);
                }
            } elseif ($via === 'socket') {
                list($resp, $err) = paypal_ipn_validate_socket($host, $path, $body, $verify);
            } else {
                $ctx = stream_context_create(array(
                    'http' => array(
                        'method' => 'POST',
                        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                        'content' => $body,
                        'timeout' => 15,
                        'ignore_errors' => true,
                    ),
                    'ssl' => array('verify_peer' => $verify, 'verify_peer_name' => $verify),
                ));
                $resp = (string)@file_get_contents($url, false, $ctx);
                if ($resp === '') $err = 'empty response';
            }
            $answer = trim((string)$resp);
            paypal_ipn_log('validate via=' . $via . ' verify=' . ($verify ? '1' : '0')
                . ' host=' . $host . ' resp=' . substr($answer, 0, 30)
                . ($err !== '' ? ' err=' . preg_replace('/\s+/', ' ', $err) : ''));
            $results[] = array('via' => $via, 'verify' => $verify, 'host' => $host,
                'answer' => $answer, 'err' => $err);
            if ($answer === 'VERIFIED' || $answer === 'INVALID') {
                return $results;
            }
        }
    }
    return $results;
}

function paypal_ipn_validate($raw)
{
    $results = paypal_ipn_postback_attempts('cmd=_notify-validate&' . $raw);
    foreach ($results as $r) {
        if ($r['answer'] === 'VERIFIED') return true;
        if ($r['answer'] === 'INVALID') return false;
    }
    paypal_ipn_log('validate FAILED: all transports empty');
    return false;
}

/* Ручной HTTPS POST через TLS-сокет (не требует allow_url_fopen).
   Возвращает array(тело ответа, текст ошибки). */
function paypal_ipn_validate_socket($host, $path, $body, $verify)
{
    $errno = 0;
    $errstr = '';
    $ctx = stream_context_create(array('ssl' => array(
        'verify_peer' => $verify,
        'verify_peer_name' => $verify,
        'SNI_enabled' => true,
        'peer_name' => $host,
    )));
    $fp = @stream_socket_client('ssl://' . $host . ':443', $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return array('', 'connect ' . $errno . ': ' . $errstr);
    stream_set_timeout($fp, 10);
    $req = "POST " . $path . " HTTP/1.1\r\n"
        . "Host: " . $host . "\r\n"
        . "Content-Type: application/x-www-form-urlencoded\r\n"
        . "Content-Length: " . strlen($body) . "\r\n"
        . "Connection: close\r\n\r\n" . $body;
    if (@fwrite($fp, $req) === false) {
        fclose($fp);
        return array('', 'write failed');
    }
    $rawResp = '';
    while (!feof($fp)) {
        $chunk = @fread($fp, 8192);
        if ($chunk === false || $chunk === '') break;
        $rawResp .= $chunk;
    }
    fclose($fp);
    $parts = explode("\r\n\r\n", $rawResp, 2);
    $respBody = isset($parts[1]) ? $parts[1] : '';
    if (isset($parts[0]) && stripos($parts[0], 'chunked') !== false) {
        $decoded = '';
        $buf = $respBody;
        while (true) {
            $eol = strpos($buf, "\r\n");
            if ($eol === false) break;
            $size = hexdec(trim(substr($buf, 0, $eol)));
            if ($size <= 0) break;
            $decoded .= substr($buf, $eol + 2, $size);
            $buf = substr($buf, $eol + 2 + $size);
            if (substr($buf, 0, 2) === "\r\n") $buf = substr($buf, 2);
        }
        $respBody = $decoded;
    }
    return array($respBody, $respBody === '' ? 'empty body' : '');
}

/* true — транзакция уже была обработана; иначе записываем её и false. */
function paypal_ipn_txn_seen_and_record($txn, $meta)
{
    $fp = @fopen(data_dir() . '/paypal_ipn_txns.json', 'c+');
    if (!$fp) return false;
    @flock($fp, LOCK_EX);
    $rows = activation_codes_read_locked($fp);
    foreach ($rows as $r) {
        if (is_array($r) && (string)($r['txn_id'] ?? '') === (string)$txn) {
            @flock($fp, LOCK_UN);
            fclose($fp);
            return true;
        }
    }
    $rows[] = array_merge(array('txn_id' => (string)$txn, 'at' => time()), $meta);
    if (count($rows) > 500) $rows = array_slice($rows, -500);
    activation_codes_write_locked($fp, $rows);
    @flock($fp, LOCK_UN);
    fclose($fp);
    return false;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    /* Диагностика транспорта до PayPal без реального платежа:
       paypal_ipn.php?check=pay — фейковый IPN должен получить ответ
       INVALID от PayPal; если хоть одна попытка дала INVALID или
       VERIFIED, связь с PayPal работает и настоящие IPN пройдут. */
    if ((string)($_GET['check'] ?? '') === 'pay') {
        paypal_ipn_log('GET diag check=pay ip=' . (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        header('Content-Type: text/plain; charset=UTF-8');
        $dummy = 'txn_id=TESTDIAG&payment_status=Completed&mc_gross=5.00&mc_currency=EUR&receiver_email=test@example.com';
        foreach (paypal_ipn_postback_attempts('cmd=_notify-validate&' . $dummy) as $r) {
            echo 'via=' . $r['via'] . ' verify=' . ($r['verify'] ? '1' : '0') . ' host=' . $r['host']
                . ' resp=' . ($r['answer'] !== '' ? $r['answer'] : '(empty)')
                . ($r['err'] !== '' ? ' err=' . $r['err'] : '') . "\n";
        }
        echo "---\n";
        echo "Любая строка resp=INVALID или resp=VERIFIED = связь с PayPal есть, настоящие платежи пройдут.\n";
        echo "Все строки resp=(empty) = хостинг блокирует исходящие запросы к PayPal, писать хостеру.\n";
        exit;
    }
    /* Ручная проверка доступности файла из браузера (POST'ы от PayPal
       с той же строки лога отличить легко). */
    paypal_ipn_log('GET probe ip=' . (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    http_response_code(200);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'paypal_ipn ok';
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

$raw = (string)file_get_contents('php://input');
if (trim($raw) === '') {
    http_response_code(200);
    exit;
}
$ipn = array();
parse_str($raw, $ipn);
$txn = trim((string)($ipn['txn_id'] ?? ''));
$status = trim((string)($ipn['payment_status'] ?? ''));
paypal_ipn_log('POST txn=' . $txn . ' status=' . $status
    . ' gross=' . (string)($ipn['mc_gross'] ?? '') . ' ' . (string)($ipn['mc_currency'] ?? '')
    . ' payer=' . (string)($ipn['payer_email'] ?? '')
    . ' receiver=' . (string)($ipn['receiver_email'] ?? '')
    . ' custom=' . (string)($ipn['custom'] ?? ''));

if ($txn === '' || !paypal_ipn_validate($raw)) {
    paypal_ipn_log('REJECTED (no txn_id or not VERIFIED) txn=' . $txn);
    http_response_code(200);
    exit;
}
if ((string)($ipn['test_ipn'] ?? '') === '1') {
    paypal_ipn_log('test_ipn ignored txn=' . $txn);
    http_response_code(200);
    exit;
}

$s = payment_settings();
$amount = (float)($ipn['mc_gross'] ?? 0);
$currency = strtoupper(trim((string)($ipn['mc_currency'] ?? '')));
$payer = trim((string)($ipn['payer_email'] ?? ''));
if ($payer === '') $payer = trim((string)($ipn['sender_email'] ?? ''));
$custom = trim((string)($ipn['custom'] ?? ''));

$row = null;
if (preg_match('/^[a-f0-9]{16}$/', $custom)) {
    $candidate = activation_request_get($custom);
    if (is_array($candidate) && (string)($candidate['kind'] ?? '') === 'payment') $row = $candidate;
}
$minimum = $row ? (float)($row['amount'] ?? 0) : (float)($s['paypal_amount'] ?? 5);
if ($minimum <= 0) $minimum = 5.0;

$info = array(
    'amount' => $amount,
    'currency' => $currency !== '' ? $currency : payment_currency(),
    'payer_email' => $payer,
    'txn_id' => $txn,
    'mac' => $row ? (string)$row['mac'] : '',
    'request_id' => $row ? (string)$row['id'] : '',
    'minimum' => $minimum,
    'fee' => (float)($ipn['mc_fee'] ?? 0),
);

/* Транзакцию обрабатываем один раз, даже если PayPal пришлёт повтор. */
if (paypal_ipn_txn_seen_and_record($txn, array(
    'status' => $status, 'amount' => $amount, 'currency' => $currency,
    'payer_email' => $payer, 'mac' => $info['mac'],
))) {
    paypal_ipn_log('DUPLICATE txn=' . $txn);
    http_response_code(200);
    exit;
}

if ($status !== 'Completed') {
    if (in_array($status, array('Refunded', 'Reversed', 'Canceled_Reversal'), true)) {
        $info['state'] = 'refund';
        paypal_ipn_notify($info);
    }
    paypal_ipn_log('IGNORED status=' . $status . ' txn=' . $txn);
    http_response_code(200);
    exit;
}

/* Получатель должен быть нашим PayPal email из настроек. */
$expectedReceiver = strtolower(trim((string)($s['paypal_email'] ?? '')));
$receiver = strtolower(trim((string)($ipn['receiver_email'] ?? '')));
if ($expectedReceiver !== '' && $receiver !== $expectedReceiver) {
    $info['state'] = 'receiver';
    paypal_ipn_notify($info);
    paypal_ipn_log('RECEIVER MISMATCH txn=' . $txn . ' receiver=' . $receiver);
    http_response_code(200);
    exit;
}

if (!$row) {
    $info['state'] = 'no_request';
    paypal_ipn_notify($info);
    paypal_ipn_log('NO REQUEST for custom=' . $custom . ' txn=' . $txn);
    http_response_code(200);
    exit;
}

/* Фиксируем факт платежа на заявке (дедуп по txn_id — выше). */
$row['payer_email'] = $payer;
$row['txn_id'] = $txn;
$row['paid_at'] = time();
$row['claimed_at'] = time();
$row['claimed_amount'] = number_format($amount, 2, '.', '');
$row['claimed_currency'] = $currency;
$row['ipn_verified'] = 1;

$rowStatus = (string)($row['status'] ?? 'pending');
if ($rowStatus === 'approved') {
    activation_request_save($row);
    $info['state'] = 'already';
    paypal_ipn_notify($info);
    http_response_code(200);
    exit;
}
if ($rowStatus !== 'pending' && $rowStatus !== 'claimed') {
    activation_request_save($row);
    $info['state'] = 'closed';
    paypal_ipn_notify($info);
    http_response_code(200);
    exit;
}
$row['status'] = 'claimed';
activation_request_save($row);

$rowCurrency = payment_currency((string)($row['currency'] ?? ''));
if ($currency !== $rowCurrency) {
    $info['state'] = 'currency';
    paypal_ipn_notify($info);
    paypal_ipn_log('CURRENCY MISMATCH txn=' . $txn . ' got=' . $currency . ' want=' . $rowCurrency);
    http_response_code(200);
    exit;
}

$minimumCents = (int)round($minimum * 100);
$paidCents = (int)round($amount * 100);
if ($paidCents < $minimumCents) {
    $info['state'] = 'below_minimum';
    paypal_ipn_notify($info);
    paypal_ipn_log('BELOW MINIMUM txn=' . $txn . ' paid=' . $paidCents . ' min=' . $minimumCents);
    http_response_code(200);
    exit;
}

/* Всё проверено по данным самого PayPal — активируем автоматически;
   решение повторно страхует activation_request_decide(). */
$result = activation_request_decide((string)$row['id'], 'approve');
$info['state'] = $result === 'approved' ? 'activated'
    : ($result === 'unpaid' ? 'below_minimum' : 'error');
paypal_ipn_notify($info);
paypal_ipn_log('ACTIVATION result=' . $result . ' txn=' . $txn . ' mac=' . (string)$row['mac']);

http_response_code(200);
