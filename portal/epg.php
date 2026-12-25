<?php
/*
 * Серверный фильтр XMLTV для больших EPG (десятки мегабайт в gzip).
 * POST /epg.php   mac=…&id=…&ids=128,5005,…&past=14&future=1
 *
 * Портал сам находит гайд по настройкам устройства, читает его потоком и
 * отдаёт только нужные каналы и ближайшие дни. Телевизор получает сжатый
 * файл в несколько мегабайт вместо 200+ МБ XML и не тратит минуты на разбор.
 *
 * Программа копится в SQLite (data/epg.db) на 14 дней назад и 3 дня вперёд:
 * провайдер часто отдаёт лишь 1–2 дня истории, но накопленное не теряется.
 * `past`/`future` задают окно ответа: списку каналов хватает past=0&future=1
 * (мгновенный старт), архиву одного канала — past=14. Файловый кэш остаётся
 * запасным вариантом без SQLite.
 */

require __DIR__ . '/lib.php';

@ignore_user_abort(true);
@set_time_limit(0);
@ini_set('max_execution_time', '0');
@ini_set('memory_limit', '256M');

/* Программа накапливается на сервере: провайдер отдаёт 1–2 дня истории,
   а нам нужен архив на 14 дней. Ближайшие дни обновляем раз в 6 часов. */
define('EPG_KEEP_PAST', 7 * 86400);
define('EPG_KEEP_FUTURE', 3 * 86400);
define('EPG_DAY_DEFAULT', 2);
define('EPG_DAY_DEEP', 14);
define('EPG_FUTURE_DEFAULT', 3);
define('EPG_CACHE_TTL', 6 * 3600);

/* сколько дней назад отдавать: много каналов — только текущую передачу
   (быстрый список), один канал — всю историю архива */
function epg_past_days($ids, $raw)
{
    $given = ($raw !== null && $raw !== '');
    $n = (int)$raw;
    if (!$given) $n = count($ids) > 60 ? EPG_DAY_DEFAULT : EPG_DAY_DEEP;
    if ($n < 0) $n = 0;
    if ($n > 14) $n = 14;
    return $n;
}

/* сколько дней вперёд: списку каналов хватает одного дня */
function epg_future_days($raw)
{
    if ($raw === null || $raw === '') return EPG_FUTURE_DEFAULT;
    $n = (int)$raw;
    if ($n < 0) $n = 0;
    if ($n > 3) $n = 3;
    return $n;
}

/* Имена каналов в плейлисте и в XMLTV часто отличаются префиксом страны
   («RU: », «DE | »), скобками («[HEVC]», «(+2)») или «HD/SD», а tvg-id у
   простых версий может отсутствовать. Сравниваем и полное, и очищенное имя. */
function epg_clean_title($s)
{
    $s = trim((string)$s);
    if ($s === '') return '';
    $s = preg_replace('/^\s*(?:\[[\p{L}\p{N}]{1,5}\]|\([\p{L}\p{N}]{1,5}\)|[\p{L}]{2,4}\s*[:|•»\-–—])\s*/iu', '', $s);
    $s = preg_replace('/\[[^\]]*\]/u', ' ', (string)$s);
    $s = preg_replace('/\((?:[^)]*(?:hd|sd|4k|uhd|fhd|hevc|h\.?265|50fps|orig|ориг|\+\d+|\-\d+|мск|msk)[^)]*)\)/iu', ' ', (string)$s);
    $s = preg_replace('/\s+[+\-]\d{1,2}(?:\s|$)/u', ' ', (string)$s);
    $s = preg_replace('/\b(?:hevc|h\.?265|h\.?264|50fps|60fps|1080p|720p|orig|ориг)\b/iu', ' ', (string)$s);
    return trim((string)$s);
}

function epg_norm_name($s)
{
    $s = trim((string)$s);
    if ($s === '') return '';
    if (function_exists('mb_strtolower')) $s = mb_strtolower($s, 'UTF-8');
    else $s = strtolower($s);
    $s = preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
    if ($s === null) return '';
    $s = preg_replace('/(?:fhd|uhd|hd|sd|4k|hevc|50fps|orig)$/u', '', $s);
    return (string)$s;
}

/* Гид часто пишет каналы латиницей («Zvezda», «TNT»), а плейлист —
   кириллицей. Приводим обе стороны к одной латинской записи. */
function epg_translit($s)
{
    static $map = array(
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd',
        'е' => 'e', 'ё' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
        'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
        'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
        'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch',
        'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '',
        'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        'і' => 'i', 'ї' => 'i', 'є' => 'e', 'ґ' => 'g',
    );
    $out = '';
    $len = function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $ch = function_exists('mb_substr') ? mb_substr($s, $i, 1, 'UTF-8') : $s[$i];
        $out .= isset($map[$ch]) ? $map[$ch] : $ch;
    }
    return $out;
}

/* Ключи имени для сравнения: точная нормализация, латинская запись и
   грубый «скелет» без гласных. Последний склеивает «Zvezda Plus» и
   «Звезда Плюс» даже при разной транслитерации. */
function epg_add_name_variants($raw, &$out)
{
    $n = epg_norm_name($raw);
    if ($n === '') return;
    $out[] = 'n' . $n;
    $t = epg_translit($n);
    if ($t !== '') $out[] = 't' . $t;
    $v = preg_replace('/[aeiouyjw]+/', '', $t);
    if ($v !== null && strlen($v) >= 4) $out[] = 'v' . $v;
}

function epg_name_keys($name)
{
    $out = array();
    epg_add_name_variants($name, $out);
    $cleaned = epg_clean_title($name);
    if ($cleaned !== '' && $cleaned !== $name) {
        epg_add_name_variants($cleaned, $out);
    }
    return array_values(array_unique($out));
}

/* Имена приходят от клиента по одному в строке: запятые встречаются в
   названиях каналов, переводы строк — нет. */
function epg_names_set($raw)
{
    $out = array();
    $parts = preg_split('/[\r\n]+/', (string)$raw);
    foreach ($parts as $part) {
        foreach (epg_name_keys($part) as $k) {
            // защита от мусорных ключей и лишней работы на больших списках
            if (strlen($k) > 140) continue;
            $out[$k] = true;
            if (count($out) >= 4000) return $out;
        }
    }
    return $out;
}

function epg_channel_names($block)
{
    $out = array();
    if (preg_match_all('/<display-name[^>]*>([\s\S]*?)<\/display-name>/i', $block, $mm)) {
        foreach ($mm[1] as $n) {
            $n = epg_clean($n, 120);
            if ($n !== '') $out[] = $n;
        }
    }
    return $out;
}

function epg_channel_matches($block, $keys)
{
    if (!$keys) return false;
    foreach (epg_channel_names($block) as $n) {
        foreach (epg_name_keys($n) as $k) {
            if (isset($keys[$k])) return true;
        }
    }
    return false;
}

function epg_error($code, $msg)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo json_encode(array('ok' => false, 'error' => $msg));
    exit;
}

function epg_cache_dir()
{
    $d = data_dir() . '/epgcache';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    return $d;
}

/* Старые наборы каналов (другое устройство/другой плейлист) чистим через
   три дня, иначе каталог кэша растёт без предела. */
