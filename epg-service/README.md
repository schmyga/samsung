# Androzon EPG service

A shared XMLTV index and compact API. Each unique guide URL is downloaded once, indexed in SQLite, and reused by every TV.

- `POST /v1/multi`: current/next for up to 5000 exact channel IDs.
- `GET /v1/schedule`: one channel's retained schedule.
- `GET /v1/status`: guide ingestion status.
- `POST /v1/vod`: cached Sharavoz/Media24 catalogue adapter. Compact responses preserve provider order, and daily snapshots track genuinely new/updated entries from 07:00 Europe/Berlin. Provider keys are accepted only in HTTPS request bodies, never persisted, and detail caches are isolated by one-way key hashes.
- `GET /health`: liveness.

The first request registers a guide and starts ingestion. Existing data remains available while a stale guide refreshes.
