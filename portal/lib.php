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
            /* Оплата через личный PayPal: ссылка PayPal.Me с минимальной
               суммой. Реальная настройка хранится в data/settings.json
               и задаётся в админке; Rechnung клиенту не отправляется. */
            'paypal_mode' => 'ipn',
            'paypal_email' => 'xseryjx2020@outlook.de',
            'paypal_me' => 'SerVik777',
            /* Сумма — МИНИМУМ за пожизненную активацию: платёж меньше
               этой суммы устройство не активирует. Больше — можно. */
            'paypal_amount' => '5.00',
            'paypal_currency' => 'EUR',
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

function activation_request_create($mac, $extra = array())
{
    $file = activation_requests_file();
    $fp = @fopen($file, 'c+');
    if (!$fp) return null;
    @flock($fp, LOCK_EX);
    $rows = activation_codes_read_locked($fp);
    $now = time();
    foreach ($rows as &$old) {
        $oldStatus = is_array($old) ? (string)($old['status'] ?? '') : '';
        if (is_array($old) && (string)($old['mac'] ?? '') === (string)$mac &&
            ($oldStatus === 'pending' || $oldStatus === 'claimed') && $now - (int)($old['created_at'] ?? 0) < 86400) {
            if (is_array($extra) && $extra && $oldStatus === 'pending') {
                foreach ($extra as $k => $v) {
                    /* Платёжная заявка может заменить старую бесплатную заявку
                       того же MAC: kind/сумму обновляем, остальные поля
                       только дополняем, если их ещё нет. Необязательный
                       email-подсказку пустым значением не затираем. */
                    if ($k === 'email') {
                        if (is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL)) $old[$k] = $v;
                    } elseif (in_array($k, array('kind', 'amount', 'currency'), true)) {
                        $old[$k] = $v;
                    } elseif (!isset($old[$k]) || $old[$k] === '' || $old[$k] === 0) {
                        $old[$k] = $v;
                    }
                }
                activation_codes_write_locked($fp, $rows);
            }
            $row = $old;
            unset($old);
            @flock($fp, LOCK_UN); fclose($fp);
            return $row;
        }
    }
    unset($old);
    $id = bin2hex(random_bytes(8));
    $row = array('id' => $id, 'mac' => (string)$mac,
        'created_at' => $now, 'status' => 'pending', 'decided_at' => 0,
        'kind' => 'telegram');
    if (is_array($extra) && $extra) {
        foreach ($extra as $k => $v) {
            if ($k === 'id' || $k === 'mac' || $k === 'created_at' || $k === 'status' || $k === 'decided_at') continue;
            /* Email клиента необязателен и служит только подсказкой для
               сверки платежа; невалидное значение просто отбрасываем. */
            if ($k === 'email') {
                $v = is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : '';
            }
            $row[$k] = $v;
        }
    }
    $rows[] = $row;
    if (count($rows) > 500) $rows = array_slice($rows, -500);
    $ok = activation_codes_write_locked($fp, $rows);
    @flock($fp, LOCK_UN); fclose($fp);
    return $ok ? $row : null;
}

/* Обновление одной заявки (например, IPN-обработчик записывает на неё
   фактически поступивший платёж). */
