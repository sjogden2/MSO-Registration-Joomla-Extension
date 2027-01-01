# Architecture & Directory Structure

**Namespace:** `Joomla\Component\Regforms`

---

## Directory Structure

```
com_regforms/
├── regforms.xml                         # Component manifest
├── script.php                           # Install/update script: converts stored recipient codes to field ids
├── scripts/
│   ├── package.php                      # Builds build/com_regforms-<version>.zip
│   └── build-daypilot.sh                # Minifies the modified DayPilot scheduler
├── tests/                               # Unit (PHPUnit), integration (HTTP) and browser (Playwright) tests — see tests/README.md
├── vendor/daypilot/                     # DayPilot sources (scheduler locally modified; see README there)
├── admin/
│   ├── access.xml                       # ACL actions (core.admin/options/manage/create/edit/delete)
│   ├── config.xml                       # Component Options: captcha, permissions
│   ├── forms/                           # Joomla form XML definitions
│   │   ├── tournament.xml
│   │   ├── formdefinition.xml
│   │   ├── formfield.xml
│   │   └── emailtemplate.xml
│   ├── language/en-GB/
│   │   ├── com_regforms.ini             # Admin language strings (the admin loads the site file too)
│   │   └── com_regforms.sys.ini         # System strings (menu labels)
│   ├── sql/
│   │   ├── install.mysql.sql            # Schema: every table
│   │   ├── updates/mysql/               # Schema updates by version (1.1.0, 1.9.0)
│   │   └── uninstall.mysql.sql
│   ├── services/
│   │   └── provider.php                 # Joomla DI service provider (registers MVCFactory, DispatcherFactory, RouterFactory)
│   ├── src/
│   │   ├── Controller/
│   │   │   ├── DisplayController.php    # Default admin display
│   │   │   ├── TournamentController.php / TournamentsController.php
│   │   │   ├── FormdefinitionController.php / FormdefinitionsController.php
│   │   │   ├── FormfieldController.php / FormfieldsController.php
│   │   │   ├── EmailtemplateController.php
│   │   │   ├── SubmissionController.php / SubmissionsController.php
│   │   │   ├── SchedulesolverController.php  # Schedule Solver apply action
│   │   │   # Note: multi-word MVC classes use Joomla's ucfirst() convention
│   │   │   # (e.g. Formdefinition, Formfield, Emailtemplate) for Linux case-sensitivity
│   │   ├── Extension/
│   │   │   └── RegformsComponent.php    # Component bootstrap (implements RouterServiceInterface)
│   │   ├── Helper/
│   │   │   └── RegformsHelper.php
│   │   ├── Service/
│   │   │   ├── DefinitionSnapshot.php   # A tournament's forms/fields/templates + placeholder resolution path
│   │   │   ├── TeamRegistrations.php    # Per team, the events its students registered for (block-event counts)
│   │   │   ├── ScheduleEvents.php       # Schedule event names must be choices of the Student Events Field; where a choice is used
│   │   │   ├── ScheduleSolver.php       # Schedule Solver: proposes a timeslot per team and self-schedule event (Joomla-free)
│   │   │   ├── SolverConfig.php         # Schedule Solver settings: save checks (team-number cutoffs)
│   │   │   ├── DefinitionReferences.php # What deleting a form/field removes and which references break
│   │   │   ├── SubmissionOverview.php   # Submissions page: expected teams, a column per linked form, stats (Joomla-free)
│   │   │   ├── Reminders.php            # Reminders: invitations to a linked form, hourly limit, ticks (Joomla-free)
│   │   │   ├── TeamField.php            # A division's team field: the one check (form save, field type change, page)
│   │   │   ├── TeamKeys.php (site)      # A team's number from a stored answer: a multi-column answer by its key, else as is
│   │   │   ├── CsvCells.php             # CSV export formula guard and its exact inverse
│   │   │   ├── CsvImportFile.php        # CSV import: read the file (codes, titles, labels, rows) (Joomla-free)
│   │   │   ├── CsvImportMapping.php     # CSV import: which column goes where; mapping problems (Joomla-free)
│   │   │   ├── CsvImportEntries.php     # CSV import: rows → entries once per UUID, parents first (Joomla-free)
│   │   │   └── CsvImport.php            # CSV import: the checked pass under the tournament lock; preview or import
│   │   ├── Model/
│   │   │   ├── TournamentModel.php / TournamentsModel.php
│   │   │   ├── FormdefinitionModel.php
│   │   │   ├── FormfieldModel.php
│   │   │   ├── EmailtemplateModel.php
│   │   │   ├── SubmissionModel.php / SubmissionsModel.php
│   │   │   ├── SubmissionimportModel.php # CSV import: the staged file (session), mapping, preview / import
│   │   │   ├── SchedulesolverModel.php   # Solver input from the entries; the apply plan; Apply (under the tournament lock)
│   │   ├── Table/
│   │   │   ├── TournamentTable.php
│   │   │   ├── FormdefinitionTable.php
│   │   │   ├── FormfieldTable.php
│   │   │   ├── EmailtemplateTable.php
│   │   │   ├── SubmissionTable.php
│   │   │   └── SubmissionValueTable.php
│   │   └── View/
│   │       ├── Tournament(s)/           # Single + list views
│   │       ├── Formdefinition(s)/
│   │       ├── Formfield(s)/
│   │       ├── Emailtemplate/
│   │       ├── Submission(s)/
│   │       └── Schedulesolver/          # Landing + solve report views
│   └── tmpl/
│       ├── tournaments/default.php      # Tournament list
│       ├── tournament/edit.php          # Tournament editor
│       ├── formdefinition/edit.php      # Form definition editor
│       ├── formfield/edit.php           # Field editor
│       ├── emailtemplate/edit.php       # Email template editor
│       ├── submissions/default.php      # Submissions list
│       ├── submission/default.php       # Single submission detail
│       └── schedulesolver/
│           ├── default.php              # Tournaments with a schedule form
│           └── default_solve.php        # Proposal grid, warnings, Apply dialog
├── site/
│   ├── language/en-GB/com_regforms.ini  # Public pages and the site services' messages
│   ├── services/provider.php
│   ├── src/
│   │   ├── Controller/
│   │   │   ├── DisplayController.php
│   │   │   └── FormController.php       # Public AJAX endpoints (submit, update, delete, resendEmail, getScheduleData); POST-only writes, rate limits, error handling
│   │   ├── Exception/
│   │   │   └── ValidationException.php  # Errors whose message is safe to show the public user
│   │   ├── Model/
│   │   │   └── FormModel.php            # Core submission logic (~970 lines), delegates email and schedule to services
│   │   ├── Service/
│   │   │   ├── Router.php               # SEF URL routing
│   │   │   ├── EmailService.php         # Email template sending, placeholder resolution, replacement maps
│   │   │   ├── EmailLog.php             # The email log: every send attempt, flags, last reminder, hourly count
│   │   │   ├── ScheduleValidator.php    # Schedule field validation (timeslot existence, per-variant states, capacity)
│   │   │   ├── SubmissionTree.php       # Delete a submission with all its descendants (public and admin delete)
│   │   │   ├── SubmissionValidator.php  # UUID checks, form/field ownership, required fields, answer formats
│   │   │   ├── Throttle.php             # DB-backed rate limiting (#__regforms_throttle)
│   │   │   ├── TournamentStatus.php     # What each tournament status allows on the site (visibility, display mode, writes, resend)
│   │   │   ├── TournamentLock.php       # Admin writes refused while a tournament is hidden
│   │   │   ├── TournamentMutex.php      # Per-tournament GET_LOCK around capacity-checked writes (submissions, solver Apply)
│   │   │   ├── Placeholders.php         # The one email placeholder syntax: patterns, tokens(), rewrite()
│   │   │   ├── RecipientFields.php      # Email recipients as field ids: decode/encode/remap, code → id migration (Joomla-free core)
│   │   │   ├── TeamList.php             # Block-event team lists: ranges (1-15, 22), team keys, duplicate/save check (Joomla-free)
│   │   │   ├── PairRule.php             # The pair rule: main/alternate team times, the ticked combinations (Joomla-free)
│   │   │   ├── PairConfig.php           # schedule_config.pairing: read, save check, conversion of the old settings, remap
│   │   │   ├── TournamentSender.php     # A tournament's From / sender name / Reply-To: allowed domains, save checks, mailer setup
│   │   │   ├── ValueWriter.php          # The only writer of stored answers; records answer history (#81)
│   │   │   ├── OptionLimits.php         # Choice option limits: counts and the check (submit, edit, write back, CSV import)
│   │   │   ├── RuleCleanup.php          # Show rules after answers changed: removes hidden answers here and below
│   │   │   └── ErrorLog.php             # Logging to administrator/logs/com_regforms.php
│   │   └── View/
│   │       └── Form/HtmlView.php
│   └── tmpl/
│       └── form/
│           ├── default.php              # Frontend form renderer
│           ├── default.xml              # Menu item type metadata (required for Joomla routing)
│           ├── default_summary.php      # Submission summary page (?edit=<uuid>)
│           └── fields/                  # Server-rendered field templates (19 PHP partials)
│               ├── _render.php          # Dispatcher — routes to type-specific partial
│               ├── _input.php            # Shared partial for simple input types (text, email, phone, number, date, etc.)
│               ├── text.php, email.php, phone.php, number.php, paragraph_text.php
│               ├── multiple_choice.php, checkbox.php, list.php
│               ├── grid.php, checkbox_grid.php, scale.php, rating.php
│               ├── date.php, datetime.php, time.php, duration.php
│               ├── rank.php, schedule.php
│               └── section_header.php, image.php, video.php
└── media/
    ├── js/
    │   ├── form-app.js                  # Frontend form orchestration (template cloning, validation wiring, submission, email warnings, captcha)
    │   ├── submit-responses.js          # Response collection from DOM attributes and AJAX submission
    │   ├── fetch-utils.js               # RegForms.parseJsonResponse() (readable AJAX errors) and RegForms.fetch() wrapper with timeouts
    │   ├── schedule-timeline.js         # DayPilot-based SCHEDULE field timeline UI
    │   ├── daypilot-common.min.js       # DayPilot Lite (vendor)
    │   ├── daypilot-scheduler.min.js    # Built from vendor/daypilot/daypilot-scheduler.src.js (locally modified)
    │   ├── form-builder.js              # Admin drag-and-drop form builder + field/email template AJAX actions
    │   ├── form-definition-editor.js    # Admin form definition editor (extracted from inline script)
    │   ├── formfield-editor.js          # Admin field editor: type sections, options + limits, paste, schedule timeslots
    │   ├── emailtemplate-editor.js      # Admin email template editor: recipients, placeholder insert/copy, validation
    │   ├── team-list.js                 # RegForms.TeamList: the editor's twin of TeamList.php
    │   ├── event-names.js               # RegForms.EventNames: schedule event-name dropdowns (flagged non-choices)
    │   ├── admin-dialog.js              # Admin message dialog: every alert, refusal and confirmation (RegForms.AdminDialog)
    │   ├── dirty-form.js                # Admin editors' save state: Save only when changed, leave warnings, save-impact dialog
    │   ├── admin-submissions.js         # Admin submissions accordion, column sorting, delete and CSV export dialogs
    │   ├── admin-reminders.js           # Reminders page: ticks, preview, sending in batches with progress
    │   ├── schedulesolver.js            # Schedule Solver page: the Apply confirm dialog
    │   ├── dialogs.js                   # Modal dialog system (namespaced under RegForms.Dialogs)
    │   └── validation.js                # Client-side field validation (with aria-invalid toggling)
    ├── css/
    │   ├── vars.css                     # CSS custom properties and colour tokens (light/dark mode)
    │   ├── form.css                     # Frontend styles
    │   ├── form-builder.css             # Admin builder styles
    │   ├── summary.css                  # Submission summary page styles
    │   ├── admin-submissions.css        # Admin submissions view styles
    │   ├── schedulesolver.css           # Schedule Solver grid (admin colour tokens)
    │   ├── schedule-timeline.css        # DayPilot schedule style overrides
    │   └── scheduler_white.css          # DayPilot theme
    └── joomla.asset.json                # Joomla WebAsset manifest
```

