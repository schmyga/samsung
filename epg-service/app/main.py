import gzip
import hashlib
import ipaddress
import json
import os
import re
import socket
import unicodedata
import sqlite3
import tempfile
import threading
import time
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from contextlib import closing
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo
from pathlib import Path
from typing import Any

from fastapi import FastAPI, HTTPException, Request
from fastapi.middleware.cors import CORSMiddleware
from fastapi.responses import JSONResponse

DATA = Path(os.environ.get("EPG_DATA", "/data"))
DATA.mkdir(parents=True, exist_ok=True)
DB_PATH = DATA / "epg.sqlite3"
REFRESH = int(float(os.environ.get("EPG_REFRESH_HOURS", "4")) * 3600)
MAX_BYTES = int(os.environ.get("EPG_MAX_DOWNLOAD_MB", "512")) * 1024 * 1024
MAX_CHANNELS = 5000
# Secondary guide is used only when the playlist's own XMLTV has no current
# programme for a channel. Playlist names, streams, logos and catchup remain
# authoritative; this supplies schedule rows only.
FALLBACK_GUIDE = os.environ.get("EPG_FALLBACK_GUIDE", "http://iptv-content.rv77.pw/guide.xml").strip()
jobs: set[str] = set()
jobs_lock = threading.Lock()

app = FastAPI(title="Androzon EPG", version="1")
app.add_middleware(CORSMiddleware, allow_origins=["*"], allow_methods=["GET", "POST", "OPTIONS"], allow_headers=["*"])


def db() -> sqlite3.Connection:
    con = sqlite3.connect(DB_PATH, timeout=30)
    con.row_factory = sqlite3.Row
    con.execute("PRAGMA journal_mode=WAL")
    con.execute("PRAGMA synchronous=NORMAL")
    return con


def init_db() -> None:
    with closing(db()) as con:
        con.executescript("""
        CREATE TABLE IF NOT EXISTS guides (
          key TEXT PRIMARY KEY, url TEXT NOT NULL, updated INTEGER NOT NULL DEFAULT 0,
          attempted INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'new', error TEXT NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS channels (
          guide TEXT NOT NULL, id TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', icon TEXT NOT NULL DEFAULT '',
          PRIMARY KEY (guide,id)
        );
        CREATE TABLE IF NOT EXISTS channel_names (
          guide TEXT NOT NULL, name TEXT NOT NULL, channel TEXT NOT NULL,
          PRIMARY KEY (guide,name,channel)
        );
        CREATE INDEX IF NOT EXISTS channel_name_lookup ON channel_names(guide,name);
        CREATE TABLE IF NOT EXISTS programmes (
          guide TEXT NOT NULL, channel TEXT NOT NULL, start INTEGER NOT NULL, stop INTEGER NOT NULL,
          title TEXT NOT NULL DEFAULT '', subtitle TEXT NOT NULL DEFAULT '', descr TEXT NOT NULL DEFAULT '',
          PRIMARY KEY (guide,channel,start)
        );
        CREATE INDEX IF NOT EXISTS prog_lookup ON programmes(guide,channel,stop,start);
        CREATE TABLE IF NOT EXISTS vod_cache (
          cache_key TEXT PRIMARY KEY, payload TEXT NOT NULL,
          updated INTEGER NOT NULL, expires INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS vod_cache_expiry ON vod_cache(expires);
        CREATE TABLE IF NOT EXISTS vod_seen (
          kind TEXT NOT NULL, item_id TEXT NOT NULL, fingerprint TEXT NOT NULL,
          first_seen INTEGER NOT NULL DEFAULT 0, changed_at INTEGER NOT NULL DEFAULT 0,
          last_seen INTEGER NOT NULL, PRIMARY KEY(kind,item_id)
        );
        CREATE TABLE IF NOT EXISTS vod_meta (
          key TEXT PRIMARY KEY, value TEXT NOT NULL
        );
        """)
        con.commit()


def guide_key(url: str) -> str:
    return hashlib.sha256(url.encode()).hexdigest()


