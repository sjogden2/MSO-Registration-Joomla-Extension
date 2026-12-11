# Change history of answers (#81)

**Status:** decided 2026-12-10 (decisions 2 and 3 in [README.md](README.md): on for every tournament,
no IP address); built in 1.22.0 (step 2).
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
| `source` | VARCHAR(20) | `edit`, `write_back`, `rule` (dependent field hidden), `solver` (Schedule Solver Apply, 1.19.0), later `import` (Phase 6) |
| `via_submission_id` | INT UNSIGNED, NULL, FK | write-back: the child entry that made the change; SET NULL on delete |
| `user_id` | INT UNSIGNED, NULL | Joomla user, when one was logged in |

Index `(submission_id, changed_at)`. `source` is a string, not an ENUM, so Phases 4 and 6 add values
without a schema change.

### What is recorded

- Every change to a stored answer **after** the entry was first submitted: public edits, manager edits
  in test mode, write-back from a child entry, answers removed because a question became hidden, the
  Schedule Solver's Apply (picks replaced or cleared, *Will not participate*; by the admin who applied),
  and later imports. Entries that Apply creates are new entries: their first answers are not history.
- Only answers that actually changed (compared as stored). The first submit is not recorded; the first
  edit's `old_value` is the original answer.
- **Who:** families have no accounts, so the record says *how* (public edit link, write-back from
  "Student Information", …) plus the Joomla user if someone was logged in (a manager editing through
  the public link while logged in shows by name). **No IP address** — the data is about children and
  their families, and an IP identifies nobody here.

### One writer

New `site/src/Service/ValueWriter.php` (site namespace, shared with the admin like `TournamentMutex`):
the only code that inserts, updates or deletes rows of `#__regforms_submission_values`, and it writes
the history rows in the caller's transaction (so a value and its history commit or roll back together).

Today three places write answers: `FormModel` submit (`insertObject`) and update (`INSERT … ON DUPLICATE
KEY UPDATE`), and `SchedulesolverModel::upsertSubmissionValue()` (Apply, 1.19.0). All three move to
`ValueWriter`; write-back, rule clearing and Phase 6 import use it from the start. A unit gate test,
like `TournamentLockGateTest`, scans `site/src` and `admin/src` and fails on any other code that writes
the values table (`insertObject`/`INSERT`/`UPDATE`/`DELETE` naming it, or `SubmissionValueTable`
stores) — shown failing on today's three writers first. Apply already skips unchanged values, so it
records only real changes.

### Setting

Tournament field **Record answer history** (Yes/No), column `track_history` TINYINT, default Yes.
Off = no new rows; existing rows stay. Duplicate and export/import carry the setting, not the history
(export format v4, shared with the other Phase 5 notes — v3 is taken by 1.16.0).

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
- Integration `[Solver]`: Apply records each replaced or cleared pick as `source = solver` with the
  admin's user id; values it leaves unchanged and entries it creates add none; a refused Apply (changed
  proposal, hidden) adds none.
- Unit gate: code writing the values table outside `ValueWriter` fails the suite — shown failing first.
- Browser: the History section in the values dialog; admin UI gate on the dialog, both themes.

## Docs when built

`DATABASE.md`, `DATA_FLOW.md` (edit flow), `ADMIN.md` (values dialog, tournament setting),
`SECURITY.md`, `MAINTENANCE.md` (rule: every answer write goes through `ValueWriter`).

## As built (1.22.0)

- As designed: table, `track_history` (default 1, on for existing tournaments), `ValueWriter` with the gate,
  Apply as `solver` with the admin's user id.
- **Admin view, changed from the note:** the values dialog exists only for linked-form entries, but the entries
  write-back will change are sub-form entries (Student). So every root row, sub-form entry and submitted linked
  form with changes gets a clock button, *Change history (n)*, opening a history dialog; the linked-form values
  dialog also shows the **changed** chips and the list, as planned.
- "No answer" is one state: a missing row and an empty stored answer both read as no answer, so a blank saved for
  an unanswered question records nothing, and a recorded first answer has `old_value` NULL.
- *By* reads how, then who: "Public edit link", "Schedule Solver Apply", or "*Name* · Public edit link" when a
  Joomla user was logged in.