function epg_prune()
{
    $dir = epg_cache_dir();
    $files = @glob($dir . '/*.xml.gz');
    if ($files) {
        $cut = time() - 3 * 86400;
        foreach ($files as $f) {
            if (@filemtime($f) >= $cut) continue;
            @unlink($f);
            @unlink($f . '.json');
            @unlink($f . '.lock');
        }
    }
    /* недокачанные гиды после таймаута */
    $old = time() - 86400;
    foreach ((array)@glob($dir . '/dl*') as $f) {
        if (@filemtime($f) < $old) @unlink($f);
    }
}

function epg_ctx($timeout, $range)
{
    $http = array(
        'timeout' => $timeout,
        'user_agent' => 'AndrozonTV-Portal/1.0',
        'follow_location' => 1,
        'max_redirects' => 3,
        'ignore_errors' => true,
    );
    if ($range !== '') {
        $http['header'] = $range;
    }
    return stream_context_create(array(
        'http' => $http,
        'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
    ));
}

function epg_stream_open($url, $timeout)
{
    return @fopen($url, 'rb', false, epg_ctx($timeout, ''));
}

/* Первые килобайты файла: нужны для url-tvg в шапке плейлиста. */
function epg_http_prefix($url, $bytes = 65536, $timeout = 15)
{
    $fp = @fopen($url, 'rb', false, epg_ctx($timeout, "Range: bytes=0-" . ($bytes - 1) . "\r\n"));
    if (!$fp) return '';
    $out = '';
    while (!feof($fp) && strlen($out) < $bytes) {
        $c = fread($fp, 16384);
        if ($c === false || $c === '') break;
        $out .= $c;
    }
    fclose($fp);
    return $out;
}

function epg_download($url, $timeout = 300, $maxBytes = 536870912)
{
    $dir = epg_cache_dir();
    $tmp = @tempnam($dir, 'dl');
    if ($tmp === false) return false;
    $in = epg_stream_open($url, $timeout);
    if (!$in) { @unlink($tmp); return false; }
    $out = @fopen($tmp, 'wb');
    if (!$out) { fclose($in); @unlink($tmp); return false; }
    $total = 0;
    while (!feof($in)) {
        $chunk = fread($in, 262144);
        if ($chunk === false || $chunk === '') break;
        fwrite($out, $chunk);
        $total += strlen($chunk);
        if ($total > $maxBytes) break;
    }
    $tooLarge = $total > $maxBytes;
    fclose($in);
    fclose($out);
    /* Никогда не индексируем обрезанный XMLTV как будто он полноценный. */
    if ($tooLarge || $total < 200) { @unlink($tmp); return false; }
    return $tmp;
}

function epg_url_from_text($text)
{
    if (preg_match('/(?:url-tvg|x-tvg-url)\s*=\s*"([^"]+)"/i', (string)$text, $m)) {
        $parts = explode(',', $m[1]);
        $u = trim($parts[0]);
        if (preg_match('~^https?://~i', $u)) return $u;
    }
    return '';
}

/* Sharavoz всегда использует свой EPG из настройки провайдера. Все остальные
   профили используют общий EPG портала. Так базы разных поставщиков не
   смешиваются даже после смены плейлиста на уже зарегистрированном ТВ. */
function epg_discover($p, $requestedSource = '')
{
    $s = settings_load();
    $lists = array();
    if (!empty($p['playlists']) && is_array($p['playlists'])) {
        foreach ($p['playlists'] as $pl) {
            $v = is_array($pl) ? trim((string)($pl['url'] ?? '')) : trim((string)$pl);
            if ($v !== '') $lists[] = $v;
        }
    }
    if (!$lists && trim((string)($p['liveUrl'] ?? '')) !== '') {
        $lists[] = trim((string)$p['liveUrl']);
    }
    $source = trim((string)$requestedSource);
    /* Клиент может выбрать только один из плейлистов своего профиля. Так
       несколько M3U не смешиваются и параметр нельзя использовать как SSRF. */
    if ($source === '' || !in_array($source, $lists, true)) $source = $lists ? $lists[0] : '';

    /* Всегда сначала уважаем url-tvg/x-tvg-url самого выбранного M3U. */
    if ($source !== '' && preg_match('~^https?://~i', $source)) {
        $u = epg_url_from_text(epg_http_prefix($source));
        if ($u !== '') return $u;
        $sib = preg_replace('~/[^/?]*(?:\?[^#]*)?$~', '/vod.m3u8', $source);
        if ($sib && $sib !== $source) {
            $u = epg_url_from_text(epg_http_prefix($sib));
            if ($u !== '') return $u;
        }
    }

    $legacySharavoz = $source !== '' &&
        preg_match('~^https?://(?:[^/]+\.)?link-pile\.ch/iptv/p/([^/]+)/~i', $source, $sm);
    /* Даже если профиль помечен Sharavoz, его дополнительные обычные M3U
       не должны получать Sharavoz EPG. Решает URL конкретного плейлиста. */
    $isSharavoz = (bool)$legacySharavoz;

    if ($isSharavoz) {
        /* Если заголовок Sharavoz не содержит EPG, используем только шаблон
           Sharavoz, настроенный владельцем портала. */
        if (function_exists('providers_load') && function_exists('provider_apply')) {
            $providers = providers_load();
            if (!empty($providers['sharavoz']['epg'])) {
                $providerKey = (string)($p['providerKey'] ?? '');
                if ($providerKey === '' && $legacySharavoz) $providerKey = rawurldecode((string)$sm[1]);
                $u = provider_apply($providers['sharavoz']['epg'],
                    $providerKey, (string)($p['providerMac'] ?? ''));
                if ($u !== '' && preg_match('~^https?://~i', $u)) return $u;
            }
        }
        $u = trim((string)($p['epgUrl'] ?? ''));
        if ($u !== '' && preg_match('~^https?://~i', $u)) return $u;
    } else {
        /* Обычный M3U без собственного гида получает общий резервный EPG. */
        $u = trim((string)($s['epg_url'] ?? ''));
        if ($u === '') $u = 'http://epg.one/pp.xml.gz';
        if (preg_match('~^https?://~i', $u)) return $u;
    }

    $first = $source;
    if (($p['kind'] ?? '') !== 'm3u') {
        $host = trim((string)($p['host'] ?? ''));
        $user = trim((string)($p['user'] ?? ''));
        $pass = trim((string)($p['pass'] ?? ''));
        if ($host !== '' && $user !== '' && $pass !== '') {
            if (!preg_match('~^https?://~i', $host)) $host = 'http://' . $host;
            return rtrim($host, '/') . '/xmltv.php?' . http_build_query(array(
                'username' => $user,
                'password' => $pass,
            ));
        }
    }
    return '';
}

function epg_time($s)
{
    if (!preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})?\s*([+-]\d{4})?/', (string)$s, $m)) {
        return 0;
    }
    $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
    $h = (int)$m[4]; $mi = (int)$m[5];
    $se = isset($m[6]) && $m[6] !== '' ? (int)$m[6] : 0;
    $utc = gmmktime($h, $mi, $se, $mo, $d, $y);
    if (!empty($m[7])) {
        $sign = $m[7][0] === '-' ? -1 : 1;
        $utc -= $sign * ((int)substr($m[7], 1, 2) * 60 + (int)substr($m[7], 3, 2)) * 60;
    }
    return $utc;
}