def norm_name(value: str) -> str:
    value = unicodedata.normalize("NFKC", str(value or "")).lower().replace("ё", "е")
    value = re.sub(r"^\s*(?:\[[^]]{1,8}\]|[a-zа-я]{2,4}\s*[:|•»\-–—])\s*", "", value)
    # Quality labels are aliases of the same station, but +2/+4 timezone
    # variants are distinct channels and must never donate their EPG/logo.
    value = re.sub(r"\([^)]*(?:hd|sd|4k|uhd|fhd|hevc|orig|ориг)[^)]*\)", " ", value)
    value = re.sub(r"\b(?:fhd|uhd|hd|sd|4k|hevc|h\.?26[45]|50fps|60fps|orig|ориг)\b", " ", value)
    # Providers sometimes spell the base feed as "+0". It is an alias of the
    # unsuffixed channel; non-zero timeshift feeds remain distinct.
    value = re.sub(r"(?:\(\s*)?\+0(?:\s*\))?(?:\s|$)", " ", value)
    normalized = re.sub(r"[^a-zа-я0-9]+", "", value)
    # The same station is variously labelled with Cyrillic letters, Latin
    # transliteration, or Latin look-alikes in epg.one (РЕН ТВ / REN TV /
    # PEH TB). Keep an optional timeshift suffix while joining those aliases.
    ren = re.fullmatch(r"(?:рентв|rentv|pehtb)(\d{1,2})?", normalized)
    if ren:
        return "rentv" + (ren.group(1) or "")
    return normalized


def timeshift_suffix(value: str) -> int:
    """Return an explicit +2/+4/+7 channel variant; base and +0 are zero."""
    found = re.search(r"(?:^|\s|\()\+(\d{1,2})(?:\s|\)|$)", str(value or ""))
    return int(found.group(1)) if found else 0


def public_url(raw: str) -> str:
    url = str(raw or "").strip()
    p = urllib.parse.urlsplit(url)
    if p.scheme not in ("http", "https") or not p.hostname or p.username or p.password:
        raise ValueError("invalid guide URL")
    try:
        infos = socket.getaddrinfo(p.hostname, p.port or (443 if p.scheme == "https" else 80), type=socket.SOCK_STREAM)
    except OSError as exc:
        raise ValueError("guide host not found") from exc
    for info in infos:
        ip = ipaddress.ip_address(info[4][0])
        if not ip.is_global:
            raise ValueError("private guide address denied")
    return url


def xml_time(value: str) -> int:
    """Parse XMLTV timestamps without losing their explicit UTC offset."""
    s = (value or "").strip()
    try:
        parts = s.split()
        base = parts[0]
        digits = base[:14] if len(base) >= 14 else base[:12]
        fmt = "%Y%m%d%H%M%S" if len(digits) == 14 else "%Y%m%d%H%M"
        if len(parts) > 1 and re.fullmatch(r"[+-]\d{4}", parts[1]):
            return int(datetime.strptime(digits + " " + parts[1], fmt + " %z").timestamp())
        # XMLTV without an offset is treated as UTC, matching the worker host.
        return int(datetime.strptime(digits, fmt).replace(tzinfo=timezone.utc).timestamp())
    except Exception:
        return 0


def child_of(node: ET.Element, tag: str) -> ET.Element | None:
    """XMLTV feeds may put every element in a default namespace."""
    for child in node:
        if child.tag.rsplit("}", 1)[-1] == tag:
            return child
    return None


def text_of(node: ET.Element, tag: str) -> str:
    child = child_of(node, tag)
    return "" if child is None else "".join(child.itertext()).strip()


def download(url: str, target: Path) -> None:
    req = urllib.request.Request(url, headers={"User-Agent": "AndrozonEPG/1.0", "Accept-Encoding": "identity"})
    total = 0
    with urllib.request.urlopen(req, timeout=90) as response, target.open("wb") as out:
        final = public_url(response.geturl())
        del final
        while True:
            chunk = response.read(1024 * 1024)
            if not chunk:
                break
            total += len(chunk)
            if total > MAX_BYTES:
                raise ValueError("guide too large")
            out.write(chunk)


