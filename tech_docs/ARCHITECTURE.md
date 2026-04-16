# Architecture & Directory Structure

**Namespace:** `Joomla\Component\Regforms`

---

## Directory Structure

```
com_regforms/
├── regforms.xml                         # Component manifest
├── admin/
│   ├── forms/                           # Joomla form XML definitions
│   │   ├── tournament.xml
│   │   ├── formdefinition.xml
│   │   ├── formfield.xml
│   │   └── emailtemplate.xml
│   ├── language/en-GB/
│   │   ├── com_regforms.ini             # Admin language strings (~90 keys)
│   │   └── com_regforms.sys.ini         # System strings (menu labels)
│   ├── sql/
│   │   ├── install.mysql.sql            # Schema: 7 tables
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
│   │   │   # Note: multi-word MVC classes use Joomla's ucfirst() convention
│   │   │   # (e.g. Formdefinition, Formfield, Emailtemplate) for Linux case-sensitivity
│   │   ├── Extension/
│   │   │   └── RegformsComponent.php    # Component bootstrap (implements RouterServiceInterface)
│   │   ├── Helper/
│   │   │   └── RegformsHelper.php
│   │   ├── Model/
│   │   │   ├── TournamentModel.php / TournamentsModel.php
│   │   │   ├── FormdefinitionModel.php
│   │   │   ├── FormfieldModel.php
│   │   │   ├── EmailtemplateModel.php
│   │   │   ├── SubmissionModel.php / SubmissionsModel.php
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
│   │       └── Submission(s)/
│   └── tmpl/
│       ├── tournaments/default.php      # Tournament list
│       ├── tournament/edit.php          # Tournament editor
│       ├── formdefinition/edit.php      # Form definition editor
│       ├── formfield/edit.php           # Field editor
│       ├── emailtemplate/edit.php       # Email template editor
│       ├── submissions/default.php      # Submissions list
│       └── submission/default.php       # Single submission detail
├── site/
│   ├── language/en-GB/com_regforms.ini
│   ├── services/provider.php
│   ├── src/
│   │   ├── Controller/
│   │   │   ├── DisplayController.php
│   │   │   └── FormController.php       # AJAX endpoints (submit, update, getStructure, resendEmail, getScheduleData, deleteSubmission)
│   │   ├── Model/
│   │   │   └── FormModel.php            # Core submission logic (~970 lines), delegates email and schedule to services
│   │   ├── Service/
│   │   │   ├── Router.php               # SEF URL routing
│   │   │   ├── EmailService.php         # Email template sending, placeholder resolution, replacement maps
│   │   │   └── ScheduleValidator.php    # Schedule field validation (timeslot existence, capacity, availability format)
│   │   └── View/
│   │       ├── Form/HtmlView.php
│   │       └── Roster/HtmlView.php
│   └── tmpl/
│       ├── form/
│       │   ├── default.php              # Frontend form renderer
│       │   ├── default.xml              # Menu item type metadata (required for Joomla routing)
│       │   └── fields/                  # Server-rendered field templates (19 PHP partials)
│       │       ├── _render.php          # Dispatcher — routes to type-specific partial
│       │       ├── _input.php            # Shared partial for simple input types (text, email, phone, number, date, etc.)
│       │       ├── text.php, email.php, phone.php, number.php, paragraph_text.php
│       │       ├── multiple_choice.php, checkbox.php, list.php
│       │       ├── grid.php, checkbox_grid.php, scale.php, rating.php
│       │       ├── date.php, datetime.php, time.php, duration.php
│       │       ├── rank.php, schedule.php
│       │       └── section_header.php, image.php, video.php
│       └── roster/
│           ├── default.php              # Roster review page
│           └── default.xml              # Menu item type metadata
└── media/
    ├── js/
    │   ├── form-app.js                  # Frontend form orchestration (template cloning, validation wiring, submission)
    │   ├── submit-responses.js          # Response collection from DOM attributes and AJAX submission
    │   ├── fetch-utils.js              # RegForms.fetch() wrapper with AbortController-based timeouts
    │   ├── schedule.js                  # Original SCHEDULE field timeline UI (preserved but not actively used)
    │   ├── schedule-mobiscroll.js       # DayPilot-based SCHEDULE field timeline UI (active)
    │   ├── form-builder.js              # Admin drag-and-drop form builder + email template AJAX actions
    │   ├── form-definition-editor.js    # Admin form definition editor (extracted from inline script)
    │   ├── dialogs.js                   # Modal dialog system (namespaced under RegForms.Dialogs)
    │   └── validation.js                # Client-side field validation (with aria-invalid toggling)
    ├── css/
    │   ├── vars.css                     # CSS custom properties and colour tokens (light/dark mode)
    │   ├── form.css                     # Frontend styles
    │   ├── form-builder.css             # Admin builder styles
    │   ├── roster.css                   # Roster display styles
    │   ├── admin-submissions.css        # Admin submissions view styles
    │   └── schedule-mobiscroll.css      # DayPilot schedule style overrides
    ├── vendor/
    │   └── daypilot/                    # DayPilot Lite Scheduler vendor files
    │       ├── daypilot-common.min.js
    │       ├── daypilot-scheduler.min.js
    │       ├── daypilot-scheduler.src.js  # Modified: showNonBusiness support for hiding non-business hours
    │       └── scheduler_white.css
    └── joomla.asset.json                # Joomla WebAsset manifest
```

