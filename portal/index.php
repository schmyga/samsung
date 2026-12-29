<?php
/*
 * Публичная страница портала: клиент без логина вводит MAC, выбирает
 * провайдера (Sharavoz) с ключом либо добавляет свои плейлисты ТВ и
 * плейлист с фильмами. Ниже — очистка всех списков по MAC и постоянная
 * активация одноразовым шестизначным кодом администратора.
 * Страница ничего не запоминает: ни сессии, ни cookie. Настройки и статус
 * попадают в devices.json, телевизор забирает их при ближайшем опросе.
 *
 * Формы защищены скрытым подписанным токеном, одноразовым номером,
 * вопросом «я не робот» и лимитом попыток на IP.
 */
require __DIR__ . '/lib.php';

date_default_timezone_set(cfg()['timezone'] ?: 'UTC');
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
}

$LANGS = array('en', 'de', 'ru');

$TXT = array(
    'en' => array(
        'title' => 'Activate your TV',
        'tab_playlist' => 'Playlist',
        'tab_clear' => 'Delete Playlist',
        'tab_activate' => 'MAC activation',
        'lead' => 'Enter the MAC from the TV screen — the TV picks up the settings within 20 seconds.',
        'mac' => 'MAC address',
        'mac_hint' => 'Shown under the logo on the TV screen.',
        'provider' => 'Provider',
        'provider_own' => 'No provider — own playlists',
        'provider_key' => 'Provider key',
        'provider_key_hint' => 'Issued by the provider after payment.',
        'provider_vod_key' => 'Video library key',
        'provider_vod_key_hint' => 'Separate key for the film library, if the provider issues one.',
        'edem_tv' => 'Direct TV playlist link',
        'edem_tv_hint' => 'Copy the complete direct M3U8 link from Playlist — not the stream access key.',
        'edem_vod' => 'Mediatheque portal string',
        'edem_vod_hint' => 'Copy the complete portal::[key:…]http://…/api/v1/ value from Mediatheque.',
        'playlists' => 'TV playlists (up to 5)',
        'vod_playlist' => 'Movie playlist (m3u)',
        'vod_playlist_hint' => 'Optional: it will show up in the Movies section on the TV. Series are available only from the provider.',
        'add' => 'Add playlist',
        'remove' => 'Remove',
        'human' => 'I am not a robot',
        'captcha_q' => 'How much is {a} + {b}?',
        'captcha_ph' => 'Answer',
        'submit' => 'Send',
        'ok' => 'Thank you! Your request has been saved. The TV receives the settings within 20 seconds.',
        'lang' => 'Language',
        'err_human' => 'Confirm that you are not a robot.',
        'err_captcha' => 'The anti-bot check failed. Refresh the page and answer the question.',
        'err_flood' => 'Too many attempts. Please wait a few minutes and try again.',
        'err_mac' => 'Enter the MAC address from the TV screen.',
        'err_max' => 'You can add no more than 5 playlists.',
        'err_list' => 'Add at least one TV or movie playlist link, or choose a provider.',
        'err_url' => 'Playlist links must start with http:// or https://.',
        'err_provider' => 'This device is already configured by the provider. Please contact support.',
        'err_provider_key' => 'Enter the provider key.',
        'err_provider_vod_key' => 'Enter the video library key.',
        'err_provider_setup' => 'This provider is not configured on the portal yet. Please contact support.',
        'err_inactive' => 'This MAC is not active: the trial period has expired or the device is paused. Request activation below or contact support.',
        'err_save' => 'The request could not be saved. Please try again later.',
        'clear_title' => 'Delete all playlists',
        'clear_hint' => 'Every playlist is removed; license and activation stay. The TV clears within 20 seconds.',
        'clear_btn' => 'Delete all playlists',
        'clear_confirm' => 'Delete all playlists for this MAC?',
        'clear_ok' => 'All playlists have been deleted. The license is preserved. The TV clears within 20 seconds.',
        'clear_notfound' => 'MAC not found. Check the address.',
        'act_title' => 'Activation / Support the project',
        'act_hint' => 'Enter the MAC/ID from the TV screen. The first 7 days are free; then the TV stays locked until activation. Recommended support: {amount} via PayPal — more is welcome and goes into the project. You can also pay during the trial period. No invoice is sent — you will see the payment in your PayPal account.',
        'act_btn' => 'Continue to PayPal',
        'act_email' => 'PayPal e-mail (optional)',
        'act_email_hint' => 'Optional — only helps us match your PayPal payment to this MAC. No invoice is sent.',
        'err_pay_setup' => 'Payment is not configured yet. Please contact support: xseryjx2020@outlook.de',
        'pay_button' => 'Pay with PayPal',
        'pay_min_hint' => 'Recommended minimum: {amount} — you can also give more. Thank you for supporting the project!',
        'pay_hint' => 'After paying, PayPal returns you to this page automatically. As soon as PayPal confirms the payment, this TV is activated — usually within a minute.',
        'pay_claim_wait' => 'Payment received — confirming it with PayPal. Activation follows automatically, usually within a minute.',
        'act_ok' => 'Your request has been accepted and will be processed shortly. Questions: xseryjx2020@outlook.de',
        'act_wait' => 'Waiting for the administrator’s decision…',
        'act_claimed' => 'Payment received — confirming with PayPal…',
        'act_approved' => 'Done! This TV is activated permanently.',
        'act_rejected' => 'The activation request was rejected.',
        'act_already' => 'This device is already activated.',
        'act_notfound' => 'MAC not found. Add playlists first or check the address.',
        'act_code_invalid' => 'The activation code is invalid.',
        'act_code_expired' => 'The activation code has expired. Ask the administrator for a new code.',
        'act_code_used' => 'This activation code has already been used.',
        'placeholder_mac' => '00:1A:2B:3C:4D:5E',
        'placeholder_key' => 'XXXX-XXXX-XXXX',
        'placeholder_pl' => 'https://provider.example/playlist.m3u?token=...',
    ),
    'de' => array(
        'title' => 'Fernseher aktivieren',
        'tab_playlist' => 'Playlist',
        'tab_clear' => 'Playlist löschen',
        'tab_activate' => 'MAC-Aktivierung',
        'lead' => 'Geben Sie die MAC vom Fernseher ein — er übernimmt die Einstellungen in 20 Sekunden.',
        'mac' => 'MAC-Adresse',
        'mac_hint' => 'Steht unter dem Logo auf dem Fernsehbildschirm.',
        'provider' => 'Anbieter',
        'provider_own' => 'Ohne Anbieter — eigene Playlists',
        'provider_key' => 'Anbieter-Schlüssel',
        'provider_key_hint' => 'Wird vom Anbieter nach der Zahlung ausgegeben.',
        'provider_vod_key' => 'Videothek-Schlüssel',
        'provider_vod_key_hint' => 'Eigener Schlüssel für die Videothek, falls der Anbieter einen ausgibt.',
        'edem_tv' => 'Direkter TV-Playlist-Link',
        'edem_tv_hint' => 'Den vollständigen direkten M3U8-Link aus Playlist kopieren — nicht den Zugangsschlüssel.',
        'edem_vod' => 'Mediathek-Portalzeile',
        'edem_vod_hint' => 'Den vollständigen Wert portal::[key:…]http://…/api/v1/ aus Mediathek kopieren.',
        'playlists' => 'TV-Playlists (bis zu 5)',
        'vod_playlist' => 'Film-Playlist (m3u)',
        'vod_playlist_hint' => 'Optional: erscheint auf dem Fernseher im Bereich Filme. Serien gibt es nur vom Anbieter.',
        'add' => 'Playlist hinzufügen',
        'remove' => 'Entfernen',
        'human' => 'Ich bin kein Roboter',
        'captcha_q' => 'Wie viel ist {a} + {b}?',
        'captcha_ph' => 'Antwort',
        'submit' => 'Senden',
        'ok' => 'Vielen Dank! Ihre Anfrage wurde gespeichert. Der Fernseher erhält die Einstellungen innerhalb von 20 Sekunden.',
        'lang' => 'Sprache',
        'err_human' => 'Bitte bestätigen Sie, dass Sie kein Roboter sind.',
        'err_captcha' => 'Die Roboter-Prüfung ist fehlgeschlagen. Seite neu laden und die Frage beantworten.',
        'err_flood' => 'Zu viele Versuche. Bitte warten Sie einige Minuten.',
        'err_mac' => 'Bitte geben Sie die MAC-Adresse vom Fernsehbildschirm ein.',
        'err_max' => 'Es sind höchstens 5 Playlists möglich.',
        'err_list' => 'Geben Sie mindestens einen TV- oder Film-Playlist-Link ein oder wählen Sie einen Anbieter.',
        'err_url' => 'Playlist-Links müssen mit http:// oder https:// beginnen.',
        'err_provider' => 'Dieses Gerät ist bereits über den Anbieter eingerichtet. Bitte wenden Sie sich an den Support.',
        'err_provider_key' => 'Bitte geben Sie den Anbieter-Schlüssel ein.',
        'err_provider_vod_key' => 'Bitte geben Sie den Videothek-Schlüssel ein.',
        'err_provider_setup' => 'Dieser Anbieter ist auf dem Portal noch nicht eingerichtet. Bitte wenden Sie sich an den Support.',
        'err_inactive' => 'Diese MAC ist nicht aktiv: Die Testphase ist abgelaufen oder das Gerät ist pausiert. Fordern Sie unten die Aktivierung an oder wenden Sie sich an den Support.',
        'err_save' => 'Die Anfrage konnte nicht gespeichert werden. Bitte versuchen Sie es später erneut.',
        'clear_title' => 'Alle Playlists löschen',
        'clear_hint' => 'Alle Playlists werden entfernt; Lizenz und Aktivierung bleiben. Der Fernseher wird in 20 Sekunden geleert.',
        'clear_btn' => 'Alle Playlists löschen',
        'clear_confirm' => 'Alle Playlists für diese MAC löschen?',
        'clear_ok' => 'Alle Playlists wurden gelöscht. Die Lizenz bleibt erhalten. Der Fernseher wird innerhalb von 20 Sekunden geleert.',
        'clear_notfound' => 'MAC nicht gefunden. Prüfen Sie die Adresse.',
        'act_title' => 'Aktivierung / Projekt unterstützen',
        'act_hint' => 'Geben Sie die MAC/ID vom Fernsehbildschirm ein. Die ersten 7 Tage sind kostenlos; danach bleibt der Fernseher bis zur Aktivierung gesperrt. Empfohlene Unterstützung: {amount} per PayPal — mehr ist willkommen und fließt in das Projekt. Auch während der Testphase möglich. Es wird keine Rechnung gesendet — die Zahlung sehen Sie in Ihrem PayPal-Konto.',
        'act_btn' => 'Weiter zu PayPal',
        'act_email' => 'PayPal-E-Mail (optional)',
        'act_email_hint' => 'Optional — hilft nur, Ihre PayPal-Zahlung dieser MAC zuzuordnen. Es wird keine Rechnung gesendet.',
        'err_pay_setup' => 'Die Zahlung ist noch nicht eingerichtet. Bitte wenden Sie sich an den Support: xseryjx2020@outlook.de',
        'pay_button' => 'Per PayPal zahlen',
        'pay_min_hint' => 'Empfohlenes Minimum: {amount} — mehr ist ebenfalls willkommen. Vielen Dank für Ihre Unterstützung!',
        'pay_hint' => 'Nach der Zahlung kehren Sie automatisch zu dieser Seite zurück. Sobald PayPal die Zahlung bestätigt, wird dieser Fernseher aktiviert — meist innerhalb einer Minute.',
        'pay_claim_wait' => 'Zahlung erhalten — wir bestätigen sie bei PayPal. Die Aktivierung erfolgt automatisch, meist innerhalb einer Minute.',
        'act_ok' => 'Ihre Anfrage wurde angenommen und wird in Kürze bearbeitet. Fragen: xseryjx2020@outlook.de',
        'act_wait' => 'Warten auf die Entscheidung des Administrators…',
        'act_claimed' => 'Zahlung erhalten — Bestätigung bei PayPal läuft…',
        'act_approved' => 'Fertig! Dieser Fernseher ist dauerhaft aktiviert.',
        'act_rejected' => 'Die Aktivierungsanfrage wurde abgelehnt.',
        'act_already' => 'Dieses Gerät ist bereits aktiviert.',
        'act_notfound' => 'MAC nicht gefunden. Tragen Sie zuerst Playlists ein oder prüfen Sie die Adresse.',
        'act_code_invalid' => 'Der Aktivierungscode ist ungültig.',
        'act_code_expired' => 'Der Aktivierungscode ist abgelaufen. Fordern Sie einen neuen Code an.',
        'act_code_used' => 'Dieser Aktivierungscode wurde bereits verwendet.',
        'placeholder_mac' => '00:1A:2B:3C:4D:5E',
        'placeholder_key' => 'XXXX-XXXX-XXXX',
        'placeholder_pl' => 'https://anbieter.example/playlist.m3u?token=...',
    ),
    'ru' => array(
        'title' => 'Активация телевизора',
        'tab_playlist' => 'Playlist',
        'tab_clear' => 'Удалить Playlist',
        'tab_activate' => 'Активация MAC',
        'lead' => 'Введите MAC с экрана телевизора — настройки придут на ТВ в течение 20 секунд.',
        'mac' => 'MAC-адрес',
        'mac_hint' => 'Показан под логотипом на экране ТВ.',
        'provider' => 'Провайдер',
        'provider_own' => 'Без провайдера — свои плейлисты',
        'provider_key' => 'Ключ провайдера',
        'provider_key_hint' => 'Ключ выдаёт провайдер после оплаты.',
        'provider_vod_key' => 'Ключ видеотеки',
        'provider_vod_key_hint' => 'Отдельный ключ для фильмов и сериалов, если провайдер его выдаёт.',
        'edem_tv' => 'Прямая ссылка на ТВ-плейлист',
        'edem_tv_hint' => 'Скопируйте целиком прямую ссылку M3U8 из раздела «Плейлист», а не ключ доступа к потокам.',
        'edem_vod' => 'Строка портала медиатеки',
        'edem_vod_hint' => 'Скопируйте целиком строку portal::[key:…]http://…/api/v1/ из раздела «Медиатека».',
        'playlists' => 'Плейлисты ТВ (до 5)',
        'vod_playlist' => 'Плейлист с фильмами (m3u)',
        'vod_playlist_hint' => 'Необязательно: появится на ТВ в разделе «Фильмы». Сериалы доступны только у провайдера.',
        'add' => 'Добавить плейлист',
        'remove' => 'Удалить',
        'human' => 'Я не робот',
        'captcha_q' => 'Сколько будет {a} + {b}?',
        'captcha_ph' => 'Ответ',
        'submit' => 'Отправить',
        'ok' => 'Спасибо! Заявка сохранена. Телевизор получит настройки в течение 20 секунд.',
        'lang' => 'Язык',
        'err_human' => 'Подтвердите, что вы не робот.',
        'err_captcha' => 'Проверка «я не робот» не пройдена. Обновите страницу и ответьте на вопрос.',
        'err_flood' => 'Слишком много попыток. Подождите несколько минут и попробуйте снова.',
        'err_mac' => 'Укажите MAC-адрес с экрана телевизора.',
        'err_max' => 'Можно добавить не больше 5 плейлистов.',
        'err_list' => 'Добавьте хотя бы одну ссылку на плейлист ТВ или фильмов либо выберите провайдера.',
        'err_url' => 'Ссылки на плейлисты должны начинаться с http:// или https://.',
        'err_provider' => 'Это устройство уже настроено провайдером. Обратитесь в поддержку.',
        'err_provider_key' => 'Введите ключ провайдера.',
        'err_provider_vod_key' => 'Введите ключ видеотеки.',
        'err_provider_setup' => 'Провайдер пока не настроен на портале. Обратитесь в поддержку.',
        'err_inactive' => 'MAC не активен: пробный период истёк или устройство на паузе. Оформите активацию ниже или обратитесь в поддержку.',
        'err_save' => 'Не удалось сохранить заявку. Попробуйте позже.',
        'clear_title' => 'Удалить все плейлисты',
        'clear_hint' => 'Удаляются все плейлисты; лицензия и активация остаются. ТВ очистится за 20 секунд.',
        'clear_btn' => 'Удалить все плейлисты',
        'clear_confirm' => 'Удалить все плейлисты у этого MAC?',
        'clear_ok' => 'Все плейлисты удалены. Лицензия сохранена. Телевизор очистится в течение 20 секунд.',
        'clear_notfound' => 'MAC не найден. Проверьте адрес.',
        'act_title' => 'Активация / Поддержка проекта',
        'act_hint' => 'Введите MAC/ID с экрана телевизора. Первые 7 дней — бесплатно; затем ТВ заблокирован до активации. Рекомендуемая поддержка: {amount} через PayPal — можно и больше, деньги идут на развитие проекта. Оплатить можно и в течение пробного периода. Счёт не отправляется — платёж вы увидите в своём PayPal.',
        'act_btn' => 'Продолжить к PayPal',
        'act_email' => 'Email PayPal (необязательно)',
        'act_email_hint' => 'Необязательно — только поможет сопоставить ваш платёж в PayPal с этим MAC. Счёт не отправляется.',
        'err_pay_setup' => 'Оплата ещё не настроена. Напишите в поддержку: xseryjx2020@outlook.de',
        'pay_button' => 'Оплатить через PayPal',
        'pay_min_hint' => 'Рекомендуемый минимум: {amount} — можно заплатить и больше. Спасибо за поддержку проекта!',
        'pay_hint' => 'После оплаты PayPal автоматически вернёт вас на эту страницу. Как только PayPal подтвердит платёж, телевизор активируется — обычно в течение минуты.',
        'pay_claim_wait' => 'Платёж получен — подтверждаем его в PayPal. Активация произойдёт автоматически, обычно в течение минуты.',
        'act_ok' => 'Ваша заявка принята и будет обработана в ближайшее время. Если есть вопросы: xseryjx2020@outlook.de',
        'act_wait' => 'Ожидаем решение администратора…',
        'act_claimed' => 'Платёж получен — подтверждаем в PayPal…',
        'act_approved' => 'Готово! Этот телевизор активирован навсегда.',
        'act_rejected' => 'Запрос на активацию отклонён.',
        'act_already' => 'Это устройство уже активировано.',
        'act_notfound' => 'MAC не найден. Сначала добавьте плейлисты или проверьте адрес.',
        'act_code_invalid' => 'Неверный код активации.',
        'act_code_expired' => 'Срок действия кода истёк. Получите новый код у администратора.',
        'act_code_used' => 'Этот код активации уже использован.',
        'placeholder_mac' => '00:1A:2B:3C:4D:5E',
        'placeholder_key' => 'XXXX-XXXX-XXXX',
        'placeholder_pl' => 'https://provider.example/playlist.m3u?token=...',
    ),
);

