# Database Schema & Field Types

All tables use `InnoDB` with `utf8mb4`. Foreign keys enforce referential integrity with `CASCADE` deletes (except `parent_submission_id` which uses `SET NULL`).

---

## Tables

### `#__regforms_tournaments`

Top-level entity. Each tournament contains a tree of form definitions.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | Auto-increment |
| `title` | VARCHAR(255) | Tournament name |
| `slug` | VARCHAR(255), UNIQUE | URL-safe identifier |
| `notes` | TEXT | Notes for administrators; never shown on the site. Was `description` until 1.71.0 (renamed, text kept) |
| `status` | ENUM(`draft`, `open`, `closed`, `hidden`) | Public visibility and whether submissions are accepted |
| `bcc_emails` | TEXT | Comma-separated BCC addresses for all outgoing emails |
| `email_from` | VARCHAR(255) | From address of the tournament's emails; empty = the site's. Must be on an allowed sender domain ([EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#sender)). Added in 1.21.0 |
| `email_from_name` | VARCHAR(100) | Sender name; empty = the site's From name. Added in 1.21.0 |
| `email_reply_to` | VARCHAR(255) | Reply-To address; empty = the site's Reply-To. Added in 1.21.0 |
| `track_history` | TINYINT(1) | Record answer history (`#__regforms_value_history`); default 1, set on for existing tournaments by the 1.22.0 update. Added in 1.22.0 |
| `setup_check` | TINYINT(1) | Show the setup check in the tournament editor ([ADMIN.md](ADMIN.md#setup-check)); default 1. Added in 1.70.0 |
| `setup_ignored` | TEXT | The setup check warnings an admin ignored: JSON list of warning keys (`team-field:<form code>` …); NULL = none. Added in 1.70.0 |
| `created` | DATETIME | |
| `modified` | DATETIME | Auto-updated |
| `created_by` | INT UNSIGNED | Joomla user ID |

**Status behavior** (see [SECURITY.md](SECURITY.md#tournament-status)):
- `draft` — Public pages return 404; logged-in managers can test it (their submissions are test entries).
- `open` — Accepts new submissions and edits.
- `closed` — No new submissions, no edits; forms and summaries stay viewable, read-only.
- `hidden` — Finished tournaments: 404 on the public site for everyone (added in 1.10.0).

### `#__regforms_form_definitions`

Defines the structure of a form. Forms are organized in a tree via `parent_form_id`.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | |
| `tournament_id` | INT UNSIGNED, FK | References `tournaments.id`, CASCADE delete |
| `parent_form_id` | INT UNSIGNED, FK, NULL | Self-referencing. NULL = division. CASCADE delete |
| `relationship_type` | ENUM(`division`, `sub_form`, `linked`) | See below |
| `title` | VARCHAR(255) | The form's **Name** (required; admin use). Families see it when `display_title` is empty |
| `display_title` | VARCHAR(255) | **Display Name** (1.48.0, N35): what families see, `''` = the Name (`FormName::shown()`) |
| `code` | VARCHAR(100) | URL-safe identifier for email block placeholders. Auto-generated from the Name. Unique within a tournament |
| `description` | TEXT | Instructions shown above form fields (divisions and linked forms; a sub-form's is not shown, and the editor does not offer it) |
| `notes` | TEXT, NULL | **Notes** (1.72.0, P10): for administrators only; never shown on the site |
| `sort_order` | INT | Display order among siblings |
| `max_instances` | INT UNSIGNED | Max entries per parent submission (`sub_form`; enforced server-side). A `linked` form can be submitted once per parent |
| `schedule_config` | JSON, NULL | Schedule configuration for self-schedule linked forms. See [Schedule Config](#schedule_config-json-structure) |
| `team_field_id` | INT UNSIGNED, NULL | Divisions only (1.30.0): the question whose options are the expected teams, a Dropdown or Multiple Choice question of the form itself (`TeamField`). Read by the Submissions page. NULL = none; cleared when the question is deleted. Not a foreign key (a cascade from the form's own fields would block deleting the form) |
| `created` / `modified` | DATETIME | |

**Relationship types:**
- **`division`** — Top-level form (*Division* in the admin; stored as `root` before 1.69.0, N50). Entry point for submissions. No parent.
- **`sub_form`** — Inline repeatable section within parent form. Submitted together with parent. Example: adding multiple students to a team registration. `max_instances` controls how many can be added.
- **`linked`** — Separate form submitted independently, linked to a parent submission. Reached via invitation email URL. Example: a parent permission slip linked to a student's registration.

### `#__regforms_form_fields`

Individual fields on a form. Uses JSON columns for flexible per-type configuration.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | |
| `form_definition_id` | INT UNSIGNED, FK | CASCADE delete |
| `field_type` | VARCHAR(30) | See field types below |
| `label` | VARCHAR(255) | Display label |
| `name` | VARCHAR(100) | Field code — URL-safe identifier (auto-generated from label via `OutputFilter::stringURLSafe`). Unique within a form. Used in email placeholders |
| `help_text` | TEXT | Shown below the field |
| `required` | TINYINT(1) | |
| `options` | JSON | Array of string options (for choice fields) |
| `validation_rules` | JSON | Custom validation config |
| `field_config` | JSON | Type-specific: `columns`, `rows`, `min`, `max`, `scaleLabelLow`, `scaleLabelHigh`, `mediaUrl`, `optionLimits`, or schedule event config (see below). Any type: `showWhen`, `fillFrom` (see below) |
| `sort_order` | INT | Display order within form |
| `created` / `modified` | DATETIME | |

### `#__regforms_submissions`

EAV header. One row per form submission.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | |
| `uuid` | CHAR(36), UNIQUE | Public identifier. Used in URLs and email links |
| `tournament_id` | INT UNSIGNED, FK | CASCADE delete |
| `form_definition_id` | INT UNSIGNED, FK | Which form was submitted. CASCADE delete |
| `parent_submission_id` | INT UNSIGNED, FK, NULL | Links sub-form/linked entries to parent. SET NULL on parent delete |
| `status` | ENUM(`draft`, `submitted`, `edited`) | |
| `submitted_by_email` | VARCHAR(255) | Captured from the first EMAIL field in the submission |
| `is_test` | TINYINT(1) | 1 = test entry: made by a manager while the tournament was a draft, or added under such an entry (added in 1.10.0) |
| `created` / `modified` | DATETIME | |

### `#__regforms_submission_values`

EAV body. One row per field answer per submission.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | |
| `submission_id` | INT UNSIGNED, FK | CASCADE delete |
| `field_id` | INT UNSIGNED, FK | References `form_fields.id`. CASCADE delete |
| `value` | TEXT | String value (max 10,000 characters). Arrays stored pipe-delimited (`a | b | c`); grids as `Row: Column | Row: Column` |

**Unique constraint:** `(submission_id, field_id)` — one value per field per submission. Used for upsert on edit.

**Written only by `ValueWriter`** (`site/src/Service/ValueWriter.php`), which records changes in
`#__regforms_value_history`; `tests/Unit/ValueWriterGateTest.php` fails on any other writer.

### `#__regforms_value_history`

Changes of stored answers after an entry was first submitted (#81, 1.22.0). Recorded when the tournament's
`track_history` is on. Admin-only (Submissions view); never shown on the public site; no IP addresses.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | |
| `submission_id` | INT UNSIGNED, FK | The entry whose answer changed. CASCADE delete |
| `field_id` | INT UNSIGNED, FK | CASCADE delete |
| `old_value` | TEXT, NULL | NULL = no answer before |
| `new_value` | TEXT, NULL | NULL = answer removed |
| `changed_at` | DATETIME | UTC |
| `source` | VARCHAR(20) | How: `edit` (public edit link or a manager on it), `solver` (Schedule Solver Apply); later `write_back`, `rule`, `import`. A string, so new kinds need no schema change |
| `via_submission_id` | INT UNSIGNED, NULL, FK | Write-back: the entry that made the change. SET NULL on delete |
| `user_id` | INT UNSIGNED, NULL | Joomla user, when one was logged in (no FK: deleting a user keeps the record) |

Index `(submission_id, changed_at)`. Only real changes are recorded: a save that stores the same answer, or
"no answer" stored as an empty string where there was none, adds nothing. The first answers of an entry
(submit, or an entry the Schedule Solver creates) are not history.

### `#__regforms_email_log`

Every email send attempt (1.31.0, plan Phase 7 U8; [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#email-log)). Written only by
`EmailService` via `EmailLog`. Admin-only.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | The last row of an entry (highest id) is its last email |
| `tournament_id` | INT UNSIGNED | For the failed-email flags of a tournament (no FK: the entry's cascade covers it) |
| `submission_id` | INT UNSIGNED, FK | The entry the email was made for. CASCADE delete |
| `template_id` | INT UNSIGNED, NULL, FK | SET NULL when the template is deleted (the row keeps its subject) |
| `source` | VARCHAR(20) | `submit`, `edit`, `resend` (summary page), `reminder` (admin), `notice` (a failure notice, 1.39.0: never the entry's last email) |
| `subject` | VARCHAR(500) | As sent (placeholders filled, Reminder prefix included) |
| `recipients` | TEXT | To addresses, comma-separated; empty for `no_recipient`. The tournament BCC is not listed |
| `status` | VARCHAR(20) | `sent`, `failed`, `no_recipient` |
| `error` | VARCHAR(500), NULL | `failed`: the message shown, with its error-log reference |
| `user_id` | INT UNSIGNED, NULL | Joomla user, when one was logged in (no FK) |
| `sent_at` | DATETIME | UTC |
| `message_id` | VARCHAR(255), NULL | The email's Message-ID header without `<>` (1.36.0); bounces quote it. Set on `failed` too when the mailer made one (a failure can come after some recipients were accepted); NULL for `no_recipient` and for rows before 1.36.0 |
| `notice` | VARCHAR(12), NULL | `failed` rows (1.39.0): what became of the template's failure notice: `sent`, `failed`, `no_recipient`, `off` ([EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#failures-and-bounces)) |
| `notice_for` | INT UNSIGNED, NULL, FK | `notice` rows (1.39.0): the email the notice is about. CASCADE delete |

Indexes `(submission_id, id)`, `(sent_at, status)` (the hourly limit), `(tournament_id)`, `(message_id)`.

### `#__regforms_email_log_recipients`

One row per address an email went to (1.36.0, plan Phase 12): To and BCC, the tournament BCC included. Written with its
log row by `EmailLog::record()`. An address that repeats in another case is one row (the mailer sends it once; the first
kept, To before BCC). `no_recipient` attempts have none; rows before 1.36.0 have none either (their To list is only in
`email_log.recipients`).

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | |
| `log_id` | INT UNSIGNED, FK | The `email_log` row. CASCADE delete |
| `address` | VARCHAR(254) | As sent |
| `kind` | VARCHAR(10) | `field` (a recipient question), `fixed` (a fixed address of the template, 1.37.0), `tournament` (the tournament BCC; `bcc` in 1.36.0, renamed by the 1.37.0 update) |
| `bcc` | TINYINT(1) | 1 = sent as BCC (1.37.0) |
| `field_id` | INT UNSIGNED, NULL, FK | `field`: the recipient question. SET NULL when the question is deleted |

Indexes `(log_id)`, `(address)`.

### `#__regforms_email_bounces`

Bounces read from the bounce mailbox (1.38.0, plan Phase 12; [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#bounces)). Written only by
`BounceCheck`, one row per failed address of a report about a logged send. Goes with the send (and so with the entry).

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | |
| `log_id` | INT UNSIGNED, FK | The `email_log` row the report is about. CASCADE delete |
| `recipient_id` | INT UNSIGNED, NULL, FK | The `email_log_recipients` row with that address; NULL when the send did not go to it, or the report could not be read. CASCADE delete |
| `address` | VARCHAR(254) | As the report gives it; empty for `unreadable` |
| `kind` | VARCHAR(12) | `failure`, `unreadable` (a report of that send the component could not read) |
| `status` | VARCHAR(12), NULL | Enhanced status code, e.g. `5.1.1`, when the report gives one (Google's own reports do not) |
| `reason` | VARCHAR(500) | One line from the report |
| `notice` | VARCHAR(12), NULL | What became of its failure notice (1.39.0): `sent`, `failed`, `no_recipient`, `off`, `too_old`, `duplicate`, `no_template`; NULL when the address is not one to notify (a fixed or BCC address, an address the email did not go to, an unreadable report, a notice's own bounce) |
| `report_key` | CHAR(64) | sha256 of the report's Message-ID (else of the report): with `address` unique, so a report is stored once |
| `arrived_at` | DATETIME, NULL | UTC: when the bounce mailbox received the report (the IMAP server's INTERNALDATE, not the report's own Date header, which the bouncing server writes). NULL when the server gave none: such a bounce is never notified. The notification's 48-hour window starts here |
| `created` | DATETIME | UTC: when it was read |

Indexes `UNIQUE (report_key, address)`, `(log_id)`, `(recipient_id)`.

### `#__regforms_bounce_mailbox`

Where reading the bounce mailbox got to (1.38.0). One row, `id` 1, written only by `BounceCheck`.

| Column | Type | Notes |
|--------|------|-------|
| `id` | TINYINT UNSIGNED, PK | Always 1 |
| `mailbox` | VARCHAR(400) | `user@host:port/folder` the position belongs to; another mailbox setting reads as for the first time |
| `uid_validity` | BIGINT UNSIGNED, NULL | The folder's UIDVALIDITY the position belongs to |
| `last_uid` | BIGINT UNSIGNED, NULL | Every message up to this UID has been handled |
| `last_run` | DATETIME, NULL | UTC |
| `last_ok` | DATETIME, NULL | UTC: the last run that read the mailbox |
| `last_result` | TEXT, NULL | JSON counts of the last run that read it |
| `last_error` | VARCHAR(500), NULL | Why the last run failed; NULL when it did not |

### `#__regforms_solver_pins`

Times the admin fixed in the Schedule Solver's proposal (1.34.0, plan Phase 7 U11; [ADMIN.md](ADMIN.md#schedule-solver-viewschedulesolver)).
Written by `SolverPins` (pin dialog, Remove pin, Clear pins); cleared by Apply. Admin-only.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | |
| `form_id` | INT UNSIGNED, FK | The self-schedule form. CASCADE delete |
| `submission_id` | INT UNSIGNED, FK | The team (division) entry. CASCADE delete |
| `field_id` | INT UNSIGNED, FK | The SCHEDULE question. CASCADE delete |
| `start_time` | VARCHAR(32) | A timeslot of the question, e.g. `Sat 09:00` (checked when pinned; left out with a warning if it is not one any more) |
| `user_id` | INT UNSIGNED, NULL | The admin who pinned it (no FK) |
| `created` | DATETIME | UTC |

Unique `(form_id, submission_id, field_id)`: one pin per cell.

### `#__regforms_solver_applies`

Each Apply of the Schedule Solver (1.34.0): the self-schedule entries it wrote, for the Reminders page's *teams the
last Apply changed*. Admin-only.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | The form's last Apply has the highest id |
| `form_id` | INT UNSIGNED, FK | The self-schedule form. CASCADE delete |
| `entries` | MEDIUMTEXT | JSON list of the self-schedule entry ids it wrote (no FK; deleted entries are skipped when read) |
| `user_id` | INT UNSIGNED, NULL | (no FK) |
| `applied_at` | DATETIME | UTC |

Index `(form_id, id)`.

### `#__regforms_email_templates`

Email templates tied to a form definition, triggered by events.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INT UNSIGNED, PK | |
| `form_definition_id` | INT UNSIGNED, FK | CASCADE delete |
| `event` | ENUM(`on_submit`, `on_edit`) | When to send |
| `subject` | VARCHAR(255) | Supports `[[placeholder]]` tokens (no block placeholders) |
| `body` | TEXT | HTML body with `[[placeholder]]` and `[[#block]]` tokens |
| `recipient_fields` | JSON | Array of `{"field_id": N}` — EMAIL fields of the form or an ancestor, for To (`"bcc": true`: for BCC, 1.37.0). `{"field_id": 0, "field_name": "…"}` is a flagged row whose field is gone ([EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#recipients)) |
| `fixed_to` | TEXT, NULL | Fixed To addresses, comma-separated (1.37.0); NULL = none. Checked on save (`AddressList`) |
| `fixed_bcc` | TEXT, NULL | Fixed BCC addresses, the same way (1.37.0) |
| `enabled` | TINYINT(1) | |
| `failure_enabled` | TINYINT(1) | Failures and bounces section on: send a notice (1.39.0; [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#failures-and-bounces)) |
| `failure_subject` / `failure_body` | VARCHAR(255) / TEXT, NULL | The notice, with the email's placeholders plus its four own |
| `failure_recipient_fields` | TEXT, NULL | The notice's recipient questions, like `recipient_fields` |
| `failure_fixed_to` / `failure_fixed_bcc` | TEXT, NULL | The notice's fixed addresses, like `fixed_to` / `fixed_bcc` |
| `created` / `modified` | DATETIME | |

### `#__regforms_throttle`

Fixed-window request counters for the public endpoints (rate limiting; see [SECURITY.md](SECURITY.md#abuse-limits)). Added in 1.9.0.

| Column | Type | Notes |
|--------|------|-------|
| `bucket` | VARCHAR(32), PK | Limit name (`write`, `resend-ip`, `resend-submission`) |
| `ident` | CHAR(64), PK | SHA-256 of the limited key (client IP or submission UUID) |
| `hits` | INT UNSIGNED | Requests in the current window |
| `window_start` | DATETIME | UTC start of the current window; rows older than a day are purged opportunistically |

---

## Field Types

| Type | HTML Input | `options` | `field_config` | Notes |
|------|-----------|-----------|----------------|-------|
| `TEXT` | `<input type="text">` | — | — | Single-line text |
| `EMAIL` | `<input type="email">` | — | — | Also used to resolve email recipients |
| `NUMBER` | `<input type="number">` | — | `min`, `max` | Numeric input with browser-native min/max validation |
| `PHONE` | `<input type="tel">` | — | `pattern` | |
| `PARAGRAPH_TEXT` | `<textarea>` | — | `rows`, `cols` | Multi-line |
| `MULTIPLE_CHOICE` | Radio buttons | String array | — | Select one |
| `CHECKBOX` | Checkboxes | String array | — | Select multiple. Stored pipe-delimited |
| `LIST` | `<select>` | String array | — | Dropdown, select one |
| `MULTI_COLUMN` | `<select>` | — | `table` | Dropdown whose choices are rows of several columns (1.57.0). See [Multi-column question](#multi-column-question-field_configtable) |
| `GRID` | Radio grid table | — | `rows` (array), `columns` (array) | Matrix with radio per row. Stored `Row: Column | Row: Column` |
| `CHECKBOX_GRID` | Checkbox grid table | — | `rows`, `columns` | Matrix with checkboxes. Stored `Row: A, B | Row: C` |
| `SCALE` | Radio scale | — | `min`, `max`, `scaleLabelLow`, `scaleLabelHigh` | Linear scale |
| `RATING` | Icon rating | — | `min`, `max`, `scaleLabelLow`, `scaleLabelHigh` | Star-style rating |
| `DATE` | `<input type="date">` | — | — | |
| `DATETIME` | `<input type="datetime-local">` | — | — | |
| `TIME` | `<input type="time">` | — | — | |
| `DURATION` | `<input type="time">` | — | — | HH:MM:SS |
| `SECTION_HEADER` | Display only | — | — | Visual section divider |
| `PAGE_BREAK` | Display only | — | — | Multi-page form separator |
| `IMAGE` | Display only | — | `mediaUrl` | Shows image |
| `RANK` | Drag-and-drop list | String array | — | Users reorder options by preference. Stored pipe-delimited in ranked order |
| `VIDEO` | Display only | — | `mediaUrl` | Embeds video |
| `SCHEDULE` | Timeline UI (JS) | — | `fullName`, `abbreviation`, `length`, `passingTime`, `timeslots` | Interactive scheduling. See [Schedule field_config](#schedule-field_config) |

**Option capacity limits:**
- Choice fields (`MULTIPLE_CHOICE`, `CHECKBOX`, `LIST`) support per-option capacity limits via `field_config.optionLimits`.
- `optionLimits` is an object keyed by option text, with integer values representing the max number of times that option can be selected across all submissions. `0` = unlimited.
- When a limit is reached, the option is disabled in the form. Remaining capacity is shown inline (e.g. "(3 left)" or "(Full)").
- Server-side validation prevents submissions (and edits) that exceed option limits. The check and the insert run under a per-tournament lock, so concurrent submissions cannot overfill a limit.

**System-generated fields (not user-created):**
- `UUID-FK` — Hidden field injected automatically on non-division forms. Contains the parent submission UUID.
- `TIMESTAMP` — Hidden field injected automatically on divisions and linked forms. Contains submission time.

---

## Multi-column question (`field_config.table`)

A Dropdown whose choices are rows of several columns, "School Name — Team Number — Main/Alternate" (plan Phase 13b, N48;
1.57.0). Stored in the question's `field_config`; `options` stays empty:

```json
"table": { "columns": [ {"id": 1, "label": "School Name", "code": "school-name"}, {"id": 2, "label": "Team Number", "code": "team-number"} ],
           "key": 2, "nextId": 3,
           "rows": [ {"1": "Oakbrook Second", "2": "30"}, {"1": "Lakeview", "2": "31"} ] }
```

- **Columns** have a stable `id` (never reused: `nextId`), a `label` and a `code` (lowercase letters, numbers, hyphens,
  unique in the question; used by placeholders). Nothing stored points at a label or a code, so both can be renamed.
- **`key`** is the id of the key column. Its values are unique (ignoring case and spaces) and not blank in any row;
  features that identify a team read it. Any column can be the key, and it can be changed.
- **Rows** are cells by column id. A row with no cell filled is dropped on save. At most 10 columns, 5,000 rows,
  255 characters a cell, no line breaks or tabs.
- **The stored answer** (`submission_values.value`) is the whole chosen row as JSON by column id, in column order:
  `{"1":"Oakbrook Second","2":"30"}`. The public form sends the **key**; the server stores the row.
  It is matched to the table by the key column's value, so a school renamed in the table shows renamed on every
  entry, and a row deleted from the table leaves its entries showing the row they were answered with (flagged on the
  Submissions page, and the edit page asks the family to choose again). An answer that is not JSON (a Dropdown question
  changed to this type) is read as a key. An edit that sends the same key keeps the stored row, so cells the admin
  edited in the table meanwhile are not a change the family made.
- **Read through `MultiColumn`** (`site/src/Service/MultiColumn.php`, Joomla-free; JS twin `media/js/multi-column.js`,
  one case file `tests/Unit/multi-column-cases.json`): `table()`, `problems()` (the save check; the same words in the
  editor), `resolve()` / `text()` (an answer as shown, "School — 30 — Alternate", non-empty cells in column order),
  `answerToStored()`, `keepStored()`, `keys()`, `choices()`.
- Checked on every save path: the field editor (`FormfieldTable::check()`) and the definition import.
- **As a team** (1.58.0): the question can be a division's **team field** and the schedule's **team number field**
  (not its student name or events field: the form editor and the field editor refuse). The team is the **key**:
  every reader of a stored team value goes through `TeamKeys::of($fieldId, $stored)` (`site/src/Service/TeamKeys.php`:
  the key of a multi-column answer, a plain answer as it is, so an answer left from before a type change still
  reads) — the schedule validator and block-event clashes, the solver, the report, team registrations, the
  reminders. `TeamField::options()` of such a question is its key column, in table order (the expected teams).
- **Placeholders and CSV** (1.61.0): `[[code.column-code]]` is one cell (EMAIL_SYSTEM.md); the CSV export writes one
  column per question column (`field:<form>:<code>.<column-code>`, labelled *Team — School Name*, the table's current
  cells) and the import reads the question from its **key column** (the other columns are the table's and are not
  read; the key column must be mapped). An older export holding the stored row in one column (`field:<form>:<code>`)
  still imports. `MultiColumn::cell()` and `columnRenames()` serve both.
- **Show rules** (1.63.0): a rule can depend on one of its columns (`showWhen.column`, below).
- **Option limits** (1.64.0, M6): `field_config.optionLimits` holds one limit per row, keyed by the row's **key**
  (`{"30": 1}`); a stored answer counts for its key (`OptionLimits`). The save keeps the limits of keys in the table only
  (a positive number each); a row whose key changes in the editor keeps its limit under the new key.
- **Fill from** (1.65.0, M7): only from another multi-column question with the **same column codes** (any order,
  any ids) and the **same key column** by code (`FillFrom::sameColumns()`; refused otherwise, by the editor and the
  save). *Starting value* fills the source answer's key when this question's table has that row (else nothing, and no
  stale note); *Display only* shows the row with the source's table; *Write back* uses the source's table and stores
  the row in the **source's** column ids.

## Show rules (`field_config.showWhen`)

A question shown only for some answers (#6, 1.23.0):

```json
"showWhen": { "fieldId": 42, "op": "is", "value": "5th grade" }
```

- `fieldId` — the source question: a multiple choice, dropdown or checkbox question **in the same form (before or
  after this one) or on a form above it**, and not one that depends on this question through its own rule (no
  cycles). Stored as an id (duplicate and import remap it; one that cannot be mapped is stored as 0).
- `op` — `is` / `is_not` (multiple choice, dropdown) or `includes` / `excludes` / `matches` / `not_matches`
  (checkboxes; *matches exactly*: the ticked boxes are exactly the chosen set, in any order).
- `value` — the choice, as its text (choices have no ids); for `matches` / `not_matches` a list of choices.
- `column` — only when the source is a **multi-column question** (1.63.0, plan Phase 13b step 5, M5): the id of the
  column the rule tests, with `is` / `is_not` and `value` one of that column's values (*Team — Role is "Alternate"*).
  The answer stands for that column's cell of its row: the table's current cell for the answer's key, else the cell it
  was stored with (`MultiColumn::cell()`). The readers attach the source's table to the rule
  (`SubmissionValidator::formRules()`); the page gets only the key column and the rule's column
  (`MultiColumn::only()`, in `data-show-when`). A column rule on a source that is not multi-column, or a multi-column
  source without a column, is broken (shown, flagged). A table change that removes the column or the last row with
  that value is refused like a removed choice.

An unanswered (or hidden) source hides the question, for every condition. A hidden question has no stored
answer: it is not required, an answer sent for it is dropped, and an edit removes the one it had. A rule that is
incomplete or points at a question it may not use shows its question; the editors flag it ("Rule broken") and
refuse to save it. Evaluated by `site/src/Service/ShowRules.php` and its browser twin `media/js/show-rules.js`
(one case file, `tests/Unit/show-rule-cases.json`); definition checks in `admin/src/Service/DependencyCheck.php`.

## Fill from (`field_config.fillFrom`)

A question that takes the answer of a question on an earlier form (#79, 1.26.0):

```json
"fillFrom": { "fieldId": 42, "mode": "start" }
```

- `fieldId` — a question **of the same type** on an **earlier form**: a form above this one with a linked form on
  the way down, so its entry is always saved before this form opens. Stored as an id (duplicate and import remap
  it; one that cannot be mapped is stored as 0, flagged in the editors, and fills nothing).
- `mode` — `start` (*Starting value*): a new entry, or an edit where the question has no answer (none or empty
  stored), starts with the answer above; it is stored as the entry's own answer. `display` (*Display only*) and
  `writeback` (*Write back*, 1.27.0) keep **one copy**: nothing is stored for the question on the entry; its answer
  is the stored answer above (`Answers`), and Write back changes that answer (history source `write_back`,
  `via_submission_id` = the entry that changed it). An answer stored for it earlier, as a Starting value, stays in
  the table unused.

The answer above is read as the public views read it (`ShownAnswers::chainValues()`): one a show rule hides is not
filled in, nor a choice answer with a choice the question lacks (`FillFrom::fits()`). Replaces the code-matching
autofill of linked forms (before 1.26.0), converted on update (`script.php`) and on import of files before format 5
(`FillFrom::migrateDatabase()`). Checks in `admin/src/Service/DependencyCheck.php`.

## `schedule_config` JSON Structure

Stored on `form_definitions.schedule_config`. Shared configuration for all SCHEDULE fields on a self-schedule linked form.

```json
{
  "variant": "single_select",          // or "availability"
  "fieldRefs": {
    "teamNumberFieldId": 42,           // field ID from parent form (team number)
    "studentNameFieldId": 55,          // field ID from student sub-form
    "studentEventsFieldId": 56         // field ID from student sub-form (checkbox of events)
  },
  "blockEvents": [
    {
      "fullName": "Written Advocacy",
      "abbreviation": "WA",
      "length": 20,                    // minutes
      "passingTime": 5,               // minutes
      "timeslots": [
        { "day": "Mon", "startTime": "08:00", "teams": "101,102,103" },
        { "day": "Mon", "startTime": "08:25", "teams": "104-106, 12-B" }
      ]
    }
  ],
  "solverConfig": {                    // optional: Schedule Solver settings
    "teamCutoffs": [ { "maxTeamNumber": 40, "latestStartTime": "12:32" } ]
  },
  "pairing": {                         // optional (1.59.0): paired teams, see below
    "pairs": [ { "main": "12", "alternate": "73" } ],
    "fieldIds": [ 311, 312 ],
    "allow": { "overlapAfter": true, "apartAfter": false, "overlapBefore": true },
    "closerElsewhere": true,
    "coachesMayBreak": true
  }
}
```

- **`variant`**: `"single_select"` (pick one timeslot) or `"availability"` (mark preferred/if-needed for multiple slots)
- **`fieldRefs`**: References to field IDs in the parent form hierarchy. Used to look up team number, student names, and student event selections.
- **`solverConfig`** (optional; only the Schedule Solver reads it, checked on save by `admin/src/Service/SolverConfig.php`):
  - `teamCutoffs`: teams numbered up to `maxTeamNumber` may not start after `latestStartTime` (a time of
    day, any day). Both values required.
- **`pairing`** (optional, 1.59.0; read through `site/src/Service/PairConfig.php`, checked on save by `PairConfig::errors()`):
  a self-schedule form's paired teams. It replaces `solverConfig.pairings` and `solverConfig.pairingRequiredEvents`
  (teamA/teamB were unordered and the events were Student Events choices by name).
  - `pairs`: `main` and `alternate` team numbers (text; the teams may not have registered yet; compared like team
    lists, `012` = `12`). A team cannot be paired with itself.
  - `fieldIds`: the form's SCHEDULE questions the rule applies to (field ids; a multi-phase event has one per phase).
    Remapped on Duplicate and import; a deleted question leaves the list; a paired question cannot change type.
  - `allow`: the combinations of times that follow the rule, `PairRule` (`site/src/Service/PairRule.php`, Joomla-free,
    JS twin `media/js/pair-rule.js`, cases in `tests/Unit/pair-rule-cases.json`). Two times *overlap* when they share at least a
    quarter of the event; the alternate starts *after* the main team at or after its start. `overlapAfter` (overlap,
    alternate after), `apartAfter` (no overlap, alternate after), `overlapBefore` (overlap, alternate before); no overlap
    with the alternate before the main team is never allowed. Missing = overlapAfter + overlapBefore (the rule that was).
    With pairs and paired events, at least one must be ticked.
  - `closerElsewhere`: the solver also prefers closer start times for paired teams in the other events (missing = on).
  - `coachesMayBreak`: the public page lets a coach choose a time that breaks the rule, with a warning and a
    confirmation (missing = on; 1.60.0). Off, such times are greyed out and the server refuses them.
  - **Conversion:** `PairConfig::migrateDatabase()` converts stored configurations on an update (`script.php`) and
    files of export format 8 or older on import: `teamA` → `main`, event names → the form's SCHEDULE questions with that
    full name (a name with no question is dropped and named in the message), `allow` = overlapAfter + overlapBefore.
- **`blockEvents`**: Pre-assigned schedule events. Each has timeslots with a team list as typed: comma-separated team numbers and inclusive ranges (`1-15, 22`), parsed by `site/src/Service/TeamList.php`. A team appears in at most one timeslot of a block event (checked on save and import). Used to compute student conflicts.

## Schedule `field_config`

Stored on each SCHEDULE field's `field_config` column. Per-event configuration.

```json
{
  "fullName": "Oral Argument",
  "abbreviation": "OA",
  "length": 15,
  "passingTime": 5,
  "timeslots": [
    { "day": "Mon", "startTime": "09:00", "capacity": 1 },
    { "day": "Mon", "startTime": "09:20", "capacity": 2 }
  ]
}
```

- **`fullName`**: One of the choices of the form's Student Events Field (`schedule_config.fieldRefs.studentEventsFieldId`), as text: the schedule matches it to students' answers exactly. Chosen from a dropdown; saves refuse any other value (`admin/src/Service/ScheduleEvents.php`). The same holds for a block event's `fullName`.
- **`capacity`**: Max teams per timeslot (default 1). `0` = unlimited. Ignored for the `availability` variant. Enforced server-side under the same lock as option limits. With shared timeslots (below) it counts the picks of every question of the group.
- **`sharedWith`** (optional, 1.66.0): the other questions this one shares its timeslots with; see "Shared timeslots".
- **`timePreference`** (optional, 1.68.0, plan Phase 13c step 3): how the Schedule Solver fills the timeslots: absent or
  `"spread"` = teams over all the timeslots (as before); `"cluster"` = as few timeslots as possible, without gaps. The
  editor stores only `"cluster"`; saves and imports refuse any other value (`ScheduleEvents::timePreferenceError()`).
  Shared with the questions of a shared-timeslot group, like the timeslots.
- **`day`**: Optional abbreviated weekday (Mon, Tue, Wed, Thu, Fri, Sat, Sun). Omit or set to empty string if not applicable.
- **`startTime`** format: `HH:MM` (24-hour time).

**Value storage in `submission_values`:**
- Single-select: `"Mon 09:00"` (the selected start time)
- Availability: `"Mon 09:00:preferred | Mon 09:20:if_needed"` (pipe-delimited with preference suffix)

### Shared timeslots (`field_config.sharedWith`)

Plan Phase 13c (N42), 1.66.0. The same event run for several divisions (e.g. two divisions) in one set of timeslots:
the schedule questions of a **group** use one list of timeslots and one length, and a timeslot's capacity counts the
picks of all of them together.

```json
"sharedWith": [ 812, 905 ]
```

- Stored on **every** question of the group: the ids of the others. Each question keeps its own copy of the shared
  parts, `timeslots`, `length` and `timePreference` (1.68.0), so every reader of a question's timeslots works as before. Name, code, label, event
  name, passing time, Required, show rule and *Allow conflicts* stay each question's own.
- **Saving one question** writes its timeslots, length, Timeslot Use and the list to the others, in the same transaction
  (`SharedSlots::plan()`, called from `FormfieldTable::store()`). Linking two questions whose timeslots differ: the one
  being saved wins. A question taken out of the list keeps its copy and counts its places alone again. An empty list
  leaves each question of the group alone.
- **Rules** (`SharedSlots::problems()`, the same words in the field editor, its save dialog and the save): questions
  of self-schedule forms with Single Timeslot Selection, of one tournament, **one per division**, and a question in
  another group joins only after leaving it. A question in a group stays a Schedule question; its form keeps Single
  Timeslot Selection and its division (`SharedSlots::formChangeProblems()`, form save and its dialog).
- **Places:** `ScheduleValidator::getScheduleSlotUsageCounts()` counts the picks of the whole group (the page's
  `usedCount`, the server's capacity check on submit, edit and CSV import). Both forms are in one tournament, so the
  per-tournament lock serialises the checks.
- **Schedule Solver** (1.67.0, plan Phase 13c step 2): the forms of a group's questions are solved in one run
  (`SharedSlots::run()`: linked through any question, transitively). `SchedulesolverModel` builds each form's part
  (`formPart()`) and joins them (`jointInput()`): team keys `<form id>:<team number>`, each team, event and cutoff
  with `scope` = its form id, each form's pair settings under `scopes`, and each group in one `pools` entry (named by
  its smallest field id), so `ScheduleSolver` counts a group's places per start time together. A single form's input
  is as before (team keys = team numbers). Each tab shows its form's part of the result (`resultFor()`); the apply
  plan and its fingerprint cover every form (each write carries `form`).
- **Delete:** a deleted question, or a form deleted with it, leaves the others' lists; the delete dialogs name them.
- **Duplicate / export / import** (export format 10): the list points at the copies. An import refuses a file whose
  lists do not agree both ways, whose shared questions have different timeslots or length, or that breaks a rule above;
  a question the file lacks leaves the list, with a warning.