---

## Key Model Methods

### `FormModel` (site) — `site/src/Model/FormModel.php`

Core submission logic (~970 lines). Delegates email sending to `EmailService` and schedule validation to `ScheduleValidator` via lazy instantiation. Instance-level memoization on `getTournament()`, `getFormDefinitions()`, and `getFormDefinitionById()`.

| Method | Description |
|--------|-------------|
| `getTournament($slugOrId)` | Loads tournament by slug or numeric ID |
| `getFormStructure($formDefId, $fkValue, $submissionUuid)` | Builds JSON for frontend renderer. Injects UUID-FK and TIMESTAMP fields. Pre-fills from existing submission when editing |
| `submitForm($data)` | Inserts submissions + values in a transaction. Resolves parent UUIDs to IDs. Captures submitter email. Triggers `sendSubmissionEmails()` |
| `updateSubmission($data)` | Upserts field values. Sets status to `edited`. Triggers `sendEditEmails()` |
| `getRosterData($tournamentId, $rootUuid)` | Recursively builds submission tree for roster view |
| `resendSubmissionEmail($uuid)` | Re-sends `on_submit` templates for a submission |
| `getChildSubmissionStructures($formDefId, $parentSubmissionId)` | Loads pre-filled sub-form data for edit mode |
| `getScheduleData($fieldId, $parentUuid, $editUuid)` | Returns schedule context (timelines, conflicts, capacity) for a SCHEDULE field |
| `deleteSubmission($uuid)` | Deletes a submission and all its descendants |
| `getSummaryData($uuid)` | Loads submission with all field values, sub-form entries, and linked form status for the summary page |
| `getExistingLinkedSubmissionUuid($parentUuid, $formDefId)` | Checks if a linked form has already been submitted for a parent; used for already-submitted redirect |

### `EmailService` (site) — `site/src/Service/EmailService.php`

Extracted from `FormModel` (~400 lines). Handles all email template sending and placeholder resolution.

| Method | Description |
|--------|-------------|
| `sendTemplatedEmail($template, $submissionId, $tournamentId)` | Core email sender. Builds replacement map, resolves all placeholder types, sends via Joomla mailer. HTML-escapes user-submitted data |
| `buildReplacementMap($submissionId)` | Recursively collects field values from submission + parent chain |
| `resolveEachBlocks($body, $submissionId)` | Processes `[[#each]]` loops |
| `resolveTablePlaceholders($body, $submissionId)` | Processes `[[#table]]` blocks |
| `resolveListPlaceholders($body, $submissionId, $replacements)` | Processes `[[#list]]` blocks |
| `resolveLinkedFormUrlPlaceholders($body, $submissionId, $subInfo)` | Processes `[[#linkedFormURL]]` blocks |

### `ScheduleValidator` (site) — `site/src/Service/ScheduleValidator.php`

Extracted from `FormModel` (~400 lines). Handles schedule field validation.

| Method | Description |
|--------|-------------|
| `validateScheduleSelection($fieldConfig, $scheduleConfig, $value, $fieldId)` | Validates timeslot existence, capacity (race-condition safe), and availability format |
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
| `duplicate()` | Deep-copies a tournament including all form definitions, fields, and email templates |
| `exportTournament($id)` | Exports full tournament definition (settings, form definitions, fields, email templates) as JSON. Preserves form tree hierarchy via index references |
| `importTournament($json)` | Creates a new draft tournament from exported JSON. Reconstructs all form definitions, fields, and email templates. Auto-appends "(Import)" to title, ensures unique slug |
