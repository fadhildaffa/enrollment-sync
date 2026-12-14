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