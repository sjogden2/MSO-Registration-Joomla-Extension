# Site Frontend & JavaScript

---

## Routing Setup

For the frontend to work, a **Joomla menu item** must exist to register the component's base route:

1. In the Joomla admin, go to **Menus → [any menu] → New**.
2. Set **Menu Item Type** to **Regforms → Registration Form**.
3. Set the **Alias** to `registration`.
4. To keep the link off site navigation, set **Display in Menu** to **No** under the **Link Type** tab.
5. Save.

This registers the `/registration` base route. The component's `Router.php` then handles the slug segment, so `/registration/{slug}` resolves to the correct tournament.

The router is registered via `RouterServiceInterface` on `RegformsComponent` and the `RouterFactory` in `admin/services/provider.php`. The `default.xml` metadata files in each `site/tmpl/` subdirectory are what make the component appear in the menu item type picker.

---

## Form View

**SEF URL patterns** (require menu item with alias `registration`):
- `/registration/{slug}` — New submission for division.
- `/registration/{slug}?edit={uuid}` — Submission summary page (field values, sub-form tables, linked form status, View/Edit and resend actions).
- `/registration/{slug}?edit_form={uuid}` — Edit a specific submission (division or sub-form entry). Optional `&return_to={division-uuid}` redirects back to summary after saving. Without `return_to`, a successful save opens the saved entry's own summary (`?edit={its uuid}`; for a linked form that is the linked form's summary, not its parent's).
- `/registration/{slug}?linked_to={parent-uuid}&form={form_definition_id}` — New linked form submission. Questions set to *Fill from* an earlier form start with that answer. If the linked form has already been submitted, automatically redirects to the linked form's submission summary page.

**Non-SEF URL patterns:**
- `index.php?option=com_regforms&slug={tournament-slug}` — New submission for division.
- `...&edit={uuid}` — Submission summary page.
- `...&edit_form={uuid}` — Edit a specific submission.
- `...&linked_to={parent-uuid}&form={form_definition_id}` — New linked form submission.

**AJAX endpoints** (via `FormController`):

| Task | Method | Description |
|------|--------|-------------|
| `form.submit` | POST | Creates new submissions. Payload: `{ tournament_id, captcha?, sections: [...] }`. Response `data`: `{ status, submissions[], warnings[] }` |
| `form.update` | POST | Updates existing submission. Payload: `{ submission_uuid, fields: [...] }`. Response `data`: `{ status, uuid, warnings[] }` |
| `form.resendEmail` | POST | Resends `on_submit` emails. Params: `submission_uuid`. Fails with the reason when nothing was sent |
| `form.delete` | POST | Deletes a sub-form entry and all its descendants. Params: `submission_uuid`. Division entries and linked forms cannot be deleted |
| `form.getScheduleData` | GET | Returns schedule context for a SCHEDULE field. Params: `field_id` and either `parent_uuid` (new linked form) or `edit_uuid` (editing; parent resolved server-side) |

All responses are Joomla `JsonResponse` objects. `warnings` lists emails that could not be sent although the data was saved; the form shows them in a dialog.

Access rules, rate limits, captcha and the deliberate absence of CSRF tokens on these endpoints are described in [SECURITY.md](SECURITY.md). The CSV export is an admin task (`submissions.exportCsv`).

**Submission payload structure:**
```json
{
  "tournament_id": 1,
  "sections": [
    {
      "form_definition_id": 1,
      "uuid": "generated-uuid-v4",
      "parent_uuid": null,
      "fields": [
        {
          "fieldId": 5,
          "question": "Team Name",
          "answer": "Acme Robotics",
          "isEmailField": false
        }
      ]
    }
  ]
}
```

Sections are ordered parent-first so that parent UUIDs resolve correctly during insertion.

---

### Form names

A form has a Name (`title`, admin) and an optional Display Name (`display_title`, 1.48.0, N35). Every public place
reads `FormName::shown()`, the Display Name or else the Name: the page heading (`formTitle`), a sub-form's headings and
Add / Remove buttons (the page config's sub-form `title`), the summary page (headings, sub-form groups, linked form
status, Add buttons) and the messages on the form (already submitted, too many entries). A row without
`display_title` fails there rather than quietly showing the Name. The browser tab keeps the tournament title.