function activation_request_save($row)
{
    $id = (string)($row['id'] ?? '');
    if ($id === '') return false;
    $file = activation_requests_file();
    $fp = @fopen($file, 'c+');
    if (!$fp) return false;
    @flock($fp, LOCK_EX);
    $rows = activation_codes_read_locked($fp);
    $ok = false;
    foreach ($rows as &$old) {
        if (!is_array($old) || (string)($old['id'] ?? '') !== $id) continue;
        $old = $row;
        $ok = activation_codes_write_locked($fp, $rows);
        break;
    }
    unset($old);
    @flock($fp, LOCK_UN); fclose($fp);
    return $ok;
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
    if (($row['kind'] ?? '') === 'payment') {
        $amount = number_format((float)($row['amount'] ?? 0), 2, ',', '.');
        $payerHint = trim((string)($row['email'] ?? ''));
        $text = "Новая заявка на оплату\n\nMAC/ID: " . (string)$row['mac'] .
            "\nPayPal email (подсказка): " . ($payerHint !== '' ? $payerHint : '—') .
            "\nМинимум: " . $amount . " " . (string)($row['currency'] ?? 'EUR') .
            "\nВремя: " . date('d.m.Y H:i:s', (int)$row['created_at']) .
            "\n\nСтатус: ⏳ ОЖИДАЕТ ОПЛАТЫ";
    } else {
        $text = "Новый запрос активации\n\nMAC/ID: " . (string)$row['mac'] .
            "\nВремя: " . date('d.m.Y H:i:s', (int)$row['created_at']) . "\n\nСтатус: ⏳ ОЖИДАЕТ";
    }
    $keys = array('inline_keyboard' => array(array(
        array('text' => '✅ Активировать', 'callback_data' => 'ar:approve:' . $id . ':' . activation_request_action_sig($id, 'approve')),
        array('text' => '❌ Отклонить', 'callback_data' => 'ar:reject:' . $id . ':' . activation_request_action_sig($id, 'reject')),
    )));
    return telegram_call('sendMessage', array('chat_id' => $chat, 'text' => $text,
        'reply_markup' => json_encode($keys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))) !== false;
}

/* Уведомление владельцу о фактически поступившем платеже (приходит из
   paypal_ipn.php после проверки IPN у PayPal): сколько зачислено, от
   кого и к какому MAC привязано. $info: amount, currency, payer_email,
   txn_id, mac, request_id, minimum, state (activated|below_minimum|
   currency|receiver|no_request|already|refund). Кнопки одобрения нужны
   только для ручного разбора случая «ниже минимума». */
