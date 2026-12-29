<?php
require __DIR__ . '/lib.php';

date_default_timezone_set(cfg()['timezone'] ?: 'UTC');
session_start_secure();

$setup = !admin_ready();
$err = '';
$flash = flash_get();
$action = ($_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['action'] ?? '') : '';

/* ---------------- POST ---------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($setup && $action === 'setup') {
        $user = clean_str($_POST['user'] ?? 'admin', 60);
        $pass = (string)($_POST['pass'] ?? '');
        $rep = (string)($_POST['repeat'] ?? '');
        if (!csrf_ok()) {
            $err = 'Сессия устарела. Обновите страницу.';
        } elseif ($user === '') {
            $err = 'Укажите логин администратора.';
        } elseif (strlen($pass) < 8) {
            $err = 'Пароль должен быть не короче 8 символов.';
        } elseif ($pass !== $rep) {
            $err = 'Пароли не совпадают.';
        } elseif (!admin_set_password($user, $pass)) {
            $err = 'Не удалось записать data/admin.json. Проверьте права на каталог data.';
        } else {
            $_SESSION['admin'] = true;
            $_SESSION['admin_user'] = $user;
            session_regenerate_id(true);
            flash_set('Пароль установлен. Добро пожаловать!');
            redirect('admin.php');
        }
    } elseif ($action === 'login') {
        $user = clean_str($_POST['user'] ?? '', 60);
        $pass = (string)($_POST['pass'] ?? '');
        if (!rate_hit('admin_login', 10, 600)) {
            $err = 'Слишком много попыток входа. Подождите 10 минут.';
        } elseif (!csrf_ok()) {
            $err = 'Сессия устарела. Обновите страницу.';
        } elseif (admin_verify($user, $pass)) {
            $_SESSION['admin'] = true;
            $_SESSION['admin_user'] = $user;
            session_regenerate_id(true);
            redirect('admin.php');
        } else {
            $err = 'Неверный логин или пароль.';
        }
    } elseif ($action === 'logout') {
        $_SESSION = array();
        session_destroy();
        redirect('admin.php');
    } elseif (is_admin()) {
        if (!csrf_ok()) {
            $err = 'Сессия устарела. Обновите страницу.';
        } elseif ($action === 'setup_telegram_webhook') {
            $schemeNow = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $hostNow = (string)($_SERVER['HTTP_HOST'] ?? '');
            $dirNow = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
            if ($dirNow === '/' || $dirNow === '.') $dirNow = '';
            $ok = $hostNow !== '' && telegram_setup_webhook($schemeNow . '://' . $hostNow . $dirNow);
            flash_set($ok ? 'Telegram webhook установлен. Бот готов принимать решения по активации.' :
                'Не удалось установить webhook. Проверьте data/telegram.php, HTTPS и доступ сервера к api.telegram.org.');
            redirect('admin.php#telegram');
        } elseif ($action === 'save_device') {
            $mac = norm_mac($_POST['mac'] ?? '');
            $kind = (($_POST['kind'] ?? 'xtream') === 'm3u') ? 'm3u' : 'xtream';
            $playlists = array();
            $plNames = isset($_POST['pl_name']) && is_array($_POST['pl_name']) ? $_POST['pl_name'] : array();
            $plUrls = isset($_POST['pl_url']) && is_array($_POST['pl_url']) ? $_POST['pl_url'] : array();
            $plCount = max(count($plNames), count($plUrls));
            for ($i = 0; $i < $plCount; $i++) {
                $url = clean_str($plUrls[$i] ?? '', 2000);
                if ($url === '') continue;
                $playlists[] = array(
                    'name' => clean_str($plNames[$i] ?? '', 120),
                    'url' => $url,
                );
                if (count($playlists) >= 20) break;
            }
            $vodAuth = (string)($_POST['vodAuth'] ?? 'basic');
            if (!in_array($vodAuth, array('basic', 'query', 'none'), true)) $vodAuth = 'basic';
            $vodKind = (string)($_POST['vodKind'] ?? '');
            if (!in_array($vodKind, array('', 'm3u', 'media24'), true)) $vodKind = '';
            $vodUrl = clean_str($_POST['vodUrl'] ?? '', 2000);
            $vodKey = clean_str($_POST['vodKey'] ?? '', 500);
            if (preg_match('/^portal::\s*\[key:([^\]]+)\]\s*(.+)$/i', trim($vodUrl), $m)) {
                if ($vodKey === '') $vodKey = trim($m[1]);
                $vodUrl = trim($m[2]);
                if ($vodKind === '') $vodKind = 'media24';
            }
            if ($vodKind === '' && preg_match('#media24\.cc/vportal#i', $vodUrl)) $vodKind = 'media24';
            if ($vodKind === 'media24' && $vodUrl === '') $vodUrl = 'https://app.media24.cc/vportal';
            $aliases = parse_aliases($_POST['aliases'] ?? '', $mac);
            /* epgUrl больше не редактируется у устройства: гайд задаётся
               один раз в настройках портала. Старое значение сохраняем,
               если поле не пришло из формы. */
            $prevEpg = '';
            $oldDev = $mac !== '' ? device_get($mac) : null;
            if (is_array($oldDev) && isset($oldDev['profile']['epgUrl'])) {
                $prevEpg = (string)$oldDev['profile']['epgUrl'];
            }
            $profile = array(
                'kind' => $kind,
                'host' => clean_str($_POST['host'] ?? '', 300),
                'user' => clean_str($_POST['user'] ?? '', 200),
                'pass' => clean_str($_POST['pass'] ?? '', 200),
                'playlists' => $playlists,
                'liveUrl' => $playlists ? $playlists[0]['url'] : '',
                'vodKind' => $vodKind,
                'vodUrl' => $vodUrl,
                'vodUser' => clean_str($_POST['vodUser'] ?? '', 200),
                'vodPass' => clean_str($_POST['vodPass'] ?? '', 200),
                'vodKey' => $vodKey,
                'vodAuth' => $vodAuth,
                'epgUrl' => clean_str($_POST['epgUrl'] ?? $prevEpg, 2000),
                'catchupTemplate' => clean_str($_POST['catchupTemplate'] ?? '', 2000),
            );
            if ($mac === '') {
                $err = 'MAC/ID указан неверно. Пример: 00:1A:2B:3C:4D:5E или ID-1LPTSY3';
            } elseif ($kind === 'xtream' && ($profile['host'] === '' || $profile['user'] === '')) {
                $err = 'Для Xtream укажите адрес сервера и логин.';
            } elseif ($kind === 'm3u' && !$playlists) {
                $err = 'Для M3U добавьте хотя бы один ТВ-плейлист.';
            } elseif ($vodKind === 'media24' && $vodKey === '') {
                $err = 'Для видеотеки Media24 укажите ключ доступа или вставьте строку portal::[key:…]…';
            } else {
                $conflict = '';
                foreach ($aliases as $alias) {
                    $other = device_find($alias);
                    if ($other && norm_mac($other['mac']) !== $mac) { $conflict = $alias; break; }
                }
                if ($conflict !== '') {
                    $err = 'Адрес ' . $conflict . ' уже привязан к другому устройству.';
                } else {
                    $device = array(
                        'mac' => $mac,
                        'name' => clean_str($_POST['name'] ?? '', 120),
                        'status' => !empty($_POST['active']) ? 'active' : 'disabled',
                        'activated' => $oldDev ? (bool)($oldDev['activated'] ?? true) : true,
                        'activated_at' => $oldDev ? (int)($oldDev['activated_at'] ?? 0) : time(),
                        'activation_requested' => (int)($oldDev['activation_requested'] ?? 0),
                        'billing_email' => (string)($oldDev['billing_email'] ?? ''),
                        'profile' => $profile,
                        'aliases' => $aliases,
                        'note' => clean_str($_POST['note'] ?? '', 500),
                        'first_seen' => (int)($oldDev['first_seen'] ?? 0),
                        'source' => (string)($oldDev['source'] ?? ''),
                    );
                    if (!device_put($device)) {
                        $err = 'Не удалось сохранить устройство. Проверьте права на каталог data.';
                    } else {
                        $msg = 'Устройство ' . $mac . ' сохранено. Телевизор получит настройки в течение 20 секунд.';
                        if ($device['status'] !== 'active') {
                            $msg = 'Устройство ' . $mac . ' сохранено на паузе. Телевизор покажет «обратитесь к провайдеру».';
                        }
                        flash_set($msg);
                        redirect('admin.php');
                    }
                }
            }
        } elseif ($action === 'set_device_status') {
            $mac = norm_mac($_POST['mac'] ?? '');
            $want = (string)($_POST['status'] ?? '') === 'disabled' ? 'disabled' : 'active';
            $dev = $mac !== '' ? device_get($mac) : null;
            if (!$dev) {
                flash_set('Устройство ' . ($mac !== '' ? $mac : '?') . ' не найдено. Обновите страницу и попробуйте снова.');
            } else {
                $dev['status'] = $want;
                if (device_put($dev)) {
                    flash_set($want === 'active'
                        ? 'Устройство ' . $mac . ' активировано. Заставка на телевизоре уйдёт в течение 10 секунд без перезапуска.'
                        : 'Устройство ' . $mac . ' поставлено на паузу. Показ не прерывается: поверх видео телевизор покажет полупрозрачное предупреждение с QR-кодами поддержки.');
                } else {
                    flash_set('Не удалось сохранить устройство ' . $mac . '. Проверьте права на каталог data.');
                }
            }
            redirect('admin.php');
        } elseif ($action === 'set_activated') {
            $mac = norm_mac($_POST['mac'] ?? '');
            $want = (string)($_POST['activated'] ?? '') === '1';
            $dev = $mac !== '' ? device_get($mac) : null;
            if (!$dev) {
                flash_set('Устройство ' . ($mac !== '' ? $mac : '?') . ' не найдено. Обновите страницу и попробуйте снова.');
            } else {
                $dev['activated'] = $want;
                if ($want) {
                    $dev['activated_at'] = time();
                    /* заявка выполнена: красная дата на строке заменяется зелёной */
                    $dev['activation_requested'] = 0;
                } else {
                    $dev['activated_at'] = 0;
                }
                if (device_put($dev)) {
                    flash_set('Устройство ' . $mac . ($want
                        ? ' отмечено как активированное. На телевизоре появится зелёное «ОК».'
                        : ' переведено в пробный режим. На телевизоре снова показывается дата окончания.'));
                } else {
                    flash_set('Не удалось сохранить устройство ' . $mac . '. Проверьте права на каталог data.');
                }
            }
            redirect('admin.php');
        } elseif ($action === 'toggle_device') {
            $mac = norm_mac($_POST['mac'] ?? '');
            $dev = $mac !== '' ? device_get($mac) : null;
            if (!$dev) {
                flash_set('Устройство ' . ($mac !== '' ? $mac : '?') . ' не найдено. Обновите страницу и попробуйте снова.');
            } else {
                $on = (string)($dev['status'] ?? 'active') === 'active';
                $dev['status'] = $on ? 'disabled' : 'active';
                if (device_put($dev)) {
                    flash_set($on
                        ? 'Устройство ' . $mac . ' поставлено на паузу. Показ не прерывается: поверх видео телевизор покажет полупрозрачное предупреждение с QR-кодами поддержки.'
                        : 'Устройство ' . $mac . ' снова активно. Заставка на телевизоре уйдёт в течение 10 секунд, показ продолжится без перезапуска.');
                } else {
                    flash_set('Не удалось сохранить устройство ' . $mac . '. Проверьте права на каталог data.');
                }
            }
            redirect('admin.php');
        } elseif ($action === 'delete_device') {
            $mac = norm_mac($_POST['mac'] ?? '');
            if ($mac !== '' && device_delete($mac)) {
                flash_set('Устройство ' . $mac . ' удалено. Телевизор получит сообщение «обратитесь к провайдеру» в течение 20 секунд.');
            } else {
                flash_set('Не удалось удалить устройство ' . ($mac !== '' ? $mac : '?') . '. Проверьте права на каталог data.');
            }
            redirect('admin.php');
        } elseif ($action === 'save_settings') {
            $s = settings_load();
            if (!empty($_POST['epg_form'])) {
                $epg = clean_str($_POST['epg_url'] ?? '', 2000);
                if ($epg !== '' && !preg_match('~^https?://~i', $epg)) {
                    $err = 'Ссылка EPG должна начинаться с http:// или https://';
                } else {
                    $s['epg_url'] = $epg;
                    flash_set($epg === ''
                        ? 'Ссылка EPG удалена.'
                        : 'Ссылка EPG сохранена. Телевизоры получат программу через портал.');
                    if (!settings_save($s)) $err = 'Не удалось записать data/settings.json.';
                    if ($err === '') redirect('admin.php#settings');
                }
            } elseif (!empty($_POST['providers_form'])) {
                $ids = isset($_POST['prov_id']) && is_array($_POST['prov_id']) ? $_POST['prov_id'] : array();
                $names = isset($_POST['prov_name']) && is_array($_POST['prov_name']) ? $_POST['prov_name'] : array();
                $lives = isset($_POST['prov_live']) && is_array($_POST['prov_live']) ? $_POST['prov_live'] : array();
                $vods = isset($_POST['prov_vod']) && is_array($_POST['prov_vod']) ? $_POST['prov_vod'] : array();
                $epgs = isset($_POST['prov_epg']) && is_array($_POST['prov_epg']) ? $_POST['prov_epg'] : array();
                $saved = (isset($s['providers']) && is_array($s['providers'])) ? $s['providers'] : array();
                $bad = '';
                foreach ($ids as $i => $rawId) {
                    $id = preg_replace('/[^a-z0-9_-]/i', '', (string)$rawId);
                    if ($id === '') continue;
                    $row = array(
                        'name' => clean_str($names[$i] ?? ucfirst($id), 60),
                        'live' => clean_str($lives[$i] ?? '', 1000),
                        'vod' => clean_str($vods[$i] ?? '', 1000),
                        'epg' => clean_str($epgs[$i] ?? '', 1000),
                    );
                    foreach (array('live', 'vod', 'epg') as $f) {
                        if ($row[$f] === '') continue;
                        /* портал видеотеки задаётся как portal::[key:…]http://… */
                        if ($f === 'vod' && preg_match('~^portal::\s*\[key:[^\]]*\]https?://~i', $row[$f])) continue;
                        if (!preg_match('~^https?://~i', $row[$f])) {
                            $bad = $row['name'] . ': ссылка должна начинаться с http:// или https://';
                            break 2;
                        }
                    }
                    $saved[$id] = $row;
                }
                if ($bad !== '') {
                    $err = $bad;
                } else {
                    $s['providers'] = $saved;
                    if (!settings_save($s)) {
                        $err = 'Не удалось записать data/settings.json.';
                    } else {
                        flash_set('Шаблоны провайдеров сохранены.');
                        redirect('admin.php#settings');
                    }
                }
            } elseif (!empty($_POST['poster_form'])) {
                $base = clean_str($_POST['poster_base'] ?? '', 500);
                if ($base !== '' && !preg_match('~^https?://~i', $base)) {
                    $err = 'Адрес постеров должен начинаться с http:// или https://';
                } else {
                    $s['poster_base'] = rtrim($base, '/');
                    if (!settings_save($s)) $err = 'Не удалось записать data/settings.json.';
                    else {
                        flash_set($base === ''
                            ? 'База постеров очищена — используется адрес видеотеки.'
                            : 'База постеров сохранена. Телевизоры получат адрес в течение 20 секунд.');
                        redirect('admin.php#settings');
                    }
                }
            } elseif (!empty($_POST['payment_form'])) {
                $amountRaw = str_replace(',', '.', trim((string)($_POST['paypal_amount'] ?? '')));
                $currency = strtoupper(trim((string)($_POST['paypal_currency'] ?? 'EUR')));
                $me = clean_str($_POST['paypal_me'] ?? '', 200);
                if (preg_match('~paypal\.me/([^/\s?]+)~i', $me, $mm)) $me = $mm[1];
                $me = trim($me, '/');
                $payEmail = clean_str($_POST['paypal_email'] ?? '', 120);
                $payMode = (string)($_POST['paypal_mode'] ?? 'ipn');
                $amount = is_numeric($amountRaw) ? (float)$amountRaw : 0;
                if ($amount <= 0 || $amount > 999) {
                    $err = 'Минимальная сумма должна быть больше 0 и не больше 999.';
                } elseif (!in_array($currency, array('EUR', 'USD'), true)) {
                    $err = 'Валюта — только EUR или USD.';
                } elseif (!in_array($payMode, array('ipn', 'me'), true)) {
                    $err = 'Способ оплаты — IPN-кнопка или PayPal.Me.';
                } elseif ($me !== '' && !preg_match('/^[A-Za-z0-9]+$/', $me)) {
                    $err = 'PayPal.Me: укажите только имя после paypal.me/ — например, SerVik777.';
                } elseif ($payEmail !== '' && !filter_var($payEmail, FILTER_VALIDATE_EMAIL)) {
                    $err = 'Email PayPal указан неверно.';
                } else {
                    $s['paypal_mode'] = $payMode;
                    $s['paypal_me'] = $me;
                    $s['paypal_email'] = $payEmail;
                    $s['paypal_amount'] = number_format($amount, 2, '.', '');
                    $s['paypal_currency'] = $currency;
                    /* старые ключи продавца и Rechnung больше не используются */
                    foreach (array('seller_name', 'seller_address', 'seller_email', 'seller_tax', 'invoice_note') as $drop) {
                        unset($s[$drop]);
                    }
                    if (!settings_save($s)) {
                        $err = 'Не удалось записать data/settings.json.';
                    } else {
                        flash_set('Настройки оплаты сохранены.');
                        redirect('admin.php#payment');
                    }
                }
            } else {
                $key = trim((string)($_POST['tmdb_key'] ?? ''));
                if (!empty($_POST['tmdb_clear'])) {
                    $s['tmdb_key'] = '';
                    flash_set('Ключ TMDB удалён.');
                } elseif ($key !== '') {
                    $s['tmdb_key'] = $key;
                    flash_set('Ключ TMDB сохранён.');
                } else {
                    flash_set('Изменений нет.');
                }
                if (!settings_save($s)) $err = 'Не удалось записать data/settings.json.';
                if ($err === '') redirect('admin.php#settings');
            }
        } elseif ($action === 'save_update') {
            $version = trim((string)($_POST['latest_version'] ?? ''));
            $url = trim((string)($_POST['update_url'] ?? ''));
            $notes = clean_str($_POST['update_notes'] ?? '', 500);
            if ($version !== '' && !preg_match('/^[0-9]+(\.[0-9]+){1,3}$/', $version)) {
                $err = 'Версия должна быть в виде 1.1.0.';
            } elseif ($url !== '' && !preg_match('#^https?://#i', $url)) {
                $err = 'Ссылка на пакет должна начинаться с http:// или https://';
            } else {
                $s = settings_load();
                $s['latest_version'] = $version;
                $s['update_url'] = $url;
                $s['update_notes'] = $notes;
                if (!settings_save($s)) {
                    $err = 'Не удалось записать data/settings.json.';
                } else {
                    flash_set('Сведения об обновлении сохранены.');
                    redirect('admin.php#settings');
                }
            }
        } elseif ($action === 'password') {
            $cur = (string)($_POST['current'] ?? '');
            $new = (string)($_POST['new'] ?? '');
            $rep = (string)($_POST['repeat'] ?? '');
            $user = (string)($_SESSION['admin_user'] ?? (admin_settings()['user'] ?? cfg()['admin_user']));
            if (!admin_verify($user, $cur)) {
                $err = 'Текущий пароль неверен.';
            } elseif (strlen($new) < 8) {
                $err = 'Новый пароль должен быть не короче 8 символов.';
            } elseif ($new !== $rep) {
                $err = 'Новые пароли не совпадают.';
            } elseif (!admin_set_password($user, $new)) {
                $err = 'Не удалось сохранить пароль.';
            } else {
                flash_set('Пароль изменён.');
                redirect('admin.php#settings');
            }
        }
    }
}

