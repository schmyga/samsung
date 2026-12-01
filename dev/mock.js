/* Мок-провайдер и мок-портал для разработки в браузере. В приложение не входит.
   index-dev.html                — портал выдаёт настройки, сразу открывается браузер
   index-dev.html?mock=wait      — портал устройство не знает, виден экран ожидания MAC
   index-dev.html?mock=paused    — устройство на паузе: экран «обратитесь к провайдеру»
   index-dev.html?mock=deleted   — портал удалил устройство: то же сообщение (нужен кэш профиля)
   index-dev.html?mock=m3u       — M3U-профиль: два плейлиста и медиатека с логином
   index-dev.html?mock=media24   — Xtream-ТВ и видеотека Media24 (/json/c, много категорий)
   index-dev.html?mock=edem      — EDEM: M3U-эфир и видеотека /api/v1 со своим ключом
   index-dev.html?mock=cleared   — портал очистил плейлисты: ТВ должен вернуться к активации
   index-dev.html?mock=liveonly  — только ТВ-плейлист: вкладок «Фильмы»/«Сериалы» быть не должно
   index-dev.html?mock=update    — портал сообщает о новой версии 1.5.23
   index-dev.html?reset=1        — очистить локальные данные перед запуском
   То же через sessionStorage, если браузер/инструмент срезает ?query#hash:
   androzontv.mockWait=1, mockPaused=1, mockDeleted=1, mockM3U=1, mockMedia24=1,
   mockEdem=1, mockUpdate=1 (и перезагрузка).
*/
(function () {
    'use strict';

    var U = window.U;
    var HOST = 'http://mock.local:8080';
    var M3U_HOST = 'http://mock.local';
    var M24_HOST = 'https://app.media24.cc/vportal/';
    var M24J_HOST = 'https://app.media24.cc/json/c/';
    var PORTAL = 'https://iptv.androzon.de';
    var q = String(location.search || '') + String(location.hash || '');
    var FORCE_WAIT = q.indexOf('mock=wait') >= 0;
    var PAUSED_MODE = q.indexOf('mock=paused') >= 0;
    var DELETED_MODE = q.indexOf('mock=deleted') >= 0;
    var M3U_MODE = q.indexOf('mock=m3u') >= 0;
    var M24_MODE = q.indexOf('mock=media24') >= 0;
    var EDEM_MODE = q.indexOf('mock=edem') >= 0;
    var CLEARED_MODE = q.indexOf('mock=cleared') >= 0;
    var LIVE_ONLY_MODE = q.indexOf('mock=liveonly') >= 0;
    var UPDATE_MODE = q.indexOf('mock=update') >= 0;
    var EDEM_API = 'http://mock.local:8080/api/v1/';
    var VOD_USER = 'demo';
    var VOD_PASS = 'secret';

    try {
        if (sessionStorage.getItem('androzontv.mockWait') === '1') FORCE_WAIT = true;
        if (sessionStorage.getItem('androzontv.mockPaused') === '1') PAUSED_MODE = true;
        if (sessionStorage.getItem('androzontv.mockDeleted') === '1') DELETED_MODE = true;
        if (sessionStorage.getItem('androzontv.mockM3U') === '1') M3U_MODE = true;
        if (sessionStorage.getItem('androzontv.mockMedia24') === '1') M24_MODE = true;
        if (sessionStorage.getItem('androzontv.mockEdem') === '1') EDEM_MODE = true;
        if (sessionStorage.getItem('androzontv.mockUpdate') === '1') UPDATE_MODE = true;
    } catch (e0) {}

    if (q.indexOf('reset=1') >= 0 || FORCE_WAIT) {
        try {
            var keys = [];
            for (var i = 0; i < localStorage.length; i++) {
                var k = localStorage.key(i);
                if (k && k.indexOf('androzontv.') === 0) keys.push(k);
            }
            for (var j = 0; j < keys.length; j++) localStorage.removeItem(keys[j]);
        } catch (e) {}
    }

    function b64(s) {
        try { return btoa(unescape(encodeURIComponent(s))); } catch (e) { return s; }
    }

    function poster(text, color, w, h) {
        var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + h + '">' +
            '<rect width="' + w + '" height="' + h + '" rx="8" fill="' + color + '"/>' +
            '<text x="' + (w / 2) + '" y="' + (h / 2 + 10) + '" font-size="' + Math.round(w / 4) +
            '" fill="#ffffff" text-anchor="middle" font-family="sans-serif" opacity="0.9">' + text + '</text></svg>';
        return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    }

    var COLORS = ['#2b4a7d', '#7d2b4a', '#2b7d5a', '#7d5a2b', '#4a2b7d', '#7d2b2b'];

    var LIVE_CATS = [
        { category_id: '1', category_name: 'Общие' },
        { category_id: '2', category_name: 'Кино' },
        { category_id: '3', category_name: 'Спорт' },
        { category_id: '4', category_name: 'Новости' },
        { category_id: '5', category_name: 'Детям' },
        { category_id: '6', category_name: 'Музыка' }
    ];

    function channelName(i) {
        var base = ['Первый', 'Россия', 'НТВ', 'СТС', 'ТНТ', 'Культура', 'Матч', 'Пятница',
            'Карусель', 'Мир', 'Звезда', 'РБК'];
        return base[i % base.length] + ' ' + (Math.floor(i / 12) + 1);
    }

    function liveStreams() {
        var out = [];
        for (var i = 1; i <= 120; i++) {
            out.push({
                num: i,
                name: channelName(i - 1),
                stream_id: i,
                stream_icon: poster(String(i), COLORS[i % COLORS.length], 96, 96),
                category_id: String((i % 6) + 1),
                tv_archive: i % 3 === 0 ? 1 : 0,
                tv_archive_duration: i % 3 === 0 ? 7 : 0,
                epg_channel_id: 'ch' + i
            });
        }
        return out;
    }

    var MOVIE_CATS = [
        { category_id: '10', category_name: 'Новинки' },
        { category_id: '11', category_name: 'Боевики' },
        { category_id: '12', category_name: 'Комедии' },
        { category_id: '13', category_name: 'Драмы' },
        { category_id: '14', category_name: 'Детям' },
        { category_id: '15', category_name: 'Документальные' }
    ];

    var MOVIE_NAMES = ['Тёмная вода', 'Последний рейс', 'Северный ветер', 'Стеклянный дом',
        'Тихий океан', 'Красная линия', 'Ночной город', 'Второй шанс', 'Белый шум', 'Далёкий свет'];

    function vodStreams() {
        var out = [];
        for (var i = 1; i <= 180; i++) {
            out.push({
                stream_id: 1000 + i,
                name: MOVIE_NAMES[i % MOVIE_NAMES.length] + ' (' + (2000 + (i % 25)) + ')',
                stream_icon: poster(String(i), COLORS[(i + 2) % COLORS.length], 160, 240),
                category_id: String(10 + (i % 6)),
                container_extension: 'mp4',
                rating: (6 + (i % 4)) + '.' + (i % 10),
                /* свежие — последними, как их докладывает провайдер */
                added: Math.floor((Date.now() - (200 - i) * 3600000) / 1000)
            });
        }
        return out;
    }

    function seriesList() {
        var out = [];
        /* «Инга»: свежее поступление провайдера — в новых с NEW-значком */
        out.push({
            series_id: 5099,
            name: 'Инга',
            cover: poster('INGA2', COLORS[3 % COLORS.length], 160, 240),
            category_id: '10',
            plot: 'Свежий сериал от провайдера.',
            rating: '8.0',
            last_modified: Math.floor((Date.now() - 6 * 3600000) / 1000)
        });
        for (var i = 1; i <= 60; i++) {
            out.push({
                series_id: 5000 + i,
                name: 'Сериал «' + MOVIE_NAMES[i % MOVIE_NAMES.length] + '»',
                cover: poster('S' + i, COLORS[(i + 4) % COLORS.length], 160, 240),
                category_id: String(10 + (i % 6)),
                plot: '',
                rating: (7 + (i % 3)) + '.5',
                last_modified: Math.floor((Date.now() - (260 - i * 2) * 3600000) / 1000)
            });
        }
        return out;
    }

    var PROG_TITLES = ['Утренние новости', 'Художественный фильм', 'Сериал: продолжение',
        'Документальный цикл', 'Ток-шоу', 'Спортивный обзор', 'Мультфильмы', 'Вечерние новости'];

    function epgFor(streamId) {
        var now = Date.now();
        var hour = 3600000;
        var base = Math.floor((now - 8 * hour) / hour) * hour;
        var list = [];
        var dur = 60 * 60000;
        for (var i = 0; i < 40; i++) {
            var start = base + i * dur;
            var title = PROG_TITLES[(i + streamId) % PROG_TITLES.length] + ' · ' + (i + 1);
            list.push({
                title: b64(title),
                description: b64('Демонстрационная передача «' + title + '».'),
                start_timestamp: String(Math.floor(start / 1000)),
                stop_timestamp: String(Math.floor((start + dur) / 1000))
            });
        }
        return list;
    }

    function seriesInfo(id) {
        var seasons = {};
        for (var s = 1; s <= 2; s++) {
            var eps = [];
            for (var e = 1; e <= 6; e++) {
                eps.push({
                    id: id * 100 + s * 10 + e,
                    episode_num: e,
                    title: 'Серия ' + e,
                    container_extension: 'mp4',
                    info: { duration: '45', plot: 'Описание серии ' + e }
                });
            }
            seasons[String(s)] = eps;
        }
        return {
            info: { name: 'Демо-сериал', plot: 'Описание сериала для проверки экрана серий.' },
            episodes: seasons
        };
    }

    function json(data) { return Promise.resolve(data); }

    function m3uText(offset, count, groups, withShift) {
        var lines = ['#EXTM3U url-tvg="' + M3U_HOST + '/epg.xml"'];
        for (var i = 0; i < count; i++) {
            var n = offset + i;
            var name = channelName(n);
            lines.push('#EXTINF:-1 tvg-id="m' + n + '" tvg-name="' + name +
                '" tvg-logo="' + poster(String((n % 99) + 1), COLORS[n % COLORS.length], 96, 96) + '"' +
                (withShift && n % 3 === 0 ? ' timeshift="6"' : '') +
                (n % 5 === 2 ? ' tvg-rec="3"' : '') +
                ' group-title="' + groups[i % groups.length] + '",' + name);
            lines.push(M3U_HOST + '/live/' + (n + 1) + '.m3u8');
        }
        return lines.join('\n');
    }

    /* Живой мастер и архивный VOD-плейлист для проверки автоопределения:
       у pl1/pl2 атрибутов catchup нет — архив виден только после пробы. */
    function liveMasterText() {
        return '#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=2000000,RESOLUTION=1280x720\nchunk.m3u8\n';
    }
    function liveArchiveText() {
        return '#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=2000000\nindex-1200-utc.m3u8\n';
    }

    function xmlEsc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    function two(n) { return n < 10 ? '0' + n : String(n); }

    function xmlTime(ts) {
        var d = new Date(ts);
        return d.getUTCFullYear() + two(d.getUTCMonth() + 1) + two(d.getUTCDate()) +
            two(d.getUTCHours()) + two(d.getUTCMinutes()) + two(d.getUTCSeconds()) + ' +0000';
    }

    /* XMLTV с id каналов, не совпадающими с tvg-id: проверка поиска по display-name. */
    function epgXml(withIcons, pastDays, futureDays) {
        var base = Math.floor(Date.now() / 1800000) * 1800000;
        var deep = pastDays > 2;
        var futHours = Math.max(4, Math.min(3, futureDays === undefined ? 3 : futureDays) * 24);
        var out = ['<?xml version="1.0" encoding="UTF-8"?>', '<tv>'];
        var i, k;
        for (i = 0; i < 120; i++) {
            out.push('<channel id="xml' + i + '"><display-name>' +
                xmlEsc(channelName(i)) + '</display-name>' +
                (withIcons ? '<icon src="' + poster('E' + i, COLORS[i % COLORS.length], 96, 96) + '"/>' : '') +
                '</channel>');
        }
        for (i = 0; i < 120; i++) {
            if (deep) {
                /* архив и программа вперёд до 3 дней, как на портале */
                var hoursBack = Math.min(pastDays, 14) * 24;
                for (k = -hoursBack; k <= futHours; k += 2) {
                    var hs = base + k * 3600000;
                    out.push('<programme start="' + xmlTime(hs) + '" stop="' + xmlTime(hs + 7200000) +
                        '" channel="xml' + i + '"><title>' + xmlEsc(channelName(i)) +
                        ' · эфир ' + (k + 1) + '</title><desc>Демо-программа</desc></programme>');
                }
            } else {
                for (k = -2; k <= 4; k++) {
                    var st = base + k * 1800000;
                    out.push('<programme start="' + xmlTime(st) + '" stop="' + xmlTime(st + 1800000) +
                        '" channel="xml' + i + '"><title>' + xmlEsc(channelName(i)) +
                        ' · программа ' + (k + 3) + '</title><desc>Демо-программа</desc></programme>');
                }
            }
        }
        out.push('</tv>');
        return out.join('\n');
    }

    function textBuffer(str) {
        if (window.TextEncoder) return new TextEncoder().encode(str).buffer;
        var out = new Uint8Array(str.length);
        for (var i = 0; i < str.length; i++) out[i] = str.charCodeAt(i) & 0xff;
        return out.buffer;
    }

    /* pako в виджете умеет только распаковку, поэтому для мока сжимаем штатным API */
    function gzipBuffer(str) {
        if (!window.CompressionStream || !window.TextEncoder) {
            return Promise.resolve(textBuffer(str));
        }
        try {
            var stream = new Blob([new TextEncoder().encode(str)]).stream()
                .pipeThrough(new CompressionStream('gzip'));
            return new Response(stream).arrayBuffer();
        } catch (e) {
            return Promise.resolve(textBuffer(str));
        }
    }

    function vodM3uText() {
        var lines = ['#EXTM3U'];
        for (var i = 1; i <= 24; i++) {
            var title = MOVIE_NAMES[i % MOVIE_NAMES.length] + ' (' + (2000 + (i % 25)) + ')';
            lines.push('#EXTINF:-1 tvg-id="v' + i + '" tvg-name="' + title +
                '" tvg-logo="' + poster('V' + i, COLORS[(i + 2) % COLORS.length], 160, 240) +
                '" group-title="' + (i % 2 ? 'Фильмы' : 'Новинки') + '",' + title);
            lines.push(M3U_HOST + '/vod/' + i + '.mp4');
        }
        /* сериалы: имя группы + SxxExx, чтобы проверить группировку серий */
        var shows = ['Большой дом', 'Тихий берег', 'Полёт над морем'];
        for (var s = 0; s < shows.length; s++) {
            for (var se = 1; se <= 2; se++) {
                for (var ep = 1; ep <= 4; ep++) {
                    var seTag = 'S' + two(se) + 'E' + two(ep);
                    var epTitle = shows[s] + ' (' + (2014 + s) + ') ' + seTag;
                    lines.push('#EXTINF:-1 tvg-id="s' + s + se + ep + '" tvg-name="' + epTitle +
                        '" tvg-logo="' + poster('S' + (s + 1), COLORS[(s + 4) % COLORS.length], 160, 240) +
                        '" group-title="Сериалы",' + epTitle);
                    lines.push(M3U_HOST + '/vod/series/' + s + '/' + se + '/' + ep + '.mp4');
                }
            }
        }
        return lines.join('\n');
    }

    function mockUpdate() {
        return {
            app: 'AndrozonTV',
            version: UPDATE_MODE ? '1.5.23' : '1.5.22',
            url: '',
            notes: UPDATE_MODE ? 'Демо-обновление: проверка виджета.' : ''
        };
    }

    /* ------- Media24 vportal (JSON POST) ------- */

    var M24_MOVIE_FID = 100;
    var M24_SERIES_FID = 200;

    function m24Root() {
        return {
            type: 'videoportal',
            items: [
                { type: 'category', title: 'Фильмы', request: { cmd: 'flicks', fid: M24_MOVIE_FID, offset: 0, limit: 100 } },
                { type: 'category', title: 'Сериалы', request: { cmd: 'flicks', fid: M24_SERIES_FID, offset: 0, limit: 100 } }
            ]
        };
    }

    function m24Movie(i) {
        var title = MOVIE_NAMES[i % MOVIE_NAMES.length] + ' (' + (2000 + (i % 25)) + ')';
        return {
            type: 'stream',
            fid: 10000 + i,
            title: title,
            original: 'Demo Movie ' + i,
            url: M3U_HOST + '/m24/movie/' + i + '.mp4',
            img: poster('M' + i, COLORS[(i + 1) % COLORS.length], 160, 240),
            description: 'Демо-фильм «' + title + '» из видеотеки Media24.',
            year: String(2000 + (i % 25)),
            duration: 6000,
            rating: (6 + (i % 40) / 10).toFixed(1),
            country: i % 4 === 0 ? 'Россия' : (i % 3 === 0 ? 'Германия' : 'США'),
            quality: i % 5 === 0 ? '4K' : 'HD',
            added: Math.floor((Date.now() - (260 - i) * 3600000) / 1000)
        };
    }

    function m24Show(i) {
        var title = i === 0 ? 'Инга' : 'Сериал «' + MOVIE_NAMES[i % MOVIE_NAMES.length] + '». Сезон 1';
        return {
            type: 'multistream',
            title: title,
            original: 'Demo Show ' + i,
            img: poster('S' + i, COLORS[(i + 3) % COLORS.length], 160, 240),
            request: { cmd: 'flicks', fid: 2000 + i },
            description: 'Демо-сериал «' + title + '» из видеотеки Media24.',
            year: i === 0 ? '2026' : String(2000 + (i % 25)),
            rating: i === 0 ? '8.0' : (5.5 + (i % 45) / 10).toFixed(1),
            country: i % 3 === 0 ? 'Россия' : 'Великобритания',
            quality: i % 4 === 0 ? '4K' : 'HD',
            added: i === 0
                ? Math.floor((Date.now() - 6 * 3600000) / 1000)
                : Math.floor((Date.now() - (30 - i) * 3600000) / 1000)
        };
    }

    function m24Cat(fid, offset, limit) {
        var off = offset || 0;
        var lim = limit || 100;
        var items = [];
        if (fid === M24_MOVIE_FID) {
            var total = 240;
            /* провайдер режет страницу до 30 и врёт про count — так было на живом
               Media24: «30 фильмов и дальше ничего» */
            lim = Math.min(lim, 30);
            for (var i = off; i < Math.min(off + lim, total); i++) items.push(m24Movie(i));
            return { type: 'category', items: items, count: 30 };
        }
        if (fid === M24_SERIES_FID) {
            var totalS = 12;
            for (var j = off; j < Math.min(off + lim, totalS); j++) items.push(m24Show(j));
            return { type: 'category', items: items, count: totalS };
        }
        return { type: 'category', items: items, count: 0 };
    }

    function m24Series(fid) {
        var showIdx = Math.max(0, fid - 2000);
        var eps = [];
        for (var e = 1; e <= 8; e++) {
            eps.push({
                type: 'stream',
                fid: fid * 100 + e,
                title: 'Серия ' + e + '. ' + MOVIE_NAMES[(showIdx + e) % MOVIE_NAMES.length],
                url: M3U_HOST + '/m24/series/' + showIdx + '/' + e + '.mp4',
                description: 'Демо-серия ' + e + ' сериала из видеотеки Media24.',
                duration: 2700
            });
        }
        return { type: 'multistream', items: eps };
    }

    function mockM24(opts) {
        var body = {};
        try { body = JSON.parse((opts && opts.body) || '{}') || {}; } catch (e) {}
        if (!body.key) return Promise.reject(new Error('mock: 401 Unauthorized'));
        if (!body.cmd) return json(m24Root());
        if (body.cmd === 'flicks') {
            var fid = parseInt(body.fid, 10) || 0;
            if (fid >= 2000) return json(m24Series(fid));
            return json(m24Cat(fid, parseInt(body.offset, 10) || 0, parseInt(body.limit, 10) || 100));
        }
        return json({ type: 'category', items: [], count: 0 });
    }

    /* ------- Media24 /json/c (Xtream API, много категорий) ------- */

    var M24J_NAMES = [
        'Новинки и премьеры этого сезона', 'Боевики и приключения', 'Комедии и романтика',
        'Драмы и мелодрамы', 'Фантастика и фэнтези', 'Ужасы и мистика',
        'Детективы и криминал', 'Исторические фильмы', 'Документальные фильмы',
        'Семейное кино и мультфильмы', 'Спорт и экстрим', 'Музыка и концерты'
    ];

    function m24jCats(prefix, count) {
        var out = [];
        for (var i = 0; i < count; i++) {
            out.push({
                category_id: String(prefix + i),
                category_name: M24J_NAMES[i % M24J_NAMES.length] + ' · ' + (Math.floor(i / M24J_NAMES.length) + 1)
            });
        }
        return out;
    }

    function m24jMovies(catId) {
        var ci = Math.max(0, parseInt(catId, 10) - 300) || 0;
        var now = Date.now();
        var out = [];
        if (String(catId) === '300') {
            /* свежий фильм: в «Новых поступлениях» с NEW-значком */
            out.push({
                stream_id: 70999,
                name: 'Свежая премьера недели',
                stream_icon: poster('NEWM', COLORS[4 % COLORS.length], 160, 240),
                category_id: '300',
                container_extension: 'mp4',
                rating: '7.5',
                year: '2026',
                added: Math.floor((now - 3 * 3600000) / 1000)
            });
        }
        for (var i = 0; i < 14; i++) {
            var n = ci * 14 + i;
            out.push({
                stream_id: 70000 + n,
                name: MOVIE_NAMES[n % MOVIE_NAMES.length] + ' (' + (2000 + (n % 25)) + ')',
                stream_icon: poster('J' + n, COLORS[n % COLORS.length], 160, 240),
                category_id: String(catId),
                container_extension: 'mp4',
                rating: (6 + (n % 4)) + '.5',
                year: String(2000 + (n % 25)),
                added: Math.floor((Date.now() - (900 - n) * 3600000) / 1000)
            });
        }
        out.sort(function (a, b) { return b.added - a.added; });
        return out;
    }

    function m24jSeries(catId) {
        var ci = Math.max(0, parseInt(catId, 10) - 400) || 0;
        var now = Date.now();
        var out = [];
        if (String(catId) === '400') {
            /* «Инга»: свежее поступление провайдера — в новых с NEW-значком */
            out.push({
                series_id: 90999,
                name: 'Инга',
                original_name: 'Inga',
                cover: poster('INGA', COLORS[2 % COLORS.length], 160, 240),
                category_id: '400',
                rating: '8.0',
                year: '2026',
                last_modified: Math.floor((now - 6 * 3600000) / 1000)
            });
            /* мульти-стрим: сервер отдал сериал без series_id, серии внутри */
            out.push({
                name: 'Инга. Полный сезон',
                category_id: '400',
                last_modified: Math.floor((now - 12 * 3600000) / 1000),
                items: [
                    { name: 'Серия 1', url: M3U_HOST + '/vod/inga/1.mp4', episode_num: 1 },
                    { name: 'Серия 2', url: M3U_HOST + '/vod/inga/2.mp4', episode_num: 2 },
                    { name: 'Серия 3', url: M3U_HOST + '/vod/inga/3.mp4', episode_num: 3 }
                ]
            });
        }
        for (var i = 0; i < 8; i++) {
            var n = ci * 8 + i;
            out.push({
                series_id: 80000 + n,
                name: 'Сериал «' + MOVIE_NAMES[n % MOVIE_NAMES.length] + '». Сезон ' + (1 + (n % 3)),
                original_name: 'Demo Show ' + n,
                cover: poster('JS' + n, COLORS[(n + 3) % COLORS.length], 160, 240),
                category_id: String(catId),
                rating: (7 + (n % 3)) + '.5',
                year: String(2005 + (n % 18)),
                last_modified: Math.floor((now - (700 - n) * 3600000) / 1000)
            });
        }
        out.sort(function (a, b) { return b.last_modified - a.last_modified; });
        return out;
    }

    function m24MovieInfo(id) {
        var n = Math.abs(id) % MOVIE_NAMES.length;
        return {
            info: {
                plot: 'Описание фильма «' + MOVIE_NAMES[n] + '». Демо-описание из мока: детективная история с неожиданной развязкой; текст длинный, чтобы проверить, как карточка и панель Info показывают несколько строк.',
                duration: '01:47:00',
                duration_secs: 6420,
                genre: 'Триллер',
                rating: '8.' + (id % 10),
                releasedate: '2024-0' + (1 + (id % 9)),
                country: 'США',
                director: 'Режиссёр ' + id,
                cast: 'Актёр Один, Актриса Два, Актёр Три',
                age: '16',
                youtube_trailer: '',
                cover_big: poster('MV' + id, COLORS[id % COLORS.length], 400, 600),
                movie_image: ''
            }
        };
    }

    function mockM24Json(url) {
        if (!/[?&]username=/.test(url)) return Promise.reject(new Error('mock: 401 Unauthorized'));
        var action = (/[?&]action=([a-z_]+)/.exec(url) || [])[1] || '';
        var cat = (/[?&]category_id=([^&]+)/.exec(url) || [])[1] || '';
        if (action === 'get_vod_categories') return json(m24jCats(300, 36));
        if (action === 'get_series_categories') return json(m24jCats(400, 18));
        if (action === 'get_vod_streams') {
            if (cat) return json(m24jMovies(cat));
            /* весь каталог одним запросом (fetch-all) */
            var all = [];
            for (var c = 300; c < 336; c++) all = all.concat(m24jMovies(String(c)));
            return json(all);
        }
        if (action === 'get_series') {
            if (cat) return json(m24jSeries(cat));
            var all2 = [];
            for (var c2 = 400; c2 < 418; c2++) all2 = all2.concat(m24jSeries(String(c2)));
            return json(all2);
        }
        if (action === 'get_series_info') return json(seriesInfo(5001));
        if (action === 'get_vod_info') {
            var vid = parseInt((/[?&]vod_id=([^&]+)/.exec(url) || [])[1] || '1', 10);
            return json(m24MovieInfo(vid));
        }
        /* на каждый каталог небольшая задержка — видно, как список наполняется */
        return Promise.resolve([]);
    }

    var VOD_HEADER = (function () {
        try { return 'Basic ' + btoa(VOD_USER + ':' + VOD_PASS); } catch (e) { return ''; }
    })();

    function mockApi(url) {
        var action = (/action=([a-z_]+)/.exec(url) || [])[1] || '';
        if (action === 'get_live_categories') return json(LIVE_CATS);
        if (action === 'get_live_streams') return json(liveStreams());
        if (action === 'get_vod_categories') return json(MOVIE_CATS);
        if (action === 'get_vod_streams') return json(vodStreams());
        if (action === 'get_series_categories') return json(MOVIE_CATS);
        if (action === 'get_series') return json(seriesList());
        if (action === 'get_series_info') {
            var id = parseInt((/series_id=(\d+)/.exec(url) || [])[1] || '5001', 10);
            return json(seriesInfo(id));
        }
        if (action === 'get_vod_info') {
            var vid = parseInt((/vod_id=(\d+)/.exec(url) || [])[1] || '1', 10);
            return json(m24MovieInfo(vid));
        }
        if (action === 'get_simple_data_table') {
            var sid = parseInt((/stream_id=(\d+)/.exec(url) || [])[1] || '1', 10);
            return json({ epg_listings: epgFor(sid) });
        }
        return json([]);
    }

    function mockDevice() {
        var saved = U.storageGet('deviceAddr', null);
        var mac = (saved && (saved.mac || saved.id)) || U.storageGet('deviceId', '') || '00:1A:2B:3C:4D:5E';
        if (FORCE_WAIT) return { ok: false, error: 'not_found', update: mockUpdate() };
        if (DELETED_MODE) return { ok: false, error: 'not_found', update: mockUpdate() };
        var profile;
        if (CLEARED_MODE) {
            /* как после кнопки «удалить все плейлисты»: устройство есть,
               источников нет — ТВ должен вернуться к активации */
            profile = {
                kind: 'm3u',
                host: '',
                user: '',
                pass: '',
                playlists: [],
                liveUrl: '',
                vodKind: '',
                vodUrl: '',
                epgUrl: '',
                catchupTemplate: ''
            };
        } else if (M24_MODE) {
            profile = {
                kind: 'xtream',
                host: HOST,
                user: 'demo',
                pass: 'demo',
                vodKind: 'media24',
                vodUrl: 'https://app.media24.cc/json/c',
                vodKey: 'demo-key',
                epgUrl: '',
                catchupTemplate: ''
            };
        } else if (EDEM_MODE) {
            /* как отдаёт портал для EDEM: эфир M3U и видеотека JSON-портала
               на /api/v1/ со своим ключом (ключ здесь демонстрационный) */
            profile = {
                kind: 'm3u',
                playlists: [
                    { name: 'Edem', url: M3U_HOST + '/edem.m3u' }
                ],
                vodKind: 'media24',
                vodUrl: EDEM_API,
                vodKey: 'demo-vod-key',
                epgUrl: '',
                catchupTemplate: ''
            };
        } else if (LIVE_ONLY_MODE) {
            /* клиент добавил только плейлист ТВ: видеотеки нет вообще */
            profile = {
                kind: 'm3u',
                playlists: [
                    { name: 'Только ТВ', url: M3U_HOST + '/pl1.m3u' }
                ],
                vodUrl: '',
                epgUrl: '',
                catchupTemplate: ''
            };
        } else if (M3U_MODE) {
            profile = {
                kind: 'm3u',
                playlists: [
                    { name: 'Пакет 1', url: M3U_HOST + '/pl1.m3u' },
                    { name: 'Пакет 2', url: M3U_HOST + '/pl2.m3u' }
                ],
                vodUrl: M3U_HOST + '/vod.m3u',
                vodUser: VOD_USER,
                vodPass: VOD_PASS,
                vodAuth: 'basic',
                epgUrl: '',
                catchupTemplate: ''
            };
        } else {
            profile = {
                kind: 'xtream',
                host: HOST,
                user: 'demo',
                pass: 'demo',
                epgUrl: '',
                catchupTemplate: ''
            };
        }
        var name = M24_MODE ? 'Demo Media24' : (EDEM_MODE ? 'Demo EDEM' :
            (M3U_MODE ? 'Demo M3U' : (LIVE_ONLY_MODE ? 'Demo TV' : 'Demo Line')));
        return {
            ok: true,
            update: mockUpdate(),
            device: {
                mac: mac,
                name: name,
                status: PAUSED_MODE ? 'disabled' : 'active',
                activated: true,
                updated: Math.floor(Date.now() / 1000),
                profile: profile
            }
        };
    }

    function mockTmdb(url) {
        var m = /[?&]q=([^&]*)/.exec(url);
        var t = /[?&]type=([^&]*)/.exec(url);
        var y = /[?&]year=([^&]*)/.exec(url);
        var l = /[?&]lang=([^&]*)/.exec(url);
        var title = m ? decodeURIComponent(m[1].replace(/\+/g, ' ')) : 'Без названия';
        var type = t ? decodeURIComponent(t[1]) : 'movie';
        var year = y ? decodeURIComponent(y[1]) : '';
        var lang = l ? decodeURIComponent(l[1]) : 'ru';

        var texts = {
            ru: 'Демо-описание TMDB: «' + title + '». Данные приходят с портала, ключ API хранится на сервере.',
            de: 'TMDB-Demo: „' + title + '“. Die Daten kommen vom Portal, der API-Schlüssel bleibt auf dem Server.',
            en: 'TMDB demo: “' + title + '”. Data is served by the portal; the API key stays on the server.'
        };
        return {
            found: true,
            title: title,
            year: year,
            rating: '7.4',
            overview: texts[lang] || texts.ru,
            poster: poster(type === 'tv' ? 'TV' : 'MOV', COLORS[title.length % COLORS.length], 320, 480),
            genres: type === 'tv' ? ['Drama', 'Crime'] : ['Action', 'Thriller']
        };
    }

    var orig = U.request;
    U.request = function (url, opts) {
        var u = String(url);
        if (u.indexOf(PORTAL + '/api.php') === 0) return Promise.resolve(mockDevice());
        if (u.indexOf(PORTAL + '/update.php') === 0) return json(mockUpdate());
        if (u.indexOf(PORTAL + '/tmdb.php') === 0) return Promise.resolve(mockTmdb(u));
        /* epg.php: серверный фильтр отдаёт сжатый XMLTV, как настоящий портал */
        if (u.indexOf(PORTAL + '/epg.php') === 0) {
            var pbody = String((opts && opts.body) || '');
            if (!/(?:^|&)(?:mac|id)=[^&]/.test(pbody)) {
                return Promise.reject(new Error('mock: 400 bad_mac'));
            }
            var pm = /(?:^|&)past=(\d+)/.exec(pbody);
            var fm = /(?:^|&)future=(\d+)/.exec(pbody);
            var xml = epgXml(true, pm ? parseInt(pm[1], 10) : 2, fm ? parseInt(fm[1], 10) : 3);
            return gzipBuffer(xml);
        }
        if (u.indexOf(M24J_HOST) === 0) return mockM24Json(u);
        if (u.indexOf(M24_HOST) === 0) return mockM24(opts);
        /* EDEM: видеотека на /api/v1/ отвечает тем же JSON-протоколом, что vportal */
        if (u.indexOf(EDEM_API) === 0) return mockM24(opts);
        if (u.indexOf(M3U_HOST + '/edem.m3u') === 0) {
            return Promise.resolve(m3uText(0, 60, ['Общие', 'Кино', 'Спорт', 'Новости'], true));
        }
        if (u.indexOf(M3U_HOST + '/pl1.m3u') === 0) {
            return Promise.resolve(m3uText(0, 60, ['Общие', 'Кино', 'Спорт', 'Новости']));
        }
        if (u.indexOf(M3U_HOST + '/pl2.m3u') === 0) {
            return Promise.resolve(m3uText(60, 40, ['Музыка', 'Детям', 'Общие']));
        }
        /* живые m3u8: без параметров — прямой эфир, с utc/lutc/start — архив */
        if (u.indexOf(M3U_HOST + '/live/') === 0) {
            var m8 = /[?&](?:utc|lutc|start|timestamp)=/.test(u);
            return Promise.resolve(m8 ? liveArchiveText() : liveMasterText());
        }
        if (u.indexOf(M3U_HOST + '/vod.m3u') === 0) {
            var h = opts && opts.headers && (opts.headers.Authorization || opts.headers.authorization);
            if (h !== VOD_HEADER) return Promise.reject(new Error('mock: 401 Unauthorized'));
            return Promise.resolve(vodM3uText());
        }
        if (u.indexOf(M3U_HOST + '/epg.xml') === 0) {
            return Promise.resolve(textBuffer(epgXml()));
        }
        if (u.indexOf(HOST + '/xmltv.php') === 0) {
            return Promise.resolve(textBuffer(epgXml()));
        }
        if (u.indexOf(HOST) === 0) {
            if (u.indexOf('player_api.php') >= 0) return mockApi(u);
            return Promise.reject(new Error('mock: неизвестный запрос'));
        }
        return orig(url, opts);
    };
})();