function epg_unesc($s)
{
    $s = preg_replace('/<!\[CDATA\[([\s\S]*?)\]\]>/', '$1', (string)$s);
    $s = strip_tags($s);
    $flags = ENT_QUOTES;
    if (defined('ENT_XML1')) $flags |= ENT_XML1;
    return html_entity_decode($s, $flags, 'UTF-8');
}

function epg_esc($s)
{
    $flags = ENT_QUOTES;
    if (defined('ENT_XML1')) $flags |= ENT_XML1;
    return htmlspecialchars((string)$s, $flags, 'UTF-8');
}

function epg_clean($s, $max)
{
    $s = epg_unesc($s);
    $s = preg_replace('/\s+/u', ' ', trim($s));
    if (function_exists('mb_substr')) return mb_substr($s, 0, $max, 'UTF-8');
    return substr($s, 0, $max);
}

/* Разбор programme в поля для базы (без сборки XML). Если $ids === null,
   принимаем все каналы гида за один проход. */
function epg_programme_data($block, $ids, $from, $to)
{
    $gt = strpos($block, '>');
    $tag = $gt === false ? $block : substr($block, 0, $gt);
    if (!preg_match('/\bchannel="([^"]*)"/', $tag, $mc)) return null;
    $ch = epg_unesc($mc[1]);
    if ($ch === '' || ($ids !== null && !isset($ids[$ch]))) return null;
    if (!preg_match('/\bstart="([^"]*)"/', $tag, $ms)) return null;
    $start = epg_time($ms[1]);
    if ($start < $from || $start > $to) return null;
    $stop = 0;
    if (preg_match('/\bstop="([^"]*)"/', $tag, $me)) $stop = epg_time($me[1]);
    if ($stop <= $start) $stop = $start + 3600;
    if ($stop < $from) return null;

    $title = '';
    if (preg_match('/<title[^>]*>([\s\S]*?)<\/title>/i', $block, $mt)) {
        $title = epg_clean($mt[1], 300);
    }
    if ($title === '') $title = '—';
    $desc = '';
    if (preg_match('/<desc[^>]*>([\s\S]*?)<\/desc>/i', $block, $md)) {
        $desc = epg_clean($md[1], 400);
    }
    if ($desc === $title) $desc = '';
    return array('ch' => $ch, 'st' => $start, 'sp' => $stop, 'title' => $title, 'descr' => $desc);
}

function epg_channel_block($block, $ids)
{
    if (!preg_match('/\bid="([^"]*)"/', $block, $m)) return '';
    $id = epg_unesc($m[1]);
    if ($id === '' || !isset($ids[$id])) return '';
    $xml = '<channel id="' . epg_esc($id) . '">';
    if (preg_match_all('/<display-name[^>]*>([\s\S]*?)<\/display-name>/i', $block, $mm)) {
        foreach ($mm[1] as $name) {
            $name = epg_clean($name, 120);
            if ($name !== '') $xml .= '<display-name>' . epg_esc($name) . '</display-name>';
        }
    }
    if (preg_match('/<icon[^>]*\bsrc="([^"]*)"/i', $block, $mi)) {
        $src = trim(epg_unesc($mi[1]));
        if (preg_match('~^https?://~i', $src)) $xml .= '<icon src="' . epg_esc($src) . '"/>';
    }
    return $xml . '</channel>';
}

function epg_programme_block($block, $ids, $from, $to, $now, &$kept)
{
    $gt = strpos($block, '>');
    $tag = $gt === false ? $block : substr($block, 0, $gt);
    if (!preg_match('/\bchannel="([^"]*)"/', $tag, $mc)) return '';
    $ch = epg_unesc($mc[1]);
    if ($ch === '' || !isset($ids[$ch])) return '';
    if (!preg_match('/\bstart="([^"]*)"/', $tag, $ms)) return '';
    $start = epg_time($ms[1]);
    if ($start > $to) return '';
    $stopRaw = '';
    $stop = 0;
    if (preg_match('/\bstop="([^"]*)"/', $tag, $me)) {
        $stopRaw = $me[1];
        $stop = epg_time($stopRaw);
    }
    if ($stop <= $start) {
        $stop = $start + 3600;
        $stopRaw = gmdate('YmdHis', $stop) . ' +0000';
    }
    /* Передача, начавшаяся до окна, нужна: это текущий эфир (past=0
       отдаёт только «сейчас и дальше», и раньше мы её теряли). */
    if ($stop < $from) return '';

    $title = '';
    if (preg_match('/<title[^>]*>([\s\S]*?)<\/title>/i', $block, $mt)) {
        $title = epg_clean($mt[1], 300);
    }
    if ($title === '') $title = '—';
    $desc = '';
    if (preg_match('/<desc[^>]*>([\s\S]*?)<\/desc>/i', $block, $md)) {
        $desc = epg_clean($md[1], 400);
    }
    if ($desc === $title) $desc = '';
    $kept++;
    $xml = '<programme start="' . epg_esc($ms[1]) . '" stop="' . epg_esc($stopRaw) .
        '" channel="' . epg_esc($ch) . '">';
    $xml .= '<title>' . epg_esc($title) . '</title>';
    if ($desc !== '') $xml .= '<desc>' . epg_esc($desc) . '</desc>';
    return $xml . '</programme>';
}

/* Потоково читаем gzip/XML и пишем отфильтрованный XMLTV в gzip-кэш.
   Запасной путь, когда на хостинге нет SQLite. */
function epg_build($guide, &$ids, $cacheFile, &$meta,
                   $pastDays = EPG_DAY_DEFAULT, $futureDays = EPG_FUTURE_DEFAULT,
                   $names = array())
{
    $src = epg_download($guide);
    if ($src === false) return false;

    $check = @fopen($src, 'rb');
    $magic = $check ? fread($check, 8) : '';
    if ($check) fclose($check);
    /* xz на обычном хостинге нечем распаковать — просим .gz/plain */
    if (strncmp($magic, "\xfd7zXZ\x00", 6) === 0) { @unlink($src); return false; }
    $isGz = (substr($magic, 0, 2) === "\x1f\x8b");
    $in = $isGz ? @gzopen($src, 'rb') : @fopen($src, 'rb');
    if (!$in) { @unlink($src); return false; }

    $tmp = $cacheFile . '.tmp' . getmypid();
    $out = @gzopen($tmp, 'wb6');
    if (!$out) {
        if ($isGz) gzclose($in); else fclose($in);
        @unlink($src);
        return false;
    }
    gzwrite($out, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
        '<tv generator-info-name="AndrozonTV"><!-- filtered by portal -->' . "\n");

    $now = time();
    $from = $now - $pastDays * 86400;
    $to = $now + $futureDays * 86400;
    $buf = '';
    $kept = 0;
    $channels = 0;

    while (true) {
        $chunk = $isGz ? gzread($in, 262144) : fread($in, 262144);
        if ($chunk === false || $chunk === '') break;
        $buf .= $chunk;
        $pos = 0;
        while (true) {
            $c = strpos($buf, '<channel', $pos);
            $p = strpos($buf, '<programme', $pos);
            if ($c === false && $p === false) {
                $pos = max($pos, strlen($buf) - 256);
                break;
            }
            if ($c !== false && ($p === false || $c < $p)) {
                $at = $c;
                $close = '</channel>';
                $isChannel = true;
            } else {
                $at = $p;
                $close = '</programme>';
                $isChannel = false;
            }
            $e = strpos($buf, $close, $at);
            if ($e === false) { $pos = $at; break; }
            $block = substr($buf, $at, $e - $at);
            if ($isChannel) {
                $cid = '';
                if (preg_match('/\bid="([^"]*)"/', $block, $mi)) $cid = epg_unesc($mi[1]);
                if ($cid !== '' && !isset($ids[$cid]) && epg_channel_matches($block, $names)) {
                    $ids[$cid] = true;
                }
                $xml = epg_channel_block($block, $ids);
                if ($xml !== '') { gzwrite($out, $xml . "\n"); $channels++; }
            } else {
                $xml = epg_programme_block($block, $ids, $from, $to, $now, $kept);
                if ($xml !== '') gzwrite($out, $xml . "\n");
            }
            $pos = $e + strlen($close);
        }
        if ($pos > 65536) $buf = substr($buf, $pos);
    }

    if ($isGz) gzclose($in); else fclose($in);
    @unlink($src);

    gzwrite($out, '</tv>' . "\n");
    gzclose($out);

    if ($kept === 0) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $cacheFile)) {
        @unlink($tmp);
        return false;
    }
    @chmod($cacheFile, 0664);
    $meta = array(
        'at' => $now,
        'guideHash' => md5($guide),
        'channels' => $channels,
        'programmes' => $kept,
        'bytes' => @filesize($cacheFile),
    );
    return true;
}

