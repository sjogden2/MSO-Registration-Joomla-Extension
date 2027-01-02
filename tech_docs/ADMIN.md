# Admin Interface

---

## Words for the form tree

The admin is written for tournament directors, not developers (plan Phase 10, N50; 1.69.0):

| The admin says | Stored / in code | Meaning |
|---|---|---|
| **Division** | `relationship_type = 'division'` (was `'root'` before 1.69.0) | A top-level form where a registration starts; a tournament can have several |
| **Attached to** (a form, an entry) | `parent_form_id`, `parent_submission_id`, CSV `Parent UUID`, `parent_uuid` | The form or entry a sub-form or linked form belongs to. Code, columns, CSV and URL/API parameters keep *parent*; the word is not shown to directors, because the forms families fill in are called *family forms* |
| **Sub-form**, **Linked** | `sub_form`, `linked` | Repeatable entries filled in inside the form they are attached to; a separate entry filled in on its own page |

---

## Colours and actions

The admin follows Atum, Joomla's admin template: its light/dark theme and any colours an administrator
sets in the template style. Component colours are `--rf-admin-*` tokens in `vars.css`, aliases of Atum's
own variables; the classes are in `media/css/admin.css`. Joomla's toolbar and Yes/No switches are drawn
by Atum and keep its colours. The design review that produced these rules (mock-ups, measurements) is
outside the repo; this section is the reference.

### Actions

- **One primary per functional area.** A functional area is a section with its own heading (a fieldset
  such as Form Fields, Email Templates, Options, Recipients; the block-event list; an open paste panel;
  a dialog). Its primary is the action on the area as a whole, usually **Add [item]**, drawn as Atum's
  solid `btn btn-sm btn-primary`. An area whose only actions are per item has none. The toolbar is
  separate: it holds page-wide actions (Save, Close, Duplicate, Export).
- **Everything else is secondary**, a neutral outline: `btn btn-sm rf-btn`.
- **Destructive** actions are a red outline: `btn btn-sm rf-btn-danger`. A dialog's destructive confirm is
  Atum's solid `btn btn-danger`.
- **Row actions are never primary.** Where the icon is unambiguous they are icon-only, square
  (`rf-icon-btn`), with the words in `title` and `aria-label`.