---

## Language files

Two files, both `en-GB/com_regforms.ini`:

- **`site/language`**: everything the public pages show (form, summary page, dialogs, the schedule widget), and the
  messages of the services in `site/src/Service`, which the admin runs too (pairs, team lists, shared timeslots, the
  pair rule, sender checks, conflict lines, the multi-column table check, email states, bounces).
- **`admin/language`**: the admin's own screens and messages.

The public site loads the site file only. The admin loads both: `Administrator\Dispatcher\Dispatcher` adds the site
file after the admin one, so a key is defined in one file only (`tests/Unit/ScriptTextTest.php` checks the site code's
keys). Scripts read keys through `RegForms.t` (`media/js/text.js`); a page registers the keys of its scripts with
`ScriptText::register()` (tech_docs/FRONTEND.md, "Language strings in scripts"). Names inside messages are in
typographic quotes (“Team”); placeholders are positional (`%1$s`).

Left in English on purpose: stored values (*Will not participate*, a bounce's reason as the report gave it), log
titles, the one-off notes of the 1.26.0 and 1.59.0 conversions (`script.php`, old-format imports), and the technical
detail `fetch-utils.js` adds to a failed request.

## Key Model Methods

### `FormModel` (site) — `site/src/Model/FormModel.php`

Core submission logic (~970 lines). Delegates email sending to `EmailService` and schedule validation to `ScheduleValidator` via lazy instantiation. Instance-level memoization on `getTournament()`, `getFormDefinitions()`, and `getFormDefinitionById()`.

| Method | Description |
|--------|-------------|
| `getTournament($slugOrId)` | Loads tournament by slug or numeric ID |
| `getFormStructure($formDefId, $fkValue, $submissionUuid)` | Builds JSON for frontend renderer. Injects UUID-FK and TIMESTAMP fields. Pre-fills from existing submission when editing |
| `submitForm($data)` | Validates every section (form ∈ tournament, fields ∈ form, parent ∈ parent form, answers, limits, captcha for divisions) and inserts submissions + values under a per-tournament lock in one transaction. Returns email `warnings` |
| `updateSubmission($data)` | Validates and upserts field values (open tournaments only). Sets status to `edited`. Triggers `sendEditEmails()` |
| `resendSubmissionEmail($uuid)` | Re-sends `on_submit` templates; throws with the reason when nothing was sent |
| `getChildSubmissionStructures($parentUuid)` | Loads pre-filled sub-form data for edit mode |
| `getScheduleContext($fieldId, $parentUuid, $editUuid)` | Returns schedule context (timelines, conflicts, capacity) for a SCHEDULE field |
| `deleteSubmission($uuid)` | Deletes a sub-form entry and all its descendants (open tournaments only) |
| `getSubmissionByUuid($uuid)` | Loads a submission header with tournament status and relationship type |
| `getCaptcha()` | Captcha configured for new registrations; throws (logged) when misconfigured |
| `getSummaryData($uuid)` | Loads submission with all field values, sub-form entries, and linked form status for the summary page |
| `getExistingLinkedSubmissionUuid($parentUuid, $formDefId)` | Checks if a linked form has already been submitted for a parent; used for already-submitted redirect |

### `EmailService` (site) — `site/src/Service/EmailService.php`

Extracted from `FormModel` (~400 lines). Handles all email template sending and placeholder resolution.

| Method | Description |
|--------|-------------|
| `sendTemplatedEmail($template, $submissionId, $tournamentId, $source, $subjectPrefix)` | Core email sender. Builds replacement map, resolves all placeholder types, sends via Joomla mailer. HTML-escapes user-submitted data. Logs the attempt (`EmailLog`, with `$source`). Returns sent / no-recipient / failed |
| `sendReminder($template, $submissionId, $tournamentId, $prefix)` | One invitation as an admin reminder (1.31.0) |
| `render($template, $submissionId, $prefix)` / `envelope($template, $submissionId)` | The email (preview) / its recipients and subject (reminders list) without sending; `prime($ids)` loads a list's entries and answers in a few queries first |
| `buildReplacementMap($submissionId)` | Recursively collects field values from submission + parent chain |
| `resolveEachBlocks($body, $submissionId)` | Processes `[[#each]]` loops |
| `resolveTablePlaceholders($body, $submissionId)` | Processes `[[#table]]` blocks |
| `resolveListPlaceholders($body, $submissionId, $replacements)` | Processes `[[#list]]` blocks |
| `resolveLinkedFormUrlPlaceholders($body, $submissionId, $subInfo)` | Processes `[[#linkedFormURL]]` blocks |

### `ScheduleValidator` (site) — `site/src/Service/ScheduleValidator.php`

Extracted from `FormModel` (~400 lines). Handles schedule field validation.

| Method | Description |
|--------|-------------|
| `validateScheduleSelection($values, $formDef, $fieldDefs, $excludeSubmissionId)` | Validates timeslot existence, per-variant states and (single-select) capacity |
| `tallySlotValues($values)` | Counts timeslot usage from stored values (strips the `:state` suffix) |
| `fullStartTime($timeslot)` | Constructs full time string from separate `day` and `startTime` fields |

### `SubmissionsModel` (admin) — `admin/src/Model/SubmissionsModel.php`

| Method | Description |
|--------|-------------|
| `getListQuery()` | Builds filtered/sorted list query for admin submissions view (tournament-based, hierarchical) |
| `getExportData()` | Exports submission hierarchy for CSV (POST endpoint). Selectable forms via checkbox tree; parent data repeated on every row |
| `exportTournamentCsv()` | CSV export handler. Uses `s.modified` for timestamps |
| `bulkLoadChildCounts()` | Recursively traverses sub-form submissions to accumulate linked form completion counts from all hierarchy levels |

### `TournamentModel` (admin) — `admin/src/Model/TournamentModel.php`

| Method | Description |
|--------|-------------|
| `duplicate($id)` | Deep-copies a tournament including all form definitions, fields, and email templates; remaps schedule field refs; one transaction |
| `exportToJson($id)` | Exports full tournament definition (format v4) as JSON. Preserves form tree hierarchy via index references and field `ref`s |
| `importFromJson($data)` | Creates a new draft tournament from exported JSON in one transaction; remaps parent forms and schedule field refs. Auto-appends "(Import)" to title, ensures unique slug |