function epg_serve($file)
{
    if (!headers_sent()) {
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: no-store, max-age=0');
        header('Access-Control-Allow-Origin: *');
    }
    readfile($file);
    exit;
}

/* ---------------- накопление в SQLite ---------------- */

function epg_db()
{
    static $db = false;
    if ($db !== false) return $db;
    $db = null;
    if (!class_exists('PDO')) return $db;
    try {
        $drivers = PDO::getAvailableDrivers();
    } catch (Exception $e) {
        return $db;
    }
    if (!in_array('sqlite', $drivers, true)) return $db;
    try {
        $file = data_dir() . '/epg.db';
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout=1500');
        $pdo->exec('PRAGMA synchronous=NORMAL');
        /* Не выполнять journal_mode и CREATE INDEX на каждом запросе TV:
           эти команды требуют schema/write lock и при нескольких клиентах
           превращали маленький SELECT в 12-секундный таймаут. */
        $schemaMarker = data_dir() . '/epg-db-schema-2';
        if (!is_file($schemaMarker)) {
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('CREATE TABLE IF NOT EXISTS prog (' .
            'guide TEXT NOT NULL, ch TEXT NOT NULL, st INTEGER NOT NULL, ' .
            'sp INTEGER NOT NULL, title TEXT, descr TEXT, PRIMARY KEY (guide, ch, st))');
        $pdo->exec('CREATE INDEX IF NOT EXISTS prog_stop ON prog (guide, sp)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS chan (' .
            'guide TEXT NOT NULL, ch TEXT NOT NULL, xml TEXT, PRIMARY KEY (guide, ch))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS chan_name (' .
            'guide TEXT NOT NULL, name TEXT NOT NULL, ch TEXT NOT NULL, ' .
            'PRIMARY KEY (guide, name, ch))');
        $pdo->exec('CREATE INDEX IF NOT EXISTS chan_name_idx ON chan_name (guide, name)');
        /* ключи имён (нормализация/транслит/скелет) — так находятся каналы,
           у которых tvg-id и display-name расходятся с гидом */
        $pdo->exec('CREATE TABLE IF NOT EXISTS chan_key (' .
            'guide TEXT NOT NULL, key TEXT NOT NULL, ch TEXT NOT NULL, ' .
            'PRIMARY KEY (guide, key, ch))');
        $pdo->exec('CREATE INDEX IF NOT EXISTS chan_key_idx ON chan_key (guide, key)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS src (' .
            'guide TEXT PRIMARY KEY, at INTEGER NOT NULL)');
        @file_put_contents($schemaMarker, "2\n", LOCK_EX);
        }
        $db = $pdo;
    } catch (Exception $e) {
        $db = null;
    }
    return $db;
}

function epg_db_src_at($db, $guide)
{
    try {
        $st = $db->prepare('SELECT at FROM src WHERE guide = ?');
        $st->execute(array($guide));
        $at = $st->fetchColumn();
        return $at ? (int)$at : 0;
    } catch (Exception $e) {
        return 0;
    }
}

/* Дополняем id каналов найденными по имени: у SD-версий часто нет tvg-id,
   и без этого программа и логотипы не совпадают с гидом. */
function epg_db_expand_ids($db, $guide, &$ids, $keys)
{
    if (!$keys) return;
    foreach (array_chunk(array_keys($keys), 300) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $db->prepare('SELECT DISTINCT ch FROM chan_key WHERE guide = ? AND key IN (' . $ph . ')');
            $st->execute(array_merge(array($guide), $chunk));
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $ch = (string)$row['ch'];
                if ($ch === '' || !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $ch)) continue;
                $ids[$ch] = true;
                if (count($ids) >= 5000) return;
            }
        } catch (Exception $e) {}
    }
}

/* Таблица ключей заполняется при первом разборе гида. Пока она пуста,
   считаем кэш устаревшим и один раз перечитываем гид после обновления. */