def ingest(key: str, url: str) -> None:
    now = int(time.time())
    tmp = Path(tempfile.mkstemp(prefix="guide-", dir=DATA)[1])
    channel_rows: list[tuple[str, str, str, str]] = []
    channel_name_rows: list[tuple[str, str, str]] = []
    programme_rows: list[tuple[str, str, int, int, str, str, str]] = []
    try:
        download(url, tmp)
        with tmp.open("rb") as probe:
            gz = probe.read(2) == b"\x1f\x8b"
        stream = gzip.open(tmp, "rb") if gz else tmp.open("rb")
        with stream:
            for _, elem in ET.iterparse(stream, events=("end",)):
                tag = elem.tag.rsplit("}", 1)[-1]
                if tag == "channel":
                    cid = (elem.attrib.get("id") or "").strip()
                    if cid:
                        icon = child_of(elem, "icon")
                        display_names = ["".join(child.itertext()).strip() for child in elem
                                         if child.tag.rsplit("}", 1)[-1] == "display-name"]
                        display_names = [name for name in display_names if name]
                        primary = display_names[0] if display_names else ""
                        channel_rows.append((key, cid, primary[:300],
                                             (icon.attrib.get("src", "") if icon is not None else "")[:2000]))
                        for display in display_names:
                            normalized = norm_name(display)
                            if normalized:
                                channel_name_rows.append((key, normalized[:300], cid))
                    elem.clear()
                elif tag == "programme":
                    cid = (elem.attrib.get("channel") or "").strip()
                    start, stop = xml_time(elem.attrib.get("start", "")), xml_time(elem.attrib.get("stop", ""))
                    if cid and start and stop > start and stop >= now - 8 * 86400 and start <= now + 4 * 86400:
                        title = text_of(elem, "title")[:500]
                        subtitle = text_of(elem, "sub-title")[:500]
                        descr = text_of(elem, "desc")[:4000]
                        # Never send a time-only row. Some XMLTV sources omit
                        # title but still provide subtitle or description.
                        if not title:
                            title = subtitle or descr[:160] or "Программа"
                        programme_rows.append((key, cid, start, stop, title, subtitle, descr))
                    # Clear only after the complete parent was read. Child end
                    # events arrive first; clearing each element erased title text.
                    elem.clear()
        if not programme_rows:
            raise ValueError("guide contains no current programmes")
        with closing(db()) as con:
            con.execute("BEGIN IMMEDIATE")
            con.execute("DELETE FROM channels WHERE guide=?", (key,))
            con.execute("DELETE FROM channel_names WHERE guide=?", (key,))
            con.execute("DELETE FROM programmes WHERE guide=?", (key,))
            con.executemany("INSERT OR REPLACE INTO channels(guide,id,name,icon) VALUES(?,?,?,?)", channel_rows)
            con.executemany("INSERT OR REPLACE INTO channel_names(guide,name,channel) VALUES(?,?,?)", channel_name_rows)
            con.executemany("INSERT OR REPLACE INTO programmes(guide,channel,start,stop,title,subtitle,descr) VALUES(?,?,?,?,?,?,?)", programme_rows)
            con.execute("UPDATE guides SET updated=?,attempted=?,status='ready',error='' WHERE key=?", (now, now, key))
            con.commit()
    except Exception as exc:
        with closing(db()) as con:
            con.execute("UPDATE guides SET attempted=?,status=CASE WHEN updated>0 THEN 'stale' ELSE 'error' END,error=? WHERE key=?",
                        (now, str(exc)[:500], key))
            con.commit()
    finally:
        tmp.unlink(missing_ok=True)
        with jobs_lock:
            jobs.discard(key)


def ensure_guide(raw_url: str) -> tuple[str, sqlite3.Row | None]:
    url = public_url(raw_url)
    key = guide_key(url)
    with closing(db()) as con:
        con.execute("INSERT OR IGNORE INTO guides(key,url) VALUES(?,?)", (key, url))
        con.commit()
        row = con.execute("SELECT * FROM guides WHERE key=?", (key,)).fetchone()
    if row is None or int(row["updated"]) < int(time.time()) - REFRESH:
        with jobs_lock:
            if key not in jobs:
                jobs.add(key)
                threading.Thread(target=ingest, args=(key, url), daemon=True).start()
    return key, row


