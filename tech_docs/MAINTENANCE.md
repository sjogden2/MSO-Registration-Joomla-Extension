# Maintenance Notes

---

## Adding a new field type

1. Add the type string to `field_type` usage (no ENUM constraint in DB — it's a VARCHAR).
2. Create a PHP template partial in `site/tmpl/form/fields/` (e.g. `mytype.php`).
3. Add a case for the new type in `site/tmpl/form/fields/_render.php`.
4. Add value extraction in `media/js/submit-responses.js` → `extractAnswer()`. Send **one** answer per field.
5. Add client validation in `media/js/validation.js` if needed, and the matching **server** check in `SubmissionValidator::validateValue()` (the server is authoritative).
6. Update the field type dropdown in `admin/forms/formfield.xml`.
7. Display-only types (no answer) must be added to `SubmissionValidator::DISPLAY_ONLY_TYPES`.

A type with its own stored shape (the multi-column question) also needs: a reader that turns the stored value into
text (`ShownAnswers::text()`, and the admin's `SubmissionsModel::shown()` for the Submissions table, the linked
values dialog and History), its save check on every write path of its configuration (`FormfieldTable::check()`, the
definition import), `SaveImpact` lines for edits that strand saved answers, and a decision for each dependent
feature (show rules, Fill from, option limits, team fields): supported, or refused with a message in
`DependencyCheck`. **Reading a stored team number or team name** (a division's team field, the schedule's team
number): never from the raw `submission_values.value`, always through `TeamKeys::of()` (the key of a multi-column
answer; a plain answer as it is), so the question can be either kind.

## Adding a new email event

1. Alter the `event` ENUM on `#__regforms_email_templates` to include the new value.
2. Add the trigger call in the appropriate location in `FormModel`.
3. Update the event dropdown in `admin/forms/emailtemplate.xml`.

## Multi-value storage

Checkbox and rank field values are stored as pipe-delimited strings (`a | b | c`) in `submission_values.value`. When reading these values back, split on ` | `. For RANK fields, the pipe-delimited order represents the user's preference ranking (first = highest). Grids are stored as `Row: Column | Row: Column` (checkbox grid `Row: A, B`); parse with `SubmissionValidator::parseGridAnswer()`.

## Option capacity limits

Choice fields (MULTIPLE_CHOICE, CHECKBOX, LIST) can have per-option capacity limits stored in `field_config.optionLimits`. This is an object keyed by option text with integer max counts (0 = unlimited). Capacity is checked server-side on submit and edit, under a per-tournament `GET_LOCK` so concurrent submissions cannot exceed it. The frontend shows remaining counts and disables full options.

## Parent chain resolution

`buildReplacementMap()` is recursive — it walks up `parent_submission_id` until it hits NULL. In deeply nested form hierarchies, this means every ancestor's field values are available as email placeholders. Child values take priority over parent values when field codes collide.

## Tournament duplication

`TournamentModel::duplicate()` deep-copies:
- The tournament record (new slug with `-copy` suffix)
- All form definitions (preserving parent-child relationships)
- All form fields
- All email templates (their recipients point at the copied fields)

It remaps `parent_form_id` references to the newly created form definition IDs, and `schedule_config.fieldRefs`, show rules, Fill from and shared timeslots to the copied field IDs, in one transaction. Triggered by the tournament editor's **Duplicate** toolbar button (`TournamentController::duplicate()`).

## Tournament export/import

**Export** (`TournamentModel::exportToJson()`): Downloads the full tournament definition as JSON (format version `14`; v4 added the tournament's sender and `track_history`, v10 shared timeslots, v11 a top-level form's `relationship_type` `division` — an older file's `root` is read as a division, a v11 file with `root` or any unknown type is refused; v12 `setup_check` and `setup_ignored`, missing = on, none ignored; v13 the tournament's `notes`, which an older file calls `description`; v14 each form's `notes`, missing = none) — tournament settings, all form definitions, fields, and email templates. Preserves form tree hierarchy via index references; each field carries `ref` (its source ID) so `schedule_config.fieldRefs` and each template's recipients (`{field_id: <ref>}`) can be remapped. Submissions are not included.

**Import** (`TournamentModel::importFromJson()`): Uploads a previously exported JSON file and creates a new tournament in `draft` status, in one transaction. Reconstructs all form definitions (remapping parent-child relationships and schedule field references), fields, and email templates. Version 1 files have no field refs: their schedule references are cleared and the admin gets a warning. Version 1/2 files name recipients by field code; they are resolved to the new tournament's fields (`RecipientFields::migrateDatabase`), unresolvable ones kept flagged with a warning. Sender values are checked like the tournament editor checks them; one that fails is left empty with a warning (older files have none). Auto-appends "(Import)" to the title and ensures a unique slug. A file whose block-event team lists the form editor would refuse (a team in two timeslots of one block event, a bad range) is not imported; the message names the form, event and team. Nor is a file whose shared timeslots disagree (lists that do not match both ways, different timeslots or length, a rule of the field editor broken); a shared question the file lacks leaves the list, with a warning.

## References to fields, forms and options

**Configuration that points at a field, form or option stores its id and gets a selector** — never a typed or stored code or label. A code is editable; an id is not, so a rename can never silently disconnect the configuration. Today's references: schedule `fieldRefs`, `parent_form_id`, answer rows (`field_id`), email recipients (`field_id`), show rules (`field_config.showWhen.fieldId`; the choice is text, guarded like schedule event names but refused rather than listed), Fill from (`field_config.fillFrom.fieldId`) and shared timeslots (`field_config.sharedWith`, [DATABASE.md](DATABASE.md#shared-timeslots-field_configsharedwith)). Show rules and Fill from are checked by `DependencyCheck` on every field save, reorder, delete and form save, and deleting their question is refused rather than listed.

When adding a reference:
1. Store the id; show the code/label for display only (picker from the existing records; a stored id that no longer resolves is shown flagged and blocks save).
2. Carry it through **duplicate** and **export/import** (remap through the old → new id map, like `TournamentModel::remapScheduleFieldRefs` / `RecipientFields::remap`; an unmappable id becomes a flagged value and an import warning, never a silent drop).
3. List it in `DefinitionReferences` so deleting its target says what breaks.
4. Add it to the guard-rail test (`[N19] guard rail …` in `tests/integration/run.php`): rename the target's code and assert the reference still resolves in the original, a duplicate and an import.

Exceptions that are still text, each documented where it lives: `[[placeholders]]` in email text (rewritten on a code rename, [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#renaming-codes)), schedule event names (choices have no ids, so the choice's text is stored — picked from a dropdown, refused on save when it is not a choice, and listed in the save dialog when a choice is removed or renamed; [ADMIN.md](ADMIN.md)) and team ids (data). The last code-matched reference, the linked-form autofill, became *Fill from* (`field_config.fillFrom.fieldId`) in 1.26.0.

## Fill from an earlier form

A question with `field_config.fillFrom` (#79) starts with the answer of a question of the same type on an earlier
form (a form above with a linked form on the way down): on a new entry, and on an edit where it has no answer. It
stays editable and is stored as the entry's own answer. Rules and the migration from code matching:
[DATABASE.md](DATABASE.md#fill-from-field_configfillfrom); design: `tech_docs/design/parent-fields.md`.

## CSV export

`SubmissionsModel::getExportData()` exports selected forms from the submission hierarchy. The admin export dialog shows a hierarchical checkbox tree to select which forms to include. Columns are ordered hierarchically (division → linked → sub-form, recursive). Parent data is repeated on every row for self-contained rows.

## CSRF protection and access control

Admin AJAX POST endpoints require Joomla's CSRF token (field name from `Session::getFormToken()`) and an ACL check (`core.create` / `core.edit` / `core.delete` on `com_regforms`).

Public frontend endpoints do **not** use CSRF tokens; the access model (capability UUIDs, status gates, rate limits, captcha) is described in [SECURITY.md](SECURITY.md). Any change to a site controller or view must keep those rules — in particular, never print an ancestor submission's UUID on a page reached with a child's UUID.

## Setting up a self-schedule form

1. **Create the linked form**: In the tournament's form definitions, create a new form with `relationship_type = linked`, parented to the division (team registration). Title it something like "Self-Schedule".

2. **Enable schedule config**: On the form definition edit page, check "Enable schedule configuration".

3. **Configure the schedule**:
   - Set the **variant** (Single Timeslot Selection or Availability Marking).
   - Select **field references** from grouped dropdowns (shows all tournament fields by form): team number field, student name field, and student events field.
   - Add **block schedule events**: each with a full name (chosen from the choices of the Student Events Field selected above), abbreviation, length (default 30 min), passing time (default 10 min), and timeslots with team number assignments (`1-15, 22, 63-87`; each team in one timeslot per block event). Each timeslot shows how many of its teams have a student registered for the event.

4. **Add SCHEDULE fields**: For each self-schedule event, add a field with type SCHEDULE. Configure its full name (chosen from the choices of the form's Student Events Field), abbreviation, length (default 30 min), passing time (default 10 min), and available timeslots.

5. **Timeslot entry**: Timeslots are entered as individual rows with Time, Teams/Capacity, and Day fields (Day at end). Paste from Spreadsheet expects columns in order: Time, Teams/Capacity, Day. Paste supports 1 or 2 columns, leaving missing columns blank. Both field-level and block event timeslots support paste-from-spreadsheet with Replace/Append modes.

6. **Send invitations**: Add an email template on the division with an `on_submit` event that includes `[[#linkedFormURL:self-schedule]]` (using the linked form's code) to generate the scheduling URL for coaches.

7. **Testing**: Submit a team registration with students assigned to events, then open the self-schedule linked form to verify timelines and conflicts render correctly.

## Adding a Schedule Solver rule

The search (`ScheduleSolver`: branch and bound over precomputed arrays) stays fixed; a rule changes its
inputs. Decide which kind the rule is:

1. **Which events a team needs.** One decision, `ScheduleSolver::need()`, read by the search, the rule check
   (`violations()`), Apply's plan and the grid. Today: a student has the event, and the team's show rule does
   not hide the question (`notShown`, filled by `SchedulesolverModel::markNotShown()`). A new rule of this kind
   adds a state to `need()` and the input that drives it — nothing in the search changes.
2. **Which placements may go together** (capacity, cutoffs, a student's events with passing time, block
   events, paired teams: `PairRule::allowed()`, one function, main team and alternate team, read by the search's
   `pairCompatible()`/`pairOk()`, the pinned-partner narrowing, `placeInConflict()` and `clashCheck()`; on the site by
   `PairCheck` (page data, the server check, stored breaks for the report and Problems) and its JS twin in the widget). These are applied in the static domains (step 2 of `solve()`), the search's clash
   checks (`clashes()`, forward checking over students' shared events), `violations()`, and on the public side
   in `ScheduleValidator` and `schedule-timeline.js`. A rule of this kind changes that relation: make it an input on
   the event, and change every place above together; `violations()` is the independent check that the search kept it.
   Allowed conflicts (U10, 1.32.0, `allowConflicts`) are the exception that relaxes it: the search keeps every clash a
   rule, and `placeInConflict()` places afterwards only the cells it left unplaced; `clashCheck()` sorts each clash
   into a violation or an allowed conflict. The site side is one finder, `ScheduleConflicts::find()`, read by
   `ScheduleValidator` (submit, edit, import; `conflictsOfEntries()` for the admin's flags) and mirrored in the
   widget. The Schedule report (U7, 1.33.0) reads `ScheduleConflicts::clashes()`: overlaps as `find()` sees them
   (`ScheduleReportTest` checks they agree) plus two block events and passing time, by the solver's rule.
   Pins (U11, 1.34.0) are cells fixed before the search: `solve()` turns each into a busy time of its students
   (a block event of the pinned event), a place taken (`withPinnedPlaces()`) and a fixed time for a paired team.
   A new rule of this kind must also hold against a pin there; `clashCheck()` reports each broken rule as an issue
   with the cells it involves, and only issues between pins alone may remain (`pinProblems`; anything else throws).
   **Several forms in one run** (Phase 13c, 1.67.0): places are counted per *place* (`ps`: a start time of a pool, else
   the slot) and bounded per capacity group (a pool, else one event), and teams, events, cutoffs and pair settings
   carry a `scope` (their form). A rule of this kind reads its settings through the scope (`allowFor()`,
   `cutoffApplies()`, `closerElsewhere()`), and anything that counts places goes through `poolOf()` / `ps`, never
   per event. Without `pools`/`scope` the input and the result are as before (checked against the previous solver).

Preferences (e.g. U9's dropped "not next to passing time") are neither: they only order the choices
(`orderedValues()`), never which schedules are allowed. Timeslot Use *Cluster* (1.68.0) also moves placed cells after
the search (`compact()`: `window()`, `tighten()`), only to places where `fits()` and capacity hold, never unplacing one;
the rule check after it (`clashCheck()`) still guards every proposal. Its tools: `devenv/tools/span_measure.php`
(span, timeslots used and idle minutes per event, Spread against Cluster), `cpsat_oracle.py --span` (the shortest
total span at the best placement count), `compare_solver.php` (Spread unchanged against a git ref),
`mutate_cluster.py`.

## Hidden tournaments (admin lock)

A hidden tournament is read-only in the admin ([SECURITY.md](SECURITY.md#tournament-status)). A new
admin task that writes to a tournament's data calls `TournamentLock::assertEditable($db, $tournamentId)` or
`TournamentLock::assertEditableFor($db, 'form'|'field'|'template'|'submission', ...$ids)` before it changes
anything; writes through the four definition tables are already checked in `store()`/`delete()`. A task
that only reads, or creates a new tournament, goes in `NOT_WRITING` in `tests/Unit/TournamentLockGateTest.php`
(that gate fails otherwise). A new editor calls `RegformsHelper::lockEditor()` and drops its write
controls when it returns true.

## Adding a custom admin controller action (AJAX pattern)

Joomla's admin views wrap page content in a single `<form id="adminForm">`. You **cannot** nest a second `<form>` inside it — browsers ignore inner forms, so submitting one silently submits the outer `adminForm` instead (typically causing a redirect to the list view with no action taken and no error).

For any action that isn't a standard FormController save/cancel, use the AJAX pattern:

1. **Button in the template** — use a plain `<button type="button">` with a `data-` attribute for the record ID. Do **not** wrap it in a `<form>`.
   ```html
   <button type="button" class="btn btn-sm btn-secondary my-action-btn"
           data-record-id="<?php echo $item->id; ?>">
       My Action
   </button>
   ```

2. **Controller method** — add a public method to the relevant `FormController`. It should:
   - Call `$this->checkToken()` for CSRF protection, then check the user's permission (`authorise('core.edit', 'com_regforms')` etc.).
   - Read parameters from input.
   - Return a `JsonResponse` (both success and error cases).
   - Call `$app->close()` to prevent Joomla from rendering HTML.
   ```php
   public function myAction(): void
   {
       $this->checkToken();
       $app = Factory::getApplication();
       $id = $app->getInput()->getInt('record_id', 0);

       // ... perform action via model ...

       echo new \Joomla\CMS\Response\JsonResponse($data, 'Done.');
       $app->close();
   }
   ```

3. **JavaScript handler** in `form-builder.js` — attach a click listener that POSTs via `fetch` to `index.php?option=com_regforms&task={controller}.{method}&format=json`, including the CSRF token. Handle the JSON response to update the DOM or redirect.

See `EmailTemplateController::deleteTemplate()` and `duplicateTemplate()` for working examples of this pattern.

## Service extraction pattern

`FormModel` delegates to service classes via lazy instantiation:
- **`EmailService`** (`site/src/Service/EmailService.php`) — all email template sending, placeholder resolution, and replacement maps. Extracted ~400 lines from `FormModel`.
- **`ScheduleValidator`** (`site/src/Service/ScheduleValidator.php`) — schedule field validation (timeslot existence, capacity, availability format). Extracted ~400 lines from `FormModel`.

**`TournamentStatus`** (`site/src/Service/TournamentStatus.php`, static, no database) is the only place
that interprets a tournament's status on the site. New status checks call it instead of comparing
strings; a new status needs a value in `TournamentStatus::ALL`, the ENUM (install + update SQL), the
admin form option, `COM_REGFORMS_STATUS_<X>` / `_DESC` language strings and a row in
[SECURITY.md](SECURITY.md#tournament-status).

**`ValueWriter`** (`site/src/Service/ValueWriter.php`) is the only code that writes stored answers:
`insertNew()` for a new entry's first answers, `change()` for every later change (it records history in the
caller's transaction, with a `source` saying how). New write paths (write-back, rule clearing, imports) call
it; `tests/Unit/ValueWriterGateTest.php` fails on any other insert/update/delete of
`#__regforms_submission_values`.

**`Answers`** (`site/src/Service/Answers.php`) is the one read path for an entry's answers: `of(ids)` gives
submission id => field id => answer, with *Display only* and *Write back* questions (#78, #80) read from the entry
above. Every reader that shows an entry's answers (summary, emails and recipients, CSV, values dialog, admin
submission view, show-rule chains) uses it; `tests/Unit/AnswersReadGateTest.php` fails on any other read of
`#__regforms_submission_values` outside its allow-list (the writer, the schedule's field-reference readers, and
counts across entries).

`FormModel` creates these services on first use and passes them the database connection and any needed context. To add a new service, follow this pattern: create a class in `site/src/Service/`, instantiate it lazily in `FormModel`, and delegate the relevant method calls.

## Errors

Throw `ValidationException` (`site/src/Exception/`) for anything the public user should read. Any other exception reaching a site controller is logged via `ErrorLog` to `administrator/logs/com_regforms.php` and the user gets a generic message with the log reference.

## Assets

JavaScript and CSS are registered in `media/joomla.asset.json` and loaded via Joomla's WebAssetManager. Admin and site views declare their dependencies in their respective `HtmlView` classes.

All stylesheets depend on `vars.css` for CSS custom properties (colour tokens, light/dark mode). DayPilot vendor assets are registered separately and loaded only when SCHEDULE fields are present. The scheduler is a locally modified DayPilot build: edit `vendor/daypilot/daypilot-scheduler.src.js` and regenerate the shipped file with `scripts/build-daypilot.sh` (see `vendor/daypilot/README.md`).

### Colour tokens

- **Every custom property the component declares is named `--rf-*`** and lives in `vars.css`, with a light and a dark value. The admin (Atum) and site (Cassiopeia) templates read unprefixed variables such as `--success`, `--danger`, `--error`, `--border` and `--btn-bg`; declaring one of those names on `:root` repaints the template's own buttons and badges on every page that loads `vars.css`.
- Other files only read tokens; they do not declare custom properties, apart from DayPilot's own `--dp-*` theme variables (pointed at `--rf-*` tokens in `schedule-timeline.css`).
- Admin tokens are `--rf-admin-*` and alias Atum's theme variables (`var(--success)`, `var(--secondary-color)` …). Only `vars.css` reads Atum variables (allow-list in `CssTokensTest::ATUM`); admin CSS reads the `--rf-admin-*` tokens. Colour meanings and classes: [ADMIN.md](ADMIN.md#colours-and-actions).
- Enforced by `tests/Unit/CssTokensTest.php` (names, and every `var(--…)` / JS token read is declared) and the browser test *vars.css leaves the host template's variables alone*.

### Styling

Styling lives in the stylesheets; templates and scripts only name classes.
- **Show/hide** with the `.regforms-hidden` class (defined once, in `vars.css`, which every component
  stylesheet loads): `el.classList.toggle('regforms-hidden', !visible)`. No `style="display:none"`, no
  `el.style.display`.
- **Sizes and states** are classes in the stylesheet of the page (`admin.css`: `.ts-time-input`,
  `.ts-capacity-input`, `.ts-day-input`, `.option-limit`, `.rf-actions-col`, `.rf-dense-row.dragging`;
  `form.css`: `.question-media`; `schedule-timeline.css`: one `.dp-schedule-legend-swatch--<state>` per
  slot state, kept equal to `SLOT_CONFIG` by `CssTokensTest`).
- **Data the CSS needs** is a custom property in a `style` attribute that holds nothing else:
  `style="--rf-depth: 2"` on a form-tree row, read as `calc(var(--rf-depth, 0) * 2rem)` in
  `form-builder.css`. Allowed data properties are listed in `CssTokensTest::DATA`.
- **Page data for a script** goes through `addScriptOptions()` in the view and `Joomla.getOptions()` in
  the script (asset dependency `core`), not PHP inside an inline `<script>`. The field and email template
  editors follow this (`formfield-editor.js`, `emailtemplate-editor.js`).
- **Exceptions:** HTML email markup in `site/src/Service/EmailService.php` (mail clients drop
  stylesheets), and styles a third-party widget writes through its own API (DayPilot's `backColor` etc.).
- Enforced by `tests/Unit/NoInlineStyleTest.php`: it fails on any `style="…"` (in markup, PHP or JS
  strings), `.style`, `cssText` or `setAttribute('style', …)` in `admin/`, `site/` and `media/js/`
  outside those exceptions. A new exception goes in its `ALLOWED_FILES` with the reason.

### Admin screens

Every admin view loads `media/css/admin.css` (asset `com_regforms.admin`). Buttons, chips, wording and
sizes follow [ADMIN.md](ADMIN.md#colours-and-actions); `tests/Unit/AdminUiTest.php` rejects other colour
classes and inline colours. A new admin screen is added to `SCREENS` in `tests/browser/admin-ui.cjs`, the
contrast/alignment/size gate.

## Building and testing

- `php scripts/package.php` → `build/com_regforms-<version>.zip` (installable package).
- Unit tests: `JOOMLA_ROOT=/path/to/joomla5 php phpunit.phar` (PHPUnit 11; `tests/Unit`).
- Integration and browser tests run against a live Joomla site with the component installed — see `tests/README.md`.
- A schema change needs both `admin/sql/install.mysql.sql` and a new `admin/sql/updates/mysql/<version>.sql`, plus the manifest `<version>` bump.
- A change to *stored data* that SQL cannot express (e.g. the 1.16.0 recipients: codes → ids) goes in `script.php` (`postflight`, repeatable, packed by `scripts/package.php`), with the pure logic in a Joomla-free class that has unit tests.

## Releasing

Sites update the component from the Joomla admin: **System → Update → Extensions** lists a new version, **Update**
installs it (the normal installer: update SQL and `script.php` run).

- **A release is a version bump merged to `main`.** CI's `release` job runs after the tests pass on a push to `main`;
  if `regforms.xml`'s `<version>` has no GitHub Release yet, it builds the package, writes `updates.xml`
  (`scripts/update-xml.php`: version, download URL, sha256), and publishes Release `v<version>` with both files and
  the version's `CHANGELOG.md` section as notes. Pushes without a bump do nothing.
- It refuses (the job fails) when the version is lower than the latest release, or `CHANGELOG.md` has no
  `## [<version>]` section.
- The manifest's `<updateservers>` points at `releases/latest/download/updates.xml`, so Joomla always reads the
  newest release. Joomla registers the server when it installs a version that has it: the first such version (1.35.0)
  is installed by hand, every later one by Update.
- `targetplatform` offers each release to Joomla 5 sites only; a site on another major sees no update until it is
  changed in `scripts/update-xml.php`.
- The update is offered as soon as the release exists. Back up the site before clicking Update during a registration
  window (schema changes run on the live tables).
- To withdraw a broken release: delete it on GitHub (Joomla then offers the previous latest, which sites already have,
  so nothing), fix, bump the version, merge.
- Local check of the file: `php scripts/package.php && php scripts/update-xml.php <zip-url> <notes-url>` →
  `build/updates.xml`.