$lang = (string)($_GET['lang'] ?? $_POST['lang'] ?? 'en');
if (!in_array($lang, $LANGS, true)) $lang = 'en';
$T = $TXT[$lang];

$providers = providers_load();

$errSave = '';
$doneSave = false;
$errClear = '';
$clearOk = false;
$errAct = '';
$actOk = false;
$actAlready = false;
$macIn = '';
$providerIn = '';
$providerKey = '';
$providerVodKey = '';
$vodIn = '';
$listIn = array('');
$clearMac = '';
$actMac = '';
$actEmail = '';
$activationRequest = null;
$payCfg = payment_settings();
$payAmount = (float)($payCfg['paypal_amount'] ?? 5);
if ($payAmount <= 0) $payAmount = 5.0;
$payCurrency = payment_currency((string)($payCfg['paypal_currency'] ?? 'EUR'));
/* Тексты вкладки активации содержат {amount} — подставляем настроенный
   минимум в локальном формате (EN: 5.00 EUR, DE/RU: 5,00 EUR). */
$payAmountText = number_format($payAmount, 2, $lang === 'en' ? '.' : ',', $lang === 'en' ? ',' : '.')
    . ' ' . $payCurrency;
foreach (array('act_hint', 'pay_min_hint') as $k) {
    if (isset($T[$k])) $T[$k] = str_replace('{amount}', $payAmountText, $T[$k]);
}