def channel_requests(payload: Any) -> list[dict[str, str]]:
    values = payload if isinstance(payload, list) else []
    out, seen = [], set()
    for value in values[:MAX_CHANNELS]:
        if isinstance(value, dict):
            cid = str(value.get("id", "")).strip()[:300]
            name = str(value.get("name", "")).strip()[:300]
            result_key = str(value.get("key", "") or cid or name).strip()[:300]
        else:
            cid = str(value).strip()[:300]
            name = ""
            result_key = cid
        if not result_key or result_key in seen:
            continue
        seen.add(result_key)
        out.append({"key": result_key, "id": cid, "name": name})
    return out


@app.on_event("startup")
def startup() -> None:
    init_db()
    if FALLBACK_GUIDE:
        try:
            ensure_guide(FALLBACK_GUIDE)
        except ValueError:
            pass


@app.get("/health")
def health() -> dict[str, Any]:
    return {"ok": True, "time": int(time.time()), "jobs": len(jobs)}


@app.post("/v1/multi")
async def multi(request: Request) -> JSONResponse:
    body = await request.json()
    try:
        key, guide = ensure_guide(body.get("guide", ""))
    except ValueError as exc:
        raise HTTPException(400, str(exc))
    requests = channel_requests(body.get("channels"))
    now = int(time.time())
    result: dict[str, Any] = {}
    logos: dict[str, str] = {}
    fallbacks: dict[str, bool] = {}
    fallback_key = ""
    if FALLBACK_GUIDE and FALLBACK_GUIDE != body.get("guide", ""):
        try:
            fallback_key, _ = ensure_guide(FALLBACK_GUIDE)
        except ValueError:
            fallback_key = ""
    with closing(db()) as con:
        available = {row["id"]: row for row in con.execute(
            "SELECT id,name,icon FROM channels WHERE guide=?", (key,)).fetchall()}
        name_rows = con.execute(
            "SELECT n.name,n.channel,COALESCE(MAX(p.stop),0) latest "
            "FROM channel_names n LEFT JOIN programmes p ON p.guide=n.guide AND p.channel=n.channel "
            "WHERE n.guide=? GROUP BY n.name,n.channel ORDER BY latest DESC", (key,)).fetchall()
        by_name: dict[str, list[str]] = {}
        # Keep all duplicate aliases in freshness order. A +4 request must only
        # use a channel whose primary XMLTV name is also +4; some epg.one rows
        # incorrectly attach +2/+4/+7 display names to the base channel ID.
        for row in name_rows:
            by_name.setdefault(str(row["name"]), []).append(str(row["channel"]))
        latest_by_id = {str(row["channel"]): int(row["latest"] or 0) for row in name_rows}
        resolved: dict[str, list[str]] = {}
        for request_row in requests:
            cid = request_row["id"] if request_row["id"] in available else ""
            wanted_shift = timeshift_suffix(request_row["name"])
            aliases = by_name.get(norm_name(request_row["name"]), []) if request_row["name"] else []
            aliases = [item for item in aliases if item in available and
                       timeshift_suffix(str(available[item]["name"] or "")) == wanted_shift]
            named = aliases[0] if aliases else ""
            # Exact current tvg-id stays authoritative. Name fallback is strict
            # about the timeshift variant and never borrows the base schedule.
            candidates = [item for item in (cid, named) if item]
            if candidates:
                if cid and latest_by_id.get(cid, 0) >= now:
                    pass  # a current exact tvg-id remains authoritative
                else:
                    current = [item for item in candidates if latest_by_id.get(item, 0) >= now]
                    cid = max(current or candidates, key=lambda item: latest_by_id.get(item, 0))
            if not cid:
                continue
            resolved.setdefault(cid, []).append(request_row["key"])
            icon = str(available[cid]["icon"] or "") if cid in available else ""
            if icon:
                logos[request_row["key"]] = icon
        ids = list(resolved)
        for offset in range(0, len(ids), 500):
            part = ids[offset:offset + 500]
            marks = ",".join("?" for _ in part)
            rows = con.execute(
                f"SELECT channel,start,stop,title,subtitle FROM programmes WHERE guide=? AND channel IN ({marks}) AND stop>? ORDER BY channel,start",
                [key, *part, now]).fetchall()
            by_channel: dict[str, list[dict[str, Any]]] = {}
            for row in rows:
                bucket = by_channel.setdefault(row["channel"], [])
                if len(bucket) < 2:
                    bucket.append({"start": row["start"], "stop": row["stop"], "title": row["title"], "subtitle": row["subtitle"]})
            for cid, programmes in by_channel.items():
                for result_key in resolved.get(cid, []):
                    result[result_key] = programmes

        # Native guide always wins. Only unresolved channels are looked up in
        # Sharavoz by normalized name; IDs from different providers are never
        # compared. Timeshift suffix must match the fallback channel itself.
        missing = [item for item in requests if item["key"] not in result and item["name"]]
        if fallback_key and missing:
            wanted: dict[str, list[dict[str, str]]] = {}
            for item in missing:
                wanted.setdefault(norm_name(item["name"]), []).append(item)
            marks = ",".join("?" for _ in wanted)
            aliases = con.execute(
                "SELECT n.name,n.channel,c.name AS primary_name,COALESCE(MAX(p.stop),0) latest "
                "FROM channel_names n JOIN channels c ON c.guide=n.guide AND c.id=n.channel "
                "LEFT JOIN programmes p ON p.guide=n.guide AND p.channel=n.channel "
                f"WHERE n.guide=? AND n.name IN ({marks}) "
                "GROUP BY n.name,n.channel,c.name ORDER BY latest DESC",
                [fallback_key, *wanted]).fetchall()
            chosen: dict[str, str] = {}
            for alias in aliases:
                items = wanted.get(str(alias["name"]), [])
                if (items and int(alias["latest"] or 0) >= now and
                        timeshift_suffix(items[0]["name"]) == timeshift_suffix(str(alias["primary_name"] or ""))):
                    chosen.setdefault(str(alias["name"]), str(alias["channel"]))
            reverse: dict[str, list[str]] = {}
            for normalized, cid in chosen.items():
                for item in wanted[normalized]:
                    reverse.setdefault(cid, []).append(item["key"])
            if reverse:
                ids = list(reverse)
                marks = ",".join("?" for _ in ids)
                rows = con.execute(
                    f"SELECT channel,start,stop,title,subtitle FROM programmes WHERE guide=? AND channel IN ({marks}) AND stop>? ORDER BY channel,start",
                    [fallback_key, *ids, now]).fetchall()
                buckets: dict[str, list[dict[str, Any]]] = {}
                for programme in rows:
                    bucket = buckets.setdefault(str(programme["channel"]), [])
                    if len(bucket) < 2:
                        bucket.append({"start": programme["start"], "stop": programme["stop"],
                                       "title": programme["title"], "subtitle": programme["subtitle"]})
                for cid, programmes in buckets.items():
                    for result_key in reverse.get(cid, []):
                        result[result_key] = programmes
                        fallbacks[result_key] = True
    status = dict(guide) if guide else {"status": "new", "updated": 0}
    return JSONResponse({"ok": True, "ready": bool(status.get("updated")), "status": status.get("status", "new"),
                         "updated": status.get("updated", 0), "channels": result, "logos": logos,
                         "fallbacks": fallbacks},
                        headers={"Cache-Control": "no-store"})