### Summary page: Table or List

Each sub-form group on the summary page is drawn both ways (1.49.0, N30): a table (the default; the same columns as
`[[#table]]`) and a list, one `<dl>` per entry with the questions that entry shows, its linked forms and nested
groups, headed by its first answer. A **Table / List** switch (shown only when a group has entries) picks one for the
whole page; the choice is kept in this browser (`localStorage` `regforms.summaryView`) and applied by an inline script
before the entries are drawn, so the page does not flash. CSS (`data-view="list"` on `#regformsSummary`) shows one.

### Shown answers (what a family sees of an entry)

The summary page, the email placeholders and *Fill from* read answers through one service,
`site/src/Service/ShownAnswers.php`:

- **A question a show rule hides is left out** — of the summary page's list and table, the `[[#list]]` and
  `[[#table]]` email blocks and Fill from; `[[code]]` and `[[#each]]` give `''` for it (never the placeholder
  text). Hidden is decided from the stored answers when read, so a rule added after answers were stored hides them.
- **Tables** (summary page, `[[#table]]`): a column for every question shown in at least one entry, in form order;
  blank where an entry does not show it (`ShownAnswers::table()`).
- **Values**: a picked timeslot reads as its time (`09:00:selected` → `09:00 AM`), on the page and in emails; a
  multi-column answer as its row, "School — 30 — Alternate" (`MultiColumn::text()`, the table's current cells);
  other answers as stored (`ShownAnswers::text()`).
- **Which questions**: every question the entry shows, on the summary page and in the email blocks alike (no
  *Show in results* switch since 1.47.0, N33).
- Admin screens (Submissions, CSV, the linked values dialog) show every stored answer.
- **Display only** (#78, partial `display_only.php`): the earlier answer as read-only text ("—" when empty), with
  `data-display-only` (no input; `submit-responses.js` skips it). **Write back** (#80): the question renders with
  the earlier question's choices and settings and its current answer; the server writes it back. Either is hidden
  (`data-rule-hidden`) where a rule hides the earlier answer.
- **Fill from** (#79, *Starting value*): an unanswered question set to fill from an earlier form starts with the
  stored answer above (`ShownAnswers::chainValues()`, from the parent link's entry on a new page, from the entry's
  own parent on an edit page; `FormModel::getFormStructure()`). Hidden answers and choices the question lacks are
  not filled in. The server resolves the entry above itself, so no ancestor UUID reaches the page.

### Multi-column question (`multi_column.php`)

A `<select>` of the table's rows: the option **value is the row's key**, the text is the row as shown. The browser
sends the key (`submit-responses.js`, like a Dropdown); `SubmissionValidator` checks it against the question's table
and stores the whole row (`MultiColumn::answerToStored()`). On an edit page the stored row's key is pre-selected; when
the table no longer has that row nothing is selected and the page says "Your saved answer, … is no longer on the
list. Please choose again." (`FormModel::getFormStructure()`: `choices`, `staleText`).

## Form Rendering

Form fields are **server-rendered** as PHP templates. No JavaScript DOM creation is needed for the initial form display.

- **Primary form fields** are rendered as HTML in the initial page response via PHP partials in `site/tmpl/form/fields/`.
- **Sub-form fields** use `<template>` elements rendered server-side; JavaScript clones them when users add entries.
- **Edit mode** server-renders pre-filled sub-form entries with existing submission data (via `FormModel::getChildSubmissionStructures()`).
- Each field element carries `data-field-type` and `data-field-id` attributes for submission collection.
- `RegFormsConfig` provides only orchestration metadata (form definition IDs, tournament ID, etc.) — no full question definitions in JSON.
- Simple input field types (text, email, phone, number, date, datetime, time, duration, paragraph) share a common `_input.php` partial.
- All field inputs include `aria-describedby` linking to help text and error messages.
- **Show rules** (#6): a question whose rule's source is on the page (its own form, or — for a sub-form entry —
  the page's main section) carries `data-show-when='{"fieldId":…,"op":…,"value":…}'`, applied live by
  `form-app.js` with `RegForms.ShowRules` (`show-rules.js`). A question whose source is a stored entry above is
  decided by the server and rendered with `data-rule-hidden="1"`; the source's answer is not in the page. A hidden
  question gets `regforms-hidden` and `data-rule-hidden`, its controls are disabled (so the browser's required
  check skips them; controls already disabled, e.g. full options, stay so), and `collectResponses()` leaves it out.
  What was typed is kept while hidden and returns when the question shows again. Showing or hiding a question
  fires `regforms:ruleVisibility` on `document`; `schedule-timeline.js` uses it so a hidden schedule question's
  pick stops blocking the student's other schedule questions (and blocks them again when shown).

### Display modes (tournament status)

`HtmlView::$displayMode` comes from `TournamentStatus::displayMode()` and is passed to JS as
`RegFormsConfig.displayMode`. Who sees which mode is in [SECURITY.md](SECURITY.md#tournament-status).

| Mode | When | Page |
|------|------|------|
| `live` | `open` | Normal form: Submit, Add/Remove entries, captcha on new registrations |
| `test` | `draft`, managers only | Same as live (captcha included), with the notice "Draft — test mode: …". Writes carry the session token (`RegFormsConfig.csrfToken` → `X-CSRF-Token` header); what is stored is flagged as test entries |
| `locked` | `closed` | Notice "Registration is closed — entries can be viewed but not changed". Questions sit in `<fieldset class="regforms-questions" disabled>` with their stored values (RANK, which reorders by drag rather than a form control, disables its own dragging inside it); the schedule widget shows the stored selection with clicks disabled; no Submit / Add / Remove; Back instead of Cancel |
| `manager` | `closed`, managers only (N28) | Same as live (captcha included), with the notice "Registration is closed — you are editing as a manager." Writes carry the session token like test mode; what is stored is a real entry (not a test entry) and emails are sent |

The summary page shows the same notice; its entry buttons say **View/Edit** when the tournament
accepts writes (open, or a manager in test or manager mode) and **View** otherwise, and Resend / Delete / Add
appear only when it accepts writes.

---

## JavaScript Architecture

All frontend JS modules are wrapped in the `RegForms` namespace (IIFE pattern) to eliminate global scope pollution. Dialog functions are namespaced under `RegForms.Dialogs`.

### Language strings in scripts

- `text.js` (`com_regforms.text`, needs `core`): `RegForms.t(key, ...args)` reads a key through `Joomla.Text` and fills
  in `%s`, `%d` and `%1$s`; `RegForms.tn(key, n, ...)` takes `KEY_1` when `n` is 1 and the file has it. Every script
  that calls them declares `com_regforms.text` as a dependency.
- `site/src/Service/ScriptText.php` lists the keys of each script (`KEYS`); a page calls
  `ScriptText::register('form-app', …)` for the scripts it loads (the form page, the summary page, the form and
  question editors). `tests/Unit/ScriptTextTest.php` holds the lists to the scripts: a key a script reads and its list
  lacks fails, and so does a script that reads keys without a list.
- The keys are in the site language file (tech_docs/ARCHITECTURE.md, "Language files"). The twins of the server checks
  (`team-list.js`, `block-clash.js`, `pair-rule.js`, `multi-column.js`) read the keys their PHP twin uses, so the shared
  case files (`tests/Unit/*-cases.json`) hold both to the same words.
- The browser suite reports a `COM_REGFORMS_…` key shown on any page (text, title, placeholder, aria-label, alt) as a
  console error, so its "no JavaScript errors" test fails on a key a page forgot to register.

### form-app.js

Frontend form orchestration. Handles template cloning for sub-form entries, validation event wiring, and form submission. Does not create DOM elements — works with server-rendered HTML and `<template>` clones. Posts only in the `live` and `test` display modes.

After a successful save it goes to a summary page: the parent's when the page was opened from there (`return_to`), otherwise the saved entry's own — the new division entry, or the linked form's own summary. If the server reports that an email could not be sent, a dialog explains it first and the redirect follows when it is closed; otherwise the page navigates at once (the loading overlay stays up until the new page loads, and is cleared if the browser restores this page from its back/forward cache).

### block-clash.js

Block-event clashes on the events question (N8, 1.46.0): the twin of `site/src/Service/BlockClash.php`, held to
`tests/Unit/block-clash-cases.json`. `RegFormsConfig.blockClash` lists, per schedule configuration whose events question
is on the page, either the block events with their team lists and the team number question (`teamFieldId`; the page
works out the typed team's times) or only the times of the team stored above (`blocks`, `teamLabel` "your team").
`form-app.js` checks each events question on change: two ticked events whose times overlap put the message under the
question and make its checkboxes invalid (`data-custom-error`, which `validation.js` keeps), so Submit stops there.
A stored answer is only checked once it changes, as on the server.

### submit-responses.js

- `collectResponses()` — Walks the DOM, extracts answers using `data-field-type` and `data-field-id` attributes.
- Type-aware value extraction (handles checkboxes as arrays, grids as objects, rank as ordered list, etc.).
- Multi-value fields (CHECKBOX, RANK) are converted to pipe-delimited strings before sending. GRID / CHECKBOX_GRID send one answer per field: `Row: Column | Row: Column` (checkbox grid: `Row: A, B`).
- Auto-generates TIMESTAMP values.
- Returns array of section objects matching the submission payload format.

### fetch-utils.js

- `RegForms.parseJsonResponse(response)` — reads the body once as text and parses it. A non-JSON reply (an HTML error page, a login redirect) or an HTTP error status throws an `Error` that names the status and the page `<title>` (`HTTP 500: Server Hiccup`, `Expected a JSON response but received: …`) instead of a raw `Unexpected token <`. Every `fetch(...)` in the public and admin JavaScript goes through it (`form-app.js`, `schedule-timeline.js`, the summary page, `form-builder.js`, `admin-submissions.js`), so a failing request always surfaces a readable message (the submit and summary dialogs show it). The assets that call it declare `com_regforms.fetch-utils` as a dependency.
- `RegForms.fetch()` wrapper supporting AbortController-based timeouts (unused at the moment).

### validation.js

- Attaches `input`/`change` event listeners for real-time validation.
- Checks: required fields, email pattern, phone pattern.
- Displays/clears error messages adjacent to fields.
- `markInvalid()` / `clearInvalid()` toggle `aria-invalid` attribute for accessibility.

### schedule-timeline.js (DayPilot-based schedule — active)

- Loaded only when the form contains SCHEDULE fields (registered in `joomla.asset.json`).
- Uses DayPilot Lite Scheduler (timeline view) instead of the original custom DOM-based timeline.
- On DOMContentLoaded, finds all `.schedule-question` elements and fetches schedule data via `form.getScheduleData`.
- **Single-select variant**: Click to select one slot, click again to deselect.
- **Availability variant**: Click cycles through unselected → preferred (green) → if-needed (yellow) → unselected.
- **Cross-event blocking**: Broadcasts `schedule:selectionChanged` custom DOM events. Other SCHEDULE widgets listen and disable overlapping timeslots. `cross_blocked` only applies to events with the same students, and checks all events from all same-student widgets (not just changed events) when updating state.
- **Non-business hours**: Uses `showNonBusiness: false` with `businessBeginsHour`/`businessEndsHour` to fully hide non-business hours (modified DayPilot source in `daypilot-scheduler.src.js`).
- **Passing time**: Intervals displayed as DayPilot "area" overlays to keep them aligned with their associated events. A timeslot overlapping a student's passing time gets the `passing` (WARNING) state; it stays selectable, and while it is selected a `.schedule-warning` line under the widget names the students and block events (`Selected time 9:40 AM overlaps passing time for: <name> (<abbr>)`).
- **Blocked slots say why** (1.45.0, N45): a `conflicted` slot (a student's block event) or `cross_blocked` slot
  (another question's pick for a shared student) has the tooltip *Not available: the block event Water Rockets (WR) at
  9:00 AM (Ann, Bob)* / *Not available: "Bridging the Gap" at 9:00 AM (Ann)*, the same wording as allowed conflicts.
  Tapping it (phones have no tooltips) picks nothing and shows the reason in a line under the widget
  (`.schedule-blocked-note`): *9:00 AM is not available: it overlaps … for Ann, Bob.* A full slot says *9:00 AM is
  full.* The line goes when a free slot is picked or another question's pick changes.
- **Allowed conflicts** (1.32.0, U10; ADMIN.md "Schedule conflicts"): with `allowConflicts` in the schedule data,
  a slot overlapping a student's block event gets `conflict_allowed` (a WARNING state, amber, clickable) instead of
  `conflicted`; a slot overlapping another widget's pick for a shared student gets it instead of `cross_blocked` when
  either widget allows conflicts (single select only). Each selected one adds a line to `.schedule-conflict-note`
  under the widget. `RegForms.ScheduleConflicts.list()` returns the selected allowed conflicts of the shown widgets
  in page order, each with its `fieldId|time` picks and a line; `form-app.js` lists them in the submit dialog
  (**Submit with schedule conflicts?**, *Go back* / *Submit anyway*) and posts the picks as `accepted_conflicts`.
- **Paired events** (1.60.0, plan Phase 13a; ADMIN.md "Paired teams"): for a paired question of a team in a pair, the
  schedule data carries `pairs` (per pair: this team's `role`, the `partner` as people read it — *team 30*, or the
  multi-column row when the team number is one — and the partner's stored pick: `partnerTime`, `partnerStart`,
  `partnerEnd`), `pairAllow` and `pairMayBreak` (`PairCheck::forPage()`). Single selection only.
  - A note above the grid (`.schedule-pair-note`): before the partner has picked, *Paired event: your alternate team is
    team 30. Your time must overlap theirs by at least a quarter of the event. Whichever team picks first can pick any
    time.*; once it has, *Paired event: team 30 picked 10:40 AM. Your time must …;* then either *other times are marked;
    you can still pick one, but you must then move team 30.* (coaches may break the rule) or *other times are greyed
    out. To move both teams: …*. The rule's wording per ticked set and role is `RegForms.PairRule.rule()`.
  - A slot that breaks the rule (`RegForms.PairRule.allowed()`, the twin of `PairRule`, on the same case file) gets
    `pair_break` (WARNING, amber, clickable; tooltip *Breaks the pair rule with team 30 (10:40 AM)*) or, when coaches
    may not break it, `pair_blocked` (BLOCKED; a tap says *11:40 AM is not allowed with team 30's 10:40 AM (paired
    event).*). The legend shows the one in use. A selected one adds a red line under the grid
    (`.schedule-pair-break-note`): *This time breaks the pair rule with team 30 (10:40 AM). You must change team 30's
    time so both times follow the rule.*
  - `RegForms.SchedulePairBreaks.list()` feeds the submit dialog (**Submit with a broken pair rule?**, or one dialog
    *…with schedule conflicts and a broken pair rule?* when both apply) and the posted `accepted_pair_breaks`
    (`fieldId|time`). The server check is `PairCheck::check()` (SECURITY.md "Server-side validation").
- **Event state system**: Each event tracks individual states with a priority-based resolver. States are split into 4 types: `BLOCKED` (cannot be selected), `SELECTED` (type of selection — exclusive, only one active at a time), `WARNING` (non-blocking warning), and `DEFAULT`. Available states are defined per schedule variant. Clicking an event rotates through available `SELECTED` states in priority order. Widget selected events are dynamically generated from assigned states rather than tracked individually.
- **Summary display**: Single-select schedule values are displayed in 12-hour `HH:mm a` format on the submission summary page and in emails (availability variant still shows raw text; "Shown answers" above).
- Updates a hidden `<input>` with the selected value(s) for form submission.
- **Read-only**: when `RegFormsConfig.displayMode === 'locked'` (closed tournament) slot clicks are disabled; the stored selection is still shown.
- New linked forms send `RegFormsConfig.fkValue` as `parent_uuid`; edit pages send only `edit_uuid` (`RegFormsConfig.submissionUuid`) — the parent UUID is never exposed to an edit page.
- **Colours** come from `vars.css` tokens (`--rf-accent`, `--rf-schedule-*`, …), mapped per slot state in `SLOT_CONFIG`; `readTheme()` resolves them with `getComputedStyle` when a widget is built, so light and dark mode need no code and a missing token throws instead of falling back to default colours. DayPilot's own theme variables (grid, header, lines) are pointed at the same tokens in `schedule-timeline.css`. No colour literals in the JS.
- **Height**: DayPilot's `Auto` height ignores the horizontal scrollbar and the full height of stacked events, so a vertical bar would appear and the last lane be cut off. `fitHeight()` measures the overflow after rendering (and again when the container width changes) and grows the grid by that amount.
- Styled via `schedule-timeline.css`.

### form-builder.js (Admin)

- Drag-and-drop reordering of fields and forms: rows move in the page; the editor's Save stores the order (`jform[field_order][]` / `jform[form_order][]`, N25).
- Delete buttons per question (a `preview=1` request first, then one confirmation stating the answers and references).
- Form definition tree visualization.
- AJAX handlers for email template actions (delete, duplicate) — uses `fetch` POST with CSRF token, returns JSON.
- Its confirmations and failures open in the admin message dialog.

### admin-dialog.js (Admin)

- `RegForms.AdminDialog.alert({ title, text, lines, after, content })` and `.confirm({ …, ok, danger })` (a promise of
  the answer): the admin's one dialog for messages and confirmations, instead of `alert()` / `confirm()` (P48). Words
  from `RegformsHelper::useAdminDialog()`; fires `regforms:message` on `document` when one opens.
  Rules: [ADMIN.md](ADMIN.md#messages-and-dialogs).

### form-definition-editor.js (Admin)

- Extracted from inline JavaScript in admin form definition template (265 lines).
- Handles schedule config UI, field reference dropdowns, block event editing; block-event team lists are checked as typed with `team-list.js` (`RegForms.TeamList`, the twin of `TeamList.php`; parity test on `tests/Unit/team-list-cases.json`) and counted against registrations (`formdefinitions.teamRegistrations`). Block-event names are dropdowns of the selected Student Events Field's choices (`event-names.js`, also used by the field editor's Full Event Name). Problems block Save through `RegForms.DirtyForm.addCheck()`.

### formfield-editor.js / emailtemplate-editor.js (Admin)

- Extracted from the inline scripts of the field and email template editors (1.13.0).
- Page data comes from `addScriptOptions()` in the view: `com_regforms.formfield` (`optionLimits`) and
  `com_regforms.emailtemplate` (`emailFields`, `validSimple`, `validBlock`, `eachChildCodes`).

### dialogs.js

- Namespaced under `RegForms.Dialogs`. The summary page destructures `RegForms.Dialogs` to access `constructSubmitDialog`, `openErrorDialog`, `loadingScreen`.
- `constructDialog(options)` — General-purpose dialog constructor, exported for use by summary page's `showSuccessDialog`.
- `showLoading(text)` — Modal loading spinner.
- `showSuccess(message)` — Success confirmation.
- `showError(message, details)` — Error with optional JSON details.
- `constructSubmitDialog(fn).openDialog(body, altFn, opts)` — `body` text or a Node; `opts.title`, `opts.submitLabel`,
  `opts.closeLabel` for one opening (the schedule conflicts dialog), defaults otherwise.
- HTML built in scripts escapes `& < > " '` (`JsEscapeGateTest` bans the `textContent` → `innerHTML` shortcut, which
  leaves quotes and broke `title="…"` values in the admin; fixed in 1.32.0).

---

## CSS Architecture

### vars.css

Centralized CSS custom properties and colour tokens. All stylesheets (`form.css`, `summary.css`, `admin-submissions.css`, `form-builder.css`, `schedule-timeline.css`) and the schedule widget's JavaScript reference these variables instead of hard-coded colour values. New colours are added as tokens (with a dark value) rather than as literals. Every token is named `--rf-*` (see MAINTENANCE.md, *Colour tokens*).

- Registered in `joomla.asset.json` as a dependency for all style assets.
- Dark mode follows Joomla's `[data-bs-theme="dark"]` attribute on `<html>`. (The `prefers-color-scheme` block at the end of the file is commented out.)
- `summary.css` styles the submission summary page (`.com-regforms-summary`): table headers use `--rf-accent`, rows alternate with `--rf-surface`. The loading overlay (`.loadingBackdrop`, in `form.css`) uses `--rf-backdrop`, `--rf-bg` and `--rf-text`.

---

## Caching

All component responses include `Cache-Control: no-cache, no-store, must-revalidate` headers to prevent SiteGround's Dynamic Cache (and similar reverse proxies) from serving stale data after form/field/submission edits. Set on all controller response points: AJAX endpoints, HTML views, and file downloads.
