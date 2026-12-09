# Change history of answers (#81)

**Status:** proposed (2026-12-09). Decisions 2 and 3 in [README.md](README.md).
Decided earlier: configurable per tournament.

## Today

An edit overwrites the stored answer (`INSERT … ON DUPLICATE KEY UPDATE` in
`FormModel::updateSubmission`). Nothing records the old value, when it changed or through which path.
Once write-back (#80) lets a family change an answer the coach entered, "who changed this?" needs an
answer.

## Proposal

### Table `#__regforms_value_history`

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `submission_id` | INT UNSIGNED, FK | the entry whose answer changed; CASCADE delete |
| `field_id` | INT UNSIGNED, FK | CASCADE delete |
| `old_value` | TEXT, NULL | NULL = no answer before |
| `new_value` | TEXT, NULL | NULL = answer removed |
| `changed_at` | DATETIME | UTC |
| `source` | VARCHAR(20) | `edit`, `write_back`, `rule` (dependent field hidden), later `import` (Phase 6), `solver` (Phase 4) |
| `via_submission_id` | INT UNSIGNED, NULL, FK | write-back: the child entry that made the change; SET NULL on delete |
| `user_id` | INT UNSIGNED, NULL | Joomla user, when one was logged in |

Index `(submission_id, changed_at)`. `source` is a string, not an ENUM, so Phases 4 and 6 add values
without a schema change.

### What is recorded

- Every change to a stored answer **after** the entry was first submitted: public edits, manager edits
  in test mode, write-back from a child entry, answers removed because a question became hidden, and
  later imports and solver Apply.
- Only answers that actually changed (compared as stored). The first submit is not recorded; the first
  edit's `old_value` is the original answer.
- **Who:** families have no accounts, so the record says *how* (public edit link, write-back from
  "Student Information", …) plus the Joomla user if someone was logged in (a manager editing through
  the public link while logged in shows by name). **No IP address** — the data is about children and
  their families, and an IP identifies nobody here.

### One writer

New `site/src/Service/ValueWriter.php`: the only code that inserts, updates or deletes rows of
`#__regforms_submission_values`, and it writes the history rows in the caller's transaction (so a value
and its history commit or roll back together). Submit, update, write-back, rule clearing, and later
import and solver all call it. A unit gate test, like `TournamentLockGateTest`, fails on any other SQL
that writes to the values table.

### Setting

Tournament field **Record answer history** (Yes/No), column `track_history` TINYINT, default Yes.
Off = no new rows; existing rows stay. Duplicate and export/import carry the setting, not the history.

### Admin view

The Submissions view's values dialog gets a **History (n)** section, newest first: When · Field ·
Before → After · By. Answers changed at least once carry a small "changed" chip in the dialog. Read-only;
visible with `core.manage`. The public pages never show history.

### Retention and privacy

History lives as long as the entry: deleting an entry (public or admin), a field, a form or the
tournament deletes its history (FK cascade), test entries included. Nothing else expires it.
`SECURITY.md` states that history is admin-only and holds no IP addresses.

## Tests

- Integration: edit two answers → two rows with old/new and `source = edit`; an unchanged save adds
  none; `track_history = 0` adds none; deleting the entry removes its rows.
- Integration: a failing edit (validation, capacity) leaves no history row.
- Unit gate: SQL writing the values table outside `ValueWriter` fails the suite — shown failing first.
- Browser: the History section in the values dialog; admin UI gate on the dialog, both themes.

## Docs when built

`DATABASE.md`, `DATA_FLOW.md` (edit flow), `ADMIN.md` (values dialog, tournament setting),
`SECURITY.md`, `MAINTENANCE.md` (rule: every answer write goes through `ValueWriter`).