function epg_db_keys_ready($db, $guide)
{
    try {
        $st = $db->prepare('SELECT 1 FROM chan_key WHERE guide = ? LIMIT 1');
        $st->execute(array($guide));
        return (bool)$st->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

/* Есть ли в базе хоть одна передача нужных каналов: тогда можно отдать
   ответ сразу, а гид обновить после отправки. */
function epg_db_has($db, $guide, $ids)
{
    $now = time();
    $from = $now - EPG_KEEP_PAST;
    $to = $now + EPG_KEEP_FUTURE;
    foreach (array_chunk(array_keys($ids), 300) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $db->prepare('SELECT 1 FROM prog WHERE guide = ? AND ch IN (' . $ph . ') ' .
                'AND sp >= ? AND st <= ? LIMIT 1');
            $st->execute(array_merge(array($guide), $chunk, array($from, $to)));
            if ($st->fetchColumn()) return true;
        } catch (Exception $e) {}
    }
    return false;
}

function epg_db_prune($db)
{
    $cron = defined('ANDROZON_EPG_CRON') && ANDROZON_EPG_CRON;
    if (!$cron && mt_rand(1, 10) !== 1) return;
    $now = time();
    $oldSource = $now - 30 * 86400;
    try {
        /* Жёсткое окно не позволяет новой базе снова вырасти до гигабайтов. */
        $db->prepare('DELETE FROM prog WHERE sp < ? OR st > ?')
            ->execute(array($now - EPG_KEEP_PAST - 86400, $now + EPG_KEEP_FUTURE + 86400));
        foreach (array('prog', 'chan', 'chan_name', 'chan_key') as $table) {
            $db->prepare('DELETE FROM ' . $table . ' WHERE guide IN (SELECT guide FROM src WHERE at < ?)')
                ->execute(array($oldSource));
        }
        $db->prepare('DELETE FROM src WHERE at < ?')->execute(array($oldSource));
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $db->exec('PRAGMA optimize');
    } catch (Exception $e) {}
}

/* Скачиваем гид и дописываем передачи в базу. Старое не стираем: так за
   несколько дней накапливается 14-дневная история, даже если провайдер
   отдаёт только 1–2 дня назад. Сохраняем все каналы гида в SQLite за один
   проход: тогда запрос программы/архива любого отдельного канала отдаётся
   мгновенно из базы без повторного скачивания 80 МБ XMLTV. */
function epg_db_ingest($db, $guide, &$ids, $names = array())
{
    $src = epg_download($guide);
    if ($src === false) return false;

    $check = @fopen($src, 'rb');
    $magic = $check ? fread($check, 8) : '';
    if ($check) fclose($check);
    if (strncmp($magic, "\xfd7zXZ\x00", 6) === 0) { @unlink($src); return false; }
    $isGz = (substr($magic, 0, 2) === "\x1f\x8b");
    $in = $isGz ? @gzopen($src, 'rb') : @fopen($src, 'rb');
    if (!$in) { @unlink($src); return false; }

    $now = time();
    $from = $now - EPG_KEEP_PAST;
    $to = $now + EPG_KEEP_FUTURE;
    $kept = 0;
    /* Не индексируем весь многогигабайтный гид. После блока <channel> ids уже
       дополнены совпадениями по имени, поэтому сохраняем программы только
       каналов данного плейлиста. Это удерживает Hostinger в лимитах CPU/RAM. */

    try {
        $db->beginTransaction();
        $stmtP = $db->prepare('INSERT OR REPLACE INTO prog ' .
            '(guide, ch, st, sp, title, descr) VALUES (?, ?, ?, ?, ?, ?)');
        $stmtC = $db->prepare('INSERT OR REPLACE INTO chan (guide, ch, xml) VALUES (?, ?, ?)');
        $stmtN = $db->prepare('INSERT OR IGNORE INTO chan_name (guide, name, ch) VALUES (?, ?, ?)');
        $stmtK = $db->prepare('INSERT OR IGNORE INTO chan_key (guide, key, ch) VALUES (?, ?, ?)');
    } catch (Exception $e) {
        if ($isGz) gzclose($in); else fclose($in);
        @unlink($src);
        return false;
    }

    $buf = '';
    while (true) {
        $chunk = $isGz ? gzread($in, 262144) : fread($in, 262144);
        if ($chunk === false || $chunk === '') break;
        $buf .= $chunk;
        $pos = 0;
        while (true) {
            $c = strpos($buf, '<channel', $pos);
            $p = strpos($buf, '<programme', $pos);
            if ($c === false && $p === false) {
                $pos = max($pos, strlen($buf) - 256);
                break;
            }
            if ($c !== false && ($p === false || $c < $p)) {
                $at = $c; $close = '</channel>'; $isChannel = true;
            } else {
                $at = $p; $close = '</programme>'; $isChannel = false;
            }
            $e = strpos($buf, $close, $at);
            if ($e === false) { $pos = $at; break; }
            $block = substr($buf, $at, $e - $at);
            try {
                if ($isChannel) {
                    $cid = '';
                    if (preg_match('/\bid="([^"]*)"/', $block, $mi)) $cid = epg_unesc($mi[1]);
                    if ($cid !== '') {
                        /* имена запоминаем для всех каналов: следующий запрос
                           найдёт по ним id даже без tvg-id в плейлисте */
                        $ck = array();
                        foreach (epg_channel_names($block) as $cname) {
                            $nn = epg_norm_name($cname);
                            if ($nn !== '') {
                                try { $stmtN->execute(array($guide, $nn, $cid)); } catch (Exception $eN) {}
                            }
                            foreach (epg_name_keys($cname) as $k) $ck[$k] = true;
                        }
                        foreach ($ck as $k => $unused) {
                            try { $stmtK->execute(array($guide, $k, $cid)); } catch (Exception $eK) {}
                        }
                        if (!isset($ids[$cid])) {
                            foreach ($ck as $k => $unused) {
                                if (isset($names[$k])) { $ids[$cid] = true; break; }
                            }
                        }
                        $xml = epg_channel_block($block, array($cid => true));
                        if ($xml !== '') $stmtC->execute(array($guide, $cid, $xml));
                    }
                } else {
                    $pdata = epg_programme_data($block, $ids, $from, $to);
                    if ($pdata) {
                        $stmtP->execute(array($guide, $pdata['ch'], $pdata['st'],
                            $pdata['sp'], $pdata['title'], $pdata['descr']));
                        $kept++;
                    }
                }
            } catch (Exception $eRow) {}
            $pos = $e + strlen($close);
        }
        if ($pos > 65536) $buf = substr($buf, $pos);
    }

    if ($isGz) gzclose($in); else fclose($in);
    @unlink($src);

    try {
        $db->prepare('INSERT OR REPLACE INTO src (guide, at) VALUES (?, ?)')
            ->execute(array($guide, time()));
        $db->commit();
    } catch (Exception $e) {
        try { $db->rollBack(); } catch (Exception $e2) {}
        return false;
    }
    epg_db_prune($db);
    return $kept > 0;
}

/* Собираем XMLTV из базы за нужное окно. Для списка каналов — 2 дня,
   для одного канала — до 14 дней. */
function epg_db_output($db, $guide, $ids, $pastDays, $futureDays)
{
    $now = time();
    $from = $now - $pastDays * 86400;
    $to = $now + $futureDays * 86400;
    $idList = array_keys($ids);
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
        '<tv generator-info-name="AndrozonTV"><!-- server archive -->' . "\n";

    foreach (array_chunk($idList, 300) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $db->prepare('SELECT xml FROM chan WHERE guide = ? AND ch IN (' . $ph . ')');
            $st->execute(array_merge(array($guide), $chunk));
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['xml'])) $xml .= $row['xml'] . "\n";
            }
        } catch (Exception $e) {}
    }

    foreach (array_chunk($idList, 300) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $db->prepare('SELECT ch, st, sp, title, descr FROM prog ' .
                'WHERE guide = ? AND ch IN (' . $ph . ') AND sp >= ? AND st <= ? ' .
                'ORDER BY ch, st');
            $args = array_merge(array($guide), $chunk, array($from, $to));
            $st->execute($args);
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $xml .= '<programme start="' . gmdate('YmdHis', (int)$row['st']) . ' +0000"' .
                    ' stop="' . gmdate('YmdHis', (int)$row['sp']) . ' +0000"' .
                    ' channel="' . epg_esc($row['ch']) . '">';
                $xml .= '<title>' . epg_esc($row['title']) . '</title>';
                if ($row['descr'] !== '' && $row['descr'] !== null) {
                    $xml .= '<desc>' . epg_esc($row['descr']) . '</desc>';
                }
                $xml .= '</programme>' . "\n";
            }
        } catch (Exception $e) {}
    }

    $xml .= '</tv>' . "\n";
    return gzencode($xml, 6);
}

/* Отдаём ответ. Если передан $after, сначала закрываем запрос для клиента
   (fastcgi_finish_request), потом выполняем фоновое обновление гида. */
