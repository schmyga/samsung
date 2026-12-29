<?php
require __DIR__ . '/lib.php';
date_default_timezone_set(cfg()['timezone'] ?: 'UTC');

/* Telegram присылает callback только с секретным заголовком webhook. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $cfg = telegram_config();
    $secret = (string)($cfg['webhook_secret'] ?? '');
    $got = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
    if ($secret === '' || $got === '' || !hash_equals($secret, $got)) {
        http_response_code(403);
        exit;
    }
    $raw = file_get_contents('php://input');
    $update = json_decode((string)$raw, true);
    $cb = is_array($update) ? ($update['callback_query'] ?? null) : null;
    if (!is_array($cb)) { http_response_code(204); exit; }
    $data = (string)($cb['data'] ?? '');
    if (!preg_match('/^ar:(approve|reject):([a-f0-9]{16}):([a-f0-9]{12})$/', $data, $m)) {
        telegram_answer_callback((string)($cb['id'] ?? ''), 'Неверная команда');
        http_response_code(204); exit;
    }
    $action = $m[1];
    $id = $m[2];
    if (!hash_equals(activation_request_action_sig($id, $action), $m[3])) {
        telegram_answer_callback((string)($cb['id'] ?? ''), 'Подпись устарела');
        http_response_code(204); exit;
    }
    $result = activation_request_decide($id, $action);
    $answer = $result === 'approved' ? 'Устройство активировано' :
        ($result === 'rejected' ? 'Запрос отклонён' :
        ($result === 'unpaid' ? 'Оплата не подтверждена или ниже минимума — сначала проверьте PayPal' :
        'Запрос уже обработан'));
    telegram_answer_callback((string)($cb['id'] ?? ''), $answer);
    $msg = $cb['message'] ?? array();
    $chatId = (string)($msg['chat']['id'] ?? '');
    $messageId = (int)($msg['message_id'] ?? 0);
    if ($chatId !== '' && $messageId > 0) {
        $text = (string)($msg['text'] ?? 'Запрос активации');
        $text = preg_replace('/\n\nСтатус:.*$/su', '', $text);
        $text .= "\n\nСтатус: " . ($result === 'approved' ? '✅ АКТИВИРОВАНО' :
            ($result === 'rejected' ? '❌ ОТКЛОНЕНО' :
            ($result === 'unpaid' ? '⚠️ НЕ ОПЛАЧЕНО / НИЖЕ МИНИМУМА' : '⚠️ УЖЕ ОБРАБОТАНО')));
        telegram_edit_message($chatId, $messageId, $text);
    }
    http_response_code(204);
    exit;
}

$id = preg_replace('/[^a-f0-9]/', '', strtolower((string)($_GET['id'] ?? '')));
$sig = (string)($_GET['sig'] ?? '');
if (!preg_match('/^[a-f0-9]{16}$/', $id) || !hash_equals(activation_request_public_sig($id), $sig)) {
    json_out(array('ok' => false, 'error' => 'bad_request'), 400);
}
$row = activation_request_get($id);
if (!$row) json_out(array('ok' => false, 'error' => 'not_found'), 404);
json_out(array(
    'ok' => true,
    'status' => (string)($row['status'] ?? 'pending'),
    'claimedAt' => (int)($row['claimed_at'] ?? 0),
    'claimedAmount' => (float)($row['claimed_amount'] ?? 0),
    'decidedAt' => (int)($row['decided_at'] ?? 0),
));