$isUrl = function ($u) {
    return (bool)preg_match('~^https?://[^\s]+$~i', $u);
};

/* Возврат браузера из PayPal (return URL платёжной кнопки):
   req+sig уже лежат в URL — показываем заявку и её живой статус
   (обновление по polling'у activation.php) вместо пустой формы. */
$fromPaypalReturn = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !empty($_GET['req'])) {
    $getId = preg_replace('/[^a-f0-9]/', '', strtolower((string)$_GET['req']));
    $getSig = (string)($_GET['sig'] ?? '');
    if (preg_match('/^[a-f0-9]{16}$/', $getId) && hash_equals(activation_request_public_sig($getId), $getSig)) {
        $getRow = activation_request_get($getId);
        if (is_array($getRow) && (string)($getRow['kind'] ?? '') === 'payment') {
            $activationRequest = $getRow;
            $fromPaypalReturn = true;
            $actMac = (string)$getRow['mac'];
            $actEmail = (string)($getRow['email'] ?? '');
        }
    }
}

$activeTab = $fromPaypalReturn ? 'activate' : 'save';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['act'] ?? 'save');
    if (!in_array($action, array('save', 'clear', 'activate'), true)) $action = 'save';
    $activeTab = $action;

    /* Введённое забираем до всех проверок: если клиент ошибся в капче
       или не поставил галочку, форма не должна стирать уже написанное. */
    if ($action === 'save') {
        $macIn = clean_str($_POST['mac'] ?? '', 60);
        $providerIn = preg_replace('/[^a-z0-9_-]/i', '', (string)($_POST['provider'] ?? ''));
        $providerKey = clean_str($_POST['provider_key'] ?? '', 300);
        $providerVodKey = clean_str($_POST['provider_vod_key'] ?? '', 300);
        $vodIn = clean_str($_POST['vod_playlist'] ?? '', 2000);
        $rawIn = isset($_POST['playlist']) && is_array($_POST['playlist']) ? $_POST['playlist'] : array();
        $listIn = array();
        foreach ($rawIn as $item) {
            $listIn[] = clean_str($item, 2000);
        }
        $listIn = array_slice($listIn, 0, 5);
        if (!count($listIn)) $listIn[] = '';
        while (count($listIn) > 1 && end($listIn) === '') array_pop($listIn);
    }
    if ($action === 'activate') {
        $actMac = clean_str($_POST['act_mac'] ?? '', 60);
        $actEmail = clean_str($_POST['act_email'] ?? '', 120);
    }

    $honey = !empty($_POST['az_ref']);
    $human = !empty($_POST['human']);
    $capTok = (string)($_POST['ct'] ?? '');
    $capAns = (string)($_POST['hans'] ?? '');
    $rateOk = rate_hit($action);

    $failed = '';
    if (!$honey) {
        if (!$rateOk) $failed = 'flood';
        elseif (!$human) $failed = 'human';
        elseif (!captcha_check($capTok, $capAns)) $failed = 'captcha';
    }
    if ($failed !== '') {
        $msg = $failed === 'flood' ? $T['err_flood']
            : ($failed === 'human' ? $T['err_human'] : $T['err_captcha']);
        if ($action === 'clear') $errClear = $msg;
        elseif ($action === 'activate') $errAct = $msg;
        else $errSave = $msg;
    } elseif ($action === 'clear') {
        $clearMac = clean_str($_POST['clear_mac'] ?? '', 60);
        if ($honey) {
            $clearOk = true;
        } else {
            $mac = norm_mac($clearMac);
            $dev = $mac !== '' ? device_find($mac) : null;
            if ($mac === '') {
                $errClear = $T['err_mac'];
            } elseif (!$dev) {
                $errClear = $T['clear_notfound'];
            } else {
                if (!isset($dev['profile']) || !is_array($dev['profile'])) $dev['profile'] = array();
                /* чистим все источники: плейлисты провайдера, свои списки и
                   логин Xtream. Лицензия и активация остаются. */
                $dev['profile']['kind'] = 'm3u';
                $dev['profile']['host'] = '';
                $dev['profile']['user'] = '';
                $dev['profile']['pass'] = '';
                $dev['profile']['playlists'] = array();
                $dev['profile']['liveUrl'] = '';
                $dev['profile']['vodKind'] = '';
                $dev['profile']['vodUrl'] = '';
                $dev['profile']['vodUser'] = '';
                $dev['profile']['vodPass'] = '';
                $dev['profile']['vodKey'] = '';
                $dev['profile']['epgUrl'] = '';
                $dev['profile']['catchupTemplate'] = '';
                if (device_put($dev)) {
                    $clearOk = true;
                    $clearMac = '';
                } else {
                    $errClear = $T['err_save'];
                }
            }
        }
    } elseif ($action === 'activate') {
        $actMac = clean_str($_POST['act_mac'] ?? '', 60);
        $actEmail = clean_str($_POST['act_email'] ?? '', 120);
        if ($honey) {
            $actOk = true;
        } else {
            $mac = norm_mac($actMac);
            $dev = $mac !== '' ? device_find($mac) : null;
            /* Email необязателен: это только подсказка, с какого адреса
               PayPal придёт платёж. Невалидное значение не блокирует
               оплату, а просто не сохраняется. */
            if ($actEmail !== '' && !filter_var($actEmail, FILTER_VALIDATE_EMAIL)) {
                $actEmail = '';
            }
            if ($mac === '') {
                $errAct = $T['err_mac'];
            } elseif ($dev && !empty($dev['activated'])) {
                /* Уже активировано: заявку и кнопку оплаты не показываем,
                   даже если оплата сейчас не настроена. */
                $actOk = true;
                $actAlready = true;
            } elseif (paypal_payment_url() === '') {
                $errAct = $T['err_pay_setup'];
            } else {
                /* Активация не зависит от наличия плейлистов: при первом
                   запросе создаём пустую карточку устройства. */
                if (!$dev) {
                    $dev = array('mac' => $mac, 'name' => '', 'status' => 'active',
                        'activated' => false, 'activated_at' => 0, 'activation_requested' => time(),
                        'billing_email' => $actEmail, /* необязательная подсказка PayPal-email */
                        'profile' => array('kind' => 'm3u', 'playlists' => array(), 'liveUrl' => ''),
                        'aliases' => array(), 'note' => '', 'first_seen' => time(), 'source' => 'activation');
                    if (!device_put($dev)) { $errAct = $T['err_save']; $dev = null; }
                }
                if ($dev && $errAct === '') {
                    if (!empty($dev['activated'])) {
                        $actOk = true;
                        $actAlready = true;
                    } else {
                        $dev['activation_requested'] = time();
                        if ($actEmail !== '') $dev['billing_email'] = $actEmail;
                        device_put($dev);
                        /* Только создаём платёжную заявку и показываем кнопку
                           PayPal. Никаких действий от клиента после оплаты
                           не нужно: PayPal сам пришлёт IPN в paypal_ipn.php,
                           который при сумме не ниже минимума активирует
                           устройство и уведомит администратора в Telegram. */
                        $activationRequest = activation_request_create((string)$dev['mac'], array(
                            'kind' => 'payment',
                            'email' => $actEmail,
                            'amount' => $payAmount,
                            'currency' => $payCurrency,
                        ));
                        if (!$activationRequest) $errAct = $T['err_save'];
                    }
                }
            }
        }
    } else {
        $allUrls = array();
        foreach ($listIn as $u) {
            if ($u !== '') $allUrls[] = $u;
        }

        $prov = ($providerIn !== '' && isset($providers[$providerIn])) ? $providers[$providerIn] : null;

        if ($honey) {
            $doneSave = true;
        } else {
            $mac = norm_mac($macIn);
            $urls = array();
            $badUrl = false;
            foreach ($allUrls as $u) {
                if (!$isUrl($u)) { $badUrl = true; break; }
                $urls[] = $u;
            }
            /* Ищем и по доп. адресам: MAC может быть алиасом устройства,
               заведённого по ID — тогда обновляем именно его. */
            $old = $mac !== '' ? device_find($mac) : null;
            $oldProfile = ($old && isset($old['profile']) && is_array($old['profile'])) ? $old['profile'] : array();
            $blocked = device_blocked($old);

            if ($mac === '') {
                $errSave = $T['err_mac'];
            } elseif ($providerIn !== '' && !$prov) {
                $errSave = $T['err_provider_setup'];
            } elseif ($providerIn !== '') {
                if ($providerKey === '') $errSave = $T['err_provider_key'];
                elseif (provider_needs_vod_key($prov['vod']) && $providerVodKey === '') {
                    $errSave = $T['err_provider_vod_key'];
                } elseif (trim((string)$prov['live']) === '') $errSave = $T['err_provider_setup'];
            }
            if ($errSave === '' && count($allUrls) > 5) $errSave = $T['err_max'];
            if ($errSave === '' && $badUrl) $errSave = $T['err_url'];
            if ($errSave === '' && $vodIn !== '' && !$isUrl($vodIn)) $errSave = $T['err_url'];
            if ($errSave === '' && !count($urls) && $providerIn === '' && $vodIn === '') $errSave = $T['err_list'];
            if ($errSave === '' && $old && (($oldProfile['kind'] ?? 'xtream') !== 'm3u')) {
                $errSave = $T['err_provider'];
            }
            if ($errSave === '' && $blocked !== '') $errSave = $T['err_inactive'];

            if ($errSave === '') {
                $playlists = array();
                if ($prov) {
                    $live = provider_apply($prov['live'], $providerKey, $mac);
                    if (!$isUrl($live)) {
                        $errSave = $T['err_provider_setup'];
                    } else {
                        $playlists[] = array('name' => (string)$prov['name'], 'url' => $live);
                    }
                }
                foreach ($urls as $u) {
                    $playlists[] = array('name' => '', 'url' => $u);
                }
                /* провайдер не занимает место среди пяти своих списков */
                $playlists = array_slice($playlists, 0, $prov ? 6 : 5);

                /* EPG Sharavoz хранится отдельно от общего EPG портала.
                   Для собственных плейлистов epgUrl намеренно очищаем: им
                   epg.php выдаст общий гайд, а не оставшийся от провайдера. */
                $provEpg = $prov ? provider_apply($prov['epg'], $providerKey, $mac) : '';
                $epgUrl = $provEpg !== '' ? $provEpg : '';

                /* Видеотека в новой заявке заменяет старую целиком:
                   провайдер подставляет свой шаблон, без провайдера —
                   только ссылка «плейлист с фильмами». Прежняя библиотека
                   не сохраняется, иначе после смены провайдера на ТВ
                   осталась бы чужая видеотека. */
                $vodUrl = '';
                $vodU = '';
                $vodP = '';
                $vodK = '';
                $kind = '';
                $provVod = $prov ? provider_apply($prov['vod'], $providerKey, $mac, $providerVodKey) : '';
                if ($provVod !== '') {
                    $vodUrl = $provVod;
                    /* portal::[key:…]http://host/api/v1/ — JSON-портал
                       видеотеки: ключ и адрес храним раздельно. */
                    if (preg_match('~^portal::\s*\[key:([^\]]+)\]\s*(.+)$~i', $vodUrl, $vm)) {
                        $kind = 'media24';
                        $vodK = trim($vm[1]);
                        $vodUrl = trim($vm[2]);
                    } elseif (preg_match('~media24\.cc|/json/c|/api/v1/?$~i', $vodUrl)) {
                        $kind = 'media24';
                        $vodK = $providerVodKey !== '' ? $providerVodKey : $providerKey;
                    } else {
                        $kind = 'm3u';
                    }
                } elseif ($vodIn !== '') {
                    $kind = 'm3u';
                    $vodUrl = $vodIn;
                }

                if ($errSave === '') {
                    $profile = array(
                        'kind' => 'm3u',
                        'host' => '',
                        'user' => '',
                        'pass' => '',
                        'playlists' => $playlists,
                        'liveUrl' => $playlists ? $playlists[0]['url'] : '',
                        'vodKind' => $kind,
                        'vodUrl' => $vodUrl,
                        'vodUser' => $vodU,
                        'vodPass' => $vodP,
                        'vodKey' => $vodK,
                        'vodAuth' => 'basic',
                        'epgUrl' => $epgUrl,
                        'provider' => $prov ? $providerIn : '',
                        'providerKey' => $prov ? $providerKey : '',
                        'providerMac' => $prov ? $mac : '',
                        'catchupTemplate' => '',
                    );
                    $device = array(
                        'mac' => $old ? (string)$old['mac'] : $mac,
                        'name' => (string)($old['name'] ?? ''),
                        'status' => $old ? (string)($old['status'] ?? 'active') : 'active',
                        'activated' => $old ? (bool)($old['activated'] ?? true) : false,
                        'activation_requested' => (int)($old['activation_requested'] ?? 0),
                        'billing_email' => (string)($old['billing_email'] ?? ''),
                        'profile' => $profile,
                        'aliases' => isset($old['aliases']) && is_array($old['aliases']) ? $old['aliases'] : array(),
                        'note' => (string)($old['note'] ?? ''),
                        'first_seen' => (int)($old['first_seen'] ?? 0),
                        'source' => 'site',
                    );
                    if (!device_put($device)) {
                        $errSave = $T['err_save'];
                    } else {
                        $doneSave = true;
                        $macIn = '';
                        $providerIn = '';
                        $providerKey = '';
                        $providerVodKey = '';
                        $vodIn = '';
                        $listIn = array('');
                    }
                }
            }
        }
    }
}

