# com_regforms — Overview

**Version:** 1.11.0
**Author:** Stephen Ogden (registration@macombso.org)
**Platform:** Joomla 5+
**Namespace:** `Joomla\Component\Regforms`

---

## Overview

com_regforms is a Joomla 5 component for building dynamic, hierarchical registration forms — designed around tournament/event workflows where multiple people submit related forms in stages.

**Core capabilities:**

- **Hierarchical forms** — A tournament contains a tree of form definitions: divisions, inline sub-forms (repeatable entries like students on a team), and linked forms (separate submission workflows accessed via email links).
- **Dynamic fields** — 21+ field types (text, email, number, grids, scales, rank, schedule, media, etc.) configured per form definition with JSON-based options and validation. Choice fields support per-option capacity limits.
- **Self-scheduling** — SCHEDULE field type with DayPilot Lite Scheduler timeline UI. Coaches see student conflict timelines and select timeslots, with capacity limits, cross-event blocking, and non-business hour hiding.
- **Email automation** — Template-driven emails with placeholder variables (including parent chain `[[form-code:field-code]]` syntax), block loops, and tables. Triggered on submit or edit. Placeholder validation on save. User-submitted data is HTML-escaped to prevent XSS.
- **EAV data model** — Submissions use Entity-Attribute-Value storage: one header row per submission, one value row per field answer. This allows forms to have arbitrary fields without schema changes.
- **Submission summary** — Per-submission summary page showing all field values, sub-form entries, linked form status, with edit and resend email actions.
- **CSV export** — Hierarchical export with selectable forms via checkbox tree. Parent data repeated on every row for self-contained rows. Uses POST with CSRF token. Optional import metadata (codes row, UUID and timestamp columns) for re-import.
- **Tournament export/import** — Export a full tournament definition (settings, form definitions, fields, email templates) as JSON. Import creates a new draft tournament with the full structure reconstructed.
- **Light/dark mode** — Full light and dark mode support via CSS custom properties (`vars.css`), respecting `prefers-color-scheme` and Joomla Atum's `[data-bs-theme="dark"]`.
- **Linked form redirect** — When a user visits a linked form URL that has already been submitted, they are automatically redirected to the linked form's submission summary page.
- **Access by link** — No accounts for coaches or families: each emailed link grants access to one submission and its descendants only. All answers are re-validated server-side; public endpoints are rate-limited and new registrations can require a captcha. See [SECURITY.md](SECURITY.md).

### Terms

- **Division**: a top-level form where a registration starts (stored `relationship_type = 'division'`).
- **Attached to** (admin wording) / **parent** (code, columns, CSV, URL parameters and these docs): the form or entry
  above another (a sub-form's or linked form's parent form; an entry's parent entry), never a person. The admin
  avoids *parent* because families are parents ([ADMIN.md](ADMIN.md#words-for-the-form-tree)).
- **Family form**: a form the students' families fill in (usually a linked form under the student, such as a
  permission slip). People are *families*, *coaches* and *directors* in help text and docs.

### Typical workflow

1. Admin creates a tournament with a division (e.g., "Team Registration") and child forms (sub-form "Student Registration", linked form "Permission Slip").
2. Tournament status set to `open`.
3. Coach fills out the division, adds N students inline as sub-form entries, and submits.
4. `on_submit` email sent to coach, including linked form URLs (e.g., for each student's family to access the "Permission Slip" form, or a self-schedule link for the coach).
5. Parent clicks link, fills out permission form — a new submission linked to the student's submission. Questions set to *Fill from* the student's or team's answers start with them.
6. Admin views submissions in hierarchical accordion view, drills into sub-form and linked form entries, or exports CSV with selectable form columns.