@app.get("/v1/schedule")
def schedule(guide: str, channel: str = "", name: str = "", days: int = 7) -> dict[str, Any]:
    try:
        key, row = ensure_guide(guide)
    except ValueError as exc:
        raise HTTPException(400, str(exc))
    days = max(1, min(8, int(days)))
    now = int(time.time())
    fallback_key = ""
    used_fallback = False
    if FALLBACK_GUIDE and FALLBACK_GUIDE != guide:
        try:
            fallback_key, _ = ensure_guide(FALLBACK_GUIDE)
        except ValueError:
            fallback_key = ""
    with closing(db()) as con:
        resolved = channel[:300]
        exact_latest = 0
        if resolved:
            exact = con.execute("SELECT COALESCE(MAX(stop),0) latest FROM programmes WHERE guide=? AND channel=?",
                                (key, resolved)).fetchone()
            exact_latest = int(exact["latest"] or 0) if exact else 0
        if name:
            wanted_shift = timeshift_suffix(name)
            found_rows = con.execute(
                "SELECT n.channel,c.name,COALESCE(MAX(p.stop),0) latest FROM channel_names n "
                "JOIN channels c ON c.guide=n.guide AND c.id=n.channel "
                "LEFT JOIN programmes p ON p.guide=n.guide AND p.channel=n.channel "
                "WHERE n.guide=? AND n.name=? GROUP BY n.channel,c.name ORDER BY latest DESC",
                (key, norm_name(name)[:300])).fetchall()
            candidates = [(resolved, exact_latest)] if resolved else []
            candidates.extend((str(found["channel"]), int(found["latest"] or 0)) for found in found_rows
                              if timeshift_suffix(str(found["name"] or "")) == wanted_shift)
            if candidates:
                if not (resolved and exact_latest >= now):
                    current = [item for item in candidates if item[1] >= now]
                    # Never present a week-old dead XMLTV channel as a valid
                    # archive. A current parent feed is useful; stale-only data
                    # is not and caused the misleading "19 December" guides.
                    resolved = max(current, key=lambda item: item[1])[0] if current else ""
        rows = con.execute("SELECT start,stop,title,subtitle,descr FROM programmes WHERE guide=? AND channel=? AND stop>=? AND start<=? ORDER BY start",
                           (key, resolved, now - days * 86400, now + 3 * 86400)).fetchall()
        if not rows and fallback_key and name:
            found_rows = con.execute(
                "SELECT n.channel,c.name,COALESCE(MAX(p.stop),0) latest FROM channel_names n "
                "JOIN channels c ON c.guide=n.guide AND c.id=n.channel "
                "LEFT JOIN programmes p ON p.guide=n.guide AND p.channel=n.channel "
                "WHERE n.guide=? AND n.name=? GROUP BY n.channel,c.name ORDER BY latest DESC",
                (fallback_key, norm_name(name)[:300])).fetchall()
            found = next((item for item in found_rows
                          if int(item["latest"] or 0) >= now and
                          timeshift_suffix(name) == timeshift_suffix(str(item["name"] or ""))), None)
            if found:
                resolved = str(found["channel"])
                rows = con.execute(
                    "SELECT start,stop,title,subtitle,descr FROM programmes WHERE guide=? AND channel=? AND stop>=? AND start<=? ORDER BY start",
                    (fallback_key, resolved, now - days * 86400, now + 3 * 86400)).fetchall()
                used_fallback = bool(rows)
    return {"ok": True, "ready": bool(row and row["updated"]), "updated": int(row["updated"] if row else 0),
            "channel": resolved, "fallback": used_fallback, "programmes": [dict(item) for item in rows]}


