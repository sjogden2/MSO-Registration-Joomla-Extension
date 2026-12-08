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
- `/registration/{slug}` — New submission for root form.
- `/registration/{slug}?edit={uuid}` — Submission summary page (field values, sub-form tables, linked form status, View/Edit and resend actions).
- `/registration/{slug}?edit_form={uuid}` — Edit a specific submission (root or sub-form entry). Optional `&return_to={root-uuid}` redirects back to summary after saving.
- `/registration/{slug}?linked_to={parent-uuid}&form={form_definition_id}` — New linked form submission. Fields matching parent field codes are auto-filled. If the linked form has already been submitted, automatically redirects to the linked form's submission summary page.
- `/registration/{slug}/roster?team={root-uuid}` — Roster view.

**Non-SEF URL patterns:**
- `index.php?option=com_regforms&slug={tournament-slug}` — New submission for root form.
- `...&edit={uuid}` — Submission summary page.
- `...&edit_form={uuid}` — Edit a specific submission.
- `...&linked_to={parent-uuid}&form={form_definition_id}` — New linked form submission.

**AJAX endpoints** (via `FormController`):

| Task | Method | Description |
|------|--------|-------------|
| `form.submit` | POST | Creates new submissions. Payload: `{ tournament_id, captcha?, sections: [...] }`. Response `data`: `{ status, submissions[], warnings[] }` |
| `form.update` | POST | Updates existing submission. Payload: `{ submission_uuid, fields: [...] }`. Response `data`: `{ status, uuid, warnings[] }` |
| `form.resendEmail` | POST | Resends `on_submit` emails. Params: `submission_uuid`. Fails with the reason when nothing was sent |
| `form.delete` | POST | Deletes a sub-form entry and all its descendants. Params: `submission_uuid`. Root registrations and linked forms cannot be deleted |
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

## Roster View

**URL:** `index.php?option=com_regforms&view=roster&slug={slug}&view_team={root-uuid}`

Displays a root submission and all descendant submissions recursively, grouped by form type, as read-only HTML tables.

---

## Form Rendering

Form fields are **server-rendered** as PHP templates. No JavaScript DOM creation is needed for the initial form display.

- **Primary form fields** are rendered as HTML in the initial page response via PHP partials in `site/tmpl/form/fields/`.
- **Sub-form fields** use `<template>` elements rendered server-side; JavaScript clones them when users add entries.
- **Edit mode** server-renders pre-filled sub-form entries with existing submission data (via `FormModel::getChildSubmissionStructures()`).
- Each field element carries `data-field-type` and `data-field-id` attributes for submission collection.
- `RegFormsConfig` provides only orchestration metadata (form definition IDs, tournament ID, etc.) — no full question definitions in JSON.
- Simple input field types (text, email, phone, number, date, datetime, time, duration, paragraph) share a common `_input.php` partial.
- All field inputs include `aria-describedby` linking to help text and error messages.

### Display modes (tournament status)