function epg_db_serve($gz, $after = null)
{
    if (!headers_sent()) {
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . strlen($gz));
        header('Cache-Control: no-store, max-age=0');
        header('Access-Control-Allow-Origin: *');
    }
    echo $gz;

    if ($after === null) exit;

    @ignore_user_abort(true);
    while (@ob_get_level() > 0) @ob_end_flush();
    @flush();
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
    try { $after(); } catch (Exception $e) {}
    exit;
}

/* Компактный now/next JSON: телевизор передаёт массив своих каналов
   [{key,name,ids:[...]}], сервер сопоставляет каждый с индексированной SQLite.
   Исходный XMLTV и многодневная история на телевизор не отправляются. */
function epg_db_now_rows($db, $guide, $channels)
{
    $now = time();
    $from = $now - 6 * 3600;
    $to = $now + 32 * 3600;
    $out = array(); $wanted = array(); $rows = array();
    foreach ($channels as $row) {
        if (!is_array($row)) continue;
        $key = substr((string)($row['key'] ?? ''), 0, 160);
        if ($key === '') continue;
        $ids = array();
        foreach ((array)($row['ids'] ?? array()) as $id) {
            $id = trim((string)$id);
            if ($id !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id)) {
                $ids[$id] = true; $wanted[$id] = true;
            }
        }
        if ($ids) $rows[] = array('key' => $key, 'ids' => array_keys($ids));
    }

    /* Выполняется cron, не телевизором: сохраняем расписание на 32 часа.
       При старте PHP фильтрует готовый JSON до now/next без SQLite. */
    $current = array();
    foreach (array_chunk(array_keys($wanted), 300) as $chunk) {
        if (!$chunk) continue;
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $q = $db->prepare('SELECT ch, st, sp, title FROM prog WHERE guide = ? ' .
                'AND ch IN (' . $ph . ') AND sp > ? AND st < ? ORDER BY ch, st');
            $q->execute(array_merge(array($guide), $chunk, array($from, $to)));
            while ($p = $q->fetch(PDO::FETCH_ASSOC)) {
                $id = (string)$p['ch'];
                if (!isset($current[$id])) $current[$id] = array();
                if (count($current[$id]) < 48) $current[$id][] = array(
                    'start' => (int)$p['st'], 'stop' => (int)$p['sp'],
                    'title' => (string)$p['title']);
            }
        } catch (Exception $e) {}
    }
    foreach ($rows as $row) {
        foreach ($row['ids'] as $id) if (isset($current[$id])) {
            $out[$row['key']] = array('channel' => $id, 'icon' => '',
                'programmes' => $current[$id]);
            break;
        }
    }
    return $out;
}

/* Компактный now/next из обычного файлового кэша. Это запасной путь для
   дешёвых хостингов без PDO SQLite: приложение всё равно получает JSON,
   а не большой XMLTV. */
function epg_now_from_cache($file, $channels)
{
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') return array();
    if (substr($raw, 0, 2) === "\x1f\x8b") {
        $xml = @gzdecode($raw);
        if ($xml === false) return array();
    } else $xml = $raw;
    unset($raw);

    $byId = array();
    $byName = array();
    if (preg_match_all('/<channel\b[^>]*\bid="([^"]+)"[^>]*>[\s\S]*?<\/channel>/i', $xml, $cm)) {
        foreach ($cm[0] as $i => $block) {
            $id = epg_unesc($cm[1][$i]);
            $icon = '';
            if (preg_match('/<icon[^>]+src="([^"]+)"/i', $block, $im)) $icon = epg_unesc($im[1]);
            $byId[$id] = array('icon' => $icon);
            foreach (epg_channel_names($block) as $name) {
                foreach (epg_name_keys($name) as $key) if (!isset($byName[$key])) $byName[$key] = $id;
            }
        }
    }
    $now = time();
    $programmes = array();
    if (preg_match_all('/<programme\b([^>]*)>([\s\S]*?)<\/programme>/i', $xml, $pm, PREG_SET_ORDER)) {
        foreach ($pm as $m) {
            if (!preg_match('/\bchannel="([^"]+)"/i', $m[1], $ci) ||
                !preg_match('/\bstart="([^"]+)"/i', $m[1], $si) ||
                !preg_match('/\bstop="([^"]+)"/i', $m[1], $ei)) continue;
            $id = epg_unesc($ci[1]);
            $start = epg_time($si[1]); $stop = epg_time($ei[1]);
            if ($stop <= $now || $start > $now + 86400) continue;
            $title = '';
            if (preg_match('/<title[^>]*>([\s\S]*?)<\/title>/i', $m[2], $ti)) $title = epg_clean($ti[1], 300);
            $programmes[$id][] = array('start' => $start, 'stop' => $stop, 'title' => $title);
        }
    }
    unset($xml);

    $out = array();
    foreach ($channels as $row) {
        if (!is_array($row)) continue;
        $key = substr((string)($row['key'] ?? ''), 0, 160);
        if ($key === '') continue;
        $id = '';
        foreach ((array)($row['ids'] ?? array()) as $candidate) {
            $candidate = (string)$candidate;
            if (isset($programmes[$candidate])) { $id = $candidate; break; }
        }
        if ($id === '') foreach (epg_name_keys((string)($row['name'] ?? '')) as $nk) {
            if (isset($byName[$nk]) && isset($programmes[$byName[$nk]])) { $id = $byName[$nk]; break; }
        }
        if ($id === '') continue;
        usort($programmes[$id], function ($a, $b) { return $a['start'] - $b['start']; });
        $list = array_slice($programmes[$id], 0, 2);
        $out[$key] = array('channel' => $id, 'icon' => (string)($byId[$id]['icon'] ?? ''), 'programmes' => $list);
    }
    return $out;
}

/* Суточный snapshot хранит расписание, но телевизору отдаём только актуальную
   и следующую передачи. Фильтрация маленького JSON не касается SQLite. */
function epg_schedule_now($data)
{
    $now = time();
    foreach ((array)($data['channels'] ?? array()) as $key => $row) {
        $keep = array();
        foreach ((array)($row['programmes'] ?? array()) as $p) {
            if ((int)($p['stop'] ?? 0) <= $now) continue;
            $keep[] = $p;
            if (count($keep) >= 2) break;
        }
        if ($keep) $data['channels'][$key]['programmes'] = $keep;
        else unset($data['channels'][$key]);
    }
    $data['updated'] = $now;
    $data['storage'] = 'daily-snapshot';
    return $data;
}

function epg_global_schedule_write($source, $rows)
{
    if ($source === '' || !$rows) return;
    $dir = data_dir() . '/epg-now';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $file = $dir . '/' . md5($source) . '.json';
    $lock = @fopen($file . '.lock', 'c');
    if ($lock) @flock($lock, LOCK_EX);
    $saved = json_read($file, array('channels' => array()));
    if (!isset($saved['channels']) || !is_array($saved['channels'])) $saved['channels'] = array();
    foreach ($rows as $row) {
        $id = (string)($row['channel'] ?? '');
        if ($id !== '' && !empty($row['programmes'])) $saved['channels'][$id] = $row['programmes'];
    }
    $saved['schema'] = 1;
    $saved['updated'] = time();
    json_write($file, $saved);
    if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
}