VOD_ACTIONS = {
    "get_vod_categories": (900, set()),
    "get_series_categories": (900, set()),
    "get_vod_streams": (600, {"category_id"}),
    "get_series": (600, {"category_id"}),
    "get_vod_info": (21600, {"vod_id"}),
    "get_series_info": (3600, {"series_id"}),
}


def berlin_day_start(now: int) -> int:
    local = datetime.fromtimestamp(now, ZoneInfo("Europe/Berlin"))
    edge = local.replace(hour=7, minute=0, second=0, microsecond=0)
    if local < edge:
        edge -= timedelta(days=1)
    return int(edge.timestamp())


def compact_vod(action: str, data: Any, now: int) -> Any:
    if action not in ("get_vod_streams", "get_series") or not isinstance(data, list):
        return data
    kind = "series" if action == "get_series" else "movies"
    id_field = "series_id" if kind == "series" else "stream_id"
    fields = ("name", "original_name", "stream_icon", "cover", "movie_image", "poster",
              "category_id", "container_extension", "rating", "year", "genre", "plot",
              "added", "add_date", "date_added", "created", "created_at", "updated",
              "updated_at", "last_modified", "releaseDate", "release_date", "items")
    with closing(db()) as con:
        existing = {str(row["item_id"]): row for row in con.execute(
            "SELECT item_id,fingerprint,first_seen,changed_at FROM vod_seen WHERE kind=?", (kind,)).fetchall()}
        initialized = bool(existing)
        out = []
        cutoff = berlin_day_start(now)
        content_maxima: list[int] = []
        global_content_max = 0
        for raw_item in data:
            content_max = 0
            if kind == "series" and isinstance(raw_item, dict):
                inner = raw_item.get("items") if isinstance(raw_item.get("items"), list) else []
                for episode in inner:
                    if not isinstance(episode, dict):
                        continue
                    for field in ("id", "stream_id"):
                        value = str(episode.get(field, ""))
                        if value.isdigit():
                            content_max = max(content_max, int(value))
                if not content_max:
                    value = str(raw_item.get("series_id", ""))
                    if value.isdigit():
                        content_max = int(value)
            content_maxima.append(content_max)
            global_content_max = max(global_content_max, content_max)
        previous_content_max = 0
        if kind == "series":
            meta = con.execute("SELECT value FROM vod_meta WHERE key='series_content_max'").fetchone()
            previous_content_max = int(meta["value"] or 0) if meta else 0
        for position, raw in enumerate(data):
            if not isinstance(raw, dict):
                continue
            item_id = raw.get(id_field)
            if item_id is None and kind == "series":
                # Multi-stream series have no series_id. Use the same stable
                # identity ingredients as the widget.
                inner = raw.get("items") if isinstance(raw.get("items"), list) else []
                first_url = str((inner[0].get("url") or inner[0].get("stream_url") or "") if inner and isinstance(inner[0], dict) else "")
                item_id = "ms:" + hashlib.sha256((str(raw.get("name", "")) + "|" + first_url).encode()).hexdigest()
            if item_id is None:
                continue
            row = {id_field: raw.get(id_field)} if raw.get(id_field) is not None else {}
            for field in fields:
                if field in raw:
                    row[field] = raw[field]
            # Provider order is authoritative: newest/updated entries are first.
            row["_androzon_order"] = position
            fp_fields = [raw.get(id_field), raw.get("name"), raw.get("added"), raw.get("updated"),
                         raw.get("updated_at"), raw.get("last_modified")]
            if kind == "series" and isinstance(raw.get("items"), list):
                fp_fields.append([(e.get("id"), e.get("episode_num"), e.get("title"))
                                  for e in raw["items"] if isinstance(e, dict)])
            fingerprint = hashlib.sha256(json.dumps(fp_fields, ensure_ascii=False, sort_keys=True,
                                                     default=str).encode()).hexdigest()
            old = existing.get(str(item_id))
            if old is None:
                first_seen = now if initialized else 0
                changed_at = first_seen
            else:
                first_seen = int(old["first_seen"] or 0)
                changed_at = int(old["changed_at"] or 0)
                # Film metadata is routinely rewritten in bulk by Sharavoz.
                # That is not a new arrival: only a previously unseen film may
                # receive today's badge. Keep series fingerprint handling for
                # whole-series catalogue changes.
                if kind == "series" and str(old["fingerprint"]) != fingerprint:
                    changed_at = now
            if kind == "series" and content_maxima[position] > 0:
                if ((previous_content_max > 0 and content_maxima[position] > previous_content_max) or
                        (previous_content_max == 0 and content_maxima[position] == global_content_max)):
                    # Sharavoz often publishes a complete series without an
                    # added timestamp/category. Episode IDs are monotonic, so
                    # the newest content edge identifies today's series.
                    changed_at = now
            con.execute("INSERT OR REPLACE INTO vod_seen(kind,item_id,fingerprint,first_seen,changed_at,last_seen) VALUES(?,?,?,?,?,?)",
                        (kind, str(item_id), fingerprint, first_seen, changed_at, now))
            fresh = first_seen if kind == "movies" else max(first_seen, changed_at)
            if fresh > 0:
                # Keep historical discovery time for stable newest-first order.
                # The separate fresh flag expires at the next 07:00 boundary.
                row["_androzon_changed"] = fresh
            if fresh >= cutoff:
                row["_androzon_fresh"] = fresh
            out.append(row)
        if kind == "series" and global_content_max > 0:
            con.execute("INSERT OR REPLACE INTO vod_meta(key,value) VALUES('series_content_max',?)",
                        (str(max(previous_content_max, global_content_max)),))
        con.commit()
    return out


