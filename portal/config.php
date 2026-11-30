<?php
/*
 * Настройки портала AndrozonTV.
 *
 * Пароль администратора задаётся при первом входе и хранится в data/admin.json.
 * Если нужно задать его заранее — впишите хеш password_hash() в admin_hash.
 * Ключ TMDB можно вписать здесь или в панели (раздел «Настройки»).
 */

return array(
    'app_name' => 'AndrozonTV',
    'timezone' => 'Europe/Berlin',
    'data_dir' => __DIR__ . '/data',

    'admin_user' => 'admin',
    'admin_hash' => '',

    'tmdb_key' => '',

    /* Обновления: версия, ссылка на пакет и примечания (можно менять в панели). */
    'latest_version' => '1.5.23',
    'update_url' => '',
    'update_notes' => '',
);
