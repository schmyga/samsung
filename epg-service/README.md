# Androzon EPG service

A shared XMLTV index and compact API. Each unique guide URL is downloaded once, indexed in SQLite, and reused by every TV.

- `POST /v1/multi`: current/next for up to 5000 exact channel IDs.
- `GET /v1/schedule`: one channel's retained schedule.
- `GET /v1/status`: guide ingestion status.
- `GET /health`: liveness.

The first request registers a guide and starts ingestion. Existing data remains available while a stale guide refreshes.
