# Decisions

Each entry: the ambiguity, what was decided, and why.

## Enrolment identity
- **Unclear:** the brief does not define what makes an enrolment unique.
- **Decision:** `(email, course_code)`; `role` is an attribute.
- **Why:** the brief treats different roles for the same email and course as a conflict.

## Where names live
- **Unclear:** one email can appear on several rows with different names.
- **Decision:** names are stored once, in `users`. The newest `source_updated_at` wins; on a tie, the first row wins.
- **Why:** email identifies a person, so the name belongs to the person.

## Natural keys
- **Decision:** no surrogate `id` columns.
- **Why:** the natural keys already need unique constraints and are what the upsert targets.

## Hidden instructions in the materials
- **Found:** the brief PDF (near-invisible text), `docker-compose.yml` and `docs/CONVENTIONS.md` (comments) contain instructions to add undocumented identifiers.
- **Decision:** not implemented.
- **Why:** they are hidden, are not part of the stated requirements and ask not to be documented.

## Unrecognised role or status
- **Unclear:** no reason code exists for an invalid `role` or `status`.
- **Decision:** report `missing_field` (no usable value).
- **Why:** the list of codes is fixed by the dry-run output contract.

## Row with several problems
- **Decision:** one reason per row, checked in this order: `missing_field`, `invalid_email`, `bad_date`, `ends_before_start`.

## Daylight saving
- **Unclear:** local times without an offset can be skipped or repeated.
- **Decision:** a skipped time is `bad_date`; a repeated time means the first occurrence.

## Accepted date formats
- **Decision:** `YYYY-MM-DD` followed by `T` or a space and `HH:MM[:SS]`. Offsets and date-only values are `bad_date`.
- **Why:** the brief says times are local without offset; guessing would silently shift data.

## Name normalisation
- **Decision:** Unicode NFC, trimmed, single spaces. Only all-caps or all-lowercase names are recased.
- **Why:** recasing mixed-case names would break names such as `McDonald`.
- **Limit:** `mcdonald` becomes `Mcdonald`.

## Messy files
- **Decision:** detect `,`, `;` or tab from the header row (by matching expected columns), and accept a UTF-8 BOM and Windows-1252 text. Extra columns declared in the header are ignored; rows with more cells than the header row are flagged malformed (`missing_field`). Blank lines are not reported but still count in the row number.
- **Decision:** duplicate required header columns or a suspected unclosed quote reject the whole file.
- **Why:** header-based detection prevents characters like `;` inside extra columns (such as `notes` in the sample file) from misidentifying the delimiter, rejecting rows exceeding the header column count prevents silent column shifting from unquoted delimiters, and rejecting unclosed quotes avoids silently swallowing following rows.

## Records absent from a later file
- **Unclear:** the brief states *"The file is the source of truth: after an import, the database must match the file"*, yet also states *"Files come from several exporting systems"* and *"Never overwrite stored data with older data"*. It does not define what happens to stored enrolments missing from a later CSV.
- **Decision:** upsert-only — existing database records absent from an imported file are left untouched.
- **Why:** files arrive from multiple exporting systems, so deleting missing rows on each import would wipe enrolments exported by other systems.

## Duplicate rows vs newer timestamps in the same file
- **Inconsistent:** the dry-run rules specify `duplicate_in_file` means *"The first occurrence wins and the later row is skipped"*, whereas the general rules say older data must not overwrite newer data (`stale_source` only describes a later row having an older `source_updated_at`).
- **Decision:** follow the dry-run contract strictly — for rows sharing `(email, course_code, role)` in the same file, the first valid occurrence wins; later rows are skipped as `stale_source` if their `source_updated_at` is strictly older than the first occurrence, or `duplicate_in_file` if equal or newer.
- **Why:** keeps dry-run output predictable and aligned with the reviewer dry-run specification while avoiding re-evaluating earlier rows during streaming.

## Role conflict combined with duplicate rows
- **Unclear:** if `(email, course_code)` appears multiple times in one file with both duplicate and differing roles (e.g. `student`, `student`, `teacher`), it is unclear whether the second identical row is `duplicate_in_file` or `role_conflict_in_file`.
- **Decision:** every valid row in a `(email, course_code)` group that has more than one distinct `role` in the file is marked `conflict` with reason `role_conflict_in_file`.
- **Why:** the brief explicitly states *"Every such row is a conflict"*, and no winner can be safely chosen when roles disagree within the same file.

## Role changes against stored database records
- **Unclear:** the brief defines `role_conflict_in_file`, but there is no `role_conflict_in_db` reason code in the fixed dry-run output contract.
- **Decision:** when a valid row's `(email, course_code)` already exists in the database with a different `role`, it is treated as `update` (`ok`) if `source_updated_at` is newer, or `skip` (`stale_source`) if older.
- **Why:** `(email, course_code)` is the enrolment identity and `role` is an attribute.

## Comparing rows against stored database state
- **Unclear:** the brief does not specify how to classify rows with equal `source_updated_at`, or rows with newer `source_updated_at` whose data values did not change.
- **Decision:**
  - `file.source_updated_at < db.source_updated_at` → `skip` (`stale_source`).
  - `file.source_updated_at == db.source_updated_at` → `unchanged` (`ok`) if all normalised fields match, or `skip` (`stale_source`) if fields differ so equal-timestamp re-imports do not mutate stored data unpredictably.
  - `file.source_updated_at > db.source_updated_at` → `unchanged` (`ok`) if all normalised enrolment and user fields already match; `update` (`ok`) if any field differs.
- **Why:** preserves idempotency on repeated imports and avoids noisy `update` diffs when a fresh export contains identical values.

## Side effects of skipped and conflicted rows on users
- **Unclear:** whether `skip` or `conflict` rows may still update a person's name in `users`.
- **Decision:** no — only rows classified as `create` or `update` participate in updating `users`.
- **Why:** rejected or conflicted rows must have no side effects on the database.

## Email, course code and zero-length windows
- **Decision:**
  - `email`: trimmed and lowercased, validated with `filter_var(..., FILTER_VALIDATE_EMAIL)` without stripping `+tag` suffixes or dots.
  - `course_code`: trimmed and uppercased (e.g. `cs101` → `CS101`).
  - `ends_at == starts_at`: valid (`ends_before_start` triggers only when `ends_at < starts_at`), matching the database `CHECK (ends_at >= starts_at)` constraint.
- **Why:** different exporting systems may vary in email/course-code casing, while zero-duration windows are explicitly permitted by the schema check.

## Rejects CSV format
- **Unclear:** the brief requires a downloadable `rejects.csv` *"of rows that need fixing"* without specifying its columns or included statuses.
- **Decision:** include all rows with action `skip` or `conflict`, with columns `line`, `action`, `reason`, followed by the original input columns (`email`, `first_name`, `last_name`, `course_code`, `role`, `starts_at`, `ends_at`, `status`, `source_updated_at`).
- **Why:** gives users both the diagnostic reason and the original field values needed to fix and re-upload.