`HtmlView::$displayMode` comes from `TournamentStatus::displayMode()` and is passed to JS as
`RegFormsConfig.displayMode`. Who sees which mode is in [SECURITY.md](SECURITY.md#tournament-status).

| Mode | When | Page |
|------|------|------|
| `live` | `open` | Normal form: Submit, Add/Remove entries, captcha on new registrations |
| `preview` | `draft`, managers only | Notice "Draft — preview only, submissions are disabled" above the form. Fields, Add/Remove of sub-form entries and the schedule widget work; no Submit, no captcha, `form-app.js` never posts. Edit pages show Back instead of Cancel |
| `locked` | `closed` | Notice "Registration is closed — entries can be viewed but not changed". Questions sit in `<fieldset class="regforms-questions" disabled>` with their stored values (RANK, which reorders by drag rather than a form control, disables its own dragging inside it); the schedule widget shows the stored selection with clicks disabled; no Submit / Add / Remove; Back instead of Cancel |

The summary page shows the same notice; its entry buttons say **View/Edit** when the tournament
accepts writes and **View** otherwise, and Resend / Delete / Add appear only when it accepts writes.

---

## JavaScript Architecture

All frontend JS modules are wrapped in the `RegForms` namespace (IIFE pattern) to eliminate global scope pollution. Dialog functions are namespaced under `RegForms.Dialogs`.

### form-app.js

Frontend form orchestration. Handles template cloning for sub-form entries, validation event wiring, and form submission. Does not create DOM elements — works with server-rendered HTML and `<template>` clones. Posts only when `RegFormsConfig.displayMode === 'live'`.

### submit-responses.js

- `collectResponses()` — Walks the DOM, extracts answers using `data-field-type` and `data-field-id` attributes.
- Type-aware value extraction (handles checkboxes as arrays, grids as objects, rank as ordered list, etc.).
- Multi-value fields (CHECKBOX, RANK) are converted to pipe-delimited strings before sending. GRID / CHECKBOX_GRID send one answer per field: `Row: Column | Row: Column` (checkbox grid: `Row: A, B`).
- Auto-generates TIMESTAMP values.
- Returns array of section objects matching the submission payload format.

### fetch-utils.js

- `RegForms.fetch()` wrapper supporting AbortController-based timeouts.
- Used by all frontend AJAX calls.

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
- **Event state system**: Each event tracks individual states with a priority-based resolver. States are split into 4 types: `BLOCKED` (cannot be selected), `SELECTED` (type of selection — exclusive, only one active at a time), `WARNING` (non-blocking warning), and `DEFAULT`. Available states are defined per schedule variant. Clicking an event rotates through available `SELECTED` states in priority order. Widget selected events are dynamically generated from assigned states rather than tracked individually.
- **Summary display**: Single-select schedule values are displayed in 12-hour `HH:mm a` format on the submission summary page (availability variant still shows raw text).
- Updates a hidden `<input>` with the selected value(s) for form submission.
- **Read-only**: when `RegFormsConfig.displayMode === 'locked'` (closed tournament) slot clicks are disabled; the stored selection is still shown.
- New linked forms send `RegFormsConfig.fkValue` as `parent_uuid`; edit pages send only `edit_uuid` (`RegFormsConfig.submissionUuid`) — the parent UUID is never exposed to an edit page.
- Styled via `schedule-timeline.css`.

### form-builder.js (Admin)

- Drag-and-drop field reordering (updates `sort_order`).
- Quick-edit and delete buttons per field.
- Form definition tree visualization.
- AJAX handlers for email template actions (delete, duplicate) — uses `fetch` POST with CSRF token, returns JSON.

### form-definition-editor.js (Admin)

- Extracted from inline JavaScript in admin form definition template (265 lines).
- Handles schedule config UI, field reference dropdowns, block event editing.

### dialogs.js

- Namespaced under `RegForms.Dialogs`. Summary and roster pages destructure `RegForms.Dialogs` to access `constructSubmitDialog`, `openErrorDialog`, `loadingScreen`.
- `constructDialog(options)` — General-purpose dialog constructor, exported for use by summary page's `showSuccessDialog`.
- `showLoading(text)` — Modal loading spinner.
- `showSuccess(message)` — Success confirmation.
- `showError(message, details)` — Error with optional JSON details.

---

## CSS Architecture

### vars.css

Centralized CSS custom properties and colour tokens. All stylesheets (`form.css`, `roster.css`, `admin-submissions.css`, `form-builder.css`) reference these variables instead of hard-coded colour values.

- Registered in `joomla.asset.json` as a dependency for all style assets.
- Full light/dark mode support via `prefers-color-scheme` media query and Joomla Atum's `[data-bs-theme="dark"]` attribute.

---

## Caching

All component responses include `Cache-Control: no-cache, no-store, must-revalidate` headers to prevent SiteGround's Dynamic Cache (and similar reverse proxies) from serving stale data after form/field/submission edits. Set on all controller response points: AJAX endpoints, HTML views, and file downloads.