- **Wording:** "Add [item]", never "+ [item]". One action has one wording and one icon everywhere:

  | Action | Shown as |
  |---|---|
  | Add an item | `icon-plus` + **Add [item]** |
  | Edit | `icon-edit` (icon only) |
  | Delete / remove | `icon-trash` (icon only), red outline. Tooltip **Delete …** when it deletes a saved record at once (field, email template, entry); **Remove …** when it takes a row out of the form until Save (option, timeslot, recipient, block event) |
  | Open in a new tab | Atum's own new-tab glyph (it draws one on every `a[target=_blank]`; no icon span) |
  | Copy to clipboard | `icon-copy` (icon only) |
  | Paste from Spreadsheet | `icon-clipboard` + words |
  | Paste panel commit | **Replace** (`icon-upload`, the panel's primary) / **Append** (`icon-plus`) |
  | Duplicate, Sort A–Z, Cancel, Close | words |
  | Expand / collapse | chevron (`btn-link rf-toggle`) |

- **Sizes:** every button in page content is `btn-sm`; icon-only buttons are squares of the same height.
  Dialog footers keep the default size, secondary first, primary last. Tightly packed lists (options,
  timeslots, block-event timeslots) use one row size: `.form-control-sm` controls in `rf-dense-row`.
- **Alignment:** text, chips and buttons in one row share a vertical centre (`rf-rows-middle` on tables).

### Lists of items

Lists of like records share one row design, `rf-item-row` (a card row; styles in `admin.css`): Form Fields
and Email Templates in the form definition editor, and the form tree in the tournament editor. A new list
of records uses it too; data tables (tournaments list, submissions) and inline editors (options,
timeslots, recipients) stay tables or dense rows.

**Narrow lists become cards** (P4, 1.79.0): a data table that is a list of records (the Tournaments list) sits in
`div.rf-card-list-wrap` and carries `rf-card-list`. When the list itself is narrower than 768 px (a phone, or a tablet
with the Joomla menu open; a container query, so the menu counts), each row is a card: the checkbox on the left, the
title cell (`rf-card-title`) and the status (`rf-card-status`) on the first line, the cells marked `rf-card-meta` on the
next, each led by its column name from `data-label`. The header row keeps only the select-all box, labelled. Checkboxes
and the count links are at least 24 px there. Grids of two-dimensional data (Schedule Report, Solver) are not lists:
they keep the table and scroll inside it.

**The page title in the header** (1.81.0): Atum keeps the title on one line and gives its buttons half the header from
768 px up, so a long title (“Schedule Report: …”) widened a phone page or broke mid-word beside the open menu. On the
component's pages the title wraps between words (a word breaks only when it is wider than the whole line), keeps clear
of the phone toolbar's gear, the header buttons take their own width, and below 1400 px they show their icons only;
their words stay in the page as their accessible names. The Joomla logo keeps its size.

| Part | Markup | Notes |
|---|---|---|
| Drag handle | `span.drag-handle` | only if the list is sortable (fields, forms; email templates have no order) |
| Kind | `badge rf-chip rf-tag` | a word, never a stored value: field type label (Multiple Choice), Division / Sub-form / Linked, On Submit / On Edit |
| Title | `strong.rf-item-title` | grows to fill the row: field label, form title, email subject |
| State chips | `badge rf-chip …` | words of their own, since there is no column header: Required, Max N, **Enabled** / **Disabled** |
| Row actions | buttons, right | Edit, then other actions (Duplicate, Add ▾ …), Delete last |

Script hooks are separate classes on the same element (`.field-row`, `.form-def-row`, `.email-template-row`).

### Chips (badges)

Chips are pill-shaped and filled, never clickable; buttons are rectangles. Class `badge rf-chip` plus:

| Class | Means | Used for |
|---|---|---|
| `rf-done` (green) | done / live | Open, Submitted, n/n linked, email template Enabled |
| `rf-pending` (amber) | pending / needs attention | Draft, Test, n/m linked (m > n), Not submitted |
| `rf-error` (red) | failed | errors (red is never "Required" or "Not submitted") |
| `rf-neutral` (light grey) | inactive state | Closed, email template Disabled |
| `rf-hidden` (hollow) | Hidden tournament | Hidden |
| `rf-tag` (light grey) | a label with no state | Division / Sub-form / Linked, field type, Required, Max N, email event, form codes, counts |

Messages use Atum's alerts (`alert-info`, `-warning`, `-danger`, `-success`); muted text uses `text-muted`; a short failure
line inside muted text uses `rf-text-error` (`--rf-admin-danger`, e.g. the last bounce check failed).

### Schedule Solver, and screens still to come

The Schedule Solver (built in 1.19.0) uses: Solved `rf-done`, Partial `rf-pending`, Timed out `rf-error`;
**Solve** is its primary before solving, **Apply proposal** after (Show stored picks secondary). Cells have one
severity, from their worst flag (1.75.0, N21): **error** (could not be placed, a pin breaks a rule) on
`--rf-admin-error-bg` (the reason in `--rf-admin-error-text`); **warning** (Conflict accepted, Not answered yet) on
`--rf-admin-pending-cell-bg`; **notice** (differs from the stored pick) is not tinted: a neutral corner mark in
`--rf-admin-text-muted` and a muted *was 9:00* line. Hatched cells (`--rf-admin-hover-bg` stripes): no student
registered, or not needed (the rule named). Pins (1.34.0): *Pinned* and *Team's pick* `rf-tag`, *Breaks a rule*
`rf-error`; a pinned cell has a 2 px `--rf-admin-control-border` ring; in the pin dialog a broken rule is
`rf-admin-warning-text` (a warning, not a refusal); Pin is the dialog's primary, Remove pin and Clear pins are
destructive outlines.

The CSV import (1.29.0) uses: column matched *By code* and *Chosen* `rf-done`, *By label: check* `rf-pending`,
*Not imported* `rf-neutral`; problems *Refused* `rf-error`, *Check* `rf-pending`; Preview and Import are the
primaries of their screens; Import entries and Export entries are toolbar buttons of the Submissions page (1.82.0).
The Submissions page (1.30.0) uses: Status *Registered* `rf-done`, *Duplicate* `rf-error`, *Not registered* and *Not on
the list* `rf-pending`, *Test entry* `rf-neutral`; a linked form's *Submitted* (or *n of n submitted*) `rf-done`, *Not
submitted* (or an incomplete count) `rf-pending`; stats tiles are `rf-panel`; stat buttons, More filters and Clear filters
are secondary (`rf-btn`); the side panel (1.82.0) has no primary: its actions are secondary, Delete entry `rf-btn-danger`,
and the row it shows is marked with the link colour (`--rf-admin-link`). Emails (1.31.0): *Email failed* / *Failed* `rf-error`, *Sent* `rf-done`; failures and bounces (1.40.0): *Email failed*,
*Bounced*, *Notification failed* `rf-error` (nobody told), *… · notified* `rf-pending`, Check now secondary,
*No address* and *Not sent: hourly limit* `rf-pending`, *Submitted meanwhile* `rf-neutral`; *Send reminders* is
secondary; on the Reminders page Send is the primary, the email preview is white in both themes (`--rf-admin-email-bg`,
as in a mail client). Schedule conflicts (1.32.0): *Conflict accepted* `rf-pending` (Submissions and the solver grid),
*Schedule conflict* `rf-error`. The Schedule report (1.33.0): *Missing pick* and *Schedule conflict* `rf-error` (their
cells on `--rf-admin-error-bg`), *Conflict accepted*, *Pair rule*, *Passing time* and *Not submitted* `rf-pending`; cells no student
needs are hatched as in the solver; it has no primary (Export Schedule by Team / by Student are toolbar actions).
New colours are added as `--rf-admin-*` tokens with light and dark values.

### Checks

- `tests/Unit/AdminUiTest.php` — admin templates, `RegformsHelper` and the admin scripts use no Bootstrap
  colour class outside this map and no inline colours.
- `tests/Unit/NoInlineStyleTest.php` — no inline styles at all: show/hide with `.regforms-hidden`, sizes
  and states are classes ([MAINTENANCE.md](MAINTENANCE.md#styling)).
- `tests/browser/admin-ui.cjs` (part of the browser suite) — on every listed admin screen, in Atum light
  and dark: text contrast ≥ 4.5:1, outline borders, icon-only buttons and drag handles ≥ 3:1, rows
  vertically aligned, content buttons `btn-sm` height, icon-only buttons square, dense rows
  `.form-control-sm` height. **A new admin screen is added to its `SCREENS` list.**

---

### Editor layout

Plan Phase 10 (N24), one pattern for the editors, built screen by screen (the tournament, form and question editors):

- The **main column** (8 of 12 columns from 992 px) holds the editor's sections; **Advanced settings** (4 of 12) holds
  the settings most admins leave alone, with labels above their fields. On a phone it comes after the main column.
- Advanced settings scrolls with the page (not sticky: Stephen, 2026-12-30 — not worth handling sidebars taller than
  the window).
- Every string the editor shows comes from `com_regforms.ini` (strings its scripts build are passed with
  `Text::script`); a test fails on a `COM_REGFORMS_…` key left in the page.

### Tournaments List (`view=tournaments`)

List of the tournaments with status badges (hover a badge for what the status means on the public site). Hidden
tournaments are left out unless **Show hidden tournaments (N)** is on (1.52.0, N29; the switch is absent when none is
hidden). The setting is per user, kept for the session, and shared with the Submissions landing page; the Schedule
Solver's landing lists every tournament. The title opens the tournament editor; the submission count opens that tournament's Submissions view. Shows the frontend registration URL for each tournament as a link (new tab) with a copy-to-clipboard button.

**Options** toolbar button (users with `core.options`): component permissions (create / edit / delete / manage, enforced on the AJAX actions too), the **captcha** used for new registrations — see [SECURITY.md](SECURITY.md#abuse-limits) — and, under **Email**, the **Sender domains** a tournament's From address may use (comma-separated; empty = the domain of the site's From email). See [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#sender). The
**Bounce Mailbox** tab (1.76.0, P47) lists the setup in five steps at its top and, once *Read Bounces* is on, shows
**Cron Job**: this site's full cron command with *<the Cron Key>* in place of the key (the key is never shown), with a
Copy button (`Field/CroncommandField.php`, stores nothing). Joomla draws this page: its title and sidebar are Joomla's.

### Tournament Editor (`view=tournament&layout=edit`)

Laid out as every editor is ([Editor layout](#editor-layout)): the main column holds **Tournament** and **Forms**,
**Advanced settings** sits beside them.

- **Tournament**: Title, URL Slug (auto-generated; must be unique, invalid characters are converted; its help shows the
  public address with **Copy** and **Open** once saved), Status, **Notes** (for administrators only; never shown on the
  site — the column was the tournament's admin-only *description* until 1.71.0, its text kept).
- **Advanced settings**: **Sender Name**, **Reply-To Address**, **From Address** (all optional; empty = the site's mail
  settings, which each field shows as its placeholder, e.g. *noreply@example.org (site)*; a From address on a domain the
  site does not send for is refused — [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#sender)), BCC emails, **Record Answer History**
  (Yes by default; No stops recording, earlier records stay — see the Submissions view), **Setup Check** (Yes by
  default; see [Setup check](#setup-check)).
- Draft or closed with Shared Sessions off: a one-line notice says the admin login does not count on the public page,
  with the full instructions behind **How**. Its close button hides it for good for that admin in that browser
  (`localStorage`, per status); the Submissions page still shows the long notice.
- Toolbar: Save, Save & Close, Close | Duplicate, Export Tournament Definition | Schedule Solver, Schedule Report (a thin divider
  before each group; Delete test entries follows when there are any).
- **Status** — the help text under the field lists what each status does (same text as the list badge tooltip; language
  strings `COM_REGFORMS_STATUS_*_DESC`), and, while the setup check is on, that saving as Open asks first:

  | Status | Public site |
  |--------|-------------|
  | Draft | Families see “page not found”. Logged-in managers can try the form on the site; what they submit is kept as test entries, and emails are sent. |
  | Open | Families can register, edit and delete their entries, and have their emails sent again. |
  | Closed | Families can look at their entries but not change them. Logged-in managers can still add, change and delete entries on the site (real entries; emails are sent). |
  | Hidden | Gone from the site for everyone, managers too (“page not found”). For finished tournaments; the admin still shows everything. |

  Full rules: [SECURITY.md](SECURITY.md#tournament-status).
- **Testing a draft** — the public site must see you as a manager: turn on **Shared Sessions** (System → Global
  Configuration → System → Session; your administrator login then counts on the site) or log in on the site with a
  `core.manage` account. While neither is the case, a draft or closed tournament's editor and Submissions page show a warning
  saying so, and its public link on the Tournaments list carries it as a tooltip; the page itself is a 404 for you.
  What Shared Sessions changes besides: [SECURITY.md](SECURITY.md#tournament-status). Then open the
  registration URL: the forms work as when open (Submit, linked forms, fields filled from the
  parent, schedule widgets, emails including the BCC list). Everything submitted is a **test entry**.
- **Delete test entries (n)** toolbar button (`core.delete`; shown while test entries exist) — deletes
  every test entry of the tournament with everything under it, after a confirmation. Saving the
  tournament with a status other than Draft while test entries exist shows a warning, because their
  links (sent in the test emails) then reach a live tournament.
- Shows the form tree for this tournament. Each row: the form's **role** chip (below), its name, *Up to n* on a
  sub-form, "n questions · n emails", Edit, **Add ▾**, **Delete form** (trash); below the tree, **Add Division**. With
  no forms yet, the section says *Next: add a division* with the button in it.

#### Form roles and the Add menu

The tree speaks tournament roles (plan Phase 10, N51; `FormRoles`). A role is worked out from what is stored, never
stored itself, and the editors still offer every relationship: a shape that matches no role shows its plain type.

| Role chip | Shape | Offered as a preset in Add ▾ on |
|---|---|---|
| **Division** | `division` | *Add Division* below the tree |
| **Students** | a sub-form attached to a division | division rows |
| **Family form** | a linked form attached to a Students form | Students rows |
| **Self-scheduling** | a linked form with a schedule configuration | division rows |
| **Sub-form** / **Linked form** | any other sub-form / linked form | every row, under *Other* |

**Add ▾** lists the row's presets first, then *Other*: Sub-form and Linked form. A preset opens the normal new-form
page with its starting values and the line *New form from the … preset* (`formdefinition.add&preset=`):
Students = a sub-form named Student; Family form = a linked form named Family Form; Self-scheduling form = a linked form
named Self-Scheduling with the schedule configuration on, its Team Number Field set to the division's team field and
its Student Name / Student Events Field to the one Text / Checkboxes question of the division's Students forms (a
reference no question or several fit stays empty, and the setup check names it). **Max Entries** has no default and
is required for a sub-form (P9).

#### Setup check

Above the tree, the tournament lists what it still misses (`SetupCheck`), in tree order, each with a button to fix it:

| Warning | Button |
|---|---|
| A form has no questions | Edit form |
| A division has no team field (Submissions and Reminders then cannot list the teams that have not registered) | Edit form |
| A division has no enabled **On Submit** email (no confirmation) | Add email |
| A form with a schedule configuration misses its Team Number, Student Name or Student Events Field | Edit form |
| A Schedule question has no timeslots | Edit question |

- Warnings only: nothing is refused. With nothing to report the check is not shown.
- **Ignore** (per warning, per tournament) moves it to *n ignored warnings* at once; **Stop ignoring** brings it back
  (`tournaments.setupIgnore`, saved immediately, refused while the tournament is hidden). A warning is keyed by codes
  (`team-field:<form code>`, `timeslots:<form code>:<question code>`), so it stays ignored through export, import and
  duplicate, and shows again when the form or question code changes.
- **Setup Check: No** in the tournament's settings turns it off for that tournament.
- Saving with Status **Open** (from another status) while warnings are shown asks first, in the save dialog: *Opening
  with n setup warnings* lists them (*Save anyway* / *Cancel*). Ignored warnings, and a save that also turns the check
  off, do not ask.
- **Delete form** (`core.delete`) — see [Deleting forms and fields](#deleting-forms-and-fields).
- **Duplicate** toolbar button — copies the tournament (forms, fields, email templates; no submissions) as a new `draft` and opens it. Schedule field references and email recipients are remapped to the copied fields.
- **Export Tournament Definition** toolbar button (named *Export JSON* before 1.71.0, *Export Definition* before 1.76.0) — downloads the full tournament definition (tournament settings, all form definitions, fields, and email templates) as a `.json` file (format version 14, see [MAINTENANCE.md](MAINTENANCE.md); the tournament's sender and Record Answer History since 4, an email template's fixed addresses and BCC recipients since 7, the setup check setting and its ignored warnings since 12, the tournament's notes as `notes` since 13, each form's notes since 14; answer history itself is not exported). Preserves the full form tree hierarchy and all field configuration. Submissions are not included.

### Tournaments List (`view=tournaments`) — Import

Columns: Title (with the public address and its copy button), Status, Forms, **Entries** (the number links to the
tournament's Submissions page; *Submissions* before 1.79.0), **Created** (*Date* before 1.79.0), ID. On a phone, or a
tablet with the Joomla menu open, each tournament is a card (see [Lists of items](#lists-of-items)).

- **Import Tournament Definition** toolbar button (tournaments list; *Import JSON* before 1.76.0) — opens a dialog that says what it creates (a new draft tournament from a definition file; entries are not in that file, Import entries brings them) with the file box, to upload a previously exported `.json` file, creating a new tournament in `draft` status with all form definitions, fields, and email templates reconstructed, in one transaction. Auto-appends "(Import)" to the title and ensures a unique slug. Schedule field references and email recipients are remapped. Files exported before version 2 cannot remap schedule references — the import shows a warning and those references must be re-selected. Files before version 3 name recipients by field code; the import resolves them within each template's form and its ancestors, and keeps any that match nothing as flagged recipients, with a warning. A sender value this site cannot use (a From address outside the allowed sender domains, an invalid Reply-To) is left empty, with a warning; so is a template's fixed address that is not an address.

### Form Definition Editor (`view=formdefinition&layout=edit`)

Laid out as every editor is ([Editor layout](#editor-layout)), except that the schedule configuration, Questions and
Email Templates run full width below (they need the width).

- **Form**: **Form Type** (Division, Sub-form, Linked form; one help line for the chosen type), **Attached to** (the
  form it belongs to, listed with its role, e.g. *N51 Team (Division)*; never the form itself nor a form below it),
  **Max Entries** (sub-forms), **Name**, **Display Name**, **Description** (divisions and linked forms only: families
  never see a sub-form's), **Notes** (for administrators only; never shown on the site).
- **Advanced settings**: **Form Code** (used in email placeholders; empty = made from the Name), **Team field**
  (divisions), **Self-scheduling** (Yes = the form has a schedule configuration).
- **Fixed Form Type** (P11): once the form has questions or attached forms, its role chip and type are shown instead of
  the select, with what fixes it (*this one has 2 questions and 1 attached form*); the server refuses a type change too
  (`FormStructure`).
- **Moving a form** (P11): a new *Attached to* asks first in the save dialog, naming the attached forms that move with
  it. Refused (save dialog and server): attaching a form below itself, and moving a form while it or a form below it
  has entries (test entries count), since those entries were made under entries of the old form.
- **Self-scheduling No** (P13) on a form with a schedule configuration asks first in the save dialog (*The schedule
  configuration is removed: 1 block event with 2 timeslots, 1 pair, no cutoff rules.*); saving empties it. A save that
  does not post the switch keeps the configuration.
- **Name and Display Name** (1.48.0, N35): the Name is required and is what the admin shows everywhere (lists,
  pickers, the form tree, the Submissions page, the CSV export, messages). Families see the Display Name: the page
  heading, a sub-form's headings and Add / Remove buttons, the summary page and the messages on the form; when it is
  empty, the Name. The browser tab keeps the tournament title. Export, import and Duplicate carry it.
- **Who reads a text field** (1.48.0, N41; P10 since 1.72.0): the form editor shows no audience chips: a text only
  admins read is **Notes**, and the Description is offered only where families see it. The field editor's Help Text
  keeps its **Shown to families** chip (`RegformsHelper::audienceLabel()`) until that editor's redesign.
- **Team field** (divisions, 1.30.0; Settings): a Dropdown, Dropdown (Several Columns) or Multiple Choice question of
  this form, each of its choices one expected team (e.g. *Team Name*; for a Several Columns question the team is the
  value of its key column, and the Submissions page shows every column, see below). The Submissions page then lists every team, registered or not, and
  counts teams per linked form ([Submissions View](#submissions-view-viewsubmissions)). Checkboxes are not offered
  (an entry is one team). The server refuses any other question; the field editor refuses changing the team field to
  another type; deleting it lists *Team field* among the references that break and leaves the form without one.
  Duplicate and the definition export/import (format 6, `team_field_ref`) keep it. Mistakes in the choices (a team
  missing or listed twice) show as such on the Submissions page: the list is the admin's to keep right.
- **Schedule configuration** (Self-scheduling Yes): variant, field references (grouped by form, each form with its
  role; each question with its code and type), block schedule events with row-based timeslot entry and spreadsheet
  paste, paired teams, solver cutoffs. Each group has a line saying what it is for and what happens when it is empty
  (P14). The section is collapsed by default; its summary line says *Single timeslot · 3 of 3 field references set · 2
  block events* and follows the page. Turning Self-scheduling on opens it, and a field in it that fails browser validation
  opens it too. A timeslot row is *Start time* and *Teams* (labelled for screen readers, a hint under the list: numbers
  and ranges); the old **Day** input is gone (P15), a stored day stays as it was. Paste from spreadsheet reads two
  tab-separated columns, Time and Teams. On a phone the rows wrap instead of scrolling sideways (P16).
  - **Schedule event names** (N9): a block event's Full Name, and a SCHEDULE field's Full Event Name (field
    editor), are chosen from a dropdown of the choices of the **Student Events Field** selected in the schedule
    configuration (for a SCHEDULE field: its own form's). The schedule matches them to students' answers by
    text, exactly, so a name must be one of those choices. Choices have no ids: the name is stored as text.
    A stored name that is not a choice (the choice was renamed or removed, or the Student Events Field changed)
    stays selected, shown "⚠ name (not a choice)" with a **Not a choice** chip, and blocks Save until a choice
    is picked; the server refuses it too (`ScheduleEvents`), and refuses any name while no Student Events Field
    is set (a form whose schedule has no block events needs none). Removing or renaming a choice that a
    schedule uses lists those schedule fields and block events in the field editor's save dialog (below); they
    are not changed automatically.
  - **Block-event team lists** take ranges: `1-15, 22, 63-87` (items separated by commas; `a-b` with whole
    numbers is inclusive; anything else, e.g. `12-B`, is one team id; `012` and `12` are the same team).
    Checked as you type, and refused on save by the server too (and by the definition import), with the
    event, team and slots named: a team in two timeslots of one block event ("Team 12 is in Oral Argument
    at 9:00 and 9:30."), a range that runs backwards, a range of more than 1000 teams, a space instead of a
    comma. Two block events with the same full name are separate events. The list is stored as typed.
  - **Block events refuse clashing events on the registration form** (N8, 1.46.0): a student cannot tick two events
    whose block-event slots for the team overlap. The family sees both events, their times and the team, and *Contact
    your tournament director to discuss your options.* — the accommodation is moving that team's slot in one of the
    block events. Managers and the CSV import get the same refusal. Entries stored before (or before a slot moved) are
    not re-checked until their events change. Rules: [SECURITY.md](SECURITY.md#server-side-validation).
  - **Passing time** (a block event's, and a SCHEDULE field's in the field editor) is minutes, 0 or more: a
    negative value blocks Save, and the server (and the definition import) refuses it with the same message
    ("Block event 2 (R): the passing time cannot be negative (-10). Enter 0 or more minutes."). The Schedule
    Solver keeps it as a rule ([Schedule Solver](#schedule-solver-viewschedulesolver)); a negative value stored
    before 1.20.0 is listed there and blocks Apply.
  - **Registered counts** (U12): each timeslot shows a chip "n of m registered" — of the m teams it lists,
    how many have a student registered for the event (the Student Events Field includes the block event's
    full name, on an entry beneath the team's entry); hover names the teams with none. Above the rows, the
    event's total, and the teams registered for the event that are in no timeslot. Counts follow the field
    references selected on the page (`formdefinitions.teamRegistrations`, read on load and when they
    change) and the lists as typed. Test entries count only while the tournament is a draft. Without the
    Team Number or Student Events field the chips show the team count and the line says what to set.
- **Paired teams** (1.59.0, plan Phase 13a, N46/N47; same section, under the block events): a school's **main team**
  and its **alternate team**, entered as two team numbers (text: the teams may not have registered yet; `012` = `12`),
  the **paired events** — checkboxes of *this form's Schedule questions* (a multi-phase event has one question per
  phase), not the Student Events choices — and the **allowed combinations of times**, ticked on their own: *overlap,
  alternate after the main team*; *no overlap, alternate after the main team*; *overlap, alternate before the main
  team*. Two times *overlap* when they share at least a quarter of the event; equal start times count as "after".
  The first and third are the rule that was (overlap, either order) and are ticked by default. **Also prefer closer
  start times in the other self-schedule events** (on by default). A paired Schedule question cannot be changed to
  another type (untick it first); deleting one lists *Paired event* in the delete dialog and takes it out of the settings.
  Rows with nothing in them are not saved; a half-filled pair, a team paired with itself and no ticked combination
  (with pairs and paired events) block Save with the same message the server refuses it with (`PairConfig`). The
  Schedule Solver keeps the rule in every paired event (below); `schedule_config.pairing` is described in DATABASE.md.
  **Coaches may break the pair rule (with a warning)** (1.60.0, on by default): on the self-schedule page, once the
  paired team has a time, times that break the rule are marked and can still be picked (the coach confirms it on
  submit; FRONTEND.md "Paired events"); off, they are greyed out and the server refuses them. Either way the Schedule
  report and the Submissions page flag every stored break as **Pair rule**.
- **Schedule Solver settings** (same section, under the paired teams; only the Schedule Solver reads them): team-number
  cutoffs (highest team number + latest start time). Rows with nothing in them are not saved; a half-filled row blocks
  Save with the same message the server refuses it with (`SolverConfig`).
- **Teams from the rows** (1.62.0, plan Phase 13b step 4): when the Team Number Field is a multi-column question, the
  pair inputs and the cutoffs' *highest team number* suggest its key column (each labelled with its row); each pair
  input shows its row after it, or **Not a row** (amber) for a number the table lacks — kept, since teams are text. Each
  block-event timeslot gets a **Pick teams** button (`icon-list`): a dialog of the rows, the slot's teams ticked; OK
  replaces the list with the ticked keys in table order, Cancel leaves it. A row whose key holds a space or a comma is
  shown but cannot be ticked (a team list cannot hold it). Choosing another Team Number Field removes all of it.
  The self-schedule page's pairing note names a partner that has not registered yet by its row too.
- **Close** returns to the form's tournament editor (the Tournaments list only for a new form opened without a tournament).
- Code must be unique within the tournament.
- **Questions**: the list with drag-and-drop reorder; the order is saved with the form's Save ([Saving](#saving)); **Add Question**. Deleting a question that already has saved answers asks for a second confirmation stating how many answers will be permanently deleted. A new form says *Save the form to add its questions and emails.*
- Embedded email template list: one row per template (event, subject, Enabled / Disabled) with Edit, Duplicate and Delete (Duplicate and Delete use AJAX, not nested forms). Both lists use the shared row design ([Lists of items](#lists-of-items)).

### Schedule conflicts

Plan Phase 7, U10 (1.32.0). A **conflict** is a picked time that overlaps, for a student who is in both, one of the
team's block events or another schedule question's pick on the same entry. Passing time is not a conflict on the site
(it stays a warning there). Availability answers are not placements: only block events count for them.

- **Allow conflicts** — a SCHEDULE question's option in the field editor, off by default. Between two questions, a
  conflict is allowed when either allows it.
- **The site:** a conflict nothing allows is refused (the slot is greyed out, and the server refuses it:
  *"Oral Argument" at Sat 09:00 overlaps the block event Written Advocacy (WA) at Sat 09:00 for Ann. Choose another
  time.*). An allowed one stays clickable, amber (**Conflict — allowed**, the students named in the tooltip), with a
  line under the widget per selected conflict. On submit, the dialog lists them (**Submit with schedule
  conflicts?**, **Go back** / **Submit anyway**); the request carries them as confirmed, and the server refuses an
  allowed conflict nobody confirmed (*… This question allows it, but it was not confirmed: reload the page, check
  the times and submit again.*). Before 1.32.0 the server checked neither kind.
- **Stored picks are not checked again**, as for capacity: a conflict that exists already (stored before 1.32.0, or
  made by a later change such as a student's events) does not stop an edit; a new or changed pick is checked.
- **The CSV import** is the admin's: allowed conflicts go in without confirmation; others are refused with the site's
  message.
- **The Submissions page** flags an entry with conflicts, and its team row: amber **Conflict accepted** when every
  one is allowed, red **Schedule conflict** when one is not; the tooltip lists them.
- **The Schedule Solver** keeps every rule first, then places an event that allows conflicts in one only when it
  cannot be placed otherwise (below).

### Schedule Solver (`view=schedulesolver`)

Opened from the tournament editor's toolbar (**Schedule Solver**); without a tournament, it lists the
tournaments that have a schedule form, with their schedule forms and **Open** and **Schedule Report** per row (1.75.0,
P38: a tournament whose schedule forms are all availability marking is marked *Availability* and *Nothing to solve*,
since the solver proposes only for single-select forms). It proposes a timeslot for every team and SCHEDULE field of
one self-schedule form (single-select only; with several schedule forms, links above the grid switch between
them), from the entries as they are now. Opening it writes nothing.

- **Opened, it shows the stored picks** (1.75.0, Q4): the grid holds each team's stored time (*Will not participate*
  muted, a dash where nothing is stored), the line above says so, and **Solve** (the page's primary) proposes. The
  search runs only then (`solve=1` in the address; the button says *Solving…* meanwhile). Solved, the line reads
  *Solved in 0.8 seconds. Self-Scheduling: 536 events placed, 3 not placed. … Nothing is saved until you Apply.*
  (P37), with **Show stored picks** and **Apply proposal**. Pins are set on a proposal: the grid's times open the pin
  dialog only once solved; Pin, Remove pin and Clear pins come back solved. Apply comes back to the stored picks.

- **Teams** are the division entries, by the Team Number Field (`012` = `12`). Test entries count only while
  the tournament is a draft. Entries without a team number (counted in the warnings) and second entries with
  the same number (named) are left out. Places such entries already hold in a timeslot stay taken: the
  proposal does not use them, and the warnings say where. A timeslot with no capacity set holds one team, and a
  start time listed twice in a SCHEDULE field is one timeslot with the last row's capacity, both as on the site.
- **Forms that share timeslots are solved together** (1.67.0, plan Phase 13c step 2; [shared
  timeslots](#formfield-editor)): a form whose questions share timeslots with another division's self-schedule form
  is solved in one search with it (and with the forms those share with, and so on). A shared question's teams of every
  form share each timeslot's places; each form keeps its own teams, cutoffs, block events, pairs and pair settings.
  Each form still has its own tab (the links above the grid), showing its own teams; the line above the grid adds
  *Solved together with "C Schedule", which share timeslots with it: n events placed and m not placed in all*, and
  the proof sentence is the run's. A shared column carries a **Shared** chip (hover: *Shares its timeslots with C
  Schedule — Boomilever*). The pin dialog counts every form's teams in a shared time (*1 of 1 place taken (1 pinned),
  1 by C Schedule*). **Apply** on any tab writes every form of the run: the dialog lists each form's changes (*Nothing
  changes in …* for one it leaves alone), it clears every form's pins and records an Apply for each form it wrote to.
  A problem of any form of the run blocks Apply on every tab, named with its form (*"C Schedule": Set the Team Number
  …*). A form that cannot be solved at all (no team form above it) is left out of the run, with a warning; its
  entries' picks then count as places taken.
- **Rules every proposal keeps:** timeslot capacity; a student's events (self-schedule events, and the block
  events the student is registered for; block-event team lists take ranges) are at least the larger of their two
  passing times apart, so never at once; team-number cutoffs; paired teams follow the pair rule (main team and alternate team, the
  ticked combinations of times) in each paired event. Among the choices that keep the rules the search prefers paired
  teams' start times closer together (first; in the paired events always, in other events when *Also prefer closer
  start times* is ticked), then more spare time between a student's events. The site only warns families about passing time; the solver keeps it. **Allowed
  conflicts** (1.32.0, [above](#schedule-conflicts)): after the search, each cell it could not place whose event
  allows conflicts (or that clashes only with events that do) is placed in the time with room, within its cutoff and
  pairing, with the fewest conflicts; nothing already placed moves, so the rest of the proposal is the one without
  the setting. Such a clash (overlap, or closer than the passing time) shows on both cells as an amber **Conflict
  accepted** chip with the students, and the summary counts the cells (*1 placed in an allowed conflict*). Non-required SCHEDULE
  fields (marked *optional* in the column header) are placed too, but only in time the required ones leave:
  one more required event beats any number of optional ones. Apply writes both. Preferences order the choices:
  closer start times with the paired team (1.59.0; in other events only with *Also prefer closer start times*), then
  more spare time between a student's events (beyond the passing time, up to 30 minutes), then spreading teams over
  the slots.
- **Timeslot Use: Cluster** (1.68.0, [question editor](#question-editor-viewformfieldlayoutedit)): for such an event
  (with shared timeslots: the questions of the group together) the search prefers, after the paired team's closeness,
  the time that keeps the event's span shortest (first used start to last used end; at an equal span, the earlier).
  After the search each such event is tightened without placing anything fewer: its placed teams move to the
  shortest window of timeslots they all fit in with the rest of the proposal as it is, then the teams at either end
  move inwards, and a free timeslot that would leave the supervisor idle takes a team from a timeslot that keeps
  others. Picks of entries the solver does not schedule and pins are part of the span. Its column header carries a
  **Cluster** chip (hover: *This proposal uses 16 of 20 timeslots, from 10:00 to 14:00*). Measured on the 2026 data
  with every event set to Cluster: the same placements, 143 instead of 178 timeslots, the supervisors' spans 1522
  instead of 1903 minutes (the shortest possible, checked with CP-SAT), no avoidable idle time. A heuristic: in
  about 1 random instance in 100 a span comes out longer than Spread's.
- **Schedule questions with a show rule** (#6, 1.24.0): a team needs an event when one of its students has it
  and the team's answers show the question — read from the team entry and its self-schedule entry. The solver
  proposes nothing for a hidden question, and its places go to other teams. Where the question it depends on has
  **no answer yet** (a team without a self-schedule entry has answered nothing on that form), the solver plans for
  the worst case: the question will be shown. Such a cell carries an amber **Not answered yet** chip naming the
  question that decides (*The question that decides: “…”*; it was *Assumed shown* before 1.75.0), and the Apply
  dialog counts these timeslots. A changed answer that shows, hides or settles
  one changes the proposal, so a reviewed one is refused.
- **Block events that clash** for a student (overlapping, or closer than the passing time) are listed in yellow
  above the grid. The block schedule sets them, so the solver cannot change them; fix them in the block events.
- **The grid:** rows are teams (with their number of students), columns are SCHEDULE fields (abbreviation;
  hover for the name). A cell shows the proposed start; *was 9:00* (muted) and a corner mark when the team's stored
  pick differs (a notice, not a warning: N21); ✗ and the reason on red when the event could not be placed; a hatched
  dash when no student of the team is registered for it; **Not needed** and the rule (*Shown when "…" is "Yes"*) when
  the team's answers hide the question (this comes first: a hidden question has no answer, not even *Will not
  participate*); **Not answered yet** (amber cell) when the team has not answered the question that decides (see
  above). Each cell has one tint, its worst flag's: red for not placed or a pin that breaks a rule, amber for an
  accepted conflict or a question not answered yet. The **legend** above the grid lists every state, always: the cells
  (Proposed, the two tints, the notice, the two hatches, the pinned ring, *optional*), then the chips. Warnings list
  what the solver ignored (unregistered paired teams, pairing events with no schedule field, schedule fields whose
  event is not a choice).
- **How it searches:** it places as many events as possible, required events first; the preferences above
  only decide between equally good schedules. A greedy pass gives a first schedule, then a backtracking
  search (branch and bound) looks for better ones within a budget of search steps, then, if it stopped
  early, a repair pass moves teams to fit in what is left. Required events come first: one more required
  event beats any number of optional ones. The line above the grid says **No schedule places more required
  events, or more events in all with as many required ones** when the search proved it, or **Not proven to be the best: up to n more might fit** when it stopped
  first (n comes from a lower bound, so it is an upper limit, often 0 in practice: on eight 84-team tests the
  result was always the best possible, checked against an external solver). The budget is counted in steps,
  not seconds, so the same entries give the same proposal; a large tournament takes about 10 s. On a slow
  server a 20 s safety stop may end the search first: the best schedule found so far is shown (not proven).
  Only if no complete schedule exists by then does the page report that the solver ran out of time.
  Solving again with unchanged entries shows the same proposal at once (kept in the admin's session). Status **Partial** means "not
  everything placed".
- **When Apply is not offered** (listed in red above the grid): the Team Number or Student Events field is not
  set or was deleted, or is not on the team form / a sub-form of it (where the team and student entries are), a
  SCHEDULE field's event is not a choice of the Student Events Field, the schedule form
  is not linked directly to the team form, a passing time is negative (stored before 1.20.0 refused it), or the
  solve ran out of time. In each case Apply would mark events
  *Will not participate* or clear picks for teams whose registrations it cannot read; the server refuses it
  too.
- **Apply proposal** (needs edit permission; not in a hidden tournament) opens a dialog stating what will be
  written: timeslots (and how many replace a different pick), picks cleared (events that could not be
  placed: an old pick would clash with the new ones), events set to *Will not participate* (no student
  registered), picks removed because the team's answers now hide the question (recorded in the answer history
  as a *rule* change, as a public edit would), and new self-schedule entries. Unchanged values are not written; changed entries are marked
  *edited*. No emails are sent. Apply writes the proposal shown on the page; if anything changed since the
  page was opened (a team edited its picks, a new entry), or the page was opened in another session, nothing
  is written and the page asks to review the proposal again
  ([SECURITY.md](SECURITY.md#schedule-solver-apply)).
- **Pins** (plan Phase 7, U11, 1.34.0; edit permission, not in a hidden tournament). Click a time in the grid (or
  the ✗ / dash of a cell not placed) to open the pin dialog: every timeslot of the event with its places (*2 of 2
  places taken (1 pinned)*; *a team placed there moves* when the others there are not pinned) and, in amber, each
  rule pinning it there would break against the other pins, the team's block events, its cutoff and the places
  (*Breaks a rule: "Oral Argument" at Mon 09:00 overlaps the block event Written Advocacy at Mon 09:00 for Ann*).
  **Pin** keeps that time: the page solves again, and the search places everything else around the pins, so
  nothing it places breaks a rule with a pin (a paired team's event is held to the pinned time's quarter). A pin
  that breaks a rule is kept, not refused: the cell shows **Pinned** and a red **Breaks a rule** chip (the rule
  in its tooltip). **Pinned times (n)** above the grid (1.75.0, N22: a section that opens and closes, closed unless a
  pin breaks a rule, then open with a red *1 breaks a rule* chip in its heading) lists the pins (team, event, time, who
  and when, the rules broken; before Solve: *Checked when solved*), with **Remove pin** per row and **Clear pins**. Pins are stored per schedule form
  (`#__regforms_solver_pins`) until Apply, which writes them with the rest of the proposal and clears them, or
  Clear pins. A pin is left out (with a warning; it stays stored) when its team is not scheduled any more, no
  student has the event or the team's answers hide the question, or its time is no longer a timeslot.
- **Keep teams' own picks** (off by default): each team's stored pick is kept as if pinned (**Team's pick**), so
  the solver places only what is not picked yet. Own picks that break a rule are listed under Pinned times (not
  removable: they are the team's). The setting is part of the page's address and of Apply.
- **After Apply** the page shows *Last applied …, to n teams* and **Email the teams it changed**: the Reminders
  page for this form, listing the self-schedule entries that Apply wrote, with the form's own emails
  ([Reminders](#reminders-viewreminders)). No email is sent on its own.

### Schedule report (`view=schedulereport`)

Plan Phase 7, U7 (1.33.0). Read-only: what the teams of one self-schedule form have stored today, against the block
events, with what needs attention. Opened from the Tournament editor's toolbar (**Schedule Report**) or the Schedule
Solver's; a tournament with more than one schedule form gets a link per form. Allowed in a hidden tournament.

- **Rows:** the teams as the Schedule Solver sees them (division entries with a team number; test entries while the
  tournament is a draft), in team-number order, with the team field's answer under the number when the team field
  (Submissions page) is another question than the team number. A team without an entry on the form is
  **Not submitted**.
- **Columns:** the form's schedule questions in form order, then every block event (the times the team is listed in).
  A question that shares its timeslots with other forms' questions (1.67.0) carries a **Shared** chip naming them in
  its tooltip; the other forms' teams fill the same places (their picks are on those forms' tabs).
  A cell shows the pick, *Will not participate*, *Not shown* (the team's answers hide the question; the rule in the
  tooltip), or for an availability form the marked times as text (*Sat 09:00 Preferred, Sat 09:30 If needed*). Cells
  no student of the team needs are hatched.
- **Flags**, one chip per kind in the cell(s) involved, the details in the chip's tooltip and once each in the
  **Flags** table above the grid:
  - **Missing pick** — a required question the team needs (a student has the event, the question is shown) has no
    time, or *Will not participate* was stored before a student added the event. Only for submitted entries.
  - **Pair rule** (1.60.0, amber) — the stored picks of a pair in a paired question break the pair rule: *"Bridge": main
    team 3 at 11:40, alternate team 4 at 10:20 (no overlap, alternate before main, not allowed)*. On both teams' cells
    (whoever moved last), counted once in the summary. Each team is read from its latest self-schedule entry.
  - **Schedule conflict** — two of a student's times overlap and nothing allows it: a pick and a block event or
    another pick (allowed by neither question), or two block events (set by the block schedule; the solver lists
    those too).
  - **Conflict accepted** — an overlap a question allows ([Schedule conflicts](#schedule-conflicts)).
  - **Passing time** — two of a student's times (picks or block events) closer than the larger of their passing
    times: the solver's rule. The site only warns about it.
  Availability marks are not placements: they are checked for overlaps with block events only, and get no passing
  time.
- **Show** filters the rows and the Flags table by flag (or *Not submitted*); the summary counts the flags (body text
  size since 1.75.0). Opened without a tournament, the report goes to the Schedule Solver's list, which has a Schedule
  Report per tournament. The team column stays in view while the grid scrolls sideways, and the page title wraps
  instead of widening a phone-width page.
- **Export Schedule by Team** (*Export Teams (CSV)* before 1.76.0) — a row per team: team number, team field, *Submitted* / *Not submitted*, a column per
  question and block event (`… (block event)`), the flags. **Export Schedule by Student** — a row per student: team,
  student, their time in each event they have (*No time picked*, *Not submitted*, *Not scheduled* for a block event
  the team is not listed in; empty for events they do not have), their own flags.

### Saving

The four editors (tournament, form definition, field, email template) share one save behaviour
(`media/js/dirty-form.js`, loaded by `RegformsHelper::useDirtyForm()`):

- **Save and Save & Close are enabled only when something changed.** On a clean form they are dimmed,
  have the tooltip *No changes to save*, stay in the tab order, and do nothing. Close is always
  available.
  - The comparison is made on the serialized form (what Save would send), including the parts the
    editors build in JavaScript: options and capacity limits, grid/scale/schedule configuration,
    timeslots, block events, recipients, and the rich-text body. Reverting an edit makes the form clean
    again.
  - An empty row (a new option, timeslot or recipient with nothing chosen) is not a change.
  - **The order of the questions (form editor) and of the forms (tournament editor) is part of the form**
    (N25, 1.42.0): dragging a row makes the editor dirty — also when the row is released outside the list, which
    used to leave a reordered screen with nothing saved — and Save stores the order together with the other changes;
    Close discards it. Each row carries a hidden `jform[field_order][]` / `jform[form_order][]` input, and
    `ListOrder` plans the write in the table's `check()` (`sort_order` = position in the list). The forms are
    listed depth first (each under its parent), so only the order among a form's siblings has an effect.
  - If the list changed elsewhere since the page was opened (a question or form added or deleted in another
    window) and the order was changed here, the whole save is refused: *Nothing was saved: the list of questions
    changed since this page was opened …* (the save preview says so first). An order left untouched does not block
    the rest of the save.
  - Deleting a question or a form from its list is saved at once (as before) and is not an unsaved change.
- **Start state.**
  - A form redisplayed after a rejected save starts dirty: what is shown is not what is stored.
  - A new record starts clean and becomes saveable as soon as anything is entered.
- **Leaving with unsaved changes asks first:** links on the page (Add Question, Edit, Add ▾ …) and toolbar
  actions that leave the page (Duplicate, Delete test entries) in the message dialog (*Leave without saving?*,
  Stay / Leave); a reload or the browser's back button in the browser's own prompt (a page cannot replace it).
  **Close does not ask**: it is the explicit way to discard changes. Save, Close and Export Tournament
  Definition never trigger the leave prompt.
- **Impact check before saving** (field, form definition and tournament editors). Before a save is sent,
  the editor asks the server what it would change (`<controller>s.saveImpact`, `admin/src/Service/SaveImpact.php`).
  When something is affected, a dialog lists it:

  | Edit | Dialog shows |
  |---|---|
  | Field or form **code renamed** | Every email template whose placeholders are rewritten, with each before → after (and how often). Bare placeholders left alone because the code is shared along the path ("check these by hand"). (Fill from points at the question itself, so a rename does not affect it.) Rules: [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#renaming-codes) |
  | **Choices removed** that saved answers use | Per choice, how many answers use it. Those answers stay; an edit of such an entry must choose again |
  | **Choices removed or renamed** that a schedule uses as an event name | Per choice, the SCHEDULE fields and block events that use it. They are not changed; afterwards they show "not a choice" and cannot be saved until a choice is picked |
  | **Field type changed** with saved answers | The answer count; answers stay as entered, and an entry whose answer does not fit the new type cannot be saved again until it is corrected |
  | **Shared timeslots** (SCHEDULE): a question joins whose timeslots or length differ | Its timeslots and length are replaced by this question's |
  | **Shared timeslots**: a question taken out of the list | It keeps its copy of the timeslots; from now on each counts its own places |
  | **Timeslots removed** (SCHEDULE, also with no shared timeslots) that saved picks use | Per question of the group and time, how many picks. They stay; an edit of such an entry needs another time |
  | Tournament **URL slug** changed | The new address, and that every shared or emailed link (registration, edit, summary, linked forms) stops working |
  | Tournament **status** to Closed or Hidden | What the status means on the site, the registration count; for Hidden, that forms can no longer be deleted |

  *Save anyway* sends the save; *Cancel* keeps the edit unsaved. A **refusal** (a rename onto a code an
  existing placeholder would then resolve to) shows only *Close*: the save cannot be sent, and
  the server refuses it too. A save with no impact goes through without a dialog. The email template editor
  has no impact check; its placeholders are validated on save (above).

### Messages and dialogs

Every message, refusal and confirmation of the admin opens in one dialog (P48, 1.77.0; `media/js/admin-dialog.js`,
`RegForms.AdminDialog.alert()` / `.confirm()`, loaded by `RegformsHelper::useAdminDialog()`, which `useDirtyForm()`
calls): the `.regforms-admin-dialog` of the page dialogs, a title, the text or a list, and a closing line that says
what to do next. The browser's `alert()` and `confirm()` are not used (an integration test fails on one in the admin
scripts); only the browser's own leave-page prompt on reload remains.

- **Buttons.** An alert has *Close*; a confirmation *Cancel* and an OK that names the action (*Delete question*,
  *Leave*, *Save anyway*), red when it destroys or discards. A destructive OK never has the focus, so Enter does not
  delete.
- **One wording per event, each with the next step** (language file, *Messages and dialogs*):

  | Event | Message |
  |---|---|
  | Expired or missing form token (every JSON task, `RegformsHelper::requireJsonToken()`) | Joomla's *…invalid security token. Please refresh the page and try again.* Page tasks keep Joomla's own check |
  | A record that is gone (tournament, form, question, email template, entry) | *This … was not found: it may have been deleted in another window.* + where to see the current list |
  | A delete or duplicate the server refuses | Title *“Name” was not deleted* / *was not duplicated*, the server's reason (it says what to change) |
  | The server cannot be reached, or answers with something else | The same title, the reason, *Reload the page and try again.* |
  | An unexpected error (logged) | What failed, *Reload the page and try again. If it happens again, send reference … to the system administrator.* (`RegformsHelper::failure()`) |
  | Save refused by an editor's own checks | *This cannot be saved yet*, the list, *Fix these and save again.* |

- **Deleting tournaments** (Tournaments list): the confirmation names what goes with them (forms, questions, email
  templates, every entry with its history and email log) and points to Hidden for keeping a finished one; the result
  says the same.
- Each opened dialog fires `regforms:message` on `document`; the browser tests record and answer the dialogs through it.

Messages built by services and models (save checks and save dialogs, the tournament definition and CSV imports, the
solver's reasons and warnings, reminders) come from the language file too (P48b, 1.78.0), each saying what to do next
where there is something to do; names in them are in typographic quotes (“Team”). Services that run without Joomla
(the CSV import readers, the solver and its settings check, the Problems panel) use only Joomla's `Text` for this.
The messages of the services shared with the public form (`site/src/Service`: pairs, team lists, shared timeslots,
the pair rule's wording, sender checks, the multi-column table check) come from the site language file, which the
admin loads too (1.81.0; tech_docs/ARCHITECTURE.md, "Language files"). The editors that repeat a check in the browser
(team lists, pairs, the multi-column table) read the same keys, so the two say the same words.

### Hidden tournaments

A **hidden** tournament is locked: nothing in it can be changed or deleted until its status changes. The
server refuses every write ([SECURITY.md](SECURITY.md#tournament-status)); the editors show it up front:

| Screen | While hidden |
|---|---|
| Tournament editor | Notice. Title, slug, notes, sender and BCC read-only; **Status** stays editable, and Save is enabled once it changes (tooltip until then: *Hidden tournament: only the status can change*). Form tree: no Add, Delete or drag; the row link is **View** (eye icon). Toolbar keeps Duplicate and Export Tournament Definition; no Delete test entries |
| Form definition, field and email template editors | Notice. Everything disabled (the rich-text body read-only); toolbar Close only. Lists: no Add, Delete, Duplicate or drag; row links are **View** |
| Submissions (one tournament) | Notice. Entries open in the side panel and can be exported; no Delete, no Import |

The Tournaments list and the Submissions landing leave hidden tournaments out until **Show hidden tournaments** is
turned on (N29). To edit again: open the tournament, choose another status, Save. A save that changes the status *and*
something else is refused, naming the other change.

### Deleting forms and fields

- **Form** (tournament editor, trash on the form's row). The dialog shows what goes: the form and every
  form beneath it, their fields and email templates, and their entries with all answers (test entries
  counted separately). It then lists the **references from forms that stay** that will stop working.
  These are listed, not blocked or cleaned up:
  - other forms' schedule configuration field references (Team number / Student name / Student events
    field) pointing at a field that goes;
  - email template placeholders naming a form that goes: `[[code:field]]`, `[[#list:code]]`,
    `[[#table:code]]`, `[[#each:code]]`, `[[#linkedFormURL:code]]`.

  Recipients cannot break: a template's recipients are fields of its own form or its ancestors, never of a
  form beneath the one deleted. **Delete permanently** is enabled only when the form's title is typed
  exactly, and the server checks the typed title again (`formdefinitions.deleteFormPreview` /
  `formdefinitions.deleteForm`, POST + token for the delete). Refused while the tournament is
  **hidden** (`TournamentLock`; the locked editor shows no Delete). The form row and the rows beneath it disappear without a reload, so
  unsaved tournament edits stay.
- **Question** (form definition editor, trash on the question's row; one confirmation since 1.77.0, P48). The page
  first asks the server what the delete takes (`formfields.deleteField` with `preview=1`, which deletes nothing; a
  question other questions depend on is refused there, naming them), then one dialog states the answer count and
  lists the references that break; *Delete question* deletes it at once. The task still refuses an unconfirmed
  delete of a question with answers or references (`needsConfirmation`), for any other caller. The references:
  - schedule field references to the field;
  - questions of other forms that share their timeslots with it (they keep the timeslots and leave its list; the
    same for the form delete dialog);
  - `[[form:field]]` anywhere in the tournament;
  - the bare `[[field]]` in templates whose parent chain resolves the code to this field,
    i.e. no nearer form has a field with the same code;
  - email templates that send to the field (recipients are stored by field id; deleting it leaves a flagged
    recipient to fix in the template editor);
  - `[[field]]` inside `[[#each:form]]` blocks of the parent's templates.
- Code: `admin/src/Service/DefinitionReferences.php`.

### Question Editor (`view=formfield&layout=edit`)

Laid out as every editor is ([Editor layout](#editor-layout)): the main column holds **Question** and the type's own
editors (Options, Columns and Rows, Number, Grid, Scale, Image or Video, Schedule Event); **Advanced settings** holds
**Question Code**, **Prefill** and **Conditional** (each a part under a thin rule, always open).

- **Question**: **Question Type** (grouped, P27: *Short answer* — Text, Paragraph Text, Email, Phone, Number ·
  *Choose* — Radio (single select), Checkboxes, Dropdown, Dropdown (Several Columns) · *Tournament* — Schedule · *Date
  and time* — Date, Date & Time, Time, Duration · *Scales and grids* — Scale, Rank, Grid (Radio), Grid (Checkbox) ·
  *Page layout* — Section Header, Page Break, Image, Video; names from `COM_REGFORMS_TYPE_<TYPE>`, the same everywhere),
  **Label**, **Help Text** (*Shown under the question on the form*; no audience chip), **Required** (not shown for
  Section Header, Page Break, Image and Video, which are saved not required, P22; for a Display only Prefill a line
  says it does not apply).
- **Question Code** (was *Field Code*; URL-safe, made from the Label until edited, unique within the form): its help
  shows the placeholder, e.g. `[[student-name]]`.
- **Rating** is gone (P23): the editor does not offer it, the server refuses saving a question of a type it does not
  offer, and the definition import refuses a file with one (*a Rating question is now a Scale*).
- No raw JSON box (P25): `field_config` is a hidden input the editors write.
- SCHEDULE timeslot rows: **Start time** and **Capacity** (labelled; default 1, `0` = unlimited, single-select variant
  only). No **Day** input (P15): a stored day stays as it was; paste reads Time and Capacity.
- SCHEDULE **Allow conflicts** (1.32.0): see [Schedule conflicts](#schedule-conflicts).
- SCHEDULE **Timeslot Use** (1.68.0, plan Phase 13c step 3, N52): how the Schedule Solver fills this event's
  timeslots. *Spread: teams over all the timeslots* (default, as before) leaves free places all day, so teams can move
  and the supervisor has fewer teams at a time; *Cluster: as few timeslots as possible, without gaps* keeps the
  supervisor's day short. A preference only: the solver never places fewer events for it, and families can still pick
  any timeslot. Questions that share timeslots share it. [Solver](#schedule-solver-viewschedulesolver).
- SCHEDULE **Shared Timeslots** (1.66.0, plan Phase 13c; [data model](DATABASE.md#shared-timeslots-field_configsharedwith)):
  the same event on the self-schedule forms of other divisions (e.g. two divisions run by one supervisor), sharing one
  list of timeslots and one length, and each timeslot's places. A dropdown offers the schedule questions it may share
  with: one per division (this question's division and those already listed are taken), on self-schedule forms with
  Single Timeslot Selection, not already sharing with others. Each listed question is a row with a remove button
  (*Stop sharing timeslots with this question*); one that no longer qualifies stays listed with a red **Not available**
  chip and blocks Save with the save's words. A line above the timeslots names the questions a save also changes.
  Saving writes this question's timeslots, length and Timeslot Use to all of them; name, code, event name, passing time, Required,
  show rule and Allow conflicts stay each question's own. On a form without Single Timeslot Selection the section says
  so instead of offering questions. The Schedule Solver solves the forms of linked questions together (1.67.0,
  [below](#schedule-solver-viewschedulesolver)).
- Dynamic sections for options (choice fields) and field_config (grids, scales, media, number min/max, schedule event config; the Full Event Name is a dropdown — see "Schedule event names" above).
- **Paste Options from Spreadsheet** button — supports newline/comma/tab/semicolon/pipe-separated lists, configurable row and column separators with auto-detect, two-column paste (second column sets capacity limit), and Replace or Append import modes. **Replace** with options already listed asks first on the button itself (P24): the first click says how many go (*Replace 4 options*), the second replaces them; editing the pasted text or Append resets it.
- **Per-option capacity limits** for choice fields — each option can have a max selection count across all submissions.
- **Dropdown (Several Columns)** (1.57.0, plan Phase 13b; [data model](DATABASE.md#multi-column-question-field_configtable)):
  two sections, **Columns** and **Rows**, in place of the options list.
  - *Columns*: one line per column — label, code (follows the label until edited by hand), the **Key** radio (the
    column that identifies the row; values must be unique) and a remove button (asks first when the column holds
    data; removing the key column makes the first column the key). Drag to reorder; **Add Column**. A new question
    starts with one column, "Column 1", as the key.
  - *Rows*: a table with a cell per column; **Add Row**; drag a row by its handle; **Sort by** any column (numbers
    sort as numbers); **Paste from Spreadsheet** (columns in the order shown, separated by tabs; Replace or Append;
    a line with more cells than columns refuses the paste and says which line). Empty lines are ignored but keep their
    number in messages.
  - Problems (a repeated or blank key, a bad code, no key chosen…) show under the table in the server's words and
    block Save. The save dialog lists the rows that saved answers use and the new table lacks.
  - **Prefill** (1.65.0, was Fill from): from another multi-column question on an earlier form with the same column codes and the
    same key column (by code; order, ids and labels may differ). The editor blocks Save otherwise, with the server's
    message. The Required toggle works as for a Dropdown.
  - **Limit** (1.64.0): each row has an optional capacity limit (how many entries may choose it; empty is unlimited),
    as a Dropdown's options do. It stays with its row through sorting, dragging and a key change. On the form a full
    row shows *(Full)* and cannot be chosen, except by the entry that already holds it.
  - Changing a column's **code** rewrites the `[[question.column]]` placeholders that use it (1.61.0); the save dialog
    lists them first.
- **Conditional** (#6, was *Show Only When*): *Question* (the choice questions of this
  form, before or after it, and of the forms above it, grouped by form; not one whose own rule depends on this
  question, which would make a cycle), *Condition* (`is` / `is not` for one-choice questions;
  `includes` / `does not include` / `matches exactly` / `does not match exactly` for checkboxes) and *Choice* (from
  the question's choices; for the two *exactly* conditions a list where several can be chosen — the question shows
  when the ticked boxes are exactly those, in any order). *Always shown (no condition)*
  removes the rule; until a question is chosen, Condition and Choice say *Choose a question first* (P20). A stored rule whose question or choice is gone stays selected with a red **Not available** /
  **Not a choice** chip and blocks Save. The questions the schedule configuration points at (Team Number, Student
  Name, Student Events) cannot have a rule. A schedule question can (1.24.0): the Schedule Solver follows it.
  **A multi-column question as the Question** (1.63.0): a *Column* select appears beside it; the Condition is `is` /
  `is not` and the Choice list is that column's values (*Team — Role is "Alternate"*). A stored column that is no longer
  in the question is flagged **Not available**, a value no longer in the column **Not a choice**; both block Save, and so
  does no column. Saving the question's table without that column, or without any row holding that value, is refused
  with the rule named. The Conditional chip and the delete dialog name the column (*"Team — Role" is "Alternate"*).
- In the form's question list a question with a rule carries a **Conditional** chip (tooltip: "Shown when
  "Student Grade" is "5th grade""); a rule that no longer fits shows a red **Rule broken** chip with the reason.
- **Prefill** (#79, was *Fill From an Earlier Form*): *Question* — a question **of the same
  type** on an *earlier form*: a form above this one whose entry is always saved before this form opens, i.e. with a
  linked form on the way down (Student Information under Student under Team Registration takes Student and Team
  Registration; a sub-form such as Student has none). Grouped by form, as "Label (code)" (the type always matches); stored by field id,
  so renaming a code changes nothing. When no earlier form has a question of this type, the select says so (*No earlier
  form has a Text question*) and Question and Mode are off (P20). *Mode*: **Starting value** — a new entry starts with that answer, and so does an
  edit where the question has none (blank, added later, or an entry the Schedule Solver created); the family can
  change it, and it is stored as the entry's own answer. An answer a show rule hides above is not filled in, nor a
  choice the question lacks (the editor names those choices). **Display only** (1.27.0): the family sees the
  earlier form's current answer, read-only; nothing is stored, *Required* does not apply (the editor turns it off).
  **Write back** (1.27.0): the family sees the earlier answer and can change it; saving changes the answer on the
  earlier form (one copy). It uses the earlier question's choices, settings and option limits. Both show the
  earlier answer on the family's own summary, emails and CSV, and are
  hidden where a rule hides the earlier answer. Their question must have its own answer (not another Display only
  or Write back question); a Schedule question cannot write back. A stored question that is not available
  (deleted, not on an earlier form, another type) stays selected with a red **Not available** chip and blocks Save.
- **Write back warning** (decision 5): when the earlier question is an email address that receives emails, or the
  schedule's Team number field, the editor shows what families could do (redirect those emails; move their team),
  and so does the message after saving. The save goes through ([SECURITY.md](SECURITY.md#write-back)). The email
  template editor shows the same warning under such a recipient.
- In the form's question list such a question carries a **Prefill from \<form\>** chip (tooltip: the mode and the
  question); one that no longer fits shows a red **Prefill broken** chip with the reason. The server's messages say
  *Prefill* too (*Prefill of "…" (…): …*).
- **Guards** (all refused with the questions named; the save dialog shows the refusal before saving), for show
  rules and Fill from alike (`DependencyCheck`): saving a rule or Fill from that does not fit; a show rule that depends on a Display only question (it depends on
  the question shown instead); changing the type of a question another fills from;
  removing or renaming a choice a rule uses, or changing its question's type so the condition no longer fits;
  moving a question above the one its rule depends on (drag-and-drop says why and puts the order back); deleting a
  question another question depends on (confirmed or not); deleting a form when questions outside it depend on its
  questions (the delete dialog lists them and offers no Delete); saving a form with a new parent or relationship
  that breaks a question that depends on another ("The form was not saved. …", 1.26.0).

### Email Template Editor (`view=emailtemplate&layout=edit`)

The main column holds **Email**, **Recipients** and **Failures and bounces**; beside it, **Placeholders** (a reference
list, not settings, so not called Advanced settings — N51 mockup decision). Toolbar: Save, Save & Close, **Close**.
Every string comes from `com_regforms.ini`, the Save refusals too (the editor and `EmailtemplateTable` use the same keys).

- **Email**: **Trigger** (*On Submit* / *On Edit*; its help says when each is sent — P28, was a separate *Event Types*
  box), Subject, Body (its help: *use the code shown on the placeholder button, e.g. [[team-name]]* — P31), Enabled.
- Recipient question selector (*Question*, labelled for screen readers like *Send as* — P30) — shows only email
  questions from the current form and its parent chain (questions resolvable at send time); the choice is stored by
  question id. A recipient whose question no longer exists shows as **Question not found** and blocks Save until replaced
  or removed.
- **Placeholders** sidebar (P32, P33) — one section per form: **This form** (its *Answers*; *Lists*: `#list`, `#changes`;
  *Links*: `editURL`, `baseURL`, `#linkedFormURL:<code>` per linked form), **Attached to** / **Further up** (the parent
  chain: *Answers* with `[[form-code:field-code]]`, *Lists*: `#list`), **Sub-form** (*Repeat for each entry*: `#each`,
  `#table`; *Answers, inside #each*), and the notice's **Failures and bounces**. Linked forms get no section of their own:
  they are not filled in yet when the email is sent (P33; only their link). Every block placeholder and link has a line
  under it saying what it gives, `#each` and `editURL` with an example. Buttons are labelled without the form code — the
  section's legend names the form; `#linkedFormURL:<code>` keeps its code (several linked forms share one part). The
  button's tooltip starts with the exact placeholder (`[[team:coach-email]] — Coach Email, from Team Registration`), and
  that full placeholder is what is inserted and copied. Clicking a placeholder inserts it at the cursor (subject or body)
  without moving the focus; the copy button beside each one puts it on the clipboard instead (for pasting elsewhere; the
  button shows a check mark, or a cross if the browser refuses clipboard access).
- **Placeholder validation** on save — scans for `[[...]]` tokens that don't map to any real question; each one is
  listed (*Subject: [[x]] is not a placeholder this email can use.*) and must be fixed before saving.
- **Send as To or BCC** (1.37.0) — per recipient question (*Send as*), and two boxes for fixed addresses that receive
  every email of the template: **Fixed To** and **Fixed BCC** ([EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#recipients)). Separate
  addresses with commas; Save refuses an entry that is not an address.
- **Recipient validation** — cannot save without at least one To recipient (a question sent as To, or a fixed To address), or with a recipient whose question is not found. While there is no To recipient, a line under the recipients says so (*No one is in To yet…*; P29, also under the notice's recipients while Send a Notice is on), so the refusal comes as no surprise. Save's checks go through the editor's common refusal (`RegForms.DirtyForm.addCheck`), one message listing every problem (P29 → P48).
- Enable/disable toggle.
- **Failures and bounces** (1.39.0) — a section under the recipients: **Send a Notice** (off by default; the fields show
  while it is on), notice subject and body (a second editor, starting from a default text), notice recipients (questions
  as To or BCC, Fixed To, Fixed BCC). Its four placeholders (`failedAddress`, `failureReason`, `failedSubject`,
  `failedAt`) have their own panel in the sidebar and are refused in the email's own subject and body. While it is on,
  Save needs its subject, body and a To recipient. When notices go out: [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#failures-and-bounces).

### Submissions View (`view=submissions`)

- **Tournament-based landing page** — shows a list of tournaments; click to drill into submissions. Hidden tournaments
  only with **Show hidden tournaments** on (the same setting as the Tournaments list, N29).
- **Toolbar** (one tournament): Back · the tournament's **Schedule Solver** and **Schedule Report** (1.53.0, N32; the
  same buttons as the tournament editor) · **Import entries** (Create and Edit) and **Export entries** (their dialogs;
  on the page before 1.82.0).
- **Divisions** (1.30.0) — a tournament with more than one division shows one tab per division (with its number of
  entries); each tab has its own table, stats and filters. The tab is in the URL (`root_form_id`).
- **The redesign (1.82.0, plan Phase 10, P39–P43)**: a table of the division's entries and a **side panel** for any
  entry. It replaced the expandable rows with nested tables and the values dialog (1.54.0–1.81.0).
- **The division table** — a scroll area of its own (75vh, sticky header; P39), so the page does not grow with the
  entries. Columns: the **ID** (pinned while the table scrolls sideways), **Status** (with a team field), **one column per
  linked form**, every other answer of the division form, **Modified**. No Actions, Flags, Sub-forms or Created
  column, no stripes.
  - **The ID column** is the [team field](#form-definition-editor-viewformdefinitionlayoutedit) (a Dropdown (Several
    Columns) team field: its key column, with its other columns right after it), else the form's first question (its
    answer is then not repeated). It holds the **open** button (the admin's square icon button; none on a team without an entry), the ID (as wide
    as it needs, up to 14rem, then it wraps) and the entry's chips under it: Test, email failures and bounces, schedule
    conflicts, block clashes, pair rule, Edited; a chip's tooltip says why.
  - Headers wrap, at most 3 lines (the full text is the header's tooltip), within a width per column kind: answers
    7–14 rem, chips (Status, linked forms) 4.5–9 rem. An answer shows at most 2 lines; a longer one ends in "…", is
    underlined dotted and is a button (click, or Enter / Space): it opens the entry in the side panel at that answer,
    highlighted. Search still finds the whole answer.
  - **A linked form's column** — one wording everywhere (1.82.0): where an entry has at most one (a linked form of the
    division, or of such a linked form) **Submitted** (green) or **Not submitted** (amber); deeper down (a permission
    slip per student) **n of m submitted** (green when all are in). A dash when there is nothing to submit.
  - **Below 640 px of the table's width** the rows become cards (container query, as the Tournaments list, P4): the ID,
    the next answer (the team's name), the chips, Status, each linked form, Modified. Below 768 px of the window the
    page scrolls, not the box.
- **The side panel** (1.82.0) — the open button shows the entry in a panel over the right of the page (42rem; the whole
  width on a phone), **below Atum's header and toolbar** (CSS anchor positioning follows the sticky toolbar; a browser
  without it starts the panel at the top). No backdrop: nothing in the table moves, the table stays usable, and another
  row's open button shows that entry instead. The row is marked in place (tint, a blue bar, a filled open button).
  Close: × or Escape (focus goes back to the row's button). The entry shown is in the URL (`#entry=<id>`), so a reload
  or a copied link reopens it. It shows **any entry of any form** (task `submissions.getEntry`), the same way:
  - **Head**: the form (a division entry with a team field: *Form · Team field label*; a linked entry: *Linked to …*) and
    its role chip (Division, Students, Family form, Self-scheduling, Sub-form, Linked form), the **title**, then the
    **breadcrumb row**: each entry above this one (*23 › Fake Student 825*), each a link back to it. The row is always
    there, one line (long crumbs end in "…"), empty for a division entry, so the head keeps its height.
  - **Title**: a division entry: its team field's answer alone (a Dropdown (Several Columns) team field: the whole row as
    shown, *23 — St. Peter Lutheran*), else its first answer; a sub-form entry: its first answer; a linked entry: its
    form's name. Sentences name an entry with the field (*Team Number “23”*, *“Self-Scheduling” of Team Number “23”*).
  - **Actions** in words with icons: **Open summary page** (new tab), **Change history (n)** and **Emails (n)** when it
    has any (dialogs), **Delete entry** (`core.delete`; not in a hidden tournament).
  - Its **problems in words** (the chip and the sentence; a division entry: those of its row, with the entries below
    it), then *Created … · Modified …*.
  - **Answers**: every question of the entry in form order with the editor's labels; several choices one per line,
    schedule picks as times (*09:12 AM*, was `09:12:selected`), no answer a dash; a **changed** chip on an answer
    changed after the first submit.
  - **Linked forms**: Form · Status · Modified · icon actions (**Open** here, **Open summary page**, **Delete entry**; a
    form not submitted yet: **Form link**, the public page that makes it).
  - **Each sub-form** (*Student (15)*): its first question (the name, with the entry's chips) · each of its linked forms'
    status · Modified · icon actions (Open, Open summary page, Delete entry).
  - Both tables sort by their headers (the name ascending at first); the sort is not kept. In a narrow panel each row
    takes two lines.
- **Expected teams** (1.30.0; division with a team field) — the table lists every choice of the team field, in the
  field's order, each with a **Status**: **Registered** (one entry chose it), **Duplicate** (more than one did; red, each
  entry is listed), **Not registered** (a row with the team and nothing else), and at the end **Not on the list** (the
  entry's answer is not a choice, or empty). A test entry outside a draft is listed with status **Test entry** and does
  not register its team. Within a team, newest first. Without a team field the table lists the entries, newest first.
  A Dropdown (Several Columns) team field (1.58.0): a team row that has no entry yet shows its cells from the table; an
  entry whose row the table lost shows the cells it was answered with, flagged **Not on the list**. Every column sorts
  (numbers as numbers: Team Number 9, 10, 100), and the **Answer** filter lists each column ("Team — Main/Alternate",
  the ID's too) with the values it has. A Several Columns question that is not the team field is one column showing the
  row, and filters by the row as shown.
- **Stats** (1.30.0; compact tiles above the table, two per row on a phone) — **Teams registered** *n of m*, with
  buttons for the teams not registered, duplicates and entries not on the list (or **Entries** without a team field,
  with a pointer to the setting); per linked form, entries submitted *of* those that should have one (*940 of 1,050
  submitted*), for linked forms with several per team *All submitted: n of m teams*, and a button **Not submitted (n)**
  / **Not all submitted (n)**. A button shows the rows behind a number (it sets the filters). Test entries are counted
  only while the tournament is a draft (a note says so); the buttons then also hide test entries, so the rows match.
- **Filters** (1.30.0; 1.82.0 layout) — **Search** (text anywhere in the row), **Status**, **More filters** (with the
  number of those set), **Clear filters** and *Showing n of m*. Behind More filters: per linked form *Submitted* / *Not
  submitted* (*All submitted* / *Not all submitted* for counts; rows with nothing to submit match neither), **Answer** (a
  Dropdown, Radio or Checkboxes question, then one of its choices; for Checkboxes any of the ticked ones), **Problem**,
  **Emails**, **Edited**, **Test entries** (*Show*, *Hide*, *Only*; each only when it has something to filter), and,
  on a phone, **Sort by** (the cards have no headers). Client-side; kept in the URL hash with the sort.
- **Sorting** — click a column header to sort ascending, again for descending, a third time for the original order
  (team order with a team field, else newest first). Numbers sort naturally (`9` before `10` before `100`), empty values
  last, a linked form's column by the exact ratio submitted ÷ expected (rows with nothing to submit last either way),
  and Status problems first (Not registered, Duplicate, Not on the list, Test entry, Registered). Kept in the URL hash
  (`#sort=<column>.<asc|desc>`, columns counted from the ID: 0; a link saved before 1.82.0 sorts by another column).
- **Dates** (P40, 1.82.0): one format everywhere on the screen and in its dialogs, `10 Dec 2026, 06:44` in the
  admin's time zone (`COM_REGFORMS_DATE_TIME_FORMAT`), formatted on the server.
- **Test entries** — entries made while the tournament was a draft carry an amber **Test** chip (table and panel).
- **Change history** (#81, 1.22.0) — the panel's **Change history (n)** on an entry whose answers were changed after
  the first submit. It opens a list, newest first: When · Question · Before · After · By (how — *Public edit link*,
  *Schedule Solver Apply* — and the Joomla user if one was logged in). Read-only; recorded only while the tournament's
  **Record Answer History** is Yes.
- **Schedule conflicts** (1.32.0) — an entry whose schedule picks conflict carries **Conflict accepted** (amber, every
  one allowed) or **Schedule conflict** (red, one is not), and so does its team row
  ([Schedule conflicts](#schedule-conflicts)).
- **Emails** (1.31.0) — the panel's **Emails (n)** on an entry that has emails in the
  [email log](EMAIL_SYSTEM.md#email-log). It lists them, newest first: When · How (*Submitted*, *Edited*, *Resend
  (summary page)*, *Reminder*, *Failure notice* with the email it is about) · Subject · To (one line per address, *BCC*
  / *fixed address* / *tournament BCC*, a **Bounced** chip with the reason and what became of its notice; reports that
  name no address of the email) · Result (*Sent*, *Failed* with the message, its error-log reference and its notice,
  *No address*) · By (the Joomla user, for reminders).
- **Failures and bounces** (1.40.0; [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#what-the-admin-sees)) — per entry and address:
  red **Email failed**, **Bounced** or **Notification failed** while nobody was told, amber **… · notified** once the
  notice went out; a division row carries the chips of the entries below it, and the tooltip lists every address. A later
  email to the same address that gets through, or a corrected answer, clears it. The **Failures and bounces** tile
  counts the entries, lists the tournament's own addresses that bounced, says when bounces were last read (or why the
  last check failed), has a button per state and **Check now** (Edit permission; reads the bounce mailbox at once; not
  on a hidden tournament). The **Emails** filter: *Failed*, *Bounced*, *Not notified*, *Notified*.
- **Send reminders** (1.31.0; Edit permission; not in a hidden tournament) — on a linked form's tile while some are
  missing: opens [Reminders](#reminders-viewreminders) for that linked form.
- **Delete** (`core.delete`) — **Delete entry** in the panel (and a trash button on each entry its tables list). The
  confirmation names the entry (*Delete Team Number “23”?*, P41) and lists what goes (e.g. "1 × Team Registration, 3 ×
  Student, 1 × Self Schedule"): the entry and everything under it, with all answers. Works in every tournament status
  but hidden. After it the page reloads with the panel on the entry above the one deleted.
- **CSV export** — **Export entries** opens a dialog with a tree of the forms (each with its role chip: Division,
  Students, Family form, Self-scheduling…; P42) to select which forms to include. Columns are ordered hierarchically (division → linked → sub-form, recursive); parent data is repeated on every row for self-contained rows. Uses POST with CSRF token. When the exported rows include test entries, a first **Test entry** column marks them "Yes" (a row is a test row when any submission it is built from is a test entry); otherwise the column is left out.
  - **Include import metadata** (off by default) adds what the CSV import (1.29.0) matches on: a first row of
    codes, one per column — `field:<form code>:<field code>` for answers, and for each form's block
    `uuid:<form code>`, `parent_uuid:<form code>` (not on the main form), `created:<form code>` and
    `modified:<form code>` columns at its start (labels *UUID*, *Parent UUID*, *Created*, *Modified*; times as
    stored, UTC `Y-m-d H:i:s`); the Test entry column's code is `test`. The two header rows below it are the usual
    form titles and question labels. Each UUID is that entry's private edit link: see `SECURITY.md` "CSV export".
  - Rows: one per leaf entry. Linked entries (1:1 with their parent, also a linked form's own linked forms) share
    their parent's row; the entries of every sub-form, including a sub-form under a linked form, get rows of
    their own carrying their ancestors' answers. A form exported without its parent form starts its own rows.
- **CSV import** (1.29.0; Create and Edit; not in a hidden tournament) — **Import entries** (*Import CSV* before 1.76.0,
  P44; the export is **Export entries**) opens a dialog: the file (one made with Export entries, with *Include import
  metadata* when possible; 4 MB at most, UTF-8) and **Insert as new copies**, each with a line saying what it is or
  does (P45). Then two screens, both with **Cancel import** in the toolbar:
  1. **Columns** — each column of the file, its code, where it goes (a dropdown per column, grouped by form: UUID,
     Parent UUID, Created, Modified and every question; *Not imported*) and how it was matched: **By code** (form
     code + question code from the codes row), **By label: check** (form title + question label, unique match only;
     files without the codes row), **Chosen** (changed by the admin). Display only and Write back questions are
     never targets: their answer is the earlier question's, imported from that question's column. Problems that stop
     the import whatever the rows hold are listed on top (two columns to one target, a form without a UUID column, a
     form whose parent cannot be found). *Questions not in the file* lists what stays as it is.
  2. **Preview** — the whole import run and rolled back: new / changed / unchanged entries per form, the stored
     answers a show rule removes, **Problems** (*Refused*: the entry cannot be imported and nothing is; *Check*:
     a Required question left empty, an answer that fails its question's check, a Created/Modified that is not a
     time — imported as it is only with **Import anyway**), answers to hidden questions that are dropped, and every
     changed answer (was / now). **Import** runs the same pass and commits; it is refused if anything differs from
     the preview (e.g. a family edited an entry meanwhile).
  - Entries: an entry repeats on every row below it (a team on each student's row); it is read once per form + UUID,
    and rows that disagree about it stop the import. A UUID already in this tournament updates that entry (only the
    columns in the file; an empty cell in an imported column clears the answer); others are added (parents first,
    under the parent of the Parent UUID column or the parent form's UUID on the row). **Insert as new copies** gives
    every entry a new UUID (needed for a file from another tournament: UUIDs are unique site-wide). Entries are
    never deleted or moved. New entries keep the file's Created/Modified; updated ones get Modified = now and status
    *edited*. In a Draft tournament new entries are test entries. History source *import*; **no emails are sent**.
  - Security and the full list of checks: `SECURITY.md` "CSV import".
- Summary sub-form tables use `table-layout: fixed` with `overflow-wrap: anywhere` to constrain to parent width and wrap long strings.

#### Edited

An **Edited** chip (grey, a label: not a problem; 1.56.0, N40) under the entry's ID marks an entry its family changed
through the public form after submitting it: a history row of source *edit* made without a logged-in user. On a team
row it covers the entry and every entry below it; the tooltip gives the last edit. Managers' changes (also through the
public form), solver Apply, CSV import, show-rule clean-up and Write back don't count; they show in History. The
**Edited** filter (Edited by the family / Not edited) is in the URL like the others. With **Record answer history** off
there is nothing to tell who changed an answer, so no entry is marked.

#### Problems

What needs a look on a tournament's Submissions page (1.55.0, N36; `SubmissionProblems`), per division row, from the data
its chips already carry:

| Problem | Chip | Comes from |
|---|---|---|
| Duplicate | red | more than one entry chose the team (team field) |
| Not on the list | amber | the answer to the team field is not one of its choices |
| Schedule conflict | red | a conflict of the entry or one below it that no question allows |
| Conflict accepted | amber (a warning) | conflicts every one of which a question allows |
| Pair rule | amber (a warning) | (1.60.0) the team's self-schedule pick and its paired team's break the pair rule (the reason as on the Schedule report, then *Move one of the two teams so both times follow the rule.*); on both teams' rows |
| Block clash | red | a student's events whose block-event times overlap for the team (N8 refuses new ones; entries stored before, or whose team's block slots moved since, keep theirs). On the team row the reason names the student (its first answer); the student's own row has the chip too |
| Email failed / Bounced (… · notified) | red, amber once notified | the entry's or a lower entry's failed and bounced emails |

Not registered teams and test entries are not problems. Where they show:
- **Problems panel** above the table (collapsed, absent when there are none): the team (or the entry's first answer),
  the chip, the reason in full, and a **Show** button that scrolls to the row and outlines it (clearing the filters
  first when they hide it).
- **Problem filter** behind More filters: *Any problem* or one kind (with counts); in the URL like the other filters
  (`problem=any|duplicate|not-on-list|conflict|conflict-accepted|pair-rule|block-clash|email`).
- **Problems card** in the stats: the number of entries, the count per kind, and **Show only these**.
- **The side panel**: an entry's own problems in words (a division entry: those of its row).

### Reminders (`view=reminders`)

Plan Phase 7, U8 (1.31.0). Opened from **Send reminders** on a linked form's stats card on the Submissions page. Edit
permission; not in a hidden tournament (the page and every request check both).

- **Who:** every entry of the linked form's parent form that has no entry of the linked form (e.g. each student without
  a permission slip), grouped by division entry: by team in the team field's order when the division has a [team
  field](#form-definition-editor-viewformdefinitionlayoutedit) (the team, then the entry's first answers), else by
  registration. A row is named by the entry's first two answered questions (Text, Number, Dropdown, Multiple Choice).
  Test entries are left out outside a draft (a note gives their number), as in the stats. Nobody to remind (1.76.0,
  P46): the page says why: *There is no entry of “…” yet* (no entry of the parent form) or *Every entry of “…” has
  submitted “…”: there is no one to remind*, and that an entry shows up here while it has not submitted.
- **Or: the teams the Schedule Solver's last Apply changed** (U11, 1.34.0; for a self-schedule form the solver has
  applied to). A line at the top switches between the two lists; the solver page links here after an Apply. The rows
  are the self-schedule entries that Apply wrote (still entries, test entries only in a draft), grouped by team. The
  emails offered are the **self-schedule form's own** enabled emails (e.g. one with `[[editURL]]`, which opens the
  entry with the times the solver wrote); *On edit* ones start ticked, as Apply marks the entries edited. The team
  form's invitations are not offered here. None enabled: a red message names the form; nothing can be sent.
- **What is sent:** the **invitations** — the parent form's enabled emails whose body has
  `[[#linkedFormURL:<linked form code>]]`, the link the family needs. *On submit* ones start ticked, *On edit* ones
  unticked; other emails of the form are not offered. Each email goes to its own recipients with today's answers,
  exactly as when the parent entry was submitted. None found: a red message names the form to add the link to; nothing
  can be sent (no fallback to another email). **Start the subject with "Reminder: "** — off by default.
- **Rows:** a box per row and per group (ticks the group; partly ticked shows as such), **Tick all**, **Untick all**;
  Recipients and Subject follow the ticked emails. A row whose ticked emails have no valid address shows **No address**
  and cannot be ticked. **Last reminded** is the last reminder sent to the entry; rows reminded in the last 24 hours
  start unticked. A row whose last email failed carries **Last email failed**.
- **Preview** shows the first ticked row's email (To, Subject, the body in a sandboxed frame), one ticked email at a
  time.
- **Send** asks first (how many emails to how many entries, the subjects), then sends in batches of 10 with a progress
  bar and **Stop**. Each row gets its result: *Sent*, *Failed* (with the message), *No address*, *Submitted meanwhile*
  (the entry has submitted since the page was opened: skipped), *Not sent: hourly limit*. A summary counts them. Sent
  rows are unticked; failures do not stop the run. Every email is logged with the entry (*Reminder*, the admin).
- **Hourly limit:** Options → Email → **Max Emails per Hour** (0 = no limit, the default). It counts every email this
  component sent in the last hour (submits, edits, resends, reminders), so a host limit holds. When it is reached the
  run stops, says when the next email can go, and the rest stay ticked. Emails to families after a submit or edit are
  never held back by it.