function epg_now_serve($data, $after = null)
{
    $data['ok'] = true;
    if (empty($data['updated'])) $data['updated'] = time();
    /* Успешный compact-ответ становится статическим снимком. Телевизоры
       получают его мгновенно даже при временно недоступном XMLTV. */
    $snapshot = $GLOBALS['EPG_NOW_SNAPSHOT_FILE'] ?? '';
    if ($snapshot !== '' && empty($GLOBALS['EPG_NOW_DONT_SAVE']) && !empty($data['channels'])) {
        if (defined('ANDROZON_EPG_CRON') && ANDROZON_EPG_CRON) $data['schema'] = 2;
        elseif (empty($data['schema'])) $data['schema'] = 1;
        json_write($snapshot, $data);
    }
    $raw = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    header('Access-Control-Allow-Origin: *');
    header('Content-Length: ' . strlen($raw));
    echo $raw;
    if ($after === null) exit;
    while (@ob_get_level() > 0) @ob_end_flush();
    @flush();
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
    try { $after(); } catch (Exception $e) {}
    exit;
}

/* ---------------- запрос ---------------- */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$mac = norm_mac($_POST['mac'] ?? $_GET['mac'] ?? '');
$devId = norm_mac($_POST['id'] ?? $_GET['id'] ?? '');
if ($mac === '' && $devId === '') epg_error(400, 'bad_mac');

$dev = device_resolve($mac, $devId);
if (!$dev) epg_error(404, 'not_found');
if ((string)($dev['status'] ?? 'active') !== 'active') epg_error(403, 'paused');

$mode = (string)($_POST['mode'] ?? $_GET['mode'] ?? '');
$nowChannels = array();
if ($mode === 'now' || $mode === 'visible') {
    $decoded = json_decode((string)($_POST['channels'] ?? ''), true);
    $limit = $mode === 'visible' ? 20 : 2000;
    if (is_array($decoded)) $nowChannels = array_slice($decoded, 0, $limit);
}

$rawIds = (string)($_POST['ids'] ?? $_GET['ids'] ?? '');
$parts = preg_split('/[,;\s]+/', $rawIds);
$ids = array();
foreach ($parts as $part) {
    $id = trim($part);
    if ($id === '' || !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id)) continue;
    $ids[$id] = true;
    if (count($ids) >= 5000) break;
}
if ($mode === 'now' || $mode === 'visible') {
    foreach ($nowChannels as $row) {
        if (!is_array($row)) continue;
        foreach ((array)($row['ids'] ?? array()) as $id) {
            $id = trim((string)$id);
            if ($id !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id)) $ids[$id] = true;
        }
    }
}
if (!$ids && !(($mode === 'now' || $mode === 'visible') && $nowChannels)) epg_error(400, 'bad_ids');

$namesRaw = (string)($_POST['names'] ?? $_GET['names'] ?? '');
if ($mode === 'now' || $mode === 'visible') {
    foreach ($nowChannels as $row) if (is_array($row)) $namesRaw .= "\n" . (string)($row['name'] ?? '');
}
$names = epg_names_set($namesRaw);

$profile = isset($dev['profile']) && is_array($dev['profile']) ? $dev['profile'] : array();
$source = trim((string)($_POST['source'] ?? $_GET['source'] ?? ''));

if ($mode === 'now') {
    $snapDir = data_dir() . '/epg-snapshots';
    $reqDir = $snapDir . '/requests';
    if (!is_dir($reqDir)) @mkdir($reqDir, 0775, true);
    /* Одинаковый плейлист/пакет делит один статический снимок между всеми
       телевизорами — 1000 клиентов не создают 1000 копий и обработок. */
    $snapshotKey = md5($source . '|' . (string)($_POST['channels'] ?? ''));
    $snapshotFile = $snapDir . '/' . $snapshotKey . '.json';
    $GLOBALS['EPG_NOW_SNAPSHOT_FILE'] = $snapshotFile;
    $forceRefresh = defined('ANDROZON_EPG_CRON') && ANDROZON_EPG_CRON;
    if (!$forceRefresh && is_file($snapshotFile)) {
        $saved = json_read($snapshotFile, array());
        /* Schema 2 содержит расписание на 32 часа: каждый запуск вычисляет
           now/next из файла, никогда не открывая SQLite. */
        if ((int)($saved['schema'] ?? 0) === 2 && !empty($saved['channels']) &&
            time() - (int)($saved['updated'] ?? 0) < 30 * 3600) {
            $GLOBALS['EPG_NOW_DONT_SAVE'] = true;
            epg_now_serve(epg_schedule_now($saved));
        }
    }
    if (!$forceRefresh) {
        json_write($reqDir . '/' . $snapshotKey . '.json', array(
            'mac' => $mac, 'id' => $devId, 'source' => $source,
            'ids' => (string)($_POST['ids'] ?? ''),
            'channels' => (string)($_POST['channels'] ?? '')
        ));
        /* Первый запуск лишь регистрирует рецепт. Никакой клиент Sharavoz не
           платит минутой ожидания SQLite — файл подготовит cron. */
        if (preg_match('~^https?://(?:[^/]+\.)?link-pile\.ch/iptv/p/~i', $source)) {
            epg_now_serve(array('channels' => array(), 'storage' => 'daily-snapshot-pending'));
        }
    }
}

$fallbackGuide = (string)($_POST['fallback'] ?? $_GET['fallback'] ?? '') === '1';
if ($fallbackGuide && !preg_match('~^https?://(?:[^/]+\.)?link-pile\.ch/iptv/p/~i', $source)) {
    /* Второй уровень только для каналов, отсутствующих в родном url-tvg.
       Клиент сначала применяет M3U/его XMLTV и никогда не заменяет найденное. */
    $portalSettings = settings_load();
    $guide = trim((string)($portalSettings['epg_url'] ?? ''));
    if ($guide === '') $guide = 'http://epg.one/pp.xml.gz';
} else {
    $guide = epg_discover($profile, $source);
}
if ($guide === '') epg_error(404, 'no_guide');

$pastDays = epg_past_days($ids, $_POST['past'] ?? $_GET['past'] ?? null);
$futureDays = epg_future_days($_POST['future'] ?? $_GET['future'] ?? null);

/* ---------------- база с накоплением ---------------- */