function paypal_ipn_notify($info)
{
    $c = telegram_config();
    $chat = trim((string)($c['chat_id'] ?? ''));
    if ($chat === '') {
        @file_put_contents(data_dir() . '/paypal_ipn.log',
            date('d.m.Y H:i:s') . ' telegram notify SKIPPED: chat_id empty in data/telegram.php' . "\n", FILE_APPEND);
        return false;
    }
    $currency = (string)($info['currency'] ?? 'EUR');
    $amount = number_format((float)($info['amount'] ?? 0), 2, ',', '.');
    $stateText = array(
        'activated' => '✅ Активировано автоматически',
        'below_minimum' => '⚠️ НИЖЕ МИНИМУМА — устройство НЕ активировано',
        'currency' => '⚠️ ВАЛЮТА НЕ СОВПАДАЕТ — устройство НЕ активировано',
        'receiver' => '⚠️ ПОЛУЧАТЕЛЬ НЕ СОВПАДАЕТ С НАСТРОЙКАМИ — не активировано',
        'no_request' => 'ℹ️ Заявка/MAC не определены (платёж без кода заявки)',
        'already' => 'ℹ️ Устройство уже было активировано',
        'closed' => 'ℹ️ Заявка уже закрыта раньше — проверьте вручную в PayPal/панели',
        'error' => '⚠️ Ошибка активации по IPN — активируйте вручную в панели',
        'refund' => '↩️ Возврат/отмена платежа — проверьте вручную в PayPal',
    );
    $state = (string)($info['state'] ?? '');
    /* Комиссия PayPal (mc_fee) из суммы платежа не вычитается при
       проверке минимума: минимум сравнивается с отправленным клиентом
       gross, а fee — издержки получателя; показываем её для ясности. */
    $fee = (float)($info['fee'] ?? 0);
    $feeText = $fee > 0
        ? "\nКомиссия PayPal: " . number_format($fee, 2, ',', '.') . " " . $currency .
          "\nЧистыми поступило: " . number_format(max(0, (float)($info['amount'] ?? 0) - $fee), 2, ',', '.') . " " . $currency
        : '';
    $text = "💶 Зачислено: " . $amount . " " . $currency .
        "\nОт: " . (trim((string)($info['payer_email'] ?? '')) !== '' ? (string)$info['payer_email'] : '—') .
        "\nMAC/ID: " . (trim((string)($info['mac'] ?? '')) !== '' ? (string)$info['mac'] : '—') .
        "\nTxn ID: " . (string)($info['txn_id'] ?? '') . $feeText .
        "\nДата: " . date('d.m.Y H:i:s') .
        (isset($info['minimum']) ? "\nМинимум: " . number_format((float)$info['minimum'], 2, ',', '.') . " " . $currency : '') .
        "\n\n" . ($stateText[$state] ?? $state);
    $params = array('chat_id' => $chat, 'text' => $text);
    $requestId = trim((string)($info['request_id'] ?? ''));
    if ($state === 'below_minimum' && preg_match('/^[a-f0-9]{16}$/', $requestId)) {
        $keys = array('inline_keyboard' => array(array(
            array('text' => '✅ Активировать', 'callback_data' => 'ar:approve:' . $requestId . ':' . activation_request_action_sig($requestId, 'approve')),
            array('text' => '❌ Отклонить', 'callback_data' => 'ar:reject:' . $requestId . ':' . activation_request_action_sig($requestId, 'reject')),
        )));
        $params['reply_markup'] = json_encode($keys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $sent = telegram_call('sendMessage', $params) !== false;
    /* Диагностика доставки боту — в тот же журнал, что и IPN-события. */
    @file_put_contents(data_dir() . '/paypal_ipn.log',
        date('d.m.Y H:i:s') . ' telegram notify state=' . $state . ' sent=' . ($sent ? '1' : '0') . "\n", FILE_APPEND);
    return $sent;
}

function activation_request_decide($id, $action)
{
    $file = activation_requests_file();
    $fp = @fopen($file, 'c+');
    if (!$fp) return 'error';
    @flock($fp, LOCK_EX);
    $rows = activation_codes_read_locked($fp);
    $result = 'done';
    $decidedRow = null;
    foreach ($rows as &$row) {
        if (!is_array($row) || (string)($row['id'] ?? '') !== (string)$id) continue;
        $status = (string)($row['status'] ?? '');
        /* «claimed» — платёж по IPN записан, но сумма ниже минимума
           (или валюта не та): такое решение ещё можно отклонить кнопкой
           в Telegram, одобрить же нельзя — см. проверку ниже. */
        if ($status !== 'pending' && $status !== 'claimed') { $result = $status; break; }
        if ($action === 'approve' && (($row['kind'] ?? '') === 'payment')) {
            /* Платёжную заявку можно активировать только после того, как
               paypal_ipn.php подтвердил поступивший платёж (статус
               claimed проставляет именно IPN-обработчик — клиент сам
               ничего не подтверждает), и только если фактическая сумма
               не ниже минимальной из заявки и в той же валюте
               (например, 0,01 EUR устройство не активирует, даже если
               нажать кнопку). */
            $minimumCents = (int)round(((float)($row['amount'] ?? 0)) * 100);
            $claimedCents = (int)round(((float)($row['claimed_amount'] ?? 0)) * 100);
            $rowCurrency = strtoupper(trim((string)($row['currency'] ?? '')));
            $paidCurrency = strtoupper(trim((string)($row['claimed_currency'] ?? '')));
            $currencyOk = $paidCurrency === '' || $rowCurrency === '' || $paidCurrency === $rowCurrency;
            if ($status !== 'claimed' || !$currencyOk || $claimedCents < $minimumCents || $minimumCents <= 0) {
                $result = 'unpaid';
                break;
            }
        }
        if ($action === 'approve') {
            $dev = device_find((string)$row['mac']);
            if (!$dev) { $result = 'error'; break; }
            $now = time();
            $dev['activated'] = true;
            $dev['activated_at'] = $now;
            $dev['activation_requested'] = 0;
            $dev['activation_method'] = (($row['kind'] ?? '') === 'payment') ? 'paypal' : 'telegram';
            if (($row['kind'] ?? '') === 'payment' && trim((string)($row['email'] ?? '')) !== '') {
                /* Поле billing_email сохранено для совместимости со старыми
                   карточками устройств: это необязательная подсказка —
                   email, с которого клиент обещал платить. Rechnung
                   клиенту не отправляется: платёж он видит в своём PayPal. */
                $dev['billing_email'] = (string)$row['email'];
            }
            if (!device_put($dev)) { $result = 'error'; break; }
            $row['status'] = 'approved';
            $row['decided_at'] = $now;
            $result = 'approved';
        } else {
            $row['status'] = 'rejected';
            $result = 'rejected';
            $row['decided_at'] = time();
        }
        $decidedRow = $row;
        activation_codes_write_locked($fp, $rows);
        break;
    }
    unset($row);
    @flock($fp, LOCK_UN); fclose($fp);

    return $result;
}

/* ---------------- оплата личным PayPal (IPN) ----------------
 *
 * Личный аккаунт не даёт REST-webhook'ов, но Payments Standard кнопка
 * (_xclick) умеет notify_url: paypal_ipn.php получает IPN от PayPal,
 * перепроверяет его POST'ом cmd=_notify-validate и только после
 * VERIFIED смотрит payment_status/receiver/сумму/валюту. В кнопку
 * кладётся custom=<id заявки> — PayPal возвращает его в IPN, так
 * платёж сам привязывается к MAC без кнопки «Я оплатил» у клиента.
 * Браузер после оплаты возвращается на страницу активации (return).
 * Сумма в кнопке — МИНИМУМ; клиент может заплатить больше, меньше —
 * оплату IPN-обработчик зафиксирует, но устройство не активирует.
 * Если email/базовый URL недоступны — запасной вариант: ссылка
 * PayPal.Me без IPN и возврата (тогда активацию делает администратор
 * вручную в панели). Rechnung клиенту не отправляется. Настройки —
 * в админ-панели (data/settings.json). */

function payment_settings()
{
    $keys = array('paypal_mode', 'paypal_email', 'paypal_me', 'paypal_amount',
        'paypal_currency');
    $out = array();
    $defaults = cfg();
    $saved = settings_load();
    foreach ($keys as $k) {
        $v = isset($saved[$k]) ? $saved[$k] : ($defaults[$k] ?? '');
        /* Пустое значение в settings.json означает «не задано»: раньше
           сохранённый пустой email молча отключал IPN-кнопку. Поэтому
           для ключей с непустым значением по умолчанию в cfg пустое
           сохранённое заменяем дефолтом. */
        if (($v === '' || $v === null) && isset($defaults[$k]) && $defaults[$k] !== '') {
            $v = $defaults[$k];
        }
        $out[$k] = $v;
    }
    return $out;
}

function payment_currency($value = '')
{
    $c = strtoupper(trim((string)$value));
    if ($c === '') {
        $s = payment_settings();
        $c = strtoupper(trim((string)($s['paypal_currency'] ?? 'EUR')));
    }
    return in_array($c, array('EUR', 'USD'), true) ? $c : 'EUR';
}

/* Публичный базовый URL портала (для notify_url/return кнопки PayPal).
   Пусто, если запрос пришёл без Host (например, CLI). */
function portal_base_url()
{
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') return '';
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $dir = rtrim(dirname($script), '/');
    if ($dir === '.' || $dir === '/') $dir = '';
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

function paypal_payment_url($row = null)
{
    $s = payment_settings();
    $amount = is_array($row) && isset($row['amount']) ? (float)$row['amount'] : (float)($s['paypal_amount'] ?? 5);
    if ($amount <= 0) $amount = 5.0;
    $amount = number_format($amount, 2, '.', '');
    $currency = payment_currency(is_array($row) ? (string)($row['currency'] ?? '') : '');
    $email = trim((string)($s['paypal_email'] ?? ''));
    $base = portal_base_url();
    /* Режим оплаты из админки: ipn — кнопка Payments Standard с
       notify_url (основной), me — ссылка PayPal.Me. Старое значение
       manual трактуется как ipn. */
    $mode = ((string)($s['paypal_mode'] ?? '')) === 'me' ? 'me' : 'ipn';

    /* Кнопка с IPN: custom=<id заявки> вернётся в IPN и привяжет
       платёж к MAC; return URL возвращает браузер на страницу
       активации с живым статусом заявки. */
    $xclickUrl = '';
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && $base !== '') {
        $q = array(
            'cmd' => '_xclick',
            'business' => $email,
            'amount' => $amount,
            'currency_code' => $currency,
            'item_name' => 'AndrozonTV Aktivierung / Projektunterstützung',
            'no_shipping' => '1',
            'notify_url' => $base . '/paypal_ipn.php',
        );
        if (is_array($row) && trim((string)($row['id'] ?? '')) !== '') {
            $requestId = (string)$row['id'];
            $q['custom'] = $requestId;
            $lang = (string)($_GET['lang'] ?? $_POST['lang'] ?? 'en');
            if (!in_array($lang, array('en', 'de', 'ru'), true)) $lang = 'en';
            $landing = $base . '/index.php?lang=' . $lang
                . '&req=' . $requestId . '&sig=' . activation_request_public_sig($requestId);
            $q['return'] = $landing;
            $q['cancel_return'] = $landing;
            $q['cbt'] = 'AndrozonTV';
        }
        $xclickUrl = 'https://www.paypal.com/cgi-bin/webscr?' . http_build_query($q);
    }

    $meUrl = '';
    $me = trim((string)($s['paypal_me'] ?? ''));
    if ($me !== '' && preg_match('~paypal\.me/([^/\s?]+)~i', $me, $m)) $me = $m[1];
    $me = trim($me, '/');
    if ($me !== '' && preg_match('/^[A-Za-z0-9]+$/', $me)) {
        $meUrl = 'https://www.paypal.me/' . $me . '/' . $amount . $currency;
    }

    if ($mode === 'me') {
        if ($meUrl !== '') return $meUrl;
        if ($xclickUrl !== '') return $xclickUrl;
    } else {
        if ($xclickUrl !== '') return $xclickUrl;
        if ($meUrl !== '') return $meUrl;
    }

    /* Совсем запасной _xclick без notify_url (нет публичного базового URL). */
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $q = array(
            'cmd' => '_xclick',
            'business' => $email,
            'amount' => $amount,
            'currency_code' => $currency,
            'item_name' => 'AndrozonTV Aktivierung / Projektunterstützung',
            'no_shipping' => '1',
        );
        if (is_array($row) && trim((string)($row['id'] ?? '')) !== '') $q['custom'] = (string)$row['id'];
        return 'https://www.paypal.com/cgi-bin/webscr?' . http_build_query($q);
    }
    return '';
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

function device_profile_has_source($dev)
{
    $p = isset($dev['profile']) && is_array($dev['profile']) ? $dev['profile'] : array();
    if (!empty($p['playlists']) && is_array($p['playlists'])) {
        foreach ($p['playlists'] as $pl) {
            $u = is_array($pl) ? (string)($pl['url'] ?? '') : (string)$pl;
            if (trim($u) !== '') return true;
        }
    }
    return trim((string)($p['liveUrl'] ?? '')) !== '' || trim((string)($p['host'] ?? '')) !== '';
}

/* Телевизор может присылать одновременно аппаратный MAC и стабильный ID.
   Если портал раньше создал две карточки, объединяем их атомарно: иначе API
   мог читать неактивную карточку по MAC, хотя на сайте активирована ID-карточка. */
function device_resolve($mac, $id)
{
    $mac = norm_mac($mac);
    $id = norm_mac($id);
    $all = devices_load();
    $findKey = function ($value) use ($all) {
        if ($value === '') return '';
        if (isset($all[$value])) return $value;
        foreach ($all as $key => $dev) {
            foreach ((isset($dev['aliases']) && is_array($dev['aliases'])) ? $dev['aliases'] : array() as $alias) {
                if (norm_mac($alias) === $value) return $key;
            }
        }
        return '';
    };
    $mk = $findKey($mac);
    $ik = $findKey($id);
    if ($mk === '' && $ik === '') return null;
    if ($mk === '' || $ik === '' || $mk === $ik) return $all[$mk !== '' ? $mk : $ik];

    $a = $all[$mk];
    $b = $all[$ik];
    /* Основным адресом оставляем реальный MAC; профиль берём из карточки,
       где источник заполнен и которая обновлялась позднее. */
    $primaryKey = strpos($mk, 'ID-') !== 0 ? $mk : (strpos($ik, 'ID-') !== 0 ? $ik :
        (((int)($a['updated'] ?? 0) >= (int)($b['updated'] ?? 0)) ? $mk : $ik));
    $otherKey = $primaryKey === $mk ? $ik : $mk;
    $primary = $all[$primaryKey];
    $other = $all[$otherKey];
    $pHas = device_profile_has_source($primary);
    $oHas = device_profile_has_source($other);
    if ((!$pHas && $oHas) || ($pHas === $oHas && (int)($other['updated'] ?? 0) > (int)($primary['updated'] ?? 0))) {
        $primary['profile'] = $other['profile'] ?? array();
        if (!empty($other['name'])) $primary['name'] = $other['name'];
    }
    $primary['activated'] = !empty($primary['activated']) || !empty($other['activated']);
    if ($primary['activated']) {
        $primary['activated_at'] = max((int)($primary['activated_at'] ?? 0), (int)($other['activated_at'] ?? 0));
        $primary['activation_requested'] = 0;
    }
    $seen = array();
    foreach (array_merge(array($otherKey), (array)($primary['aliases'] ?? array()), (array)($other['aliases'] ?? array())) as $alias) {
        $n = norm_mac($alias);
        if ($n !== '' && $n !== $primaryKey) $seen[$n] = true;
    }
    $primary['aliases'] = array_keys($seen);
    $primary['first_seen'] = min(array_filter(array((int)($primary['first_seen'] ?? 0),
        (int)($other['first_seen'] ?? 0))) ?: array(0));
    $primary['updated'] = time();
    $primary['mac'] = $primaryKey;
    unset($all[$otherKey]);
    $all[$primaryKey] = $primary;
    devices_save($all);
    return $primary;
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
        'sharavoz_pro' => array(
            'name' => 'Sharavoz Pro',
            'live' => 'https://links-s-pro.cc/{key}/siptvepg.m3u8',
            'vod' => 'https://app.media24.cc/json/c',
            'epg' => '',
        ),
        /* Edem/iLookTV issues two independent links. The TV direct-playlist
           token cannot be derived from the stream access key, and the
           mediatheque host can change. Ask for the two complete values shown
           in the account instead of hard-coding a customer's domains. */
        'edem' => array(
            'name' => 'Edem / iLookTV',
            'live' => '{keyraw}',
            'vod' => '{vodkeyraw}',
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
           провайдеры (например, Edem) не должны возвращаться из settings.
           Sharavoz и Sharavoz Pro — отдельные профили: поле шаблона содержит
           ровно один URL, список через запятую здесь намеренно не разбирается. */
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
    $keyRaw = trim((string)$key);
    $vodKeyRaw = trim((string)$vodKey);
    $k = rawurlencode($keyRaw);
    $v = rawurlencode($vodKeyRaw);
    return trim(str_replace(
        array('{key}', '{KEY}', '{vodkey}', '{VODKEY}', '{keyraw}', '{KEYRAW}',
              '{vodkeyraw}', '{VODKEYRAW}', '{mac}'),
        array($k, $k, $v, $v, $keyRaw, $keyRaw, $vodKeyRaw, $vodKeyRaw, $plain),
        (string)$tpl
    ));
}

/* Нужен ли клиенту отдельный ключ видеотеки: шаблон провайдера
   содержит {vodkey}. */
function provider_needs_vod_key($tpl)
{
    return preg_match('/\{(?:vodkey|VODKEY|vodkeyraw|VODKEYRAW)\}/', (string)$tpl) === 1;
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
