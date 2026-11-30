<?php
/*
 * Прокси TMDB. Ключ API хранится на сервере и в приложение не попадает.
 * GET /tmdb.php?q=Название&year=2019&type=movie&lang=de
 *
 * Ответ: {"found":true,"title":"...","overview":"...","rating":"7.4",
 *         "poster":"https://image.tmdb.org/...","year":"2019","genres":["..."]}
 */

require __DIR__ . '/lib.php';

$q = trim((string)($_GET['q'] ?? ''));
$year = trim((string)($_GET['year'] ?? ''));
$type = (($_GET['type'] ?? 'movie') === 'tv') ? 'tv' : 'movie';
$lang = (string)($_GET['lang'] ?? 'ru');

if ($q === '') {
    json_out(array('found' => false));
}
if (tmdb_key() === '') {
    json_out(array('found' => false, 'error' => 'no_api_key'));
}

json_out(tmdb_lookup($q, $year, $type, $lang));
