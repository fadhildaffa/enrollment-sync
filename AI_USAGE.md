# AI usage

## Where AI helped
- Analysing the brief and listing ambiguities in `DECISIONS.md`.
- Project setup: Docker configuration, database connection, schema, and `create-schema` command.
- Structuring the shared two-pass streaming `ImportService`, CLI, HTTP API, React TypeScript UI, and PHPUnit test suite.

## Where AI output was wrong or needed correcting
1. **Repeated DST fall-back time in `Pacific/Auckland`**
   - **What was wrong:** Initial timestamp parsing relied directly on `DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', ..., new DateTimeZone('Pacific/Auckland'))`. On repeated fall-back wall-clock times (such as `2026-04-05T02:30:00`), PHP silently picked the *second* occurrence (`+12:00`, `14:30:00Z`) instead of the *first* occurrence (`+13:00`, `13:30:00Z`) specified in `DECISIONS.md`.
   - **How I noticed:** Tested the DST transition timestamps directly with `php -r` before locking in the unit tests.
   - **How I fixed it:** Updated `AucklandTime::parseToUtc()` to probe 3600 seconds earlier and use that timestamp when it formats to the same local wall-clock time, plus added a dedicated regression test in `AucklandTimeTest`.

2. **Leftover guard in `bin/sync` blocking `import` subcommand**
   - **What was wrong:** When refactoring `bin/sync` to delegate to `SyncApplication`, the legacy `if ($arguments !== ['create-schema']) { exit(EXIT_USAGE); }` block remained above `exit($app->run($argv))`, causing `php bin/sync import ...` to exit with usage error `2`.
   - **How I noticed:** Ran `php -d memory_limit=128M bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json` inside the `api` container.
   - **How I fixed it:** Removed the legacy guard in `bin/sync` and added a subprocess test in `SyncApplicationTest` that executes `bin/sync` directly.

3. **Delimiter detection and host/container `node_modules` conflict**
   - **What was wrong:** Naive delimiter guessing across the whole file would be misled by `;` inside extra columns (like the `notes` column in `sample/enrolments_sample.csv`), and sharing macOS `web/node_modules` into the Linux `node:22` container breaks native `esbuild` binaries.
   - **How I noticed:** Inspected row 21 of `enrolments_sample.csv` and reviewed the Docker volume mounts for `web`.
   - **How I fixed it:** Restricted delimiter detection to the header row in `CsvReader` and isolated container dependencies using a named volume `web_node_modules` in `docker-compose.yml`.
