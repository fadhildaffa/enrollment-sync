# Enrolment Sync

A tool for synchronising student, teacher, and assistant enrolment exports from Student Information Systems (SIS) into PostgreSQL. A single PHP 8.4 import core powers the CLI, HTTP API, and React TypeScript Web UI.

## Overview

Import pipeline:

1. **Upload / Read** – Streams CSV files (`,`, `;`, or tab-delimited, UTF-8 BOM, Windows-1252, extra columns ignored).
2. **Parse & Normalise** – Normalises emails (`trim` + lowercase), course codes (`trim` + uppercase), display names (Unicode NFC, whitespace collapsed, smart recasing), and institution-local `Pacific/Auckland` timestamps to UTC.
3. **Validate & Diff Preview** – Classifies every row (`create`, `update`, `unchanged`, `skip`, `conflict`) with explicit reason codes before any database write.
4. **Apply** – Batches upserts inside a PostgreSQL transaction protected by an advisory lock (`pg_advisory_xact_lock`) so concurrent imports never corrupt data, and preserves newer stored values (`source_updated_at`).

Designed to handle 200,000+ rows within `PHP memory_limit=128M` using a two-pass streaming design and chunked database queries.

## Quick Start (Docker Compose)

1. Optionally copy `.env.example` to `.env` and adjust credentials/ports (`DB_USER`, `DB_PASSWORD`, `DB_NAME`, `DB_EXTERNAL_PORT`, `API_PORT`, `WEB_PORT`). Defaults fall back to `sync` / `sync` / `sync`.
2. Start all services (PostgreSQL 16, PHP 8.4 API, React Vite Web UI):

```bash
docker compose up --build
```

Services started:
- **PostgreSQL 16**: `localhost:5432` (configurable via `DB_EXTERNAL_PORT`)
- **HTTP API**: `http://localhost:8000` (health check at `GET /health`)
- **Web UI**: `http://localhost:5173`

## Configuration

All database connection settings are read from environment variables (never hard-coded):

| Variable | Description | Default in Compose |
| --- | --- | --- |
| `DB_HOST` | PostgreSQL host | `db` |
| `DB_PORT` | PostgreSQL port | `5432` |
| `DB_USER` | PostgreSQL username | `sync` |
| `DB_PASSWORD` | PostgreSQL password | `sync` |
| `DB_NAME` | PostgreSQL database name | `sync` |
| `API_PROXY_TARGET` | Upstream API URL for Vite proxy | `http://api:8000` |
| `VITE_API_BASE_URL` | Optional explicit API base URL for UI | `""` (uses Vite proxy) |

## Running the CLI

Create or verify the schema:

```bash
php bin/sync create-schema
```

Run a dry-run preview (does not modify the database):

```bash
php -d memory_limit=128M bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

Apply an import with human-readable output:

```bash
php -d memory_limit=128M bin/sync import --file sample/enrolments_sample.csv --format=text
```

When running via Docker Compose:

```bash
docker compose exec api php -d memory_limit=128M bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

## Web UI

Open `http://localhost:5173`:

1. Choose a CSV file and click **Upload & Preview**.
2. Inspect the summary counts and filter rows by action, reason code, or search text.
3. Click **Apply Import** to commit valid changes to PostgreSQL.
4. Click **Download rejects.csv** to export skipped and conflicted rows with their reason codes for fixing.

## HTTP API

All endpoints share the same `ImportService` core as the CLI:

- `GET /health` – Liveness check (`{"status":"ok"}`).
- `POST /api/imports/preview` – Multipart `file` upload; runs dry-run preview and returns `{ token, filename, summary, rows, total, page, pageSize }`.
- `GET /api/imports/{token}/rows?action=&reason=&search=&page=1&pageSize=50` – Paginated/filtered diff rows.
- `POST /api/imports/{token}/apply` – Applies the staged CSV inside an advisory-locked transaction.
- `GET /api/imports/{token}/rejects.csv` – Downloads `rejects.csv` containing `skip` and `conflict` rows.
- `POST /api/imports?dry_run=false` – Direct single-request CSV upload endpoint.

## Running Tests

Unit tests (no external database required, includes 200,000-row `memory_limit=128M` verification):

```bash
composer test
```

PostgreSQL integration tests (requires `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, e.g. inside the `api` container):

```bash
docker compose exec api composer test:all
```

Frontend TypeScript strict type-check and production build:

```bash
npm --prefix web run typecheck
npm --prefix web run build
```

## Design Decisions & AI Notes

- [DECISIONS.md](DECISIONS.md) – Resolution of brief ambiguities and edge cases.
- [AI_USAGE.md](AI_USAGE.md) – Where AI tools helped and where AI output required correction.