/* ---------------- страница входа ---------------- */

if (!is_admin()) {
    $csrf = csrf_token();
    ?><!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(cfg()['app_name']) ?> — вход</title>
<link rel="icon" type="image/png" href="icon.png">
<link rel="apple-touch-icon" href="icon.png">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { min-height: 100vh; display: flex; align-items: center; justify-content: center;
    background: radial-gradient(circle at 50% 30%, #2e2e2e 0%, #1c1c1c 70%);
    color: #eef1f4; font-family: "Segoe UI", "Noto Sans", Arial, sans-serif; padding: 24px; }
.login { width: 460px; background: #232323; border: 1px solid #3b3e42; border-radius: 18px; padding: 36px 38px; }
.brand { font-size: 36px; font-weight: 700; letter-spacing: -0.5px;
    color: #e6e9ec;
    background: linear-gradient(180deg, #ffffff 0%, #d5dade 28%, #9299a1 54%, #eef1f3 72%, #a8afb7 100%);
    -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; }
.brand span { font-weight: 300; }
.sub { color: #9aa1a8; font-size: 15px; margin-top: 6px; }
h1 { font-size: 22px; margin: 28px 0 4px; }
p.hint { color: #9aa1a8; font-size: 14px; line-height: 21px; margin-bottom: 18px; }
p.hint code { color: #d6dce1; }
label { display: block; font-size: 13px; letter-spacing: 1px; text-transform: uppercase; color: #9aa1a8; margin: 14px 0 6px; }
input { width: 100%; height: 46px; background: #191919; border: 2px solid #3b3e42; border-radius: 9px;
    color: #eef1f4; font-size: 16px; padding: 0 14px; outline: none; }
input:focus { border-color: #cbd3da; }
button { width: 100%; height: 48px; margin-top: 22px; border: 0; border-radius: 10px;
    background: linear-gradient(180deg, #f0f3f5 0%, #cdd4da 52%, #aeb7bf 100%);
    color: #1c1c1c; font-size: 16px; font-weight: 600; cursor: pointer; }
button:hover { background: linear-gradient(180deg, #ffffff 0%, #dde3e8 52%, #bcc5cc 100%); }
.msg { margin-top: 16px; padding: 12px 14px; border-radius: 8px; font-size: 14px; line-height: 20px; }
.msg.err { background: rgba(224,69,69,.12); border: 1px solid #b84848; color: #ffb3b3; }
.msg.ok { background: rgba(63,191,106,.10); border: 1px solid #2f7d55; color: #b6f5cd; }
.back { display: block; margin-top: 18px; color: #9aa1a8; font-size: 14px; text-align: center; }
.back:hover { color: #eef1f4; }
</style>
</head>
<body>
<form class="login" method="post" action="admin.php" autocomplete="off">
    <div class="brand">Androzon<span>TV</span></div>
    <div class="sub">портал устройств</div>
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <?php if ($setup): ?>
        <input type="hidden" name="action" value="setup">
        <h1>Первый запуск</h1>
        <p class="hint">Задайте пароль администратора. Он сохранится в <code>data/admin.json</code> и понадобится для входа на этот портал.</p>
        <?php if ($flash !== ''): ?><div class="msg ok"><?= e($flash) ?></div><?php endif; ?>
        <?php if ($err !== ''): ?><div class="msg err"><?= e($err) ?></div><?php endif; ?>
        <label for="user">Логин</label>
        <input id="user" name="user" value="admin" maxlength="60" required>
        <label for="pass">Пароль (минимум 8 символов)</label>
        <input id="pass" name="pass" type="password" minlength="8" required>
        <label for="repeat">Повторите пароль</label>
        <input id="repeat" name="repeat" type="password" minlength="8" required>
        <button type="submit">Установить пароль</button>
    <?php else: ?>
        <input type="hidden" name="action" value="login">
        <h1>Вход в панель</h1>
        <p class="hint">Здесь вы добавляете телевизоры по MAC-адресу и выдаёте им ссылки провайдера.</p>
        <?php if ($flash !== ''): ?><div class="msg ok"><?= e($flash) ?></div><?php endif; ?>
        <?php if ($err !== ''): ?><div class="msg err"><?= e($err) ?></div><?php endif; ?>
        <label for="user">Логин</label>
        <input id="user" name="user" value="<?= e(admin_settings()['user'] ?? cfg()['admin_user']) ?>" maxlength="60" required>
        <label for="pass">Пароль</label>
        <input id="pass" name="pass" type="password" required>
        <button type="submit">Войти</button>
    <?php endif; ?>
    <a class="back" href="index.php">← На главную</a>
</form>
</body>
</html>
<?php
    exit;
}

/* ---------------- данные формы ---------------- */

$devices = devices_load();
/* Заявки на активацию поднимаем наверх списка, чтобы не терялись. */
$pendingReq = array();
$otherDev = array();
foreach ($devices as $mac => $d) {
    if (empty($d['activated']) && !empty($d['activation_requested'])) $pendingReq[$mac] = $d;
    else $otherDev[$mac] = $d;
}
$devices = $pendingReq + $otherDev;
$editMac = isset($_GET['edit']) ? norm_mac($_GET['edit']) : '';
$edit = ($editMac !== '') ? device_get($editMac) : null;

function profile_playlists($p)
{
    $out = array();
    if (!empty($p['playlists']) && is_array($p['playlists'])) {
        foreach ($p['playlists'] as $pl) {
            $url = is_array($pl) ? trim((string)($pl['url'] ?? '')) : trim((string)$pl);
            if ($url === '') continue;
            $out[] = array(
                'name' => is_array($pl) ? (string)($pl['name'] ?? '') : '',
                'url' => $url,
            );
        }
    }
    if (!$out && trim((string)($p['liveUrl'] ?? '')) !== '') {
        $out[] = array('name' => '', 'url' => trim((string)$p['liveUrl']));
    }
    return $out;
}

function posted_playlist_rows()
{
    $names = isset($_POST['pl_name']) && is_array($_POST['pl_name']) ? $_POST['pl_name'] : array();
    $urls = isset($_POST['pl_url']) && is_array($_POST['pl_url']) ? $_POST['pl_url'] : array();
    $count = max(count($names), count($urls));
    $out = array();
    for ($i = 0; $i < $count; $i++) {
        $out[] = array(
            'name' => (string)($names[$i] ?? ''),
            'url' => (string)($urls[$i] ?? ''),
        );
    }
    return $out;
}

$form = array(
    'mac' => '', 'name' => '', 'kind' => 'xtream',
    'host' => '', 'user' => '', 'pass' => '',
    'playlists' => array(array('name' => '', 'url' => '')),
    'vodKind' => '', 'vodUrl' => '', 'vodUser' => '', 'vodPass' => '', 'vodKey' => '', 'vodAuth' => 'basic',
    'epgUrl' => '', 'catchupTemplate' => '',
    'aliases' => '',
    'status' => 'active', 'note' => '',
);
if ($edit) {
    $p = isset($edit['profile']) && is_array($edit['profile']) ? $edit['profile'] : array();
    $form = array(
        'mac' => $edit['mac'],
        'name' => (string)($edit['name'] ?? ''),
        'kind' => (($p['kind'] ?? 'xtream') === 'm3u') ? 'm3u' : 'xtream',
        'host' => (string)($p['host'] ?? ''),
        'user' => (string)($p['user'] ?? ''),
        'pass' => (string)($p['pass'] ?? ''),
        'playlists' => profile_playlists($p),
        'vodKind' => in_array(($p['vodKind'] ?? ''), array('m3u', 'media24'), true) ? (string)$p['vodKind'] : '',
        'vodUrl' => (string)($p['vodUrl'] ?? ''),
        'vodUser' => (string)($p['vodUser'] ?? ''),
        'vodPass' => (string)($p['vodPass'] ?? ''),
        'vodKey' => (string)($p['vodKey'] ?? ''),
        'vodAuth' => in_array(($p['vodAuth'] ?? 'basic'), array('basic', 'query', 'none'), true)
            ? (string)$p['vodAuth'] : 'basic',
        'epgUrl' => (string)($p['epgUrl'] ?? ''),
        'catchupTemplate' => (string)($p['catchupTemplate'] ?? ''),
        'aliases' => isset($edit['aliases']) && is_array($edit['aliases']) ? implode(', ', $edit['aliases']) : '',
        'status' => (string)($edit['status'] ?? 'active'),
        'note' => (string)($edit['note'] ?? ''),
    );
    if (!$form['playlists']) $form['playlists'][] = array('name' => '', 'url' => '');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_device' && $err !== '') {
    $rows = posted_playlist_rows();
    if (!$rows) $rows = array(array('name' => '', 'url' => ''));
    $form = array(
        'mac' => (string)($_POST['mac'] ?? ''),
        'name' => (string)($_POST['name'] ?? ''),
        'kind' => (($_POST['kind'] ?? 'xtream') === 'm3u') ? 'm3u' : 'xtream',
        'host' => (string)($_POST['host'] ?? ''),
        'user' => (string)($_POST['user'] ?? ''),
        'pass' => (string)($_POST['pass'] ?? ''),
        'playlists' => $rows,
        'vodKind' => in_array(($_POST['vodKind'] ?? ''), array('', 'm3u', 'media24'), true) ? (string)$_POST['vodKind'] : '',
        'vodUrl' => (string)($_POST['vodUrl'] ?? ''),
        'vodUser' => (string)($_POST['vodUser'] ?? ''),
        'vodPass' => (string)($_POST['vodPass'] ?? ''),
        'vodKey' => (string)($_POST['vodKey'] ?? ''),
        'vodAuth' => (string)($_POST['vodAuth'] ?? 'basic'),
        'epgUrl' => (string)($_POST['epgUrl'] ?? ''),
        'catchupTemplate' => (string)($_POST['catchupTemplate'] ?? ''),
        'aliases' => (string)($_POST['aliases'] ?? ''),
        'status' => !empty($_POST['active']) ? 'active' : 'disabled',
        'note' => (string)($_POST['note'] ?? ''),
    );
}

$selected = !empty($form['mac']) ? norm_mac($form['mac']) : '';
$editing = ($selected !== '' && device_get($selected) !== null);
$activeCount = 0;
$requestCount = 0;
foreach ($devices as $d) {
    if ((string)($d['status'] ?? 'active') === 'active') $activeCount++;
    if (empty($d['activated']) && !empty($d['activation_requested'])) $requestCount++;
}
$waitingCount = count($devices) - $activeCount;
$csrf = csrf_token();
$adminUser = (string)($_SESSION['admin_user'] ?? (admin_settings()['user'] ?? cfg()['admin_user']));

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = (string)($_SERVER['HTTP_HOST'] ?? 'iptv.androzon.de');
$dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
if ($dir === '/' || $dir === '.') $dir = '';
$baseUrl = $scheme . '://' . $host . $dir;
$apiUrl = $baseUrl . '/api.php?mac=' . rawurlencode($selected);
$tmdbSet = tmdb_key() !== '';
$updateInfo = update_info();
$settingsAll = settings_load();
$epgUrl = trim((string)($settingsAll['epg_url'] ?? ''));
$posterBase = trim((string)($settingsAll['poster_base'] ?? ''));
$providers = providers_load();
$telegramCfg = telegram_config();
$payCfg = payment_settings();
$payConfigured = paypal_payment_url() !== '';
?><!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(cfg()['app_name']) ?> — устройства</title>
<link rel="icon" type="image/png" href="icon.png">
<link rel="apple-touch-icon" href="icon.png">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { background: radial-gradient(circle at 50% 0%, #2e2e2e 0%, #1c1c1c 55%); min-height: 100vh;
    color: #eef1f4; font-family: "Segoe UI", "Noto Sans", Arial, sans-serif; font-size: 15px; }
a { color: #cbd3da; text-decoration: none; }
a:hover { text-decoration: underline; }
.top { position: sticky; top: 0; z-index: 40; display: flex; align-items: center; gap: 20px;
    padding: 16px 28px; background: rgba(28,28,28,.96); border-bottom: 1px solid #3b3e42; }
.brand { font-size: 26px; font-weight: 700;
    color: #e6e9ec;
    background: linear-gradient(180deg, #ffffff 0%, #d5dade 28%, #9299a1 54%, #eef1f3 72%, #a8afb7 100%);
    -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; }
.brand span { font-weight: 300; }
.top .tag { font-size: 12px; color: #9aa1a8; border: 1px solid #3b3e42; border-radius: 20px; padding: 4px 10px; }
.top .spacer { flex: 1; }
.top form { margin: 0; }
.linkbtn { background: none; border: 0; color: #9aa1a8; font-size: 14px; cursor: pointer; }
.linkbtn:hover { color: #eef1f4; }
.wrap { max-width: 1500px; margin: 0 auto; padding: 26px 28px 60px; }
.msg { margin: 0 0 18px; padding: 12px 16px; border-radius: 10px; font-size: 14px; }
.msg.err { background: rgba(224,69,69,.12); border: 1px solid #b84848; color: #ffb3b3; }
.msg.ok { background: rgba(63,191,106,.10); border: 1px solid #2f7d55; color: #b6f5cd; }
.stats { display: flex; gap: 14px; margin-bottom: 22px; flex-wrap: wrap; }
.stat { background: #232323; border: 1px solid #3b3e42; border-radius: 12px; padding: 14px 20px; min-width: 150px; }
.stat b { display: block; font-size: 26px; margin-top: 4px; }
.stat span { font-size: 12px; letter-spacing: 1px; text-transform: uppercase; color: #8a9097; }
.stat.req { border-color: #7d2f39; background: #2c2224; }
.stat.req b { color: #ff8a8a; }
.act-g { display: inline-block; font-size: 12.5px; font-weight: 600; color: #7fe0a4; white-space: nowrap; }
.act-r { display: inline-block; font-size: 12.5px; font-weight: 700; color: #ff8a8a; white-space: nowrap; }
.card { background: #232323; border: 1px solid #3b3e42; border-radius: 14px; overflow: visible; }
.card h2 { font-size: 17px; padding: 18px 20px; border-bottom: 1px solid #33363a; display: flex; align-items: center; gap: 12px; }
.card h2 .spacer { flex: 1; }
.card .body { padding: 20px; }
table { width: 100%; border-collapse: collapse; }
th { text-align: left; font-size: 11px; letter-spacing: 1px; text-transform: uppercase; color: #8a9097;
    padding: 10px 12px; border-bottom: 1px solid #33363a; font-weight: 500; }
td { padding: 14px 12px; border-bottom: 1px solid #2b2d30; vertical-align: middle; }
tbody tr:last-child td { border-bottom: 0; }
tr:hover td { background: #2a2a2a; }
.mac { font-family: Consolas, monospace; font-size: 14px; color: #e3e7ea; white-space: nowrap; }
.name { font-weight: 600; }
.small { font-size: 12px; color: #9aa1a8; margin-top: 3px; word-break: break-all; }
.badge { display: inline-block; font-size: 11px; letter-spacing: .6px; text-transform: uppercase; border-radius: 20px; padding: 4px 10px; }
.badge.on { background: rgba(63,191,106,.12); color: #7fe0a4; border: 1px solid #2f7d55; }
.badge.off { background: rgba(224,69,69,.12); color: #ff9a9a; border: 1px solid #7d2f39; }
.actions { display: flex; gap: 8px; justify-content: flex-end; flex-wrap: nowrap; }
.actions form { margin: 0; }
.actions .btn, .actions button { font-size: 13px; padding: 8px 13px; border-radius: 8px; border: 1px solid #4a4e53;
    background: #2a2a2a; color: #d6dce1; cursor: pointer; white-space: nowrap; }
.actions .btn:hover, .actions button:hover { border-color: #cbd3da; color: #fff; text-decoration: none; }
.actions button[disabled] { opacity: .35; cursor: default; border-color: #3b3e42; color: #8a9097; }
.actions .del:hover { border-color: #b84848; color: #ffb3b3; background: #3a2426; }
.actions .sw { display: flex; align-items: center; gap: 9px; padding: 7px 12px 7px 8px; }
.sw-dot { width: 34px; height: 18px; border-radius: 10px; background: #3b3e42; position: relative; flex: 0 0 34px; transition: background .15s; }
.sw-dot::after { content: ''; position: absolute; left: 2px; top: 2px; width: 14px; height: 14px; border-radius: 50%; background: #9aa1a8; transition: left .15s, background .15s; }
.sw.on .sw-dot { background: #2f7d55; }
.sw.on .sw-dot::after { left: 18px; background: #7fe0a4; }
.sw-txt { font-size: 12px; color: #9aa1a8; letter-spacing: .3px; }
.sw.on .sw-txt { color: #a9e8c2; }
.peek { position: relative; display: inline-block; }
.peek-label { font-size: 13px; color: #cbd3da; border-bottom: 1px dashed #5a6068; cursor: default; }
.peek-body { display: none; position: absolute; left: 0; top: 100%; margin-top: 8px; z-index: 50;
    min-width: 420px; max-width: 780px; background: #1c1c1c; border: 1px solid #4a4e53; border-radius: 10px;
    padding: 12px 14px; box-shadow: 0 16px 40px rgba(0,0,0,.65); }
.peek:hover .peek-body { display: block; }
.peek-row { padding: 5px 0; }
.peek-name { display: block; font-size: 11px; letter-spacing: .6px; text-transform: uppercase; color: #8a9097; }
.peek-url { display: block; font-family: Consolas, monospace; font-size: 12px; color: #e3e7ea; word-break: break-all; }
.empty { padding: 40px 20px; text-align: center; color: #8a9097; line-height: 24px; }
label { display: block; font-size: 12px; letter-spacing: 1px; text-transform: uppercase; color: #9aa1a8; margin: 16px 0 6px; }
label:first-child { margin-top: 0; }
input:not([type]), input[type=text], input[type=password], input[type=url], select, textarea {
    width: 100%; background: #191919; border: 2px solid #3b3e42; border-radius: 9px; color: #eef1f4;
    font-size: 15px; padding: 10px 12px; outline: none; font-family: inherit; }
input:focus, select:focus, textarea:focus { border-color: #cbd3da; }
textarea { resize: vertical; min-height: 64px; }
.row2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.btn-main { width: 100%; height: 48px; margin-top: 22px; border: 0; border-radius: 10px;
    background: linear-gradient(180deg, #f0f3f5 0%, #cdd4da 52%, #aeb7bf 100%);
    color: #1c1c1c; font-size: 16px; font-weight: 600; cursor: pointer; }
.btn-main:hover { background: linear-gradient(180deg, #ffffff 0%, #dde3e8 52%, #bcc5cc 100%); }
.btn-secondary { height: 40px; margin-top: 12px; border: 1px solid #4a4e53; border-radius: 9px; background: #2a2a2a;
    color: #d6dce1; font-size: 14px; padding: 0 16px; cursor: pointer; }
.check { display: flex; align-items: center; gap: 10px; margin-top: 18px; font-size: 15px; color: #d6dce1; }
.check input { width: 18px; height: 18px; }
.hintline { font-size: 12px; color: #8a9097; margin-top: 6px; line-height: 18px; }
.settings { margin-top: 22px; }
.settings .body { max-width: 640px; }
.settings h2 { cursor: pointer; }
details > summary { list-style: none; cursor: pointer; }
details > summary::-webkit-details-marker { display: none; }
</style>
</head>
<body>
<header class="top">
    <div class="brand">Androzon<span>TV</span></div>
    <div class="tag">портал устройств</div>
    <div class="spacer"></div>
    <a href="admin.php">Устройства</a>
    <a href="#settings">Настройки</a>
    <a href="index.php">Сайт</a>
    <span class="tag"><?= e($adminUser) ?></span>
    <form method="post" action="admin.php">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="logout">
        <button class="linkbtn" type="submit">Выйти</button>
    </form>
</header>

<div class="wrap">
    <?php if ($flash !== ''): ?><div class="msg ok"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($err !== ''): ?><div class="msg err"><?= e($err) ?></div><?php endif; ?>

    <div class="stats">
        <div class="stat"><span>Всего устройств</span><b><?= count($devices) ?></b></div>
        <div class="stat"><span>Активных</span><b><?= $activeCount ?></b></div>
        <div class="stat"><span>На паузе</span><b><?= $waitingCount ?></b></div>
        <div class="stat req"><span>Заявки на активацию</span><b><?= $requestCount ?></b></div>
    </div>

        <section class="card">
            <h2>Устройства</h2>
            <?php if (!count($devices)): ?>
                <div class="empty">
                    Пока нет ни одного устройства.<br>
                    Выключите и включите телевизор с AndrozonTV — заявка появится здесь автоматически.
                </div>
            <?php else: ?>
            <table>
                <thead>
                    <tr><th>MAC / ID</th><th>Плейлист</th><th>Видеотека</th><th>Активация</th><th>Первая установка</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($devices as $mac => $d): ?>
                    <?php
                    $p = isset($d['profile']) && is_array($d['profile']) ? $d['profile'] : array();
                    $kind = (($p['kind'] ?? 'xtream') === 'm3u') ? 'M3U' : 'Xtream';
                    $pls = profile_playlists($p);
                    $on = (string)($d['status'] ?? 'active') === 'active';
                    $aliases = isset($d['aliases']) && is_array($d['aliases']) ? $d['aliases'] : array();
                    $host = trim((string)($p['host'] ?? ''));
                    $vodKind = (string)($p['vodKind'] ?? '');
                    $vodUrl = trim((string)($p['vodUrl'] ?? ''));
                    $clientName = trim((string)($d['name'] ?? ''));
                    $act = array_key_exists('activated', $d) ? (bool)$d['activated'] : true;
                    $actAt = (int)($d['activated_at'] ?? 0);
                    $reqAt = (int)($d['activation_requested'] ?? 0);
                    ?>
                    <tr>
                        <td class="mac"><?= e($mac) ?>
                            <?php if ($aliases): ?><div class="small">+ <?= e(implode(', ', $aliases)) ?></div><?php endif; ?>
                            <div class="small"><?= $clientName !== '' ? e($clientName) : '—' ?><?= (($d['source'] ?? '') === 'site') ? ' · заявка с сайта' : '' ?></div>
                            <?php if (!empty($d['billing_email'])): ?><div class="small">PayPal email (подсказка): <?= e($d['billing_email']) ?></div><?php endif; ?>
                        </td>
                        <td>
                            <?php if ($pls): ?>
                                <div class="peek">
                                    <span class="peek-label">Плейлистов: <?= count($pls) ?></span>
                                    <div class="peek-body">
                                        <?php foreach ($pls as $pi => $pl): ?>
                                            <div class="peek-row">
                                                <span class="peek-name"><?= e($pl['name'] !== '' ? $pl['name'] : ('Плейлист ' . ($pi + 1))) ?></span>
                                                <span class="peek-url"><?= e($pl['url']) ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php elseif ($kind === 'Xtream' && $host !== ''): ?>
                                <div class="peek">
                                    <span class="peek-label">Xtream</span>
                                    <div class="peek-body">
                                        <div class="peek-row">
                                            <span class="peek-name">Сервер</span>
                                            <span class="peek-url"><?= e($host) ?></span>
                                        </div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <span class="small">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($vodKind === 'media24'): ?>
                                <div class="peek">
                                    <span class="peek-label">Media24</span>
                                    <div class="peek-body">
                                        <div class="peek-row">
                                            <span class="peek-name">Адрес видеотеки</span>
                                            <span class="peek-url"><?= e($vodUrl !== '' ? $vodUrl : 'https://app.media24.cc/vportal') ?></span>
                                        </div>
                                    </div>
                                </div>
                            <?php elseif ($vodUrl !== ''): ?>
                                <div class="peek">
                                    <span class="peek-label">M3U</span>
                                    <div class="peek-body">
                                        <div class="peek-row">
                                            <span class="peek-name">Ссылка видеотеки</span>
                                            <span class="peek-url"><?= e($vodUrl) ?></span>
                                        </div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <span class="small">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($act): ?>
                                <span class="act-g"><?= $actAt ? 'Активирован ' . e(date('d.m.Y H:i', $actAt)) : 'Активирован' ?></span>
                            <?php elseif ($reqAt): ?>
                                <span class="act-r">Заявка <?= e(date('d.m.Y H:i', $reqAt)) ?></span>
                            <?php else: ?>
                                <span class="small">Пробный период</span>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= !empty($d['first_seen']) ? e(date('d.m.Y H:i', (int)$d['first_seen'])) : '—' ?></td>
                        <td>
                            <div class="actions">
                                <form method="post" action="admin.php">
                                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="set_activated">
                                    <input type="hidden" name="mac" value="<?= e($mac) ?>">
                                    <input type="hidden" name="activated" value="<?= $act ? '0' : '1' ?>">
                                    <button type="submit" class="sw<?= $act ? ' on' : '' ?>">
                                        <span class="sw-dot"></span><span class="sw-txt">Активировано</span>
                                    </button>
                                </form>
                                <form method="post" action="admin.php">
                                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="set_device_status">
                                    <input type="hidden" name="mac" value="<?= e($mac) ?>">
                                    <input type="hidden" name="status" value="<?= $on ? 'disabled' : 'active' ?>">
                                    <button type="submit"><?= $on ? 'Пауза' : 'Включить' ?></button>
                                </form>
                                <form method="post" action="admin.php" onsubmit="return confirm('Удалить устройство <?= e($mac) ?>? Телевизор покажет «обратитесь к провайдеру».');">
                                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="delete_device">
                                    <input type="hidden" name="mac" value="<?= e($mac) ?>">
                                    <button class="del" type="submit">Удалить</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="hintline" style="padding:14px 20px 18px;">
                «Пауза» не обрывает показ: поверх видео телевизор показывает полупрозрачное предупреждение
                с QR-кодами поддержки. Снятие паузы убирает заставку в течение 10 секунд без перезапуска.
                «Удалить» убирает устройство полностью — телевизор остановится и покажет то же предупреждение.
                Переключатель «Активировано» включает на телевизоре зелёное «ОК»; выключенный — пробный режим с датой окончания.
                Заявка с сайта показывается красной датой; после включения «Активировано» дата меняется на зелёную — время активации.
            </div>
            <?php endif; ?>
        </section>

    <section class="card settings" id="payment">
        <h2>Оплата PayPal</h2>
        <div class="body">
            <p class="hintline">Автоматический вариант для личного PayPal (IPN): клиент вводит MAC/ID (email PayPal — необязательная подсказка), нажимает кнопку PayPal с минимальной суммой (больше — можно, это поддержка проекта), платит и возвращается на страницу активации. После оплаты PayPal сам присылает подтверждение в <code>paypal_ipn.php</code>; сайт проверяет его у PayPal, сумму не ниже минимальной и привязывает платёж к MAC по коду заявки. Устройство активируется автоматически, а в Telegram приходит сообщение «Зачислено: сумма, от кого, MAC». Платёж ниже минимума устройство не активирует (придёт предупреждение). Никакой кнопки «Я оплатил» у клиента нет. Rechnung не отправляется. Если поле Email PayPal пустое, используется запасная ссылка PayPal.Me — без IPN и автоматической активации.</p>
            <div style="margin-top:14px;">
                <span class="<?= $payConfigured ? 'act-g' : 'act-r' ?>"><?= $payConfigured ? 'Платёжная ссылка настроена' : 'Платёжная ссылка не настроена' ?></span>
                <span class="hintline"> Сейчас: <?= e(number_format((float)($payCfg['paypal_amount'] ?? 5), 2, ',', '.')) ?> <?= e(payment_currency((string)($payCfg['paypal_currency'] ?? 'EUR'))) ?></span>
            </div>
            <form method="post" action="admin.php">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_settings">
                <input type="hidden" name="payment_form" value="1">
                <label for="paypal_mode">Способ оплаты на сайте</label>
                <select id="paypal_mode" name="paypal_mode">
                    <option value="ipn"<?= ((string)($payCfg['paypal_mode'] ?? '')) !== 'me' ? ' selected' : '' ?>>IPN-кнопка по email — автоматическая активация (рекомендуется)</option>
                    <option value="me"<?= ((string)($payCfg['paypal_mode'] ?? '')) === 'me' ? ' selected' : '' ?>>Ссылка PayPal.Me — без IPN и автоматической активации</option>
                </select>
                <div class="hintline">Для IPN-кнопки обязательно включите IPN в профиле PayPal аккаунта получателя: Settings → Account settings → Website payments → Instant payment notifications → On, URL: <code>https://iptv.androzon.de/paypal_ipn.php</code> (без этого PayPal подтверждения не шлёт вообще).</div>
                <label for="paypal_me">PayPal.Me имя (paypal.me/ИМЯ)</label>
                <input id="paypal_me" name="paypal_me" type="text" value="<?= e($payCfg['paypal_me'] ?? '') ?>" placeholder="SerVik777">
                <div class="hintline">Запасная ссылка, если поле Email PayPal пустое. Сайт сам добавит минимальную сумму и валюту: <code>paypal.me/ИМЯ/5.00EUR</code> — клиент может заплатить и больше. У этой ссылки нет IPN и возврата браузера.</div>
                <label for="paypal_email">Email PayPal (основной вариант, для IPN-кнопки)</label>
                <input id="paypal_email" name="paypal_email" type="email" value="<?= e($payCfg['paypal_email'] ?? '') ?>" placeholder="you@example.com">
                <div class="hintline">Он же должен быть получателем платежа: IPN сверяет receiver_email с этим адресом. Кнопка ведёт в PayPal, после оплаты браузер возвращается на страницу активации, а подтверждение платежа приходит в paypal_ipn.php (нужен доступный снаружи HTTPS URL портала).</div>
                <div class="row2">
                    <div>
                        <label for="paypal_amount">Минимальная сумма</label>
                        <input id="paypal_amount" name="paypal_amount" type="text" inputmode="decimal" value="<?= e($payCfg['paypal_amount'] ?? '5.00') ?>">
                        <div class="hintline">Платёж меньше этой суммы активацию не даёт. Минимум сравнивается с суммой, которую отправил клиент; комиссию PayPal удержат из ваших денег (в Telegram-уведомлении будет видна сумма чистыми).</div>
                    </div>
                    <div>
                        <label for="paypal_currency">Валюта</label>
                        <select id="paypal_currency" name="paypal_currency">
                            <option value="EUR"<?= payment_currency((string)($payCfg['paypal_currency'] ?? 'EUR')) === 'EUR' ? ' selected' : '' ?>>EUR — евро</option>
                            <option value="USD"<?= payment_currency((string)($payCfg['paypal_currency'] ?? 'EUR')) === 'USD' ? ' selected' : '' ?>>USD — доллары</option>
                        </select>
                    </div>
                </div>
                <button class="btn-main" type="submit">Сохранить оплату</button>
            </form>
        </div>
    </section>

    <section class="card settings" id="telegram">
        <h2>Активация через Telegram</h2>
        <div class="body">
            <p class="hintline">Когда PayPal подтверждает поступление денег, бот присылает «Зачислено: сумма, от кого (email плательщика), MAC/ID» и результат проверки. При сумме не ниже минимальной устройство активируется автоматически; для случая «ниже минимума» в сообщении есть кнопки «Активировать»/«Отклонить» ручного разбора. Результат автоматически появляется у клиента на странице.</p>
            <p class="hintline" style="margin-top:10px;">Конфигурация: <code>data/telegram.php</code>. Токен в админке и GitHub не хранится.</p>
            <div style="margin-top:14px;">
                <span class="<?= !empty($telegramCfg['bot_token']) ? 'act-g' : 'act-r' ?>">Bot token: <?= !empty($telegramCfg['bot_token']) ? 'задан' : 'не задан' ?></span><br>
                <span class="<?= !empty($telegramCfg['chat_id']) ? 'act-g' : 'act-r' ?>">Chat ID: <?= !empty($telegramCfg['chat_id']) ? 'задан' : 'не задан' ?></span><br>
                <span class="<?= !empty($telegramCfg['webhook_secret']) ? 'act-g' : 'act-r' ?>">Webhook secret: <?= !empty($telegramCfg['webhook_secret']) ? 'задан' : 'не задан' ?></span>
            </div>
            <form method="post" action="admin.php">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="setup_telegram_webhook">
                <button class="btn-main" type="submit">Установить / обновить Telegram webhook</button>
            </form>
        </div>
    </section>

    <details class="card settings" id="settings" <?= $err !== '' && ($action === 'password' || $action === 'save_settings' || $action === 'save_update') ? 'open' : '' ?>>
        <summary><h2>Настройки</h2></summary>
        <div class="body">
            <form method="post" action="admin.php">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_settings">
                <input type="hidden" name="epg_form" value="1">
                <label for="epg_url">Ссылка на EPG (XMLTV)</label>
                <input id="epg_url" name="epg_url" value="<?= e($epgUrl) ?>" placeholder="https://provider.example/epg.xml.gz">
                <div class="hintline">Общий адрес для всех собственных плейлистов и остальных источников. Sharavoz использует отдельный EPG из своей настройки ниже. Приложение адрес не видит: программа приходит через <code>epg.php</code> и копится в <code>data/epg.db</code>.</div>
                <button class="btn-main" type="submit">Сохранить EPG</button>
            </form>

            <form method="post" action="admin.php" style="margin-top:30px;">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_settings">
                <input type="hidden" name="poster_form" value="1">
                <label for="poster_base">База ссылок на постеры</label>
                <input id="poster_base" name="poster_base" value="<?= e($posterBase) ?>" placeholder="https://app.media24.cc">
                <div class="hintline">Если постеры фильмов и сериалов не показываются: адрес сайта, от которого считаются относительные пути картинок. Пусто — берётся адрес видеотеки. Применяется ко всем устройствам.</div>
                <button class="btn-main" type="submit">Сохранить базу постеров</button>
            </form>

            <form method="post" action="admin.php" style="margin-top:30px;">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_settings">
                <input type="hidden" name="providers_form" value="1">
                <h3 style="font-size:16px;margin-bottom:6px;">Провайдеры на странице клиента</h3>
                <div class="hintline">Клиент выбирает провайдера и вводит свой ключ. В шаблонах <code>{key}</code> заменяется URL-кодированным ключом, <code>{mac}</code> — MAC без двоеточий. Если у видеотеки отдельный ключ, пишите <code>{vodkey}</code>. Для провайдеров, выдающих целые ссылки (Edem/iLookTV), используются <code>{keyraw}</code> и <code>{vodkeyraw}</code> без кодирования. Пустой ТВ-шаблон — провайдер не предлагается к подключению. EPG Sharavoz всегда берётся отсюда отдельно и не смешивается с общим EPG.</div>
                <?php foreach ($providers as $pid => $prow): ?>
                    <div style="margin-top:22px;padding-top:16px;border-top:1px solid #33363a;">
                        <input type="hidden" name="prov_id[]" value="<?= e($pid) ?>">
                        <label>Название</label>
                        <input name="prov_name[]" value="<?= e($prow['name']) ?>" maxlength="60">
                        <label>Шаблон ТВ-плейлиста</label>
                        <input name="prov_live[]" value="<?= e($prow['live']) ?>" maxlength="1000" placeholder="https://provider.example/playlist/{key}.m3u">
                        <label>Шаблон видеотеки</label>
                        <input name="prov_vod[]" value="<?= e($prow['vod']) ?>" maxlength="1000" placeholder="https://provider.example/vod/{key}.m3u">
                        <label>Шаблон EPG (XMLTV)</label>
                        <input name="prov_epg[]" value="<?= e($prow['epg']) ?>" maxlength="1000" placeholder="https://provider.example/epg/{key}.xml.gz">
                    </div>
                <?php endforeach; ?>
                <button class="btn-main" type="submit">Сохранить провайдеров</button>
            </form>

            <form method="post" action="admin.php" style="margin-top:30px;">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_settings">
                <label for="tmdb_key">Ключ TMDB API</label>
                <input id="tmdb_key" name="tmdb_key" type="password" placeholder="<?= $tmdbSet ? 'ключ задан — введите новый, чтобы заменить' : 'вставьте ключ из themoviedb.org' ?>">
                <div class="hintline">Ключ хранится на сервере в <code>data/settings.json</code> и в приложение не передаётся. TMDB используется для описаний, рейтингов и постеров фильмов и сериалов.</div>
                <?php if ($tmdbSet): ?>
                    <div class="check"><input id="tmdb_clear" type="checkbox" name="tmdb_clear" value="1"><label for="tmdb_clear" style="margin:0;text-transform:none;letter-spacing:0;font-size:15px;color:#c3cee0;">Удалить сохранённый ключ</label></div>
                <?php endif; ?>
                <button class="btn-main" type="submit">Сохранить ключ</button>
            </form>

            <form method="post" action="admin.php" style="margin-top:30px;">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_update">
                <label for="latest_version">Последняя версия приложения</label>
                <input id="latest_version" name="latest_version" value="<?= e($updateInfo['version']) ?>" placeholder="1.1.0">
                <label for="update_url">Ссылка на новый пакет (необязательно)</label>
                <input id="update_url" name="update_url" value="<?= e($updateInfo['url']) ?>" placeholder="https://iptv.androzon.de/files/AndrozonTV.wgt">
                <label for="update_notes">Что нового</label>
                <textarea id="update_notes" name="update_notes" placeholder="Кратко для провайдера и клиента"><?= e($updateInfo['notes']) ?></textarea>
                <div class="hintline">Телевизор раз в сутки спрашивает <code>update.php</code> и показывает подсказку, если версия на портале новее. Сам он обновиться не может — пакет ставится через Tizen Studio или заново через sdb.</div>
                <button class="btn-main" type="submit">Сохранить сведения об обновлении</button>
            </form>

            <form method="post" action="admin.php" style="margin-top:30px;">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="password">
                <label for="current">Текущий пароль</label>
                <input id="current" name="current" type="password" required>
                <label for="new">Новый пароль</label>
                <input id="new" name="new" type="password" minlength="8" required>
                <label for="repeat">Повторите новый пароль</label>
                <input id="repeat" name="repeat" type="password" minlength="8" required>
                <button class="btn-main" type="submit">Сменить пароль</button>
            </form>
        </div>
    </details>
</div>

<script>
(function () {
    var kind = document.getElementById('kind');
    function sync() {
        if (!kind) return;
        var xt = document.getElementById('g-xtream');
        var m3 = document.getElementById('g-m3u');
        if (xt) xt.style.display = kind.value === 'xtream' ? '' : 'none';
        if (m3) m3.style.display = kind.value === 'm3u' ? '' : 'none';
    }
    if (kind) {
        kind.addEventListener('change', sync);
        sync();
    }

    var vodKind = document.getElementById('vodKind');
    var vodUrl = document.getElementById('vodUrl');
    var vKey = document.getElementById('v-key');
    var vAuth = document.getElementById('v-auth');
    function vodMode() {
        if (!vodKind) return 'm3u';
        if (vodKind.value === 'media24') return 'media24';
        if (vodKind.value === 'm3u') return 'm3u';
        var u = vodUrl ? vodUrl.value : '';
        if (/^\s*portal::\s*\[key:/i.test(u) || /media24\.cc\/vportal/i.test(u)) return 'media24';
        return 'm3u';
    }
    function syncVod() {
        var mode = vodMode();
        if (vKey) vKey.style.display = mode === 'media24' ? '' : 'none';
        if (vAuth) vAuth.style.display = mode === 'media24' ? 'none' : '';
    }
    if (vodKind) {
        vodKind.addEventListener('change', syncVod);
        if (vodUrl) vodUrl.addEventListener('input', function () {
            if (vodKind.value === '' || vodKind.value === 'media24') syncVod();
        });
        syncVod();
    }

    var plList = document.getElementById('pl-list');
    var plTpl = document.getElementById('pl-tpl');
    function bindRow(row) {
        var del = row.querySelector('.pl-del');
        if (!del) return;
        del.addEventListener('click', function () {
            var rows = plList.querySelectorAll('.pl-row');
            if (rows.length <= 1) {
                var inputs = row.querySelectorAll('input');
                for (var i = 0; i < inputs.length; i++) inputs[i].value = '';
                if (inputs[0]) inputs[0].focus();
                return;
            }
            plList.removeChild(row);
        });
    }
    if (plList) {
        var initial = plList.querySelectorAll('.pl-row');
        for (var r = 0; r < initial.length; r++) bindRow(initial[r]);
        var addPl = document.getElementById('add-pl');
        if (addPl && plTpl && plTpl.content && plTpl.content.firstElementChild) {
            addPl.addEventListener('click', function () {
                var row = plTpl.content.firstElementChild.cloneNode(true);
                plList.appendChild(row);
                bindRow(row);
                var first = row.querySelector('input');
                if (first) first.focus();
            });
        }
    }

    var copy = document.getElementById('copy-api');
    if (copy) {
        copy.addEventListener('click', function () {
            var input = document.getElementById('api-url');
            if (!input) return;
            input.select();
            try { document.execCommand('copy'); copy.textContent = 'Скопировано'; } catch (e) {}
        });
    }
})();
</script>
</body>
</html>
