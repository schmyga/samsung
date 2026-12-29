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

function paypal_ipn_validate($raw)
{
    $url = 'https://ipnpal.paypal.com/cgi-bin/webscr';
    $body = 'cmd=_notify-validate&' . $raw;
    $resp = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => array('Content-Type: application/x-www-form-urlencoded'),
        ));
        $resp = (string)curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(array('http' => array(
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $body,
            'timeout' => 15,
            'ignore_errors' => true,
        )));
        $resp = (string)@file_get_contents($url, false, $ctx);
    }
    /* Ответ PayPal в лог: пусто = исходящий HTTPS/POST чем-то запрещён. */
    paypal_ipn_log('validate resp=' . substr(trim($resp), 0, 30));
    return trim($resp) === 'VERIFIED';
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