def media24_request(key: str, action: str, params: dict[str, str]) -> Any:
    query = {"username": key, "password": key, "action": action, **params}
    url = "https://app.media24.cc/json/c/player_api.php?" + urllib.parse.urlencode(query)
    req = urllib.request.Request(url, headers={"User-Agent": "AndrozonTV/1.0", "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=75) as response:
        raw = response.read(64 * 1024 * 1024 + 1)
    if len(raw) > 64 * 1024 * 1024:
        raise ValueError("VOD response too large")
    return json.loads(raw.decode("utf-8-sig"))


@app.post("/v1/vod")
def vod_proxy(body: dict[str, Any]) -> JSONResponse:
    """Credential-safe cached adapter for the Sharavoz/Media24 catalogue."""
    key = str(body.get("key", "")).strip()
    action = str(body.get("action", "")).strip()
    if not key or len(key) > 256 or action not in VOD_ACTIONS:
        raise HTTPException(400, "invalid VOD request")
    ttl, allowed = VOD_ACTIONS[action]
    raw_params = body.get("params", {})
    if not isinstance(raw_params, dict):
        raise HTTPException(400, "invalid VOD parameters")
    compact = bool(body.get("compact", False))
    params: dict[str, str] = {}
    for name, value in raw_params.items():
        if name not in allowed:
            raise HTTPException(400, "invalid VOD parameter")
        text = str(value).strip()
        if not re.fullmatch(r"[A-Za-z0-9_.:-]{1,128}", text):
            raise HTTPException(400, "invalid VOD parameter")
        params[name] = text
    # Catalogue lists are identical for all current Sharavoz subscriptions and
    # contain metadata/IDs only. Detail responses may embed user-specific URLs,
    # so their cache is isolated by a one-way key hash. The key itself is never
    # written to disk or logs.
    scope = "shared" if action in ("get_vod_categories", "get_series_categories",
                                    "get_vod_streams", "get_series") else hashlib.sha256(key.encode()).hexdigest()
    compact_version = "compact-v3" if compact else "raw"
    signature = json.dumps([scope, action, sorted(params.items()), compact_version], ensure_ascii=True, separators=(",", ":"))
    cache_key = hashlib.sha256(signature.encode()).hexdigest()
    now = int(time.time())
    with closing(db()) as con:
        cached = con.execute("SELECT payload FROM vod_cache WHERE cache_key=? AND expires>?", (cache_key, now)).fetchone()
    if cached:
        return JSONResponse(json.loads(str(cached["payload"])), headers={"X-Androzon-Cache": "hit"})
    try:
        data = media24_request(key, action, params)
    except Exception as exc:
        raise HTTPException(502, "Sharavoz catalogue unavailable") from exc
    if compact:
        data = compact_vod(action, data, now)
    payload = json.dumps(data, ensure_ascii=False, separators=(",", ":"))
    if scope == "shared" and key in payload:
        private_sig = json.dumps([hashlib.sha256(key.encode()).hexdigest(), action,
                                  sorted(params.items()), compact_version],
                                 ensure_ascii=True, separators=(",", ":"))
        cache_key = hashlib.sha256(private_sig.encode()).hexdigest()
    with closing(db()) as con:
        con.execute("INSERT OR REPLACE INTO vod_cache(cache_key,payload,updated,expires) VALUES(?,?,?,?)",
                    (cache_key, payload, now, now + ttl))
        con.execute("DELETE FROM vod_cache WHERE expires<?", (now - 86400,))
        con.commit()
    return JSONResponse(data, headers={"X-Androzon-Cache": "miss"})


@app.get("/v1/status")
def status(guide: str) -> dict[str, Any]:
    try:
        key, _ = ensure_guide(guide)
    except ValueError as exc:
        raise HTTPException(400, str(exc))
    with closing(db()) as con:
        row = con.execute("SELECT updated,attempted,status,error FROM guides WHERE key=?", (key,)).fetchone()
    return {"ok": True, **(dict(row) if row else {"status": "new"})}