$capSave = captcha_issue();
$capClear = captcha_issue();
$capAct = captcha_issue();
$capSaveQ = str_replace(array('{a}', '{b}'), array($capSave['a'], $capSave['b']), $T['captcha_q']);
$capClearQ = str_replace(array('{a}', '{b}'), array($capClear['a'], $capClear['b']), $T['captcha_q']);
$capActQ = str_replace(array('{a}', '{b}'), array($capAct['a'], $capAct['b']), $T['captcha_q']);
?><!DOCTYPE html>
<html lang="<?= e($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(cfg()['app_name']) ?> — <?= e($T['title']) ?></title>
<link rel="icon" type="image/png" href="icon.png">
<link rel="apple-touch-icon" href="icon.png">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body {
    min-height: 100vh; padding: 30px 20px 46px;
    background: radial-gradient(circle at 50% 0%, #373633 0%, #242422 52%, #1c1c1a 100%);
    color: #f0eee9; font-family: "Segoe UI", "Noto Sans", Arial, sans-serif;
}
/* флажки всегда в правом верхнем углу, поверх прокрутки */
.langbar {
    position: fixed; right: 16px; top: 12px; display: flex; gap: 6px; z-index: 100;
    padding: 5px; border-radius: 11px; border: 1px solid rgba(216,213,205,.14);
    background: rgba(30,29,27,.86);
}
.langbtn {
    width: 38px; height: 28px; padding: 0; border-radius: 6px; cursor: pointer;
    border: 1px solid rgba(255,255,255,.18); background: rgba(255,255,255,.04);
    display: flex; align-items: center; justify-content: center;
}
.langbtn svg { width: 20px; height: 13px; display: block; border-radius: 2px; }
.langbtn:hover { border-color: rgba(216,213,205,.58); }
.langbtn.active { border-color: #d8d5cd; background: rgba(216,213,205,.15); }
.topbar { display: flex; justify-content: center; margin-bottom: 16px; }
.brand {
    font-size: 30px; font-weight: 700; letter-spacing: 0;
    color: #e6e3dc;
    background: linear-gradient(180deg, #ffffff 0%, #e0ddd5 28%, #9b978e 54%, #f4f2ed 72%, #aba79e 100%);
    -webkit-background-clip: text; background-clip: text;
    -webkit-text-fill-color: transparent;
}
.card {
    width: 590px; max-width: 100%; margin: 0 auto; position: relative;
    background: transparent; border: 0; border-radius: 0; padding: 0;
    box-shadow: none;
}
.tabbar {
    display: flex; align-items: flex-end; gap: 4px; padding: 0 14px;
    border-bottom: 1px solid #3d3934;
}
.tab {
    position: relative; min-height: 38px; padding: 0 15px;
    border: 1px solid transparent; border-bottom: 0; border-radius: 8px 8px 0 0;
    background: transparent; color: #a8a29a;
    font: 600 12.5px/1.25 "Segoe UI", "Noto Sans", Arial, sans-serif;
    cursor: pointer;
}
.tab:hover { color: #efeae2; background: rgba(216,213,205,.06); }
.tab.active {
    color: #f2ede5; border-color: #3d3934; background: #2b2824;
}
.tab.active::after {
    content: ''; position: absolute; left: 0; right: 0; bottom: -1px; height: 1px;
    background: #2b2824;
}
.tab:focus { outline: 2px solid #d8d5cd; outline-offset: 2px; }
.card-body {
    background: #2b2824; border: 1px solid #3d3934; border-top: 0;
    border-radius: 0 12px 12px 12px; padding: 20px 24px 24px;
    box-shadow: 0 22px 60px rgba(0,0,0,.28);
}
h1 { font-size: 22px; margin-bottom: 6px; }
h2 { font-size: 16px; margin-bottom: 4px; }
.lead { color: #cbc7bf; font-size: 13.5px; line-height: 19px; margin-bottom: 12px; }
label { display: block; font-size: 11.5px; letter-spacing: 1px; text-transform: uppercase; color: #aaa69d; margin: 13px 0 5px; }
input[type=text], input[type=email], input[type=url], select {
    width: 100%; height: 42px; background: #211f1c; border: 2px solid #45423e;
    border-radius: 8px; color: #f0eee9; font-size: 15px; padding: 0 11px; outline: none;
}
select { cursor: pointer; -webkit-appearance: none; appearance: none; }
input[type=text]:focus, input[type=email]:focus, input[type=url]:focus, select:focus { border-color: #d8d5cd; }
input::placeholder { color: #79766f; }
.hint { font-size: 12px; color: #9c9890; line-height: 17px; margin-top: 5px; }
.plrow { display: flex; gap: 8px; margin-top: 6px; }
.plrow input { flex: 1; min-width: 0; }
.rm {
    width: 42px; flex: 0 0 42px; height: 42px; border-radius: 8px; cursor: pointer;
    border: 2px solid #45423e; background: #211f1c; color: #cbc7bf; font-size: 21px; line-height: 1;
}
.rm:hover { border-color: #9c9890; color: #fff; }
.add {
    margin-top: 8px; height: 42px; padding: 0 18px; border-radius: 9px; cursor: pointer;
    border: 1px solid rgba(216,213,205,.35); background: rgba(216,213,205,.08);
    color: #dedbd4; font-size: 14px;
}
.add:hover { background: rgba(216,213,205,.16); }
.add:disabled { opacity: .35; cursor: default; }
.sect { margin-top: 18px; padding-top: 14px; border-top: 1px solid #3d3b37; }
.captcha {
    display: flex; align-items: center; gap: 11px; margin-top: 16px;
    background: #1b1b19; border: 2px solid #45423e; border-radius: 9px;
    padding: 10px 13px; color: #d0ccc4; font-size: 15px;
}
.captcha input[type=checkbox] { width: 20px; height: 20px; accent-color: #c9c5bd; }
.capq { display: flex; align-items: center; gap: 11px; margin-top: 8px; }
.capq-text { font-size: 14px; color: #d0ccc4; }
.capq input[type=text] {
    width: 100px; height: 42px; font-size: 17px; text-align: center; padding: 0 9px;
}
.hp { position: absolute; left: -9999px; width: 1px; height: 1px; opacity: 0; }
button[type=submit] {
    width: 100%; height: 46px; margin-top: 16px; border: 0; border-radius: 8px;
    background: linear-gradient(180deg, #f4f2ed 0%, #d4d0c8 52%, #b4b0a7 100%);
    color: #242321; font-size: 16px; font-weight: 600; cursor: pointer;
}
button[type=submit]:hover { background: linear-gradient(180deg, #ffffff 0%, #e3dfd7 52%, #c3bfb6 100%); }
.msg { margin-top: 14px; padding: 11px 14px; border-radius: 9px; font-size: 14px; line-height: 20px; }
.msg.err { background: rgba(224,69,69,.12); border: 1px solid #b84848; color: #ffb3b3; }
.msg.ok { background: rgba(63,191,106,.10); border: 1px solid #2f7d55; border-color: #2f7d55; color: #b6f5cd; }
.panel-clear h2 { color: #e7a9a9; }
.panel-clear input[type=text] {
    height: 52px; font-size: 19px; letter-spacing: 1px; border-color: #57403c;
}
.panel-clear input[type=text]:focus { border-color: #d08a8a; }
.panel-clear button[type=submit] {
    width: 100%; height: 46px; margin-top: 12px; border-radius: 8px; cursor: pointer;
    border: 1px solid #8c4646; background: rgba(224,69,69,.10); color: #ffc2c2; font-size: 15px;
    font-weight: 500;
}
.panel-clear button[type=submit]:hover { background: rgba(224,69,69,.2); border-color: #d06a6a; color: #fff; }
.panel-activate h2 { color: #ddd9d1; }
.panel-activate button[type=submit] {
    width: 100%; height: 46px; margin-top: 12px; border-radius: 8px; cursor: pointer;
    border: 1px solid #77736b; background: rgba(216,213,205,.09); color: #ece8e0; font-size: 15px;
    font-weight: 500;
}
.panel-activate button[type=submit]:hover { background: rgba(216,213,205,.17); border-color: #aaa59b; color: #fff; }
.paybox {
    margin-top: 14px; padding: 16px; border-radius: 10px;
    border: 1px solid #4a4e53; background: #20252a;
}
.paybox .lead { margin-bottom: 10px; }
.paypal-btn {
    display: flex; align-items: center; justify-content: center; min-height: 48px;
    border-radius: 8px; background: #ffc439; color: #003087;
    font-size: 16px; font-weight: 700; text-decoration: none;
}
.paypal-btn:hover { background: #ffdb7a; }
.pay-meta { font-size: 13px; line-height: 20px; color: #cbc7bf; margin-bottom: 12px; word-break: break-all; }
.hidden { display: none; }
@media (max-width: 680px) {
    body { padding: 22px 12px 38px; }
    .card-body { padding: 18px 16px 20px; }
    .brand { font-size: 26px; }
    h1 { font-size: 20px; }
    .langbar { right: 10px; top: 10px; padding: 4px; }
    .langbtn { width: 34px; height: 25px; }
    .langbtn svg { width: 18px; height: 12px; }
    .tabbar { gap: 2px; padding: 0 8px; }
    .tab { padding: 0 9px; font-size: 11.5px; }
    .capq { flex-wrap: wrap; }
}
</style>
</head>
<body>

<div class="langbar" aria-label="<?= e($T['lang']) ?>">
    <a class="langbtn<?= $lang === 'en' ? ' active' : '' ?>" href="?lang=en" aria-label="English">
        <svg viewBox="0 0 24 16" xmlns="http://www.w3.org/2000/svg"><rect width="24" height="16" fill="#1d3f8f"/><path d="M0 0l24 16M24 0L0 16" stroke="#fff" stroke-width="5"/><path d="M0 0l24 16M24 0L0 16" stroke="#cf2338" stroke-width="2"/><path d="M12 0v16M0 8h24" stroke="#fff" stroke-width="5"/><path d="M12 0v16M0 8h24" stroke="#cf2338" stroke-width="2"/></svg>
    </a>
    <a class="langbtn<?= $lang === 'de' ? ' active' : '' ?>" href="?lang=de" aria-label="Deutsch">
        <svg viewBox="0 0 24 16" xmlns="http://www.w3.org/2000/svg"><rect width="24" height="16" fill="#111"/><rect y="5.34" width="24" height="5.33" fill="#d62828"/><rect y="10.67" width="24" height="5.33" fill="#f4c542"/></svg>
    </a>
    <a class="langbtn<?= $lang === 'ru' ? ' active' : '' ?>" href="?lang=ru" aria-label="Русский">
        <svg viewBox="0 0 24 16" xmlns="http://www.w3.org/2000/svg"><rect width="24" height="16" fill="#fff"/><rect y="5.34" width="24" height="5.33" fill="#2f6fed"/><rect y="10.67" width="24" height="5.33" fill="#d62828"/></svg>
    </a>
</div>

<div class="topbar"><div class="brand">Androzon TV</div></div>

<main class="card">
    <div class="tabbar" role="tablist" aria-label="<?= e($T['title']) ?>">
        <button type="button" tabindex="<?= $activeTab === 'save' ? '0' : '-1' ?>" class="tab<?= $activeTab === 'save' ? ' active' : '' ?>" id="tab-save" data-tab="save" role="tab" aria-selected="<?= $activeTab === 'save' ? 'true' : 'false' ?>" aria-controls="panel-save"><?= e($T['tab_playlist']) ?></button>
        <button type="button" tabindex="<?= $activeTab === 'clear' ? '0' : '-1' ?>" class="tab<?= $activeTab === 'clear' ? ' active' : '' ?>" id="tab-clear" data-tab="clear" role="tab" aria-selected="<?= $activeTab === 'clear' ? 'true' : 'false' ?>" aria-controls="panel-clear"><?= e($T['tab_clear']) ?></button>
        <button type="button" tabindex="<?= $activeTab === 'activate' ? '0' : '-1' ?>" class="tab<?= $activeTab === 'activate' ? ' active' : '' ?>" id="tab-activate" data-tab="activate" role="tab" aria-selected="<?= $activeTab === 'activate' ? 'true' : 'false' ?>" aria-controls="panel-activate"><?= e($T['tab_activate']) ?></button>
    </div>

    <div class="card-body">
    <h1><?= e($T['title']) ?></h1>
    <p class="lead"><?= e($T['lead']) ?></p>

    <section id="panel-save" class="tab-panel<?= $activeTab === 'save' ? '' : ' hidden' ?>" role="tabpanel" aria-labelledby="tab-save" aria-hidden="<?= $activeTab === 'save' ? 'false' : 'true' ?>">
    <?php if ($doneSave): ?>
        <div class="msg ok"><?= e($T['ok']) ?></div>
    <?php endif; ?>
    <?php if ($errSave !== ''): ?>
        <div class="msg err"><?= e($errSave) ?></div>
    <?php endif; ?>

    <form method="post" action="index.php?lang=<?= e($lang) ?>" autocomplete="off">
        <input type="hidden" name="lang" value="<?= e($lang) ?>">
        <input type="hidden" name="act" value="save">
        <input type="hidden" name="ct" value="<?= e($capSave['token']) ?>">

        <label for="mac"><?= e($T['mac']) ?></label>
        <input id="mac" name="mac" type="text" value="<?= e($macIn) ?>" maxlength="60"
               placeholder="<?= e($T['placeholder_mac']) ?>">
        <div class="hint"><?= e($T['mac_hint']) ?></div>

        <label for="provider"><?= e($T['provider']) ?></label>
        <select id="provider" name="provider">
            <option value=""><?= e($T['provider_own']) ?></option>
            <?php foreach ($providers as $pid => $prow): ?>
                <option value="<?= e($pid) ?>" data-vodkey="<?= provider_needs_vod_key($prow['vod']) ? '1' : '0' ?>"<?= $providerIn === $pid ? ' selected' : '' ?>><?= e($prow['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <div id="prov-key" class="<?= $providerIn !== '' ? '' : 'hidden' ?>">
            <label id="provider-key-label" for="provider_key"><?= e($T['provider_key']) ?></label>
            <input id="provider_key" name="provider_key" type="text" value="<?= e($providerKey) ?>" maxlength="300"
                   placeholder="<?= e($T['placeholder_key']) ?>">
            <div id="provider-key-hint" class="hint"><?= e($T['provider_key_hint']) ?></div>
        </div>
        <div id="prov-vod-key" class="<?= ($providerIn !== '' && isset($providers[$providerIn]) && provider_needs_vod_key($providers[$providerIn]['vod'])) ? '' : 'hidden' ?>">
            <label id="provider-vod-key-label" for="provider_vod_key"><?= e($T['provider_vod_key']) ?></label>
            <input id="provider_vod_key" name="provider_vod_key" type="text" value="<?= e($providerVodKey) ?>" maxlength="300"
                   placeholder="<?= e($T['placeholder_key']) ?>">
            <div id="provider-vod-key-hint" class="hint"><?= e($T['provider_vod_key_hint']) ?></div>
        </div>

        <div class="sect">
            <label><?= e($T['playlists']) ?></label>
            <div id="playlists">
                <?php foreach ($listIn as $idx => $url): ?>
                    <div class="plrow">
                        <input name="playlist[]" type="url" value="<?= e($url) ?>" maxlength="2000"
                               placeholder="<?= e($T['placeholder_pl']) ?>">
                        <button type="button" class="rm" title="<?= e($T['remove']) ?>">&times;</button>
                    </div>
                <?php endforeach; ?>
            </div>
            <button type="button" class="add" id="add-pl">+ <?= e($T['add']) ?></button>
        </div>

        <div class="sect">
            <label for="vod_playlist"><?= e($T['vod_playlist']) ?></label>
            <input id="vod_playlist" name="vod_playlist" type="url" value="<?= e($vodIn) ?>" maxlength="2000"
                   placeholder="https://provider.example/movies.m3u8?token=...">
            <div class="hint"><?= e($T['vod_playlist_hint']) ?></div>
        </div>

        <label class="captcha" for="human">
            <input id="human" name="human" type="checkbox" value="1">
            <span><?= e($T['human']) ?></span>
        </label>
        <div class="capq">
            <span class="capq-text"><?= e($capSaveQ) ?></span>
            <input name="hans" type="text" inputmode="numeric" maxlength="3" autocomplete="off"
                   placeholder="<?= e($T['captcha_ph']) ?>" aria-label="<?= e($T['captcha_q']) ?>">
        </div>

        <input class="hp" type="text" name="az_ref" value="" tabindex="-1" autocomplete="off">
        <button type="submit"><?= e($T['submit']) ?></button>
    </form>
    </section>

    <section id="panel-clear" class="tab-panel panel-clear<?= $activeTab === 'clear' ? '' : ' hidden' ?>" role="tabpanel" aria-labelledby="tab-clear" aria-hidden="<?= $activeTab === 'clear' ? 'false' : 'true' ?>">
    <h2><?= e($T['clear_title']) ?></h2>
    <p class="hint" style="margin-top:0;"><?= e($T['clear_hint']) ?></p>

    <?php if ($clearOk): ?>
        <div class="msg ok"><?= e($T['clear_ok']) ?></div>
    <?php endif; ?>
    <?php if ($errClear !== ''): ?>
        <div class="msg err"><?= e($errClear) ?></div>
    <?php endif; ?>

    <form method="post" action="index.php?lang=<?= e($lang) ?>" autocomplete="off"
          onsubmit="return confirm('<?= e($T['clear_confirm']) ?>');">
        <input type="hidden" name="lang" value="<?= e($lang) ?>">
        <input type="hidden" name="act" value="clear">
        <input type="hidden" name="ct" value="<?= e($capClear['token']) ?>">
        <label for="clear_mac"><?= e($T['mac']) ?></label>
        <input id="clear_mac" name="clear_mac" type="text" value="<?= e($clearMac) ?>" maxlength="60"
               placeholder="<?= e($T['placeholder_mac']) ?>">

        <label class="captcha" for="clear_human">
            <input id="clear_human" name="human" type="checkbox" value="1">
            <span><?= e($T['human']) ?></span>
        </label>
        <div class="capq">
            <span class="capq-text"><?= e($capClearQ) ?></span>
            <input name="hans" type="text" inputmode="numeric" maxlength="3" autocomplete="off"
                   placeholder="<?= e($T['captcha_ph']) ?>" aria-label="<?= e($T['captcha_q']) ?>">
        </div>

        <input class="hp" type="text" name="az_ref" value="" tabindex="-1" autocomplete="off">
        <button type="submit"><?= e($T['clear_btn']) ?></button>
    </form>
    </section>

    <section id="panel-activate" class="tab-panel panel-activate<?= $activeTab === 'activate' ? '' : ' hidden' ?>" role="tabpanel" aria-labelledby="tab-activate" aria-hidden="<?= $activeTab === 'activate' ? 'false' : 'true' ?>">
    <h2><?= e($T['act_title']) ?></h2>
    <p class="hint" style="margin-top:0;"><?= e($T['act_hint']) ?></p>

    <?php if ($actOk): ?>
        <div class="msg ok"><?= e($actAlready ? $T['act_already'] : $T['act_ok']) ?></div>
    <?php endif; ?>
    <?php if ($activationRequest):
        $requestId = (string)$activationRequest['id'];
        $requestSig = activation_request_public_sig($requestId);
        $reqStatus = (string)($activationRequest['status'] ?? 'pending');
        $reqIsPayment = (string)($activationRequest['kind'] ?? '') === 'payment';
        $payUrl = $reqIsPayment ? paypal_payment_url($activationRequest) : '';
        $payText = number_format((float)($activationRequest['amount'] ?? $payAmount), 2,
            $lang === 'en' ? '.' : ',', $lang === 'en' ? ',' : '.');
    ?>
        <p class="hint" style="margin-top:0;">Support: <a href="mailto:xseryjx2020@outlook.de">xseryjx2020@outlook.de</a></p>
        <?php if ($reqIsPayment && ($reqStatus === 'pending' || $reqStatus === 'claimed')): ?>
        <div class="paybox">
            <div class="pay-meta">
                MAC/ID: <?= e((string)$activationRequest['mac']) ?><br>
                <?php if (trim((string)($activationRequest['email'] ?? '')) !== ''): ?>
                    <?= e($T['act_email']) ?>: <?= e((string)$activationRequest['email']) ?><br>
                <?php endif; ?>
                <?= e($T['pay_min_hint']) ?>
            </div>
            <?php if ($reqStatus === 'pending' && $payUrl !== '' && empty($fromPaypalReturn)): ?>
                <a class="paypal-btn" href="<?= e($payUrl) ?>"><?= e($T['pay_button']) ?> — <?= e($payText) ?> <?= e((string)($activationRequest['currency'] ?? $payCurrency)) ?></a>
                <p class="hint"><?= e($T['pay_hint']) ?></p>
            <?php elseif ($reqStatus === 'pending' || $reqStatus === 'claimed'): ?>
                <div class="msg ok" style="margin-top:0;"><?= e($T['pay_claim_wait']) ?></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <div id="activation-result" class="msg" style="background:#20252a;border:1px solid #59636d;color:#eef1f4;"
             data-url="activation.php?id=<?= e($requestId) ?>&amp;sig=<?= e($requestSig) ?>"
             data-wait="<?= e($T['act_wait']) ?>" data-claimed="<?= e($T['act_claimed']) ?>"
             data-approved="<?= e($T['act_approved']) ?>"
             data-rejected="<?= e($T['act_rejected']) ?>"><?= e($reqStatus === 'approved' ? $T['act_approved'] : ($reqStatus === 'rejected' ? $T['act_rejected'] : ($reqStatus === 'claimed' ? $T['act_claimed'] : $T['act_wait']))) ?></div>
    <?php endif; ?>
    <?php if ($errAct !== ''): ?>
        <div class="msg err"><?= e($errAct) ?></div>
    <?php endif; ?>

    <form method="post" action="index.php?lang=<?= e($lang) ?>" autocomplete="off">
        <input type="hidden" name="lang" value="<?= e($lang) ?>">
        <input type="hidden" name="act" value="activate">
        <input type="hidden" name="ct" value="<?= e($capAct['token']) ?>">
        <label for="act_mac"><?= e($T['mac']) ?></label>
        <input id="act_mac" name="act_mac" type="text" value="<?= e($actMac) ?>" maxlength="60"
               placeholder="<?= e($T['placeholder_mac']) ?>">

        <label for="act_email"><?= e($T['act_email']) ?></label>
        <input id="act_email" name="act_email" type="email" value="<?= e($actEmail) ?>" maxlength="120"
               placeholder="you@example.com">
        <div class="hint"><?= e($T['act_email_hint']) ?></div>

        <label class="captcha" for="act_human">
            <input id="act_human" name="human" type="checkbox" value="1">
            <span><?= e($T['human']) ?></span>
        </label>
        <div class="capq">
            <span class="capq-text"><?= e($capActQ) ?></span>
            <input name="hans" type="text" inputmode="numeric" maxlength="3" autocomplete="off"
                   placeholder="<?= e($T['captcha_ph']) ?>" aria-label="<?= e($T['captcha_q']) ?>">
        </div>

        <input class="hp" type="text" name="az_ref" value="" tabindex="-1" autocomplete="off">
        <button type="submit"><?= e($T['act_btn']) ?></button>
    </form>
    </section>
    </div>
</main>

<script>
(function () {
    var tabs = document.querySelectorAll('.tab[data-tab]');
    function selectTab(name, focus) {
        for (var i = 0; i < tabs.length; i++) {
            var tab = tabs[i];
            var active = tab.getAttribute('data-tab') === name;
            tab.className = 'tab' + (active ? ' active' : '');
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
            tab.tabIndex = active ? 0 : -1;
            if (active && focus) tab.focus();
        }
        var panels = document.querySelectorAll('.tab-panel');
        for (var j = 0; j < panels.length; j++) {
            var panel = panels[j];
            var visible = panel.id === 'panel-' + name;
            panel.className = 'tab-panel' + (panel.classList.contains('panel-clear') ? ' panel-clear' : '') +
                (panel.classList.contains('panel-activate') ? ' panel-activate' : '') + (visible ? '' : ' hidden');
            panel.setAttribute('aria-hidden', visible ? 'false' : 'true');
        }
    }
    for (var ti = 0; ti < tabs.length; ti++) {
        tabs[ti].addEventListener('click', function () {
            selectTab(this.getAttribute('data-tab'), false);
        });
        tabs[ti].addEventListener('keydown', function (e) {
            var index = Array.prototype.indexOf.call(tabs, this);
            if (e.key === 'ArrowRight') index = (index + 1) % tabs.length;
            else if (e.key === 'ArrowLeft') index = (index + tabs.length - 1) % tabs.length;
            else return;
            e.preventDefault();
            selectTab(tabs[index].getAttribute('data-tab'), true);
        });
    }
    var active = document.querySelector('.tab.active');
    selectTab(active ? active.getAttribute('data-tab') : 'save', false);

    var box = document.getElementById('playlists');
    var add = document.getElementById('add-pl');
    var MAX = 5;

    function rows() { return box.querySelectorAll('.plrow'); }

    function sync() {
        var list = rows();
        for (var i = 0; i < list.length; i++) {
            var rm = list[i].querySelector('.rm');
            if (rm) rm.style.display = list.length > 1 ? '' : 'none';
        }
        if (add) add.disabled = list.length >= MAX;
    }

    function addRow() {
        if (rows().length >= MAX) return;
        var first = box.querySelector('.plrow');
        var row = first.cloneNode(true);
        var input = row.querySelector('input');
        if (input) { input.value = ''; input.placeholder = first.querySelector('input').placeholder; }
        box.appendChild(row);
        sync();
        if (input) input.focus();
    }

    if (add) add.addEventListener('click', addRow);
    if (box) {
        box.addEventListener('click', function (e) {
            var t = e.target;
            if (!t || !t.classList || !t.classList.contains('rm')) return;
            if (rows().length <= 1) return;
            var row = t.parentNode;
            box.removeChild(row);
            sync();
        });
    }
    sync();

    /* Ключ показываем только для провайдера: без провайдера поле не нужно.
       Отдельный ключ видеотеки — если шаблон провайдера содержит {vodkey}. */
    var sel = document.getElementById('provider');
    var key = document.getElementById('prov-key');
    var vkey = document.getElementById('prov-vod-key');
    var keyLabel = document.getElementById('provider-key-label');
    var keyHint = document.getElementById('provider-key-hint');
    var vodLabel = document.getElementById('provider-vod-key-label');
    var vodHint = document.getElementById('provider-vod-key-hint');
    var normalText = <?= json_encode(array(
        'key' => $T['provider_key'], 'keyHint' => $T['provider_key_hint'],
        'vod' => $T['provider_vod_key'], 'vodHint' => $T['provider_vod_key_hint']
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    var edemText = <?= json_encode(array(
        'key' => $T['edem_tv'], 'keyHint' => $T['edem_tv_hint'],
        'vod' => $T['edem_vod'], 'vodHint' => $T['edem_vod_hint']
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    function syncProvider() {
        var own = !sel || sel.value === '';
        if (key) key.className = own ? 'hidden' : '';
        var need = false;
        if (sel && sel.selectedIndex >= 0) {
            var opt = sel.options[sel.selectedIndex];
            need = !!(opt && opt.getAttribute('data-vodkey') === '1');
        }
        if (vkey) vkey.className = (own || !need) ? 'hidden' : '';
        var text = sel && sel.value === 'edem' ? edemText : normalText;
        if (keyLabel) keyLabel.textContent = text.key;
        if (keyHint) keyHint.textContent = text.keyHint;
        if (vodLabel) vodLabel.textContent = text.vod;
        if (vodHint) vodHint.textContent = text.vodHint;
        var keyInput = document.getElementById('provider_key');
        var vodInput = document.getElementById('provider_vod_key');
        if (keyInput) keyInput.placeholder = sel && sel.value === 'edem' ? 'https://…/playlist.m3u8' : <?= json_encode($T['placeholder_key']) ?>;
        if (vodInput) vodInput.placeholder = sel && sel.value === 'edem' ? 'portal::[key:…]http://…/api/v1/' : <?= json_encode($T['placeholder_key']) ?>;
    }
    if (sel) {
        sel.addEventListener('change', syncProvider);
        syncProvider();
    }

    /* После отправки запроса карточка сама получает решение из Telegram. */
    var activationResult = document.getElementById('activation-result');
    if (activationResult && window.fetch) {
        var statusUrl = activationResult.getAttribute('data-url');
        function checkActivation() {
            fetch(statusUrl, { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (res) {
                if (!res || !res.ok) { setTimeout(checkActivation, 5000); return; }
                if (res.status === 'approved') {
                    activationResult.textContent = activationResult.getAttribute('data-approved');
                    activationResult.className = 'msg ok';
                } else if (res.status === 'rejected') {
                    activationResult.textContent = activationResult.getAttribute('data-rejected');
                    activationResult.className = 'msg err';
                } else if (res.status === 'claimed') {
                    activationResult.textContent = activationResult.getAttribute('data-claimed') || activationResult.getAttribute('data-wait');
                    setTimeout(checkActivation, 5000);
                } else {
                    activationResult.textContent = activationResult.getAttribute('data-wait');
                    setTimeout(checkActivation, 5000);
                }
            }).catch(function () { setTimeout(checkActivation, 7000); });
        }
        setTimeout(checkActivation, 2500);
    }
})();
</script>
</body>
</html>