$db = epg_db();
if ($db) {
    /* Visible использует только точные tvg-id. Выполняем этот путь до поиска
       имён, проверки freshness и любых обслуживающих запросов базы. */
    if ($mode === 'visible') {
        $visible = array('channels' => epg_db_now_rows($db, $guide, $nowChannels),
            'storage' => 'visible-exact');
        epg_now_serve(epg_schedule_now($visible));
    }

    epg_db_expand_ids($db, $guide, $ids, $names);
    $lockFile = epg_cache_dir() . '/db-' . md5($guide) . '.lock';
    $srcAt = epg_db_src_at($db, $guide);
    $fresh = $srcAt > 0 && (time() - $srcAt < EPG_CACHE_TTL);
    $keysReady = epg_db_keys_ready($db, $guide);

    if ($mode === 'now') {
        $isSharavozSource = (bool)preg_match('~^https?://(?:[^/]+\.)?link-pile\.ch/iptv/p/~i', $source);
        if (!empty($forceRefresh)) {
            /* Первый record данного guide обновляет XMLTV; остальные устройства
               используют уже свежую общую SQLite-базу и лишь пишут свой снимок. */
            if ($srcAt <= 0 || time() - $srcAt > 20 * 3600) {
                $cronLock = @fopen($lockFile, 'c');
                if ($cronLock) @flock($cronLock, LOCK_EX);
                $again = epg_db_src_at($db, $guide);
                if ($again <= 0 || time() - $again > 20 * 3600) epg_db_ingest($db, $guide, $ids, $names);
                if ($cronLock) { @flock($cronLock, LOCK_UN); @fclose($cronLock); }
            }
            $cronRows = epg_db_now_rows($db, $guide, $nowChannels);
            if ($isSharavozSource) epg_global_schedule_write($source, $cronRows);
            epg_now_serve(array('channels' => $cronRows, 'storage' => 'snapshot-cron'));
        }
        $rows = $srcAt > 0 ? epg_db_now_rows($db, $guide, $nowChannels) : array();
        if ($rows) {
            if (!$fresh || !$keysReady) {
                $lock = @fopen($lockFile, 'c');
                if (!$lock || @flock($lock, LOCK_EX | LOCK_NB)) {
                    epg_now_serve(array('channels' => $rows), function () use ($db, $guide, $ids, $names, $lock) {
                        epg_db_ingest($db, $guide, $ids, $names);
                        if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
                    });
                }
                if ($lock) fclose($lock);
            }
            epg_now_serve(array('channels' => $rows));
        }
        /* На телевизоре Sharavoz никогда не ждём скачивания 100+ MB XMLTV.
           Пустой cold miss возвращается сразу, а PHP продолжает один общий
           прогрев после закрытия ответа. Следующие клиенты используют SQLite. */
        if ($isSharavozSource && empty($forceRefresh)) {
            $lock = @fopen($lockFile, 'c');
            if ($lock && @flock($lock, LOCK_EX | LOCK_NB)) {
                epg_now_serve(array('channels' => array(), 'storage' => 'snapshot-miss'),
                    function () use ($db, $guide, $ids, $names, $nowChannels, $snapshotFile, $lock) {
                        if (epg_db_ingest($db, $guide, $ids, $names)) {
                            $ready = array('ok' => true, 'updated' => time(),
                                'storage' => 'snapshot-built',
                                'channels' => epg_db_now_rows($db, $guide, $nowChannels));
                            if (!empty($ready['channels'])) json_write($snapshotFile, $ready);
                        }
                        @flock($lock, LOCK_UN); @fclose($lock);
                    });
            }
            if ($lock) @fclose($lock);
            epg_now_serve(array('channels' => array(), 'storage' => 'snapshot-warming'));
        }

        /* Обычные небольшие источники разрешено прогреть синхронно один раз. */
        $lock = @fopen($lockFile, 'c');
        if ($lock) @flock($lock, LOCK_EX);
        if (!$rows) epg_db_ingest($db, $guide, $ids, $names);
        if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
        epg_now_serve(array('channels' => epg_db_now_rows($db, $guide, $nowChannels)));
    }

    if ($srcAt > 0 && $fresh && $keysReady) {
        epg_db_serve(epg_db_output($db, $guide, $ids, $pastDays, $futureDays));
    }

    if ($srcAt > 0 && epg_db_has($db, $guide, $ids)) {
        /* архив уже есть — отдаём сразу. Гид перечитываем в фоне только
           когда истёк TTL или новая таблица ключей ещё не заполнена. */
        $gz = epg_db_output($db, $guide, $ids, $pastDays, $futureDays);
        if (!$fresh || !$keysReady) {
            $lock = @fopen($lockFile, 'c');
            if (!$lock || @flock($lock, LOCK_EX | LOCK_NB)) {
                epg_db_serve($gz, function () use ($db, $guide, $ids, $names, $lock) {
                    epg_db_ingest($db, $guide, $ids, $names);
                    if ($lock) {
                        @flock($lock, LOCK_UN);
                        @fclose($lock);
                    }
                });
            }
            if ($lock) fclose($lock);
        }
        epg_db_serve($gz);
    }

    /* данных ещё нет (холодный старт или истёк TTL без совпадений) — качаем один раз под общим замком */
    $lock = @fopen($lockFile, 'c');
    if ($lock) @flock($lock, LOCK_EX);
    $srcAtAfter = epg_db_src_at($db, $guide);
    if ($srcAtAfter > 0 && (time() - $srcAtAfter < EPG_CACHE_TTL) && epg_db_keys_ready($db, $guide)) {
        epg_db_expand_ids($db, $guide, $ids, $names);
        $gz = epg_db_output($db, $guide, $ids, $pastDays, $futureDays);
        if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
        epg_db_serve($gz);
    }
    $ok = epg_db_ingest($db, $guide, $ids, $names);
    if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
    if ($ok) {
        epg_db_expand_ids($db, $guide, $ids, $names);
        epg_db_serve(epg_db_output($db, $guide, $ids, $pastDays, $futureDays));
    }
    /* база недоступна/гид не скачался — ниже старый путь через файловый кэш */
}

/* ---------------- запасной путь: файловый кэш ---------------- */

$idList = array_keys($ids);
sort($idList, SORT_STRING);
$cacheKey = md5($guide . '|' . $pastDays . '|' . $futureDays . '|' .
    implode(',', $idList) . '|' . implode(',', array_keys($names)));
$cacheFile = epg_cache_dir() . '/' . $cacheKey . '.xml.gz';
$metaFile = $cacheFile . '.json';

$fresh = is_file($cacheFile) && (time() - (int)@filemtime($cacheFile) < EPG_CACHE_TTL);
if ($fresh) {
    if ($mode === 'now') epg_now_serve(array('channels' => epg_now_from_cache($cacheFile, $nowChannels), 'storage' => 'file'));
    epg_serve($cacheFile);
}

if (mt_rand(1, 20) === 1) epg_prune();

$lock = @fopen($cacheFile . '.lock', 'c');
if ($lock) @flock($lock, LOCK_EX);

/* пока строили, кэш мог появиться */
if (is_file($cacheFile) && (time() - (int)@filemtime($cacheFile) < EPG_CACHE_TTL)) {
    if ($lock) { @flock($lock, LOCK_UN); fclose($lock); }
    if ($mode === 'now') epg_now_serve(array('channels' => epg_now_from_cache($cacheFile, $nowChannels), 'storage' => 'file'));
    epg_serve($cacheFile);
}

$meta = array();
$ok = epg_build($guide, $ids, $cacheFile, $meta, $pastDays, $futureDays, $names);
if ($ok) json_write($metaFile, $meta);

if ($lock) { @flock($lock, LOCK_UN); fclose($lock); }

if (!$ok) {
    /* старая версия кэша лучше, чем ничего */
    if (is_file($cacheFile) && time() - (int)@filemtime($cacheFile) < 2 * 86400) {
        if ($mode === 'now') epg_now_serve(array('channels' => epg_now_from_cache($cacheFile, $nowChannels), 'storage' => 'file-stale'));
        epg_serve($cacheFile);
    }
    epg_error(502, 'build_failed');
}
if ($mode === 'now') epg_now_serve(array('channels' => epg_now_from_cache($cacheFile, $nowChannels), 'storage' => 'file'));
epg_serve($cacheFile);
