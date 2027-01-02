# Changelog

All notable changes to com_regforms will be documented in this file.

## [1.82.0] - Unreleased

The Submissions page, redesigned (plan Phase 10, P39–P43): the division's entries in a table of their own, and a side
panel for any entry. tech_docs/ADMIN.md, "Submissions View".

### Changed
- **The division table** scrolls in its own box (sticky header) instead of growing the page (P39). Its first column,
  pinned while the table scrolls sideways, is the **ID**: the team field (a Dropdown (Several Columns) team field: its
  key column, its other columns right after it), else the first question. It holds the open button (the admin's icon button, was 11 px),
  the ID and the entry's chips (Test, emails, conflicts, block clashes, pair rule, Edited). Then Status, one column per
  linked form, every other answer, Modified. The Flags, Sub-forms, Created and Actions columns and the row stripes
  are gone.
- **The side panel** replaces the expandable rows, the nested tables and the values dialog. It opens over the right of
  the page below the header and toolbar (the table does not move) and shows any entry of any form: the form and its
  role, the entry's name, a breadcrumb row under it (always one line, so the head does not jump), its actions (Open
  summary page, Change history, Emails, Delete entry), its problems in words, every question with its answer in full (a dash for none; schedule picks as
  times, several choices one per line), its linked forms and each sub-form's entries (name, completion, Modified, icon
  actions; both tables sort by their headers). A listed entry opens in the panel; the breadcrumbs go back. The entry
  shown is in the URL (`#entry=`). Escape or × closes it.
- **Names in the panel**: a division entry is titled by its team field's answer alone (a Several Columns one: the
  whole row), else its first answer; a sub-form entry by its first answer; a linked entry by its form, *Linked to …*
  above it.
- **Delete names the entry** (P41): *Delete Team Number “23”?*, then what goes with it.
- **One completion wording**: *Submitted* / *Not submitted* for one expected, *n of m submitted* for several (was
  *Missing*, *Not submitted*, *0/15*); filters *All submitted* / *Not all submitted* (was *Some missing*); tile buttons
  *Not submitted (n)* / *Not all submitted (n)* (was *Missing (n)*, *Teams missing some (n)*); the tile note *All
  submitted: n of m teams* (was *Teams with all submitted: n of m*).
- **One date format** (P40): `10 Dec 2026, 06:44`, in the admin's time zone, in the table, the panel and the History
  and Emails dialogs (was three formats, the dialogs in the browser's time zone).
- **Filters**: Search, Status, **More filters** (with the number of those set) and Clear filters; the others (linked
  forms, Answer, Problem, Emails, Edited, Test entries) behind More filters. The Answer filter also filters by the ID
  column's question. On a phone the panel also has Sort by.
- **Toolbar**: Import entries and Export entries moved from the page into the toolbar, after Schedule Solver and
  Schedule Report.
- **Tiles** are compact, two per row on a phone.
- **Export entries** names the forms' roles (Division, Students, Family form, Self-scheduling) instead of `sub_form` /
  `linked` (P42).
- **Below 640 px of the table's width** the rows become cards.
- Every word of the screen and its script comes from the language file.
- **The sort in the URL** counts columns from the ID column (0): a link saved before sorts by another column.

### Removed
- The JSON tasks `submissions.getChildren` and `submissions.getFieldValues`; `submissions.getEntry` returns what the
  panel shows (the sub-form groups and linked forms under the same keys, the answers as `answers`).

## [1.81.0] - Unreleased

The public form's words and the messages of the services it shares with the admin come from the site language file
(plan Phase 10, site language); the admin's page title fits the header at every width.

### Changed
- **The site language file holds the public side** (tech_docs/ARCHITECTURE.md, "Language files"):
  - the form page, the summary page, their dialogs and the schedule widget (slot states, notes, tooltips, the pair
    rule's wording);
  - the server's refusals on the public form (answers, timeslots, capacity, pairs, block-event clashes, limits);
  - the messages of the services the admin shares: team lists, pairs and their settings, shared timeslots, conflict
    lines, the multi-column table check, sender checks, email states and their chips, the bounce check and the mailbox
    client, Conditional summaries, Prefill mode names, and the default Failures and bounces notice.
  The admin loads the site file too (a new admin dispatcher). Scripts read keys through `RegForms.t` (`media/js/text.js`),
  and each page registers the keys of the scripts it loads (`ScriptText`).
- **Names in these messages are in typographic quotes** (“Team”), as in the admin's.
- **Refusals a normal page never gets say what to do:** a request the server cannot read answers *This request could not
  be read. Reload the page and try again.* (was *Malformed form data.*, *Missing submission UUID.* and the like); a
  missing entry, form or schedule question says *… was not found. Reload the page and try again.*; a link to a missing
  registration, form or entry says *… was not found: check the link.*
- **Wording with a next step:**
  - a timeslot that is not one of the question's: *“Oral Argument”: 10:00 is not one of its timeslots. Reload the page
    and pick the time again.* (was *invalid timeslot 10:00*);
  - a full timeslot ends with *Choose another time.*;
  - an answer sent twice or unreadable, and a grid row that is unknown or answered twice, end with *Reload the page and
    try again.*;
  - *Paired events: question 9 is not a schedule question of this form.* ends with *Untick it and save again.*;
  - pair settings that cannot be read: *The pair settings could not be read. Reload the page and try again.*;
  - a failed bounce check: *The bounce check failed (ref …). The site's error log has the details.*
- The public page's loading line reads *Loading…* (the admin's wording).
- **The admin's page title in the header** wraps between words, keeps clear of the phone toolbar's gear and of the
  header buttons, and no longer widens a phone page or breaks mid-word beside the open menu; below 1400 px the header
  buttons show their icons only (their words stay their accessible names). tech_docs/ADMIN.md, "Lists of items".

### Fixed
- On a 320 px phone the Tournaments list's public address wraps inside its card instead of widening the page.

## [1.80.0] - Unreleased

The admin's remaining hard-coded words move to the language file (plan Phase 10, leftovers after P48b and P4). The
English stays the same except where noted.

### Changed
- **From the language file now:**
  - the hidden-tournament Save tooltip and the *Show hidden tournaments (n)* switch;
  - the title of an imported definition without a title, and a new form's default title;
  - the names of the schedule's question references (*Team number field* …);
  - the field names in the hidden-tournament refusal, and the Conditional summary *Shown only for some answers*;
  - the Schedule Report's cell words and its CSV headers;
  - the Problems kinds (the panel's counts and the Problem filter);
  - the event-name dropdowns (*— Select event —*, *⚠ … (not a choice)*, the *Not a choice* chip);
  - the multi-column row count and code placeholder, the *Showing n of m* line of the Schedule Report, *BCC* on the
    Reminders page, and the example text in the option-paste and grid boxes.
- **Next steps added:**
  - The Schedule Solver's repeated-timeslot warning ends with *Remove the repeated time from the question.*
  - The solver's warning for a paired event that has no Schedule question now reads *The paired event “…” is not on the
    schedule: untick it in the pair settings, or add its Schedule question.* (was *Paired event '…' not present on
    the schedule.*).

### Removed
- `RegformsHelper::getEntityTypes()`, which nothing called.

## [1.79.0] - Unreleased

The Tournaments list on a phone (plan Phase 10, P4). `tech_docs/ADMIN.md` "Lists of items".

### Changed
- **Each tournament is a card when the list is narrow**: on a phone, or on a tablet or small laptop with the Joomla
  menu open (the list's own width decides: below 768 px). The card has the checkbox on the left, the title, public
  address and status on top, and Forms, Entries, Created and ID below, each with its name. Before, the table was
  about 760 px wide and the page scrolled sideways (784 px at 390, 1,061 px at 1024 with the menu open).
- The select-all box is labelled *Check All Items* in the card layout; checkboxes and the Entries link are 24 px there.
- Column names: **Entries** (was *Submissions*; the number still opens the tournament's Submissions page) and
  **Created** (was *Date*). The copy button says *Copy the public address*, as in the tournament editor. The column
  names come from the language file.

## [1.78.0] - Unreleased

The second half of P48 (plan Phase 10): the messages built by services and models come from the language file, each
saying what to do next. `tech_docs/ADMIN.md` "Messages and dialogs".

### Changed
- **Messages in the language file.** The messages that were written in the code now come from the admin language
  file (292 new keys, counting singular forms and the words they use):
  - the save refusals of tournaments, forms, questions and entries;
  - the save dialog's lines;
  - the show rule and Prefill checks;
  - code renames;
  - the tournament definition import;
  - the CSV import (file, mapping, rows);
  - the Schedule Solver's reasons, warnings and pin problems;
  - the Schedule Report's warnings;
  - reminders;
  - the Problems panel;
  - the hidden-tournament notices.

  The form editor's checks of block events and solver cutoffs, and the question editor's event check, read the same
  keys as the server.
- **Each says what to do next** where it did not. Examples:
  - *2 entries chose 12; each team needs one.* now adds *Delete the extra entries or change their team.*
  - *“Second” must be on the same form or a form above it* now adds *; choose a question there.*
  - *The file is empty.* is now *The file is empty: choose the CSV file again.*
  - *Invalid file format. Expected a com_regforms tournament export.* is now *This file is not a tournament
    definition: choose a file made with Export Tournament Definition.*
- **Names are in typographic quotes** in these messages (*The show rule of “Team only” (Team): …*), as in the dialogs.
- Wording that still said *field* for a question now says *question* (*Another question in this form already uses
  the code …*, *Schedule question “…”*, *Choose it in the question editor*). The entry dialog's title *Field Values*
  is now *Answers*.
- Not yet in the language file: the messages of the services shared with the public form (pairs, team lists, shared
  timeslots, the pair rule's wording, sender checks) and the multi-column table check.

## [1.77.0] - Unreleased

The cross-screen item of the plan Phase 10 clarity audit: one dialog and one wording per event (P48). Messages built by
services (save checks, imports, the solver's reasons) follow in P48b. `tech_docs/ADMIN.md` "Messages and dialogs".

### Changed
- **One dialog for every admin message** (`media/js/admin-dialog.js`): the browser's `alert()` and `confirm()` boxes
  are gone from the admin. Save refusals of the editors, *Leave without saving?* (Stay / Leave), the save-impact
  dialog, deleting a question or an email template, removing a filled column of a multi-column question, a failed
  setup-check change, a failed load of attached entries and an export with no form ticked all open in the same
  dialog as the page dialogs, with a title, the details and what to do next. A red OK never has the focus, so Enter
  does not delete or discard.
- **Deleting a question asks once.** The dialog states how many saved answers go with it and which references stop
  working (before, a bare *Are you sure?* came first, then a second box with the count). `formfields.deleteField`
  takes `preview=1` (deletes nothing) for it.
- **One wording per event, each with the next step.**
  - An expired or missing form token on any JSON task: Joomla's *…Please refresh the page and try again.* in the
    dialog, instead of a bare *Invalid Token* page or a redirect the page could not read (16 tasks). Page tasks keep
    Joomla's own check.
  - A tournament, form, question, email template or entry that is gone: *This … was not found: it may have been
    deleted in another window*, and where to see the current list (was *Tournament not found.*, *Invalid field ID.*,
    *Not found: field 12.* …).
  - A delete or duplicate that fails: *“Name” was not deleted* with the reason (was *Delete failed* or *Delete error*
    for the same event); when the server cannot be reached, *Reload the page and try again.*
  - Unexpected errors: what failed, *Reload the page and try again. If it happens again, send reference … to the system
    administrator.* (the schedule report, solver, import, reminders, bounce check and team lookups).
- **Deleting tournaments** names what goes with them (forms, questions, email templates, every entry with its history
  and email log) and suggests Hidden for keeping a finished one; afterwards *Tournament deleted, with its forms,
  questions, email templates and entries.* (Joomla's generic *Are you sure you want to delete?* before).
- The controllers' messages (deleted, duplicated, refused, not found) come from the language file.

## [1.76.0] - Unreleased

The exports, imports, reminders and Options items of the plan Phase 10 clarity audit (N18b/P44, P45, P46, P47).
`tech_docs/ADMIN.md` "Tournaments", "CSV import", "Reminders", "Schedule report"; `tech_docs/EMAIL_SYSTEM.md` "Setting up
bounces".

### Changed
- **Names say what is exported or imported** (N18b, P44): **Export Tournament Definition** (was *Export Definition*)
  and **Import Tournament Definition** (was *Import JSON*); on the Submissions page **Export entries** and **Import
  entries** (were *Export CSV*, *Import CSV*); on the Schedule Report **Export Schedule by Team** and **Export Schedule
  by Student** (were *Export Teams (CSV)*, *Export Students (CSV)*).
- **Import Tournament Definition opens a dialog** that says what it creates (a new draft tournament with the settings,
  forms, questions and email templates; entries are not in that file, Import entries brings them) before the file is
  chosen. Its refusals say what to do (*Choose a definition file (.json) to import.*, *The file is not a tournament
  definition (…). Choose a file made with Export Tournament Definition.*).
- **The Import entries dialog** (P45) names the file it takes (one made with Export entries, with *Include import
  metadata* when possible) in the new names.
- **Reminders, nobody to remind** (P46): the page says why (*There is no entry of “…” yet* or *Every entry of “…” has
  submitted “…”: there is no one to remind*) and when an entry shows up there. Before, both read *Every entry … has
  submitted*.
- **Options → Bounce Mailbox** (P47): the setup in five steps at the top instead of a pointer to a file in the
  repository; with *Read Bounces* on, **Cron Job** shows this site's full cron command (the key left out) with a Copy
  button.
- Answers dropped on import are said to be hidden by a **Conditional** (was *show rule*), as in the editors.
- Every string of the import screens (dialog, columns, preview, messages), the export dialog, the reminders page and
  its script, the definition import and the Options' saved-secret hints comes from the language file.

## [1.75.0] - Unreleased

The Schedule Solver and Schedule Report items of the plan Phase 10 clarity audit (N21, N22, P37, P38; Q4).
`tech_docs/ADMIN.md` "Schedule Solver", "Schedule report", "Colours and actions".

### Changed
- **The Schedule Solver opens on the stored picks** (Q4): the grid shows each team's stored time and the line above
  says nothing is proposed yet; **Solve** runs the search (`solve=1`). Solved, the line starts *Solved in 0.8
  seconds.* and ends *Nothing is saved until you Apply.* (P37), with **Show stored picks** next to Apply. Pins are set
  on a proposal (the times open the pin dialog once solved); Pin, Remove pin and Clear pins come back solved, Apply
  comes back to the stored picks. Bookmarks of the solver page now open on the stored picks.
- **One severity per cell** (N21): red for could not be placed or a pin that breaks a rule, amber for an accepted
  conflict or a question not answered yet; *differs from the stored pick* is a notice, no longer an amber cell with a
  ring: a muted *was 9:00* and a neutral corner mark. *Assumed shown* is now **Not answered yet** (*The question that
  decides: “…”*). The legend lists every state, always, in two groups (cells, chips), *Not needed* apart from *No
  student registered*.
- **Pinned times** (N22) opens and closes: *Pinned times (n)*, closed unless a pin breaks a rule (then open, with a
  *1 breaks a rule* chip).
- **The solver's tournament list** (P38) shows each tournament's schedule forms, marks availability-marking forms,
  says *Nothing to solve* where every schedule form is one, and has **Open** (was *Solve*) and **Schedule Report** per
  row. The Schedule Report without a tournament goes there.
- **Schedule Report** (P38): the summary line is body-sized; on the component's pages the page title wraps instead of
  widening a phone-width page (Atum keeps it on one line).
- Every string of the solver page, its pin dialog script, its tournament list and the controller's messages comes
  from the language file.

## [1.74.0] - Unreleased

The email template editor's items of the plan Phase 10 clarity audit (P28–P33; P34 rejected). `tech_docs/ADMIN.md`
"Email Template Editor".

### Changed
- **Trigger** (was *Trigger Event*): its help says when On Submit and On Edit are sent; the *Event Types* box in the
  sidebar is gone (P28). The Body's help says to use the code shown on the placeholder button, e.g. `[[team-name]]` (P31).
- **Recipients:** while no one is in To, a line under the recipients says so (also under the notice's recipients while
  Send a Notice is on), instead of a surprise on Save; Save's refusals come as one message listing every problem, through
  the same check every editor uses (P29). The question and *Send as* selects are labelled for screen readers (P30);
  *Field* is now *Question* (column, *Choose a question*, *Question not found*).
- **Placeholders** (was *Available Placeholders*, P32): each form's section is split into *Answers*, *Lists* (`#list`,
  `#changes`), *Links* (`editURL`, `baseURL`, `#linkedFormURL`) and, for a sub-form, *Repeat for each entry* (`#each`,
  `#table`) and *Answers, inside #each*; every block placeholder and link has a line saying what it gives (`#each` and
  `editURL` with an example), as do the Failures and bounces placeholders. The *Block Placeholders* heading under every
  form is gone. A form with no questions of its own still offers its lists and links.
- The never-reached *linked form* branch of the sub-form section is removed (P33): linked forms are not filled in when
  the email goes, so only their link is offered.
- Toolbar says **Close**. Every string of the editor, its script and the Save refusals (`EmailtemplateTable`) comes from
  the language file; `FailureNotice::outsideMessage()` moved into the table.

## [1.73.0] - Unreleased

The question editor gets the editor layout of plan Phase 10 (N24) and its items of the clarity audit (P15, P19–P25,
P27). `tech_docs/ADMIN.md` "Question Editor".

### Changed
- **Layout:** the **Question** section (Question Type, Label, Help Text, Required) and the type's own editors in the
  main column; **Advanced settings** beside them with **Question Code** (was Field Code), **Prefill** and
  **Conditional**, each always open under a thin rule (was two collapsed boxes with a title twice and a raw JSON box).
  The toolbar says **Close**.
- **Prefill** (was *Fill From an Earlier Form*; its *How* is now **Mode**) and **Conditional** (was *Show Only
  When*), also in the form editor's chips (*Prefill from …*, *Prefill broken*) and in the messages that refuse a save.
  Its questions read *Label (code)*, without the type, which always matches.
  When nothing on an earlier form fits, Prefill says so (*No earlier form has a Text question*) and is off; Condition and
  Choice say *Choose a question first* until a question is chosen (P20).
- **Question Type** in groups (P27): Short answer, Choose, Tournament, Date and time, Scales and grids (with Rank), Page
  layout. *Multiple Choice* is now **Radio (single select)**, everywhere the type is named.
- **Rating** is removed (P23): not offered, refused on save and in a definition import.
- **Required** is not shown for Section Header, Page Break, Image and Video, which are saved not required (P22).
- **Raw JSON** box removed (P25).
- **Schedule timeslots** lose the **Day** input (P15; a stored day is kept); Time and Capacity are labelled; paste reads
  Time and Capacity.
- **Paste Options → Replace** with options listed asks first on the button (*Replace 4 options*) (P24); grid row and
  column lists have labels.
- **Help Text** says *Shown under the question on the form.*; the audience chips are gone from every editor (P10), and
  `RegformsHelper::audienceLabel()` with them.
- Every string of the question editor, its script and the multi-column editor comes from the language file.

## [1.72.0] - Unreleased

The form editor gets the editor layout of plan Phase 10 (N24) and its items of the clarity audit (P10–P16).
`tech_docs/ADMIN.md` "Form Definition Editor".

### Changed
- **Layout:** the **Form** section (Form Type, Attached to, Max Entries, Name, Display Name, Description, Notes) sits
  beside **Advanced settings** (Form Code, Team field, Self-scheduling); the schedule configuration, **Questions** (was
  Form Fields; *Add Question*) and Email Templates stay full width below. The toolbar says **Close**.
- **Notes** (P10) on every form, for administrators only. The **Description** is offered only on divisions and linked
  forms (families never see a sub-form's), and the form editor shows no audience chips.
- **Form Type** (P11) is fixed once the form has questions or attached forms: the editor shows the role and type and
  says why; the server refuses a change. Each type has a one-line help.
- **Attached to** (P11, P12) lists forms with their role (*Team Registration (Division)*), never the form itself or a
  form below it. A change asks first in the save dialog, naming the attached forms that move with it; it is refused
  while the form or a form below it has entries, and when the new form is below it.
- **Self-scheduling** (P13) is a Yes/No switch (was the *Enable schedule configuration* checkbox). No on a form with a
  schedule configuration asks first, saying what is removed.
- **Schedule configuration** (P14–P16): a help line per group (variant, field references, block events, pairs,
  cutoffs) on what it is for and what an empty one means; the collapsed section's summary line (*Single timeslot · 3 of
  3 field references set · 2 block events*); field references list each form with its role and each question with its
  type's name. Timeslot rows lose the **Day** input (a stored day is kept), get labels for screen readers and a hint on
  team lists; paste reads Time and Teams. On a phone the rows wrap instead of scrolling sideways.
- Every string of the form editor and its script comes from the language file.

### Database
- `#__regforms_form_definitions.notes` (TEXT).
- Tournament definition export format **v14**: each form's `notes`.

## [1.71.0] - Unreleased

The tournament editor gets the editor layout of plan Phase 10 (N24) and the tournament editor's items of the clarity
audit (P2, P3, P5, P6, P7, P10). `tech_docs/ADMIN.md` "Editor layout", "Tournament Editor".

### Changed
- **Layout:** the main column holds the **Tournament** and **Forms** sections; **Advanced settings** (sender, BCC, Record
  Answer History, Setup Check) sits beside them, after them on a phone.
- **Notes** replaces the tournament's Description, which families never saw: for administrators only, no chip. The
  stored text is kept (the column is renamed).
- **Public address** (P7) under the URL Slug, with **Copy** and **Open**.
- **Status help** (P3) in families' words (families see "page not found" instead of "404"); it also says that saving as
  Open asks first while the setup check is on. The list badge tooltips use the same text.
- **Sender fields** (P6) show what an empty field uses, e.g. *noreply@example.org (site)*; their help is shorter.
- **Draft / closed notice** (P2): one line with the instructions behind **How**, closed for good by its close button
  (per admin and browser), instead of three lines on every visit. The Submissions page keeps the long notice.
- **Toolbar** (P5): Save / Tournament (Duplicate, **Export Definition**, was Export JSON) / Schedule groups with a thin
  divider; **Close** also on a new tournament (was Cancel).
- Every string of the tournament editor, its form tree, setup check and Delete form dialog comes from the language
  file; the Delete form dialog says "questions" for fields.

### Database
- `#__regforms_tournaments.description` is renamed `notes` (text kept).
- Tournament definition export format **v13**: the tournament's `notes`; a file before v13 has it as `description`.

## [1.70.0] - Unreleased

The tournament editor speaks tournament roles and says what is still missing before a tournament opens (plan Phase 10,
N51; `tech_docs/ADMIN.md` "Form roles and the Add menu", "Setup check").

### Added
- **Form roles** in the form tree: *Division*, *Students*, *Family form*, *Self-scheduling*, worked out from the stored
  relationship and schedule configuration (nothing new is stored; a shape that matches no role shows *Sub-form* or
  *Linked form*). Each row also shows "n questions · n emails", and *Up to n* replaces *Max n* on sub-forms.
- **Add ▾** on each tree row replaces *Add Sub-form* and *Add Linked Form*: the row's presets first (Students and
  Self-scheduling form on a division, Family form on Students), then Sub-form and Linked form. A preset opens the new-form
  page with its starting values and says so; every setting stays editable. The Self-scheduling preset turns the schedule
  configuration on and sets each field reference that exactly one question fits.
- **Setup check** above the tree: forms with no questions, a division with no team field or no enabled On Submit email,
  a schedule configuration missing a field reference, a Schedule question with no timeslots, each with a button to fix
  it. **Ignore** / **Stop ignoring** per warning (saved at once); **Setup Check: No** in the tournament's settings turns it
  off. Saving a tournament as **Open** with warnings shown asks first in the save dialog.
- A tournament with no forms says *Next: add a division* with the button, instead of "No form definitions yet. Save the
  tournament first, then add forms."

### Changed
- **Max Entries** has no default: a sub-form saved without it is refused ("Max Entries is required for a sub-form"),
  so a new one is no longer silently limited to one entry (P9). Other forms store 1 as before.
- Tournament definition export format **v12**: `setup_check` and `setup_ignored`. Older files import with the check on
  and nothing ignored; duplicate copies both.

### Database
- `#__regforms_tournaments.setup_check` (TINYINT, default 1) and `setup_ignored` (TEXT, JSON list of warning keys).

## [1.69.0] - Unreleased

The top-level form is now called a **division**, and the admin says **Attached to** instead of *parent* (plan Phase 10,
N50). The database changes one stored value; code, columns, CSV columns and URL/API parameters keep *parent*.

### Changed
- **Division** replaces *Root form* everywhere in the admin: the form type dropdown, the form tree chip, **Add Division**
  under the tree, the Submissions list (*Division Entries*), the solver/report/shared-timeslot messages and the captcha
  help. The stored `relationship_type` value is `division` (was `root`): the update converts every form.
- **Attached to** replaces *Parent Form* in the form editor (*— Select a form —*). The form type help says what each type is
  with tournament examples. The email template sidebar lists **Attached to:** and **Further up:** instead of *Parent* and
  *Ancestor*, and **Sub-form:** instead of *Child:* (the dead *Linked* chip there is gone; only sub-forms are listed).
  Save messages about recipients and `#list`/`#each` placeholders say "the form it is attached to" and "sub-form"
  instead of parent/child form. The submission view's *Child Submissions* is *Attached Entries*.
- Not renamed (decided 2026-12-30): `parent_form_id`, `parent_submission_id`, the CSV `Parent UUID` column and its
  messages, URL and API parameters (`root_form_id`, `parent_uuid`, `relationship_type`'s name). Developer docs keep
  *parent*; `tech_docs/ADMIN.md` "Words for the form tree" maps the two vocabularies.
- **Tournament definition export format v11:** a division is written as `division`. Importing a v1–v10 file reads
  `root` as a division; a v11 file with `root`, or any file with an unknown type, is refused naming the form.

### Database
- `relationship_type` is `ENUM('division','sub_form','linked')`, default `division`. `script.php` widens the column
  before the update (Joomla's database checker flags any `MODIFY` that is not the column's final type) and
  `1.69.0.sql` converts the rows and narrows it.

## [1.68.0] - Unreleased

Timeslot Use per schedule question: the Schedule Solver can cluster an event into as few timeslots as possible (plan
Phase 13c step 3, N52). No database change.

### Added
- **Timeslot Use** in the field editor's schedule section: *Spread: teams over all the timeslots* (default, as before)
  or *Cluster: as few timeslots as possible, without gaps*, for an event whose supervisor should have a short day.
  Stored as `field_config.timePreference`; questions that share timeslots share it (the save writes it to them, and
  the save dialogs and import check include it). Saves and imports refuse any other value.
- **Cluster in the Schedule Solver:** the search prefers the time that keeps the event's span shortest, then each such
  event is tightened (the shortest window its teams fit in, the ends moved inwards, gaps filled), never placing fewer
  events. Pins and picks the solver does not schedule count in the span. A **Cluster** chip on the column header says
  how many timeslots the proposal uses and from when to when. On the real 2026 data with every event set to Cluster:
  the same 536 placements, 143 instead of 178 timeslots, 1522 instead of 1903 supervisor-minutes (the shortest
  possible, checked with CP-SAT), no avoidable idle time, in 0.6 s instead of 0.9 s.

### Changed
- The Schedule Solver's Apply cache key changes (solver version 9): proposals cached in the session are solved again.
- The shared-timeslot messages name Timeslot Use with the timeslots and length (*saving changes their timeslots,
  length and Timeslot Use too*).

## [1.67.0] - Unreleased

The Schedule Solver solves divisions that share timeslots together (plan Phase 13c step 2, N42). No database change.

### Added
- **One run for forms that share timeslots:** a self-schedule form whose questions share timeslots with another
  division's form is solved in one search with it (and with the forms those share with). The shared questions' teams
  share each timeslot's places; each form keeps its own teams, cutoffs, block events, pairs and pair settings. On
  the real 2026 data split into two divisions, with any of its events shared, the run places as many events as the best
  possible schedule (checked against an external solver) in about a second; with the teams entered twice (164 teams)
  in under 6 seconds.
- Each form keeps its own tab (the form links above the grid), showing its own teams. The summary adds *Solved
  together with "C Schedule", which share timeslots with it: n events placed and m not placed in all*; a shared column
  carries a **Shared** chip naming the questions it shares with (also on the Schedule report).
- **Apply on any tab writes every form of the run:** the dialog lists each form's changes, every form's pins are
  cleared and an Apply is recorded for each form written (the Reminders page lists its teams). A problem of any form
  of the run blocks Apply on every tab, named with its form.
- The pin dialog counts every form's teams in a shared timeslot (*1 of 1 place taken (1 pinned), 1 by C Schedule*).

### Changed
- The Schedule Solver no longer counts the other division's picks in a shared timeslot as places taken (1.66.0): it
  schedules those teams too. A form that cannot be solved with the run (no team form above it) is left out with a
  warning, and its picks still count as taken.

## [1.66.0] - Unreleased

Shared timeslots between root forms (plan Phase 13c step 1, N42): the same self-schedule event of several divisions,
run by one supervisor in one set of timeslots. No database change. The Schedule Solver solving the divisions together
follows in the next version. Rules: `tech_docs/DATABASE.md` "Shared timeslots".

### Added
- **Shared Timeslots** in a Schedule question's editor: pick the same event's question on the self-schedule form of
  another root form (one per root form, any number of them). The questions then use one list of timeslots and one
  length, editable from any of them (a save writes them to the others), and **share each timeslot's places**: a
  timeslot's capacity counts the teams of every question together. Name, code, event name, passing time, Required,
  show rule and Allow conflicts stay each question's own. Families see a slot the other division filled as full, as
  for their own division, without who holds it.
- Refused, with the same words in the editor, its save dialog and the save: a question of a form without Single
  Timeslot Selection, two questions under one root form, a question already sharing with others (it leaves that list
  first), and changing a shared question's type. A form whose question shares timeslots keeps Single Timeslot
  Selection and its root form.
- The save dialog says when a question joining gets other timeslots, when one taken out of the list counts its places
  alone again, and how many saved picks are at timeslots the save removes (for any Schedule question, shared or not:
  they stay stored, and an edit of such an entry needs another time).
- Deleting a shared question, or its form, takes it out of the others' lists; the delete dialogs name them.
- The **Schedule Solver** counts the other forms' picks as places taken, and its warning says so.
- Definition **export format 10** carries the lists; Duplicate and import point them at the copies. An import refuses a
  file whose lists do not match both ways or whose shared questions have different timeslots or length; a shared
  question the file lacks leaves the list, with a warning.

## [1.65.0] - 2026-12-25

Fill from / Write back between multi-column questions (plan Phase 13b step 5c, M7). No database change. Completes
Phase 13b.

### Added
- **Fill from** on a multi-column question, from another one on an earlier form with the **same column codes and key
  column** (refused otherwise, in the editor and on save). Starting value fills the row by its key when this question
  has it; Display only shows the earlier row; Write back stores the row in the earlier question's own columns.

## [1.64.0] - 2026-12-25

Option limits on a multi-column question (plan Phase 13b step 5b, M6). No database change.

### Added
- A **Limit** per row in the multi-column question's editor: how many entries may choose that row. On the form a full
  row shows *(Full)* and cannot be chosen; the server refuses it on submit, edit, write back and CSV import, naming the
  row (*The option "Oakbrook Second — 30 — Alternate" has reached its capacity limit*). Limits are stored by the row's
  key and follow the row through sorting and key changes.

## [1.63.0] - 2026-12-25

Show rules on a multi-column question (plan Phase 13b step 5, M5). No database change.

### Added
- A question can be **shown only when a column of a multi-column question** has a value (*Team — Role is
  "Alternate"*): the field editor's Show Only When section offers a **Column** select for such a question, then that
  column's values. The page and the server evaluate it on the answer's row (the table's current cells; the stored ones
  for a row the table no longer has); the page gets only the key column and that column.
- The Conditional chip, the delete dialog and the save refusals name the column.

## [1.62.0] - 2026-12-25

Teams picked from the rows of a multi-column Team Number Field (plan Phase 13b step 4). No database change.

### Added
- **Schedule settings:** with a multi-column Team Number Field, the pair and cutoff inputs suggest its key column, each
  pair input shows its row (or **Not a row**), and each block-event timeslot has a **Pick teams** dialog that ticks rows
  into its team list (rows whose key holds a space or comma cannot be listed).

### Changed
- The self-schedule page's pairing note names a partner that has not registered yet by its row (*School 6 — 6*) instead
  of *team 6*, when the table has it.

## [1.61.0] - 2026-12-25

The multi-column question in emails and CSV (plan Phase 13b step 3). No database change.

### Added
- **`[[code.column-code]]`** email placeholders: one cell of a multi-column answer (also `[[form:code.column-code]]` and
  inside `#each`). The template editor offers a button per column and accepts them. `[[code]]` stays the whole row.
- Renaming a column's code in the field editor **rewrites** those placeholders (the save dialog lists them); a field code
  rename keeps the column part; deleting the question lists them among the references that break.

### Changed
- **CSV export:** a multi-column question is one column per question column (`Team — School Name`), the table's current
  cells. **CSV import** reads it from its key column (which must be mapped; refused when both the old whole-answer
  column and the columns are mapped). Older exports, with the stored row in one column, still import.

## [1.60.0] - 2026-12-25

Paired teams on the self-schedule page (plan Phase 13a, N46, second part). No database change.

### Added
- **Self-schedule page:** a paired question shows a note above the grid: the paired team (its number, or its row when the
  team number is a Dropdown (Several Columns) question), its time once it has picked one, and the rule in words for
  the ticked combinations and this team's role. Whichever team picks first can pick any time.
- **Coaches may break the pair rule (with a warning)** (form settings, on by default). On: once the paired team has a
  time, times that break the rule are amber (*Breaks the pair rule*) and can still be picked; a red line under the
  grid says the other team must then move, and the submit dialog **Submit with a broken pair rule?** asks to confirm
  (one dialog with schedule conflicts when both apply). Off: those times are greyed out (*Not allowed (paired
  event)*) and a tap says why.
- **Server check** on submit, edit and CSV import, under the tournament lock: a new or changed pick that breaks the
  rule with the paired team's stored pick is refused when the setting is off, and otherwise unless confirmed. A stored
  break is not checked again until that answer changes.
- **Pair rule** flag (amber) on the **Schedule report** (both teams' cells, counted once, in the Flags table and the
  CSV) and on the **Submissions page** (a chip on both teams' rows, and a Problem with its filter and card).
- `RegForms.PairRule` (`media/js/pair-rule.js`): the JS twin of `PairRule`, held to the same case file.

## [1.59.0] - 2026-12-25

Paired teams (plan Phase 13a, N46/N47), first part: the settings, the pair rule and the Schedule Solver. The public
self-schedule page, the coach override and the Schedule report flag follow in the next release.

### Changed
- **Paired teams** replace "Team pairings" and "Pairing-overlap events" in the form definition's schedule configuration:
  - a pair is a **main team** and an **alternate team** (it had two unordered teams);
  - the **paired events** are ticked from the form's own **Schedule questions** (they were the Student Events choices, by
    name, which was not what the self-schedule form shows);
  - the **allowed combinations of times** are ticked on their own: *overlap, alternate after the main team*; *no overlap,
    alternate after*; *overlap, alternate before*. Overlap means sharing at least a quarter of the event; equal start
    times count as after. Today's rule (overlap, either order) stays the default;
  - **Also prefer closer start times in the other self-schedule events** (on) replaces the "prefer overlap" preference.
  Saving with pairs and paired events but no combination ticked is refused. A paired Schedule question cannot change
  type; deleting one lists it in the delete dialog and takes it out of the settings.
- **Schedule Solver:** the ticked combinations are a hard rule in every paired event (the solver, its rule check, pins,
  and the placement of cells in an allowed conflict). Among the choices that keep the rules it now prefers paired teams'
  start times **closer together** first (it preferred overlap), then more spare time between a student's events. The
  rule check names the combination that was made ("no overlap, alternate after main").
- **Updating converts the stored settings** (installer message): `teamA`/`teamB` become main/alternate, pairing-overlap
  event names become the Schedule questions with that name (a name with no question is dropped and named), and the
  allowed combinations are overlap in either order, as before. Definition files of format 8 or older are converted the
  same way on import. Exports are format 9; Duplicate and import point the paired questions at the copies.

## [1.58.0] - 2026-12-25

The multi-column question as a team (plan Phase 13b step 2, N48): it can be a root form's **team field** and the
schedule's **team number field**. No database change.

### Added
- **Team field:** a Dropdown (Several Columns) question is accepted as a root form's team field. The expected teams are
  the values of its key column, in table order. The Submissions page shows **one column per question column, at the
  front**, instead of the one answer column; a team that has not registered shows its cells from the table; an entry
  whose row the table lost shows the cells it was answered with and is flagged *Not on the list*. Every column sorts
  (numbers as numbers) and the **Answer** filter offers each column with its values ("Team — Main/Alternate").
- **Schedule team number field:** the same question works as the schedule's team number. The team is its key: block-event
  clashes (on submit, edit and the stored ones), the Schedule Solver, the Schedule report, the team registrations of
  the block-event editor and the reminders all read it by the key (`TeamKeys`); the reminders and the report show the
  team as its row.

### Changed
- The form editor and the field editor still refuse a Several Columns question as the schedule's **student name** or
  **events** field (a text question and a multiple-choice question), saying so. The "yet" refusal of 1.57.0 for the team
  number and the team field is gone.

## [1.57.0] - 2026-12-25

The multi-column question (plan Phase 13b step 1, N48/N44): a Dropdown whose choices are rows of several columns,
"School Name — Team Number — Main/Alternate". No database change. This step is the type, its editor, the public form,
storage and validation; the team field, the Submissions columns, placeholders, CSV and definition export are the
next steps.

### Added
- **Dropdown (Several Columns)** question type. In the field editor: **Columns** (label, code, the **Key** column whose
  values must be unique, drag to reorder) and **Rows** (a cell per column, drag, **Sort by** any column, **Paste from
  Spreadsheet** with one cell per column). The check's messages are the same in the editor and on the server; a
  repeated or blank key blocks Save. The save dialog lists rows that saved answers use and the new table lacks.
- **Public form:** a dropdown of the rows, "Oakbrook Second — 30 — Alternate"; the family picks one. The whole row is
  stored, matched to the table by the key column, so a renamed school shows renamed on every entry. A row deleted from
  the table leaves its entries showing the row they were answered with, and the edit page asks the family to choose
  again. An edit that keeps the key is not recorded as a change when only the table's cells were edited.
- **Shown as the row** on the summary page, in emails (`[[code]]`, lists, tables, `[[#changes]]`), on the Submissions
  page (table cells, the linked values dialog, History) and in entry labels.
- Definition **export, import and Duplicate** carry the table; an import whose table the editor would refuse is
  refused whole, naming the form and question.

### Not yet (later steps of Phase 13b)
- Using the question as a root form's team field or the schedule's team-number field; Submissions columns per question
  column; `[[code.column-code]]` placeholders; CSV export and import as one column per column (until then the CSV
  holds the stored row as JSON, and importing it back works); pairs and team lists picked from the rows; show rules,
  option limits and Fill from on this type (the editor refuses Fill from with a message).

## [1.56.0] - 2026-12-25

Entries the family changed are marked (plan Phase 11b, N40). No database change.

### Added
- **Edited** chip in the Submissions table's Flags column: the family changed the entry (or, on a team row, an entry
  below it) through the public form after submitting it. The tooltip gives the last such edit. Managers', solver,
  import, rule and Write back changes don't count (they are in History). An **Edited** filter. Needs answer history:
  with *Record answer history* off nothing is marked.

## [1.55.0] - 2026-12-25

Problems on the Submissions page (plan Phase 11b, N36). No database change.

### Added
- **Problems panel** above the Submissions table (collapsed; absent when there are none): one line per problem with
  the team, the chip, the reason in full and a **Show** button that brings the row into view, outlined. Problems:
  Duplicate, Not on the list, Schedule conflict, Conflict accepted (a warning), Block clash, and failed or bounced
  emails.
- **Problem filter** (Any problem, or one kind) and a **Problems card** in the stats with **Show only these**.
- **Block clash chip:** entries stored before the N8 refusal (or whose team's block slots moved since) whose
  student's events overlap for the team. On the team row (naming the student) and on the student.

## [1.54.0] - 2026-12-25

A more compact Submissions table (plan Phase 11b, N37). No database change.

### Changed
- **First column:** only the expand arrow, left-aligned, so it is in line on every row (it moved right on rows with a
  chip).
- **Flags column:** the entry's chips (Test, email failures and bounces, schedule conflicts) have their own column,
  in the root table and the nested tables.
- **Headers wrap** (at most 3 lines, full text in the tooltip) within a width per column kind, and **answers show at
  most 2 lines**. On the 2026 data the table is 2,278 px wide instead of 3,325, and rows are at most 73 px instead of
  97.
- **A cut answer** ends in "…" and is a button: clicking it (or Enter / Space) opens the row and brings the answer
  into view, highlighted.
- **The expanded row starts with Answers:** the entry's own answered questions in full, in form order, then its
  linked forms and sub-forms (nested entries alike). Opening a row at a cut answer scrolls a table that was scrolled
  sideways back to its left edge, where the Answers start.
- The sort saved in a page link (`#sort=<n>.asc`) counts columns from the arrow, so a link saved before this version
  sorts by the column to the left of the one it used to.

### Tests
- The admin UI gate's row alignment measures a clamped answer by what is on screen (it counted the hidden lines).

## [1.53.0] - 2026-12-25

Solver and Report from the Submissions page (plan Phase 11b, N32). No database change.

### Added
- The Submissions page of a tournament has the **Schedule Solver** and **Schedule Report** toolbar buttons, as the
  tournament editor does.

## [1.52.0] - 2026-12-25

Hidden tournaments step out of the way (plan Phase 11b, N29). No database change.

### Added
- **Show hidden tournaments (N)** switch on the Tournaments list and the Submissions landing page. Off by default:
  hidden tournaments are left out of both lists. The setting is per user, kept for the session and shared by the two
  lists; the switch is absent when no tournament is hidden. The Schedule Solver's landing still lists every
  tournament.

## [1.51.0] - 2026-12-25

"Family" wording (plan Phase 11, N23). No database change; text only.

### Changed
- Help text and docs that used "parent" for a person say "family" instead: the Relationship Type help (a linked form
  is e.g. a *family form*), the component description, and the docs' access and workflow notes. "Parent" keeps
  meaning the form or entry above; `tech_docs/OVERVIEW.md` "Terms" says so.

## [1.50.0] - 2026-12-25

A `[[#changes]]` email placeholder: what an edit changed (plan Phase 11, N34). No database change.

### Added
- **`[[#changes]]`** in an email body lists what the edit changed, one line per answer: *Team Name: Team C → Team C2*
  (*—* for no answer). It covers the edited entry's own answers of questions it shows after the edit; answers a rule
  cleared, or that a Write back question changed above, are left out. It works with answer history off. Empty when
  nothing changed and in emails that are not an edit's (submit, resend, reminders, failure notices). The template
  editor has a button for it under *Block Placeholders*; like the other blocks it cannot be in the subject.
- An edit changes one entry: a sub-form entry is edited, added or deleted on its own (adding one sends its form's
  On Submit emails), so `[[#changes]]` lists the answers of the entry whose form sends the email.

### Changed
- `ValueWriter::change()` returns the change set (field id => [old, new]) instead of the changed ids.

## [1.49.0] - 2026-12-25

The summary page shows sub-form entries as a table or a list (plan Phase 11, N30). No database change.

### Added
- **Table / List switch** on the public summary page. Table is the default and is unchanged; List shows each
  sub-form entry on its own: its answers, linked forms and actions, headed by its first answer (the student's name),
  which reads better on a phone. The choice is per visitor and kept in that browser.

## [1.48.0] - 2026-12-25

Forms get a Display Name, and the admin says who reads each description field (plan Phase 11, N35 + N41). Database
change: `#__regforms_form_definitions.display_title` (`sql/updates/mysql/1.48.0.sql`).

### Added
- **Display Name** on a form (N35). The form's title is now labelled **Name** (still required) and stays what the
  admin shows: lists, pickers, the form tree, the Submissions page, the CSV export and messages. Families see the
  Display Name: the page heading, a sub-form's headings and its Add / Remove buttons, the summary page and the
  messages on the form. Empty, they see the Name as before, so nothing changes until one is set. The browser tab
  keeps the tournament title. Export, import and Duplicate carry it; an older export imports with it empty.
- **"Shown to families" / "Not shown" / "Admin only" chips** after the labels of the text fields (N41): a root or
  linked form's Description, the Display Name and a field's Help Text are shown to families; a sub-form's Description
  is not shown (the chip follows the Relationship Type as it changes); the tournament's Description is admin only.

### Changed
- The delete-form dialog asks to type the form's name (was "title"); the Form Code help says it is made from the Name.

## [1.47.0] - 2026-12-25

*Show in results* is removed (plan Phase 11, N33). Database change: `#__regforms_form_fields.show_in_results` dropped
(`sql/updates/mysql/1.47.0.sql`).

### Removed
- **The field editor's *Show in Results* switch.** Every question an entry shows (one a rule does not hide) is on the
  public summary page and in the `[[#table]]` and `[[#list]]` email blocks. On the 2026 definitions every question had
  it on, so nothing changes there; a question that had it off now shows.
- The field editor's sidebar *Settings* box, which held only that switch; *Advanced* moves up.
- The tournament export no longer writes `show_in_results`; an older export that has it imports as before (the key is
  ignored).

## [1.46.0] - 2026-12-24

Block-event clashes are refused on the events question (plan Phase 11, N8). Rules: `tech_docs/SECURITY.md`
"Server-side validation". No database change.

### Added
- **A student cannot tick two events whose block-event times overlap for the team.** The registration form says so
  under the events question as soon as the second event is ticked (or the team number changes), and Submit stops
  there: *"Amazing Arthropods" (11:00 AM) and "Rock Hound" (11:00 AM) overlap for team 23, so a student cannot take
  both. Contact your tournament director to discuss your options.* The server refuses the same, on new entries and on
  edits that change the events, for managers and in the CSV import too. The accommodation is the director's: move the
  team's slot in one of the block events.
- Overlap only: events back to back, or within each other's passing time, are not refused.
- Entries stored before this check (or before a slot moved) are kept and not re-checked until their events change. On
  the 2026 entries that is 2 of 1,105 students (teams 23 and 39).
- A page whose team number is stored above (a student's own page) gets only that team's block times, never the team
  number; its message says "your team".

### Changed
- `validation.js`: a checkbox question keeps a page check's message (`data-custom-error`) when the browser's own
  checks re-run.

## [1.45.0] - 2026-12-24

Self-schedule: a slot that cannot be picked says why (plan Phase 11, N45). Details: `tech_docs/FRONTEND.md`
"schedule-timeline.js". No database change.

### Fixed
- **A greyed-out slot named neither the event nor (for another question's pick) the student.** A slot blocked by a
  student's block event now has the tooltip *Not available: the block event Water Rockets (WR) at 9:00 AM (Ann,
  Bob)*, and one blocked by another self-schedule pick *Not available: "Bridging the Gap" at 9:00 AM (Ann)* — the
  wording allowed conflicts already use.
- **On phones and tablets** (no tooltips), tapping such a slot shows the reason in a line under the schedule: *9:00 AM
  is not available: it overlaps the block event Water Rockets (WR) at 9:00 AM for Ann, Bob.* A full slot says it is
  full. The tap still picks nothing.

## [1.44.0] - 2026-12-24

Managers can still change a closed tournament's entries (plan Phase 11, N28). Rules: `tech_docs/SECURITY.md`
"Tournament status". No database change.

### Added
- **Closed tournaments, managers:** a logged-in manager (the site sees the admin login with Shared Sessions on, or a
  site login) gets the live form on a closed tournament, with the notice *Registration is closed — you are editing as
  a manager.* They can add teams and entries, edit and delete entries, and resend emails. What they save is a real
  entry (not a test entry), emails are sent as usual, and option limits and timeslot capacities still apply. Like
  draft test mode, each write needs the page's session token. The public still gets the read-only page; hidden
  tournaments still refuse everyone.
- The "your administrator login does not count on the public site" warning (1.43.0) now also appears for closed
  tournaments, saying the page is read-only for the admin until Shared Sessions is on.
- The Closed status description (tournament editor, list badge) mentions what managers can do.

To see a page as a family sees it, open it logged out or in a private window.

## [1.43.0] - 2026-12-24

Backend-only admins and draft tournaments (plan Phase 11, N27). The fix is a site setting, Joomla's **Shared
Sessions**; the component now says when it is missing. Details: `tech_docs/SECURITY.md` "Tournament status". No
database change.

### Added
- **"Your administrator login does not count on the public site" warning.** With Shared Sessions off (Joomla's
  default), a backend login is not a login on the public site, so a draft's public page is a 404 for the admin too,
  with nothing saying why. A draft tournament's editor and Submissions page now show a warning that names the fix
  (turn on Shared Sessions in Global Configuration → System → Session, or log in on the public site as well), and
  its public link on the Tournaments list carries the same text as its tooltip. Shared Sessions switched on by hand
  in `configuration.php` without the session name Global Configuration generates does not work, and counts as off.

### Documentation
- SECURITY.md: how manager mode follows the site's login, and what Shared Sessions changes (everyone logged out once
  on each switch, not with Force HTTPS = "Administrator only", one logout and one Session Lifetime for both sides,
  Front-end Editing pencils on modules for admins, families unaffected). ADMIN.md "Testing a draft" updated.

## [1.42.0] - 2026-12-24

The order of questions and forms is saved with the editor's Save (plan Phase 11, N25). How it works: `tech_docs/ADMIN.md`
"Saving". No database change.

### Fixed
- **A drag released outside the list** (or cancelled with Esc) left the list reordered on screen with nothing saved and
  no sign of it. The order is now part of the editor's form, so the screen and what Save stores always agree.

### Changed
- **Reordering questions (form editor) and forms (tournament editor) makes the editor dirty:** Save and Save & Close
  become available, leaving the page asks first, Save stores the order with the other changes, and Close discards it.
  Until now a drop saved the order at once over AJAX.
- **A list changed elsewhere** since the page was opened (a question or form added or deleted in another window)
  refuses a save that changes the order, naming why; the save preview says so before the save is sent. An unchanged
  order does not block the rest of the save.
- A hidden tournament's status-only save is refused when it also changes the form order, like a title change.
- Deleting a question or form from its list is still saved at once, and does not count as an unsaved change.

### Removed
- The AJAX tasks `formfields.reorder` and `formdefinitions.reorder`.

## [1.41.0] - 2026-12-24

Show rules can depend on a later question (plan Phase 11, N26). Design: `tech_docs/design/dependent-fields.md`.
No database change.

### Changed
- **Show Only When** may depend on any choice question of the same form, before or after the question, or of a form
  above it. A form below is still refused (its entry is filled after this one). The field editor offers the later
  questions too; the help text says so.
- **Rules are evaluated in rule order, not form order** — on the public page, on submit and edit, in the public
  views and in the Schedule Solver: each question after the question it depends on, so a hidden later source
  counts as unanswered. On a form where every source comes earlier (every form until now) nothing changes.
- **Reordering questions** no longer refuses an order because of a show rule.

### Added
- **No cycles:** a rule that depends on itself through others (A shown when B …, B shown when A …) is refused by
  the field save and its save preview, naming the chain once: *it depends on itself through "B" → "C"; choose a
  question that does not depend on this one.* The field editor leaves such questions out of its list. A cycle that
  arrives another way (an edited definition file on import, a change outside the admin) is stored like any other
  broken rule: the form's question list flags it **Rule broken**, and the public form shows its questions.

## [1.40.0] - 2026-12-21

Bounces, step 5 (plan Phase 12): failures and bounces on the Submissions page, and **Check now**. How it works:
`tech_docs/EMAIL_SYSTEM.md` "What the admin sees". No database change.

### Added
- **Per address, not per entry:** the latest email of an entry to an address decides. A failed send or a bounce flags
  that address until a later email of the entry to it gets through, or the answer that gave it changes (corrected, or
  the question deleted). An email to another address no longer clears it. Notices never set or clear a flag.
- **Chips:** red **Email failed**, **Bounced** or **Notification failed** while nobody was told; amber **… · notified**
  once the notice went out. On the entry, on expanded rows and on its root row; the tooltip lists every address with
  when, why and what became of its notice.
- **Failures and bounces** stats card: entries flagged, the tournament's own addresses that bounced (a template's fixed
  address or the BCC list: listed once, never on an entry), when bounces were last read or why the last check failed,
  a button per state, and **Check now** (Edit permission; not on a hidden tournament) to read the bounce mailbox at
  once.
- **Emails** filter: *Failed*, *Bounced*, *Not notified*, *Notified*.
- **Emails dialog:** each email lists its addresses (To or BCC, fixed or tournament BCC) with a **Bounced** chip, the
  reason and what became of its notice; reports that name no address of the email; a failed send's notice; a notice
  names the email it is about.

### Changed
- The **Emails failed** card and the *Last email failed* filter are replaced by the above. Emails logged before 1.36.0
  (no per-address record) still flag the entry as a whole until any later email of it is sent.

### Fixed
- `tech_docs/SECURITY.md` said the bounce check sends nothing; since 1.39.0 it sends the templates' failure notices.

## [1.39.0] - 2026-12-21

Bounces, step 4b (plan Phase 12): the email template's **Failures and bounces** section and its notice.
How it works: `tech_docs/EMAIL_SYSTEM.md` "Failures and bounces".

### Added
- **Failures and bounces** section in every email template (off by default): **Send a Notice**, a notice subject and
  body (starting from a default text), and its own recipients (questions as To or BCC, Fixed To, Fixed BCC). Four
  placeholders only it can use: `[[failedAddress]]`, `[[failureReason]]`, `[[failedSubject]]`, `[[failedAt]]`; the
  entry's own placeholders work as in the email.
- **When a send fails**, the notice follows at once. **When an address from a recipient question bounces**, the notice
  goes out when the bounce check reads it, leaving the bounced address out (also of the tournament's BCC list). A
  bounce read more than 48 hours after it arrived is never notified (a backlog, a cron outage, the first read), nor a
  second report of the same failure, nor a fixed or BCC address (the tournament's), nor a notice's own failure.
- What became of each notice is recorded with the failure (sent, failed, no recipient, off, too old, duplicate, no
  template), for the Submissions page in the next version. A notice is listed with the entry's emails and never counts
  as its last email.
- Export format **v8** carries the section; import turns off a notice that has no subject, body or To recipient and
  says so. Duplicate (tournament and template), field and form code renames and delete warnings include it.

## [1.38.0] - 2026-12-21

Bounces, step 4a (plan Phase 12): the component reads the bounce mailbox and stores the bounces of its own emails. They
are not shown yet: the Submissions page, *Check now* and the template's *Failures and bounces* notification come next.
Setup: `tech_docs/EMAIL_SYSTEM.md` "Setting up bounces".

### Added
- **Options → Bounce Mailbox:** *Read Bounces*, IMAP server, port, user, **App Password**, folder and **Cron Key**. The
  app password and the key are write-only: the page never shows them; leave the box blank to keep them.
- **Cron URL** `index.php?option=com_regforms&task=bounces.check&format=json` with the Cron Key in an `X-RegForms-Key`
  header (every 15 minutes from SiteGround's Cron Jobs). It reads new messages since the last run, downloads only
  delivery reports, and stores a report only when it is about an email this site logged, of a tournament that is not
  hidden: one row per failed address, tied to the address the email went to (or to none, listed anyway). It does
  nothing while every tournament is hidden. The mailbox is never changed. 10 wrong keys from one address within an hour
  block it for the rest of the hour. Security: `tech_docs/SECURITY.md` "Bounce check".
- Each bounce keeps when the mailbox received it (the IMAP server's own time). The notification that comes next is sent
  only for bounces read within 48 hours of that; older ones (a backlog after every tournament was hidden, a cron
  outage, the first read) will be admin flags only, never emails to families.
- `BounceReport` reads a delivery report (bounce): which address failed, why, and which email it was about (its
  Message-ID). It reads Google's relay format (empty status part, `X-Failed-Recipients`, the reason in the text) and the
  standard RFC 3464 one, ignores delay notices, and keeps reports it cannot read for the admin to see.
- `ImapClient` reads a mailbox over TLS without PHP's `imap` extension (the host has none, and PHP 8.4 dropped it):
  sign in, open a folder read-only, list new messages by UID or date, fetch headers and messages without marking them
  read. It never deletes, moves or flags anything, and always verifies the server's certificate.
- New tables `#__regforms_email_bounces` and `#__regforms_bounce_mailbox` (`tech_docs/DATABASE.md`).

## [1.37.0] - 2026-12-20

To or BCC for every recipient, and fixed addresses on email templates (plan Phase 12, N38).

### Added
- **Send as To or BCC.** Each recipient question of an email template has a *Send as* choice: **To** (as before) or
  **BCC**. Existing recipients stay To.
- **Fixed addresses.** Two boxes under the recipient questions, **Fixed To** and **Fixed BCC**: addresses that receive
  every email of the template (e.g. the organisers' inbox). Save refuses an entry that is not an email address and
  normalises the rest (comma-separated, an address repeated in another case once). New columns
  `email_templates.fixed_to` and `fixed_bcc`.
- The email log records whether each address was To or BCC (`email_log_recipients.bcc`); the tournament BCC's rows are
  now `kind = tournament` (they were `bcc`; the update renames them).
- The Reminders page shows each row's BCC recipients under To (marked *BCC*), and the preview has a BCC line.
- Export JSON format **version 7** carries the fixed addresses and the BCC choice; Import JSON leaves out an entry that
  is not an address, with a warning. Duplicating a template or a tournament keeps them.

### Changed
- **A template needs at least one To recipient** (a question sent as To, or a fixed To address); BCC is optional. The
  server refuses it too now (the editor already refused a template without recipients). All existing templates on the
  real 2026 definition have one.
- **An entry with no To address gets no email** — its BCC recipients and the tournament BCC included — as before for an
  entry without a recipient address (`no_recipient` in the email log).
- **The tournament BCC list also accepts semicolons, spaces and line breaks between addresses** (it read commas only; an
  entry like `a@x.org b@x.org` was skipped as one invalid address). Same reader as the fixed addresses.

## [1.36.0] - 2026-12-19

Bounces, step 1: emails sent from this version on can be matched to the bounces they cause (the matching itself comes in
a later version).

### Added
- **The email log keeps each email's Message-ID and every address it went to.** A bounce quotes the original
  Message-ID and names the failed address; with both stored, a later version can tie each bounce to the entry and the
  address. One row per address, the tournament BCC included, with where it came from (a recipient question, or the
  BCC): new table `#__regforms_email_log_recipients`, new column `email_log.message_id`. Nothing changes on screen.
  Emails sent before this version have neither, so their bounces will not be matched.

### Changed
- An address that two recipient questions hold in different case (`Coach@x.org`, `coach@x.org`) is listed once in the
  email log and on the Reminders page; the mailer already sent it once.

### Documentation
- **Google Workspace SMTP relay** (`tech_docs/EMAIL_SYSTEM.md`): the IP restriction is now optional, because a host's
  dashboard IP can differ from the address Google sees. New "Troubleshooting the relay" section: what "MAIL FROM
  command failed" means, what to check, and how to read the real outgoing IP from a test mail's `Received:` header.
- New "Separate inboxes per tournament": replies go to Reply-To (else From), bounces to From; one Google Group per
  tournament as From gives both an inbox.

## [1.35.1] - 2026-12-15

### Fixed
- **False "wrong type or attributes for column 'status'" in System → Maintenance → Database.** Joomla's schema
  checker reads the type of a `MODIFY` statement up to the first space, so `ENUM('draft', 'open', …)` in
  `1.10.0.sql` was read as `ENUM('draft',` and never matched the table. The statement now has no spaces inside the
  `ENUM(…)`. The table was always correct; nothing to repair on an installed site — updating clears the message.
- Known, left as is: on MariaDB the same page still lists `recipient_fields` (`1.16.0.sql`, type `JSON`), because
  MariaDB stores `JSON` as `LONGTEXT`. MySQL does not show it.

## [1.35.0] - 2026-12-15

Updates from the Joomla admin (one click).

### Added
- **Update server.** Joomla now lists new versions of Registration Forms under System → Update → Extensions, with an
  Update button. Each version merged to `main` becomes a GitHub Release (the package, its sha256 checksum, and these
  notes); Joomla downloads it from there and checks the checksum before installing. Install 1.35.0 once by hand (its
  manifest registers the update server); later versions arrive this way. How releases are made:
  `tech_docs/MAINTENANCE.md` "Releasing".
- `scripts/update-xml.php` writes the update server file for a built package.

## [1.34.0] - 2026-12-14

Editing the Schedule Solver's proposal (plan Phase 7, U11; decided with Stephen 2026-12-12).

### Added
- **Pins.** Click a time in the Schedule Solver's grid to choose another: the pin dialog lists every timeslot of the
  event with its places and, per time, the rules pinning it there would break (against the other pins, the team's
  block events, its cutoff, the places). **Pin** keeps the time; the proposal is solved again and everything else
  is placed around the pins, so nothing the solver places breaks a rule with one. A pin that breaks a rule is kept,
  not refused (decision 21): **Pinned** and a red **Breaks a rule** chip with the rule. **Pinned times** lists them,
  with Remove pin and **Clear pins**. Pins are kept per schedule form until Apply (which writes and clears them) or
  Clear pins.
- **Keep teams' own picks** (off by default): each team's stored pick is kept as if pinned; own picks that break a
  rule are listed.
- After an Apply: **Email the teams it changed** opens the Reminders page with a new list, *teams the Schedule
  Solver's last Apply changed*: the self-schedule entries it wrote, offered the self-schedule form's own emails (On
  edit ticked; e.g. one with `[[editURL]]`). Nothing is sent on its own.
- Tables `#__regforms_solver_pins` and `#__regforms_solver_applies`.
- On the real 2026 entries: with no pins the proposal is the same as before, cell for cell (656 cells); with Keep
  teams' own picks every stored pick is kept and the rules they break are the 5 passing-time clashes the Schedule
  report lists.

### Fixed
- Reminders: a linked form whose parent form has no email with its link threw a JavaScript error on the page (since
  1.31.0); the entries are now listed with their boxes disabled, under the red message that says why.
- Reminders: the `[[#linkedFormURL:…]]` code in the "no email has the link" message was unreadable in dark mode
  (1.61:1).
- A slot whose places are all held by entries the solver does not schedule stays in the solver's input, marked full,
  instead of disappearing (a pin may be there; the proposal is unchanged).

## [1.33.0] - 2026-12-13

The Schedule report (plan Phase 7, U7; decided with Stephen 2026-12-12).

### Added
- **Schedule Report** (`view=schedulereport`, from the Tournament editor's and the Schedule Solver's toolbars): every
  team of a self-schedule form against every event (its schedule questions, then the block events) as stored today.
  Flags: *Missing pick* (a required question a student needs, no time), *Schedule conflict* (an overlap nothing allows,
  including two block events), *Conflict accepted*, *Passing time* (closer than the larger passing time, the solver's
  rule); teams without an entry are *Not submitted*. A Flags table lists each once; *Show* filters by flag.
  Availability answers show as text. Read-only, also in a hidden tournament.
- Export Teams (CSV) and Export Students (CSV): a row per team (with the team field) or per student (their times and
  their own flags). Cells go through the formula guard.
- On the real 2026 entries: 82 teams, all submitted; 2 schedule conflicts (block events set at the same time for one
  student each, as the solver lists) and 5 passing-time clashes; no missing picks. An independent recount from the
  database agreed team by team.

### Fixed
- The Schedule Solver's grid widened the whole admin page when it was wider than the window (on the real 2026 data, at a
  1000 px window: 288 px of page scroll), instead of scrolling inside its own box.

## [1.32.0] - 2026-12-13

Schedule conflicts, allowed with a warning (plan Phase 7, U10; decided with Stephen 2026-12-12).

### Added
- A SCHEDULE question's **Allow conflicts** option (field editor, off by default). A conflict is a picked time that
  overlaps, for a student in both, a block event of the team or another schedule question's pick; between two
  questions it is allowed when either allows it. Passing time stays a warning on the site.
- Site: an allowed conflict stays clickable, amber (**Conflict — allowed**, students in the tooltip), with a line
  under the widget per selected one; the submit dialog lists them (**Submit with schedule conflicts?**, *Go back* /
  *Submit anyway*).
- Submissions page: **Conflict accepted** (amber) / **Schedule conflict** (red, not allowed) chips on the entry and its
  team row, the conflicts in the tooltip.
- Schedule Solver: an event that allows conflicts is placed in one only when the search could not place it otherwise
  (the time with the fewest conflicts; nothing else moves). Both cells of such a clash carry **Conflict accepted**
  with the students; the summary counts them.

### Changed
- **The server now checks conflicts** (it checked only capacity before; the widget alone greyed conflicts out): a new
  or changed pick that conflicts is refused unless its question allows it and the family confirmed it. Picks stored
  before are not checked again, so no existing entry is locked. On the real 2026 entries: none of the 82 self-schedules
  has a conflict. The CSV import refuses conflicts nothing allows and takes allowed ones without confirmation.
- The Schedule Solver's cache key changes (version 5): open proposals are solved again.

### Fixed
- Admin scripts escape quotes in HTML they build: a Submissions chip tooltip, and a failed reminder's result tooltip
  (1.31.0), ended their `title="…"` at the first quote of a value, and the rest of the value (a student's name, an
  email subject) became markup on the admin page.

## [1.31.0] - 2026-12-13

Reminders and the email log (plan Phase 7, U8; decided with Stephen 2026-12-12).

### Added
- **Email log**: every email send attempt is recorded with the entry — when, how (submitted, edited, resend from the
  summary page, reminder), subject, recipients, result (sent, failed with the message and its error reference, no
  address) and the admin for reminders. New table `#__regforms_email_log`, removed with the entry.
- Submissions page: an **Emails** button on every entry with logged emails opens its list; an entry whose last email
  failed is flagged **Email failed** (its team row too), with an **Emails failed** stats card and an **Emails** filter.
- **Reminders** (`view=reminders`, Edit permission, not in a hidden tournament): **Send reminders** on a linked form's
  stats card lists every entry that has not submitted it, grouped by team, with recipients, subject and last reminder.
  It sends the parent form's emails that contain the link to the linked form (on-submit ones ticked; none found is
  said, with no fallback), optionally with "Reminder: " before the subject; preview; sent in batches with progress,
  a result per row and a summary. Rows without an address cannot be ticked; rows reminded in the last 24 hours start
  unticked; entries that submit meanwhile are skipped.
- Options → Email → **Max Emails per Hour** (0 = no limit, the default): reminders stop when the site has sent that many
  emails in the last hour; emails after a submit or edit always go.

### Changed
- `EmailService` renders through one path for sending, the reminders preview and the reminders list; recipients are
  de-duplicated per email.

## [1.30.0] - 2026-12-13

Submissions page: expected teams, a column per linked form, stats and filters (plan Phase 7, U3/U4/U6; decided with
Stephen 2026-12-12).

### Added
- **Team field** on root forms (form editor, Settings): a Dropdown or Multiple Choice question of the form whose choices
  are the expected teams. Stored in the new column `team_field_id`; kept by duplicate and the definition export/import
  (format 6). The server refuses another question, and changing the team field to another type; deleting it says so
  and leaves the form without one.
- On the Submissions page, with a team field: every team is listed in the field's order with a **Status**
  (*Registered*, *Duplicate*, *Not registered*, *Not on the list*, *Test entry*); teams without an entry get a row.
- **Stats** above the table: teams registered of expected (or the number of entries), and per linked form the entries
  submitted of those expected plus, where a team has several, **teams with all submitted**. Buttons show the rows
  behind a number. Test entries count only in a draft.
- **Filters**: search, status, per linked form *Submitted* / *Missing*, an answer to a choice question, test entries;
  kept in the URL with the sort.
- **Tabs**, one per root form, when a tournament has more than one.

### Changed
- The **Linked** column (one count over all linked forms) is replaced by one column per linked form: *Submitted* /
  *Missing* where an entry has at most one, else a count (`12/14`); the same in the nested tables. Sorting by such a
  column sorts by its ratio.
- The definition export is format 6 (`team_field_ref` on root forms); older files import as before (no team field).

### Fixed
- A tournament with more than one root form: the Submissions page took one root form at random for its columns and
  listed every root entry under them, so the other forms' entries showed with blank answers. Each root form now has
  its own tab.

## [1.29.0] - 2026-12-12

CSV import (plan Phase 6, step 3; notes #37). Port of `4a430b1` and `c7d52b0` from the `data-import` branch,
reworked on 1.28.0 to the decisions of 2026-12-12 (Stephen). Needs 1.28.0 (export metadata).

### Added
- **Import CSV** on a tournament's Submissions page (Create and Edit; not in a hidden tournament): upload a CSV export,
  check where each column goes (by code, by label, or chosen), preview every change and problem, then **Import**.
  Updates entries by UUID, adds the others (**Insert as new copies** gives every entry a new UUID). All or nothing,
  under the tournament lock, with the checks of a public submit or edit; Required, answer-format and timestamp
  problems can be imported anyway after review. Show rules apply as on an edit; Display only and Write back columns
  are not imported. History source *import*. No emails are sent. Details: `tech_docs/ADMIN.md` "CSV import",
  `tech_docs/SECURITY.md` "CSV import".

### Fixed (found by the mutation proofs, before release)
- A parent entry named in the file was accepted whatever its form (a student could be put under another student of the
  same file); it must be an entry of the parent form.

### Changed
- The branch's email opt-in, dry run, result page and "download skipped rows" are not ported (decisions 5, 14: the
  preview is the dry run; nothing is skipped, a refused entry stops the import).
- Option limits and show-rule cleanup moved out of `FormModel` into `OptionLimits` and `RuleCleanup`, shared by the
  public path and the import (no behaviour change). A new entry's answers are stored in one statement (the import
  of 1,269 real entries went from 18 s to 7 s).
- CSV export formula guard: a typed apostrophe before a formula (`'=x`) now gets the guard too (`''=x`), so the import
  can tell it apart from a guarded `=x`. Spreadsheets show both as before.

## [1.28.0] - 2026-12-12

CSV export: optional import metadata (plan Phase 6, step 2; notes #37). Port of `f35e0e2` from the
`data-export` branch, reworked on 1.27.0; the import follows as 1.29.0.

### Added
- **Include import metadata** in the Export CSV dialog, **off by default**. When ticked the file gains a first
  row of codes (`field:<form code>:<field code>`, `uuid:<form code>`, `parent_uuid:<form code>`,
  `created:<form code>`, `modified:<form code>`, `test` for the Test entry column) and, at the start of each
  form's block, *UUID*, *Parent UUID* (not on the main form), *Created* and *Modified* columns. Without the
  checkbox the file is unchanged. The dialog warns that each UUID is that entry's private edit link
  (`tech_docs/SECURITY.md` "CSV export").

### Fixed
- Entries of a sub-form under a linked form (e.g. Travel → Traveler) were never exported: their columns were
  there but every row left them empty. They now get rows of their own, like any sub-form's entries.
- Exporting a form without its parent form (e.g. only the Student form) gave a file with headers and no rows.
  Each entry now starts a row of its own (port of the `c7d52b0` fix on the `data-import` branch).

## [1.27.0] - 2026-12-12

*Fill from* modes **Display only** and **Write back** (plan Phase 5, PR B; notes #78, #80; design
`tech_docs/design/parent-fields.md`, revised 2026-12-11). Needs 1.26.0 (PR #23).

### Added
- **Display only** (#78): the family sees the earlier form's current answer, read-only. Nothing is stored; an
  answer sent for it is refused; *Required* does not apply (the field editor turns it off).
- **Write back** (#80): the family sees the earlier answer and can change it; saving changes the answer on the
  earlier form — **one copy** (Stephen, 2026-12-10: "the whole point is to keep data synced"). It is checked as
  the earlier question (its choices, format rules, option limits for that entry) in the same save; any refusal
  fails the whole save. The earlier entry's history records it as *Write-back from ‹form›*; the rules of that
  entry and the entries below it are applied again; the earlier form's edit emails are not sent.
- Both: shown on the family's own summary, emails (placeholders, `#list`, `#table`, recipients), CSV export, values
  dialog and admin submission view as the earlier form's current answer; follow their own *Show in results*;
  hidden where a rule hides the earlier answer.
- **Write back warnings** (decision 5): writing back to an email address that receives emails (naming the
  templates) or to the schedule's Team number field is warned about in the field editor, the email template
  editor (under the recipient) and after saving either. The save goes through.
- `Answers` (`site/src/Service/Answers.php`): the one read path for entries' answers; a gate test fails on any
  other read outside an allow-list.

### Changed
- Refused in the field editor and on save (`DependencyCheck`): a Display only or Write back question whose source
  is itself Display only or Write back; a Write back Schedule question; a show rule that depends on a Display only
  question (it names the question shown instead).
- A show rule on a Write back choice question checks its choices against the earlier question's.
- Removed the unused `SubmissionModel::getValuesMap()`.

### Tests
- Unit: `DependencyCheckTest` (modes, the new refusals), `FillFromTest` (one copy), `AnswersReadGateTest`.
  Integration: `[#80] Write back` (page, write, history via, no stored copy, emails, coach edits shown, rules
  applied above, refusals leave everything unchanged, Starting value stays own), `[#78] Display only`,
  `[#78][#80]` readers (summary, email, CSV, values dialog, admin view, hidden earlier answer), `[#80]` admin
  (modes, warnings in both editors and after save, rule refusals). Browser: the family's page end to end, the
  editor modes and warnings; admin UI gate on three new screens. All shown failing on 1.26.0; six mutations
  (history source, earlier option limit, rules above, readers, Display only refusal, hidden earlier answer) each
  fail them.

## [1.26.0] - 2026-12-12

*Fill from* an earlier form, Starting value (plan Phase 5 step 4, PR A; note #79; design
`tech_docs/design/parent-fields.md`, revised 2026-12-11). Replaces the code-matching autofill of linked forms.

### Added
- **Fill from an earlier form** (field editor, `field_config.fillFrom = {fieldId, mode}`): any question can take the
  answer of a question **of the same type** on an *earlier form* — a form above whose entry is always saved
  before this form opens (a linked form on the way down; e.g. *Student Information* takes the coach's answers on
  *Student* and *Team Registration*). Mode **Starting value**: a new entry starts with that answer, and so does an
  edit where the question has none (blank, added later, or a self-schedule entry the Schedule Solver created —
  Stephen's `1574748`); the family can change it, and it is stored as the entry's own answer. An answer a show
  rule hides is not filled in, nor a choice answer with a choice the question lacks (the editor names those
  choices). *Display only* and *Write back* follow in the next release.
- Field editor: the *Question* picker (the earlier forms' questions of the question's type, grouped by form,
  "Label (code / type)"); one that is no longer available is flagged **Not available** and blocks Save. The
  form's question list shows **Fill from \<form\>** (or a red **Fill broken** with the reason).
- Duplicate and export/import carry Fill from (remapped; one not in the file is kept flagged, with an import
  warning). **Export format 5.**

### Changed
- **No more code matching.** Before, a new linked entry pre-filled every question whose *code* matched a question
  above. The update converts exactly those pairs to Fill from (Starting value) — in Stephen's tournament *Student
  Information*'s student name, parent name and parent email, from *Student* — and imports of files before
  format 5 are converted the same way. A pair of different types (which code matching filled anyway) is kept as
  a flagged Fill from and named in the installer or import messages. Renaming a code no longer affects filling,
  and the rename dialog no longer lists autofill pairs.
- `ShowRuleCheck` is now **`DependencyCheck`**: one check for show rules and Fill from, used by the field save and
  its save preview, reorder, field and form delete, and form save.
- **Deleting a question another question fills from is refused**, naming it (as for a show rule's source); so is
  changing its type. Field delete message: "other questions depend on it".
- **Saving a form with a new parent or relationship that breaks a dependant is refused** ("The form was not
  saved. …"), for show rules too: before, moving a form, or turning a linked form into a sub-form, could silently
  break the rules of its questions. The form editor's save preview shows the same refusal.
- The admin Submissions model uses the shared display-only type list (`SubmissionValidator::DISPLAY_ONLY_TYPES`).
- Upgrades leave the old `admin/src/Service/ShowRuleCheck.php` on the site (Joomla does not delete removed files);
  nothing loads it.

### Tests
- Unit `DependencyCheckTest` (the earlier-forms rule on Stephen's form tree, Fill from problems, form-change and
  delete refusals), `FillFromTest` (setting, which values fit, the conversion). Integration `[#79]` × 3: the page
  (new, edit, unanswered only, hidden and unfitting not filled, no code matching, stored as its own, no ancestor
  UUID), the admin (picker, refusals on field save, source type change, save preview, delete and form save, list
  chips), copies and old-format imports; `[N19] guard rail` covers Fill from; `[N16-C]` no longer lists autofill.
  Browser: picker by type, flagged question blocking Save, choice hint; admin UI gate on four screens (light and
  dark). All shown failing on `main`; four mutations (hidden answers filled, choice check off, mismatch not
  flagged, same-type check off) each fail them. Upgrade checked on the dev site: Stephen's two tournaments got
  their three pairs each; a reinstall changes nothing.

## [1.25.0] - 2026-12-11

Public views leave hidden questions out, and the summary page and the email placeholders read answers through
one service (plan Phase 5; note #6, Stephen 2026-12-11).

### Changed
- **One source for what a family sees of an entry** (`site/src/Service/ShownAnswers.php`): the summary page's list
  and table, `[[#list]]`, `[[#table]]`, `[[code]]`, `[[#each]]` and linked-form auto-fill. The summary page and the
  email table now show the same columns and values.
- **Hidden questions are left out** of the summary page, `[[#list]]`, `[[#table]]` and auto-fill; `[[code]]` and
  `[[#each]]` give nothing for them (before: a blank line or column, and the placeholder text itself, e.g.
  `[[bus-company]]`). Hidden is decided from the stored answers when read, so a rule added after answers were
  stored hides them too.
- `[[#table]]`: a column only for questions shown in at least one entry (before: every *Show in results* question).
- Emails show a picked timeslot as its time (`09:00 AM`), as the summary page does (before: `09:00:selected`).
- Summary page: respects **Show in results**, like the email blocks (Stephen, 2026-12-11: "respect it for
  consistency"); before, it listed every question. Every question in the current tournaments has it on.
- Summary page: a question added to the form after the entry was made is listed with "—" (before: left out). A
  typed answer that looks like a time (`12:30`) is no longer shown as `12:30 PM`; only timeslots are.

### Documentation
- `show_in_results`: `DATABASE.md` said it controlled the CSV export, which it never did; it now reads: summary page
  and the two email blocks.

### Tests
- Unit `ShownAnswersTest` (table columns and rows, timeslot text). Integration `[#6] public answers`: summary page,
  `#list`, `#table`, `[[code]]`, `#each`, auto-fill, the page and email table alike, *Show in results* off on both,
  and answers stored before a rule hid them. Shown failing on `main`.

## [1.24.0] - 2026-12-11

Schedule questions with a show rule, and the Schedule Solver follows them (plan Phase 5 step 3b; note #6,
decision 10). Design: `tech_docs/design/dependent-fields.md`.

### Added
- **A schedule question can have a show rule** (e.g. *Arthropods Collection Check In* only when *Will you be
  submitting an Arthropods collection?* is Yes). On the public form it follows the rule like any question.
- **The Schedule Solver follows it:** a team needs an event when one of its students has it *and* the team's
  answers (team entry and self-schedule entry, as the public form decides) show the question. A hidden one gets
  no proposal; its places go to other teams. The grid shows **Not needed** with the rule. A changed answer that
  shows or hides a question makes Apply refuse the reviewed proposal, like any other change.
- **No answer yet means planned, and flagged:** where the question a schedule question depends on is not answered
  (e.g. the team has no self-schedule entry yet), the solver assumes the worst case — the question will be shown
  — and marks the cell **Assumed shown**, naming the unanswered question; the Apply dialog counts these timeslots
  (`ShowRules::plannedVisibility()`).
- **Apply removes a pick the team's answers now hide** (e.g. one stored before the rule was added), recorded in
  the answer history as a *rule* change; the dialog and the result message count them. A hidden question gets
  no *Will not participate* either.
- One decision for "does this team need this event" (`ScheduleSolver::need()`), read by the search, its rule
  check, Apply's plan and the grid (they each worked it out before). Solver `VERSION` 4.

### Fixed
- Summary page, sub-form table: columns follow the form's question order. A column for a question hidden in the
  first entries (show rules: no answer stored) was added at the end. A hidden question is still left out of an
  entry's list and blank in the table.
- On the public form a pick in a hidden schedule question no longer blocks the student's other schedule
  questions ("Blocked by Self-Schedule"); showing the question again blocks them again.

### Tests
- Unit: `need()`; the solver places nothing a rule hides and gives the place to another team; the rule check
  reports such a placement; the apply plan removes hidden picks as rule changes, with no *Will not participate*.
- Integration `[#6][Solver]`: the admin saves a rule on a schedule question; Not needed (with the rule) for a team
  that answered No or has no answer; Apply refused after the answer changed; Apply removes the hidden pick with
  history *rule*; a source on the team form decides for a team without a self-schedule entry; the public submit
  drops a pick for a hidden schedule question. All shown failing on `main`; three mutations each failed it.
- Unit `plannedVisibility()` (assumed where unanswered, chains, sources on the form above).
- Integration: *Assumed shown* for a team without an entry, and through a chain; `[#6] nested rules` — a three-form
  chain (team → student → linked permission) in one request, on the permission page and on a team edit (each
  removal recorded as *rule*); `[#6] summary page` (column order, hidden left out). Browser: the nested chain on the
  page (shown failing with the page ignoring a hidden source).
- Browser: hiding a schedule question unblocks the other question's overlapping slot, showing it blocks again,
  the hidden pick is kept (shown failing with the listener broken, and without the hidden-widget filter).

## [1.23.0] - 2026-12-11

Show a question only for some answers (plan Phase 5 step 3a; note #6). Design: `tech_docs/design/dependent-fields.md`.

### Added
- **Show Only When** (field editor): a question can be shown only when an earlier multiple choice, dropdown or
  checkbox question of its form, or of a form above it, *is* / *is not* / *includes* / *does not include* a choice —
  e.g. a student's *Next school* only for grade 5, a student question only for teams coming by bus. All three parts
  are pickers; stored as `field_config.showWhen` (the question by id). Checkbox questions also offer **matches
  exactly** / **does not match exactly**: pick several choices; shown when the ticked boxes are exactly those.
- A conditional question can be **required**: the requirement applies whenever it is shown (e.g. *Co-Coach Name*,
  required, shown when *Do you have a co-coach?* is Yes).
- **On the public form** the question follows its source live — in its own entry, and in each student entry from
  the team answers on the same page. When the source is a saved entry above (a linked form, a student's edit page)
  the server decides, and the page does not contain that entry's answer. Closed pages show and hide from the saved
  answers. Hiding keeps what was typed until the question shows again.
- **Enforced on the server:** a hidden question is not required, an answer sent for it is dropped without an
  error, and an edit that hides a question removes its saved answer — also in the entries below when a team or
  student edit hides their questions. Each removal is in the answer history as a *rule* change. Option and
  timeslot places a removed answer held are freed.
- **Admin:** a **Conditional** chip in the form's question list (a red **Rule broken** chip, with the reason, for a
  rule that no longer fits); the editor flags a stored rule whose question or choice is gone and blocks Save.
- **Guards**, refused with the questions named: a rule that does not fit; removing or renaming a choice a rule
  uses, or a type change that breaks its condition; moving a question above the one its rule depends on; deleting
  a question other rules depend on; deleting a form when questions outside it depend on its questions.
- Duplicate and definition import point rules at the copied questions; an import whose rule names a question not
  in the file keeps it flagged, with a warning.
- `ShowRules` (site, with its twin `media/js/show-rules.js` and one shared case file) and `ShowRuleCheck` (admin).

### Not yet
- Schedule questions cannot have a show rule until the Schedule Solver follows rules (decision 10, next step).

### Tests
- Unit `ShowRulesTest` on `tests/Unit/show-rule-cases.json` (incl. *matches exactly* as a set, any order); the
  browser suite runs the same cases in the page.
- Integration `[#6]`: submit (hidden required may be empty, hidden answers dropped and not validated, rules per
  student entry and from the team section in the same request); edit (hidden answers removed with *rule* history,
  here and below; a refused edit removes nothing); the page (same-page rules sent, stored-source rules decided on
  the server with the answer not in the page, including a sub-form template under a linked form, whose parent link
  stays empty); admin guards (own rule, choice removal or rename, type change, the
  save preview, reorder, field and form delete, chips); duplicate and import. Shown failing on `main`, and ten
  mutations (each guard and server path broken in the installed copy) each failed the right test.
- Browser: live show/hide per entry and from the team section, typed answers kept, hidden required questions do
  not block Submit, a closed page from saved answers; the field editor pickers, a flagged rule blocking Save,
  removing a rule. Admin UI gate: the field editor with a rule and with a flagged one, the question list's chips.

## [1.22.0] - 2026-12-11

Change history of answers (plan Phase 5 step 2; note #81). Design: `tech_docs/design/value-history.md`.

### Added
- **Answer history.** Every change to a submitted answer is recorded: before, after, when, how (*Public edit
  link*, *Schedule Solver Apply*) and the Joomla user if one was logged in. **No IP addresses.** The first
  answers of an entry are not history; a save that changes nothing records nothing.
- **Submissions view:** a clock button, *Change history (n)*, on every root row, sub-form entry and submitted
  linked form that has changes, opening the list newest first (When · Field · Before · After · By). The
  linked-form values dialog marks changed answers with a **changed** chip and lists them under **History (n)**.
  Admin only; the public site never shows it.
- **Record Answer History** (tournament editor, Settings): Yes by default, and switched on for every existing
  tournament by the update. No stops recording; earlier records stay. Duplicate, export (v4) and import carry the
  setting (a file without it records history); the history itself is not exported. Locked in a hidden tournament.
- **`ValueWriter`** (`site/src/Service`): the one writer of stored answers. Submit, edit and the Schedule
  Solver's Apply use it; write-back, rule clearing and imports (later Phase 5/6 steps) will too.

### Changed
- Schedule Solver Apply records each pick it changes in an existing self-schedule entry as the applying admin's
  change; entries it creates hold first answers, not history.

### Tests
- Unit `ValueWriterGateTest`: any other code that inserts, updates or deletes stored answers fails the suite
  (shown failing on the three writers it replaced: submit, edit, solver Apply).
- Integration `[#81]`: an edit records each changed answer (a first answer has no "before"; a removed one no
  "after"); unchanged saves, refused edits and tracking off record nothing; a logged-in manager's edit records
  the user; deleting the entry deletes its history; the admin history endpoint (newest first, token required) and
  the History button with its count; the setting through the editor, export, import and duplicate; Apply records
  only changed picks of existing entries as `solver` with the admin, nothing for entries it creates or for a
  refused Apply. Each part was broken in turn in the installed copy to see the tests fail.
- Browser: the History buttons, dialog and the values dialog's chip and list; admin UI gate on the history dialog
  (both themes); Record Answer History is locked in a hidden tournament.

### Upgrade
- `sql/updates/mysql/1.22.0.sql` adds `#__regforms_tournaments.track_history` (default 1) and the
  `#__regforms_value_history` table. Recording starts with the first change after the update.

## [1.21.0] - 2026-12-10

Sender per tournament (plan Phase 5 step 1; note #30). Design: `tech_docs/design/tournament-sender.md`.

### Added
- **Sender Name, Reply-To Address and From Address per tournament** (tournament editor, Settings). Every email
  of the tournament uses them — submit, edit, resend, draft test emails. Empty fields use the site's mail
  settings, as before.
- **From is limited to the domains the site sends for**: Registration Forms → Options → Email → **Sender
  domains** (comma-separated), or, when empty, the domain of the site's From email. Another domain is refused on
  save with the way out ("put the address in Reply-To instead"); receiving servers would mark such mail as spam or
  reject it (SPF/DMARC). Reply-To takes any valid address.
- Duplicate copies the sender; definition export is **format v4** with the sender; import takes it, and leaves
  out (with a warning) a From this site cannot send as or an invalid Reply-To. v1–v3 files import with no sender.
- A hidden tournament's sender is locked like its other settings.
- `TournamentSender` (`site/src/Service`): the sender rules and the mailer setup.

### Fixed
- The site's **Reply-To** setting (Global Configuration → Server → Mail) was not applied to the component's
  emails: Joomla's mailer leaves Reply-To to the caller. It is now used when the tournament has none.

### Tests
- Unit `TournamentSenderTest`: allowed domains, From / Reply-To / name checks, resolving tournament vs site values.
- Integration `[#30]`: From, sender name and Reply-To on a submit email and a resend (SMTP sink headers); name
  alone keeps the site's address; a From on another domain and an invalid Reply-To refused; the Sender domains
  option widens it; export v4, import (with the warning for a foreign From; v1 and v3 files without a sender) and
  duplicate; a hidden tournament refuses a sender change. Each part was broken in turn to see the test fail.
- Browser: the sender fields are read-only in a hidden tournament.

### Upgrade
- `sql/updates/mysql/1.21.0.sql` adds the three columns (empty = today's behaviour). For sending through
  Google Workspace, see `tech_docs/EMAIL_SYSTEM.md` ("Sender").

### Documentation
- New `tech_docs/design/`: design notes agreed before a feature is built. First set (plan Phase 5,
  decided 2026-12-10): sender per tournament (#30), answer history (#81), dependent fields (#6), fields
  that use a parent form's answer (#78, #79–80), and invitation links (`invitation-links.md`).
- `SECURITY.md` now states what an invitation link grants: it carries the UUID of the entry it is sent
  for, so its holder can view and edit that entry and, for a sub-form entry, delete it (accepted).

## [1.20.0] - 2026-12-10

Schedule Solver: passing time, block-event clashes, gaps (plan Phase 4 steps 4-6; notes #87-#89).

### Changed
- **Passing time is a rule of the Schedule Solver** (#88): two events of one student, self-scheduled or block,
  are at least the larger of their two passing times apart. Before, it was only a preference, and the proposal
  could leave a student no time to get from one event to the next. The site still only warns families about
  passing time. On the real 2026 entries this costs no placement (536 of 539, proven best).
- **More time between a student's events is preferred** (#89): among equally good schedules, a slot leaving more
  spare time beyond the passing time (up to 30 minutes) comes first, before spreading teams over the slots. On the
  real 2026 entries: 10 back-to-back pairs instead of 141, mean spare time 27.5 minutes instead of 20.9.
- Unplaced cells name passing time in their reason; the rule check reports a pair that is too close with the
  minutes it has and needs. A proposal solved by an earlier version is solved again (`ScheduleSolver::VERSION` 3).
- **A negative passing time is refused** (Stephen, 2026-12-10): the field editor (SCHEDULE fields) and the form
  editor (block events) block Save, and the server and the definition import refuse it with the same message.
  Before, the editors stored it. A negative value stored earlier is listed on the Schedule Solver page and blocks
  Apply; the solver itself counts it as 0 (before, it made the solve fail with HTTP 500 and hid overlapping block
  events; independent review).

### Added
- **Block events that clash** (#87): the Schedule Solver page lists students whose block events overlap or leave
  less than the passing time between them, above the grid. The block schedule sets them, so the solver cannot
  change them (the real 2026 entries have two: both overlaps).

### Known limit
- On harsh synthetic entries (every team in every event, students in two or three events at random times) the hard
  passing rule leaves the search short of the best schedule (about 10 required events in the worst of six runs,
  checked against an external solver without pairings or cutoffs, which those entries do not use); the page says so
  (**Not proven to be the best: up to n more might fit**).

### Tests
- Unit: passing time between a student's events and around block events (each passing time, and the larger one
  counts), the rule check's message, block clashes, the gap preference and its 30-minute cap; random instances now
  carry passing times and the independent rule check tests them (it failed on the previous solver); a negative
  passing time; `ScheduleEvents::passingTimeError`; the exhaustive optimality test now checks the rules on its own instead of through the solver's
  `violations()` (it fails when both forget passing time).
- Integration `[Solver]`: passing time around a block event on the page, and the clash list (both seen failing).
  `[#88]`: a negative passing time refused by the field save, the form save and the import, and blocking Apply when
  stored (each check removed in turn to see it fail).
- Browser: both editors block Save on a negative passing time with the server's wording (seen failing without the
  editor check).

## [1.19.0] - 2026-12-10

The Schedule Solver, ported from Stephen's `schedule-solver` branch (plan Phase 4 step 3; note #86). The five
branch commits are cherry-picked with their authorship; this release reworks them onto main.

### Added
- **Schedule Solver** (admin; **Schedule Solver** in the tournament editor's toolbar). For one self-schedule form
  it proposes a timeslot for every team and SCHEDULE field, from the entries as they are: capacity, no student in
  two events at once (self-schedule events and the block events the student is registered for), team-number
  cutoffs, and paired teams overlapping in the chosen events. SCHEDULE fields that share an event name
  (multi-phase events) are separate columns; non-required fields (marked *optional* in the column header) are
  placed too, but only in time the required ones leave. The grid shows each proposal, the stored pick where it differs, why an event could not be placed, and teams with
  no student registered. Opening it writes nothing.
- **Apply proposal** writes the proposal into the teams' self-schedule entries after a dialog stating what will be
  written (timeslots, picks replaced or cleared, events set to *Will not participate*, new entries). Unchanged
  values are not written; changed entries are marked *edited*; no emails are sent.
- **Schedule Solver settings** in the form-definition editor's schedule configuration: team-number cutoffs,
  team pairings and pairing-overlap events (stored in `schedule_config.solverConfig`).

### Changed (from the branch)
- **Apply is guarded like every admin write:** form token, `core.edit`, refused in a hidden tournament, and run
  under the tournament's lock that public submissions take (`TournamentMutex`, moved out of the site
  `FormModel`). It writes the proposal the admin reviewed (kept in the session with a hash of its inputs) and
  refuses when any input changed meanwhile — before, it re-solved and wrote whatever that produced. The search
  never runs inside the lock. It is a form POST with a message
  instead of a JSON call with `alert()`.
- **Teams follow the rest of the component:** block-event team lists take ranges (`TeamList`; the branch split on
  commas, so `1-15` blocked nobody), team numbers compare as keys (`012` = `12`, also in pairings), test entries
  count only in a draft tournament (before, always), and entries Apply creates under a test entry are test
  entries (before, never). Teams without a number and repeated numbers are named in the warnings.
- **Pairing-overlap events are checkboxes** of the Student Events Field's choices (N9; were a comma-separated text
  box). A stored name that is not a choice is flagged and blocks Save; removing or renaming a choice that is one
  is listed in the field editor's save dialog. Half-filled cutoff and pairing rows, and a team paired with itself,
  block Save (the branch dropped such rows silently); the server refuses them with the same messages
  (`SolverConfig`).
- **Cutoffs are a time of day.** The branch compared the cutoff with the slot's minutes counted from Monday, so
  on slots with a day (`Sat 09:00`) every slot was past any cutoff. A slot may start *at* the latest start time.
- **Apply never overbooks and never guesses.** Places already held by entries the solver does not schedule
  (test entries in a live tournament, teams without a number or entered twice) count against capacity, and a
  timeslot with no capacity set holds one team, and a start time listed twice is one timeslot, as on the site (the
  branch read a missing capacity as unlimited and counted duplicates twice). Apply is not offered, and the server
  refuses it, when the Team Number or Student Events field is not set, was deleted or is on the wrong form, a
  schedule event name is not a choice, the schedule form is not linked directly to the team form, or the solve
  ran out of time: in those cases it would have marked events *Will not participate* or cleared picks. Errors
  other than these refusals are logged with a reference instead of shown.
- With several schedule forms, the solver page links between them (the branch used the first silently); an
  availability-marking form is explained rather than solved.
- Colours follow the admin colour map (status chips, tinted cells on `--rf-admin-*` tokens, light and dark); the
  landing lists only tournaments with a schedule form, with a status chip and a Solve row action.

### Not ported
- The branch's `dialogs.js` id change (`Math.random()*100`, collides): ids now come from a counter
  (`crypto.randomUUID()` needs HTTPS). The `FormModel` autofill-on-edit change is left to the parent-field
  autofill design (#79–80). The `ScheduleValidator` slot-count fix was already on main (1.9.0).

- **A real search** (decided with Stephen). The branch's search never revisited a placement (it was greedy:
  against an exhaustive search on 500 small instances it placed fewer events than possible in 69). Now: the
  greedy pass, then branch and bound (most events placed, required first; lower bound from empty choices and
  capacity, sharpened at the start per event and per team), then a repair pass when the search stops early.
  The page says whether the result is proven best. The budget is in search steps (250,000, about 12 s for 84
  teams), so identical entries give an identical proposal; a 20 s safety stop for slow servers returns the best
  schedule found so far (Apply blocked only when there is none); the lower bounds computed before the search stop
  at a quarter of it (an unfinished one counts 0). The cached proposal is dropped after Apply and when the solver
  changes version. On Stephen's definition with corrected capacities
  and 84 teams, all eight test runs returned the optimum (confirmed with an external solver, CP-SAT); the branch's
  search left 0–12 more events unplaced (7–12 when every team enters every event). Every proposal is checked against an independent rule check before it
  is shown.

### Tests
- Unit `ScheduleSolverTest`: the search against an exhaustive one (400 small instances, proven and equal), the
  repair pass (only adds, valid, never better than the full search); capacity, students, block events, cutoffs (with days), pair overlap, multi-phase and
  optional events, determinism, every rule checked on 300 random instances, the apply plan and its fingerprint,
  the settings messages; the safety stop landing inside the lower bounds at several short clocks, so it is
  exercised on any machine (a slow CI runner found a TypeError there that a fast one never reached).
- Integration `[Solver]`: the proposal (block events, capacity, test entries, teams without a number, nothing
  written on view); Apply and its refusals (no token, no `core.edit`, hidden, changed proposal, lock held: busy);
  draft test entries; the settings save checks and a cutoff applied; the save preview listing a pairing event;
  places held by left-out entries and a slot without a capacity; Apply refused for each unreadable configuration.
  Each guard was removed in turn to see its test fail.
- Browser: the settings rows, checkboxes, flagged non-choice and Save blocked with the server's wording; the
  toolbar link, the Apply dialog and the write; admin UI gate on the solver landing, grid, Apply dialog and the
  settings (light and dark).

## [1.18.0] - 2026-12-10

Schedule event names are picked, not typed (plan Phase 4: N9; note N19 reference R3).

### Changed
- **Event names are dropdowns.** A block event's Full Name and a SCHEDULE field's Full Event Name are chosen from the choices of the Student Events Field set in the form's schedule configuration. Before, they were typed, and a name that did not exactly match a choice silently matched no students (the widget showed nobody; the block event blocked nobody).
- **A name that is not a choice is flagged and blocks Save** — shown as "⚠ name (not a choice)" with a *Not a choice* chip, kept until another is picked. The server refuses such a save too (also while no Student Events Field is set, for a SCHEDULE field or a form with block events).
- **Removing or renaming a choice that a schedule uses** lists those SCHEDULE fields and block events in the field editor's save dialog. They are not changed; afterwards they show as not a choice until fixed. Choices still have no ids — the name is stored as text, so no data changes.
- The field editor's raw JSON configuration is now under a collapsed **Advanced** section.
- The block events' Full Name column is wider (long event names were cut off).

### Tests
- Unit `ScheduleEventsTest` (the save messages).
- Integration `[N9]`: SCHEDULE field and form-definition saves refuse a name that is not a choice, an empty name, and a missing or non-choice Student Events Field (checked against the refs posted in the same save); the save preview lists the schedule fields and block events using a removed or renamed choice, and afterwards the stale schedule field cannot be saved.
- Browser: both dropdowns (choices, flagged stored name, chip, Save blocked with the server's wording, fixed and saved), choices following the selected Student Events Field, a new block event, the collapsed Advanced section; admin UI gate on both flagged screens.

## [1.17.0] - 2026-12-10

Block-event team lists (plan Phase 4: N10, N11, U12).

### Added
- **Team ranges** in block-event timeslots: `1-15, 22, 63-87`. A range is inclusive; anything else is one team id (`12-B` stays a literal), and `012` and `12` are the same team. The list is stored as typed; the student schedule (block-event conflicts) reads the ranges.
- **Registered counts** in the form-definition editor: each block-event timeslot shows "n of m registered" (teams it lists that have a student registered for the event; hover names the rest), and above the rows the event's total and the registered teams that are in no timeslot. Counts follow the field references selected on the page and the lists as typed; test entries count only in a draft tournament.

### Changed
- **A team in two timeslots of one block event is refused** — before, it silently blocked its students twice. Also refused: a range that runs backwards, a range of more than 1000 teams, and a space where a comma belongs. The editor marks the rows and blocks Save as you type; the server refuses the save with the event, team and slots named ("Team 12 is in Oral Argument at 9:00 and 9:30."), and the definition import refuses such a file. Two block events with the same full name are separate events.
- The form-definition save refuses a schedule configuration that is not JSON (it was silently dropped).

### Fixed
- A team with no team number was blocked by every block-event timeslot whose list was empty or ended in a comma.

### Tests
- Unit `TeamListTest` on cases shared with the browser suite (`tests/Unit/team-list-cases.json`), so the editor's parser and the server's cannot drift; Stephen's definition (12 block events) passes the new checks.
- Integration `[N10]` ranges, padding, literals and an empty team number in the schedule data; `[N11]` save and import refusals with the messages; `[U12]` the registrations endpoint (test entries, another tournament's fields, a missing field reference).
- Browser: counts, hover list, summary, rows marked and Save blocked on a duplicate or a backwards range, stored as typed; admin UI gate on the error state.

## [1.16.0] - 2026-12-09

Email recipients are stored by field, not by field code (plan Phase 4, note N19 step R1: no reference works on a plain code alone).

### Changed
- **An email template's recipients are the fields themselves** (stored as field ids). Renaming a field's code, or giving another field that code, no longer changes who an email goes to; before, either made the recipient resolve to nothing and the email silently went to fewer people (or nobody). The editor's field list is unchanged.
- **Renaming a field or form code no longer rewrites recipients** (there is nothing to rewrite). The rename dialog and its refusals now concern email placeholders only.
- Duplicating a tournament and importing a definition point each template's recipients at the **copied** fields.
- **Definition export is format v3** (recipients carry the field's `ref`). v1 and v2 files still import: their recipient field codes are resolved within each template's form and its parent forms.
- A recipient whose field no longer exists (the field was deleted, or an old file named a code that matches nothing) is **kept as a flagged recipient**, never dropped: the template editor shows it with a "Field not found" chip and will not save until it is replaced or removed, the server refuses it too, and no email goes to it meanwhile (logged). Deleting a field lists the templates that send to it.
- The template server-side check now refuses a recipient that is not an email field of the template's form or its parent forms.

### Added
- `script.php` (install/update script, packed by `scripts/package.php`): after every install or update it converts stored recipient codes to field ids. A bare code takes the nearest form's field; `form-code:field` that form's field. Rows that match nothing stay flagged and are listed in the installer messages and the Joomla log. Repeatable.
- `RecipientFields` (`site/src/Service`): the one place that reads and writes recipient rows.
- `tech_docs/MAINTENANCE.md` "References to fields, forms and options": configuration that points at a field, form or option stores its id and gets a selector; how to carry such a reference through duplicate, import and delete checks.

### Tests
- Unit `RecipientFieldsTest` (decode/encode, bare and prefixed code resolution, flagged rows, remap).
- Integration `[N19]`: a flagged, deleted or foreign-tournament recipient sends nothing and a resend says so; the template editor refuses a text field, another tournament's field, a child form's field, a flagged row and a code; a v2 export imports with its codes resolved (and an unmatched code flagged with a warning); guard rail — after renaming field codes, recipients and schedule references resolve in the original, a duplicate and an import. `[B5]` compares every template's recipients between source, duplicate and import.
- Browser: flagged recipients show a chip and block Save until replaced or removed; the admin UI gate covers that state.

### Upgrade
- The recipients of existing templates are converted when this version is installed over an older one. Check the installer messages for rows listed as matching no field.

## [1.15.0] - 2026-12-09

Hidden tournaments locked in the admin (plan Phase 9d; note N20).

### Added
- **A hidden tournament cannot be changed or deleted in the admin** until its status changes (N20).
  - The server refuses every write: editor saves, the Tournaments list Delete, field/form reorder, field,
    template, form and entry deletes, template duplicate, Delete test entries. The message says to change
    the status first.
  - The way out is a save that changes only the status. Saving another change with it is refused, and
    the message names that change.
  - The editors open read-only: a notice at the top, inputs disabled (Status stays editable in the
    tournament editor), no Add / Delete / Duplicate / drag, row links read **View**, and toolbar Close
    only in the form, field and email template editors. The Submissions view has no Delete.
  - Still allowed: viewing, CSV and definition export, Duplicate (a new draft), import.
  - Rules: `tech_docs/ADMIN.md` ("Hidden tournaments"), `tech_docs/SECURITY.md` ("Tournament status").

### Fixed
- Deleting an email template reported success even when the delete failed.

### Tests
- Unit `TournamentLockGateTest`: fails on an admin write task (own or inherited) without the lock, on a
  definition table whose `store()`/`delete()` skips it, and on a caller missing the import.
- Integration `[N20]`: 17 write paths refused while hidden with the data unchanged; exports and Duplicate
  allowed; the status-only save unlocks, after which all 17 go through.
- Browser: the read-only editors, Submissions without Delete, and unlocking by status. Admin UI gate:
  the four editors of a hidden tournament (15 screens).

## [1.14.0] - 2026-12-09

Save behaviour of the admin editors (plan Phase 9c; notes N16, N19).

### Added
- **Save buttons react to changes** (N16, layer A). In the tournament, form definition, field and email
  template editors:
  - Save and Save & Close are enabled only when something changed. A clean form shows them dimmed with
    *No changes to save*, and reverting an edit makes the form clean again.
  - Changes made in JavaScript count too: options, timeslots, block events, recipients, and the
    rich-text body.
  - A form redisplayed after a rejected save starts with Save enabled.
- **Unsaved changes are no longer lost silently.** Leaving an editor with unsaved changes asks first:
  links on the page, reload or back, Duplicate, Delete test entries. Close still discards without
  asking. Rules: `tech_docs/ADMIN.md`, "Saving".
- **Renaming a field or form code keeps the emails working** (N19). The email placeholders and recipients
  that use the code are rewritten in every template of the tournament: subjects, bodies, and placeholders
  inside links (`href="[[…]]"`, `mailto:`, `#linkedFormURL`).
  - A bare placeholder whose code is shared along the form chain (e.g. `team-number` on both the team and
    the student form) is not changed. It is listed for you to check instead.
  - A rename onto a code that an existing placeholder or recipient would then pick up is refused, naming
    the template.
  - Rules: `tech_docs/EMAIL_SYSTEM.md`, "Renaming codes".
- **Edits that affect saved data or links are explained before they are saved** (N16, layer C). The
  field, form definition and tournament editors show a dialog first (*Save anyway* / *Cancel*) when the
  save would:
  - rename a code (what gets rewritten, what to check by hand, which linked-form autofill changes);
  - remove choices that saved answers use (counts per choice);
  - change the type of a field that has answers;
  - change the tournament's URL slug (every link already sent stops working);
  - move the tournament to Closed or Hidden.

### Tests
- Integration `[N19]` (renames: rewrite, end-to-end email after renames, shared codes, refusals,
  duplicated tournament) and `[N16-C]` (every preview, plus the consequences it states: a removed choice
  and a changed type refuse an edit that keeps the old answer; an old slug's links return 404).
- Browser: save state per editor (load, edit, revert, JS-built payloads, TinyMCE, rejected save, new
  record), leave prompts, and the impact dialog (refusal, Cancel, Save anyway) in the field, form and
  tournament editors. Admin UI gate: the open impact dialog (11 screens).

### Changes
- Email placeholders have one definition, `site/src/Service/Placeholders.php`. The email sender, the
  template editor's validation and the admin reference checks all use it; how placeholders resolve is
  unchanged.

## [1.13.0] - 2026-12-09

Admin UX round 2 (plan Phase 9a; notes N13–N17).

### Changes
- **Styling lives in the stylesheets** (N17). Templates and scripts no longer write styles: the 24 inline
  `style="…"` attributes and 21 JavaScript style writes are now classes. Rules: `tech_docs/MAINTENANCE.md`
  ("Styling").
  - Show/hide uses one class, `.regforms-hidden`, defined once in `vars.css` (it was defined twice, in
    `admin-submissions.css` and `form-builder.css`, and absent on the field editor and the public form).
  - Fixed widths of the timeslot and option-capacity inputs, the recipients Actions column and the image
    field are classes; the dragged option row uses the `dragging` class like the field and form rows.
  - The form tree's indent is `--rf-depth` on each row, the margin is in `form-builder.css`.
  - The self-schedule legend swatches use one class per slot state, coloured by the same token as the slot.
  - Nothing else looks different (every element on ten admin screens and two public pages measured
    before/after, light and dark). One intended change: in a block event's timeslot rows, Time and Day
    had widths in `form-builder.css` that never applied (Bootstrap's `.form-control` width won), so the
    three inputs were equal thirds. They are now 140 px and 120 px, and Team IDs takes the rest of the row.
- The field editor's and email template editor's scripts moved out of their templates into
  `media/js/formfield-editor.js` and `media/js/emailtemplate-editor.js`. Page data comes through
  `addScriptOptions()`; the buttons no longer use `onclick` attributes. A template override of these two
  editors that called `addOptionRow()`, `togglePastePanel()`, `importPastedOptions()`,
  `sortOptionsAlphabetically()` or `addRecipientRow()` must bind its buttons to the new ids instead
  (`addOptionBtn`, `sortOptionsBtn`, `togglePasteBtn`, `pasteReplaceBtn`, `pasteAppendBtn`,
  `pasteCancelBtn`, `addRecipientBtn`).
- **One row design for the lists** (N15). Form Fields, Email Templates and the tournament's form tree use
  the same card rows: [drag handle] [kind] [title] [state] [actions] (`tech_docs/ADMIN.md`, "Lists of
  items").
  - Email templates are no longer a table. Each row shows **On Submit** / **On Edit**, the subject, and
    **Enabled** / **Disabled** (was Yes/No under an Enabled header).
  - Field rows show the type's name (Multiple Choice, Grid (Radio)) instead of the stored constant
    (`MULTIPLE_CHOICE`); email rows show the event's name instead of `on_submit` / `on_edit`.
  - Removed `RegformsHelper::getFieldTypes()`: an unused second list of field types that had fallen behind
    (no Number, Phone, Rank or Schedule). The list is `FormfieldModel::getFieldTypes()`.
- **Shorter placeholder buttons in the email template editor** (N13). Parent and ancestor field buttons
  show the field code alone (`coach-email`, was `team:coach-email`); `#list`, `#table` and `#each` drop the
  form code. The section heading already names the form. `#linkedFormURL:<code>` is unchanged. What a
  button inserts or copies is unchanged (`[[team:coach-email]]`), and its tooltip now starts with that
  exact placeholder.

### Added
- **Delete a form** (N14) from the tournament editor's form tree (trash on each row, `core.delete`).
  - The dialog says what goes: the form and the forms beneath it, their fields and email templates, and
    their entries with all answers (test entries counted apart).
  - It lists the references from other forms that will stop working: schedule field references, and
    email placeholders that name a deleted form.
  - **Delete permanently** is enabled only when the form's title is typed exactly; the server checks the
    typed title too.
  - Refused while the tournament is **Hidden**: hidden tournaments are locked in the admin (new
    `TournamentLock`; the other admin write paths follow in a later release).
  - Rules: `tech_docs/ADMIN.md`, "Deleting forms and fields".
- **Deleting a field lists the references that would break** (schedule field references, placeholders,
  recipients) in its second confirmation. That confirmation now also appears for a field without saved
  answers when something refers to it.

### Fixed
- **A placeholder click could be lost** in the email template editor. Pressing the mouse on a placeholder
  button near the edge of the window focused the button, the page scrolled it into view, and the release
  landed beside it, so nothing was inserted. The buttons no longer take the focus on a mouse press, which
  also keeps the cursor in the subject or body.
- **Pasting block-event timeslots kept text only up to the first `"`** (form definition → schedule
  configuration → Paste from Spreadsheet, and rows added there). The rest of the Team IDs or Day text was
  parsed as HTML, so pasted markup ran in the admin page. Values are now set as text, as the field
  editor's paste panels already did. A browser test checks all three paste panels.

### Tests
- `tests/Unit/NoInlineStyleTest.php`: fails on any inline style outside the documented exceptions (HTML
  email markup). `CssTokensTest` also checks that each legend swatch class matches its slot state's token.
- Browser tests: the three lists share the row design and row height, chips are words; email template
  Duplicate and Delete from the rows (they had no test); placeholder labels, tooltips, insert and copy,
  for parent and ancestor sections too; the delete-form dialog (contents, typed title, hidden refusal).
- Integration tests `[N14]`: delete a leaf form and a form with children and entries (the delete
  matches the preview), refusals (wrong title, hidden tournament, no `core.delete`, GET), and field
  delete references. The admin UI gate covers the open delete-form dialog (ten screens). `TEST_FILTER=<regex>` runs a subset of the suite.


Admin colours and actions (plan Phase 8). The rules are in `tech_docs/ADMIN.md` ("Colours and actions").

### Changes
- **The admin follows Atum's colours in light and dark.** Every text, button border and icon on the
  component's admin screens now meets WCAG contrast (4.5:1 text, 3:1 borders and icons). Before, dark
  mode had near-invisible navy buttons (Edit, View Summary, Paste from Spreadsheet: 1.4:1) and a white
  paste panel with white text. In light mode the yellow "+ Linked" button was 1.7:1. Component colours
  are `--rf-admin-*` tokens in `vars.css` that alias Atum's own variables, so an administrator's Atum
  colour settings carry through.
- **One colour, one meaning.**
  - Solid blue marks the main action of each section, usually its Add button: Add Root Form, Add Block
    Event, Add Field, Add Email Template, Add Option, Add Timeslot, Add Recipient, Replace in a paste
    panel, Export CSV.
  - Every other action is a grey outline; delete/remove is a red outline. "Add" is no longer green.
  - The toolbar is unchanged.
- **Badges are chips:** pill-shaped and filled, so they no longer look like buttons.
  - Green = done/live (Open, Submitted, 2/2, Yes).
  - Amber = pending (Draft, Test, 1/2, Not submitted).
  - Light grey = inactive (Closed, No) or a plain label (Root/Sub-form/Linked, field type, Required, Max N,
    email event).
  - Hollow = Hidden.
  - "Required" and "Not submitted" are no longer red. The chip text is centred on its capitals.
- **One wording and one icon per action.**
  - Delete/remove is a trash icon everywhere: it was "Delete", "Remove", "×" or a trash icon depending on
    the screen. The tooltip says what it deletes.
  - Edit is a pencil icon.
  - "+ Sub-form" / "+ Linked" are now **Add Sub-form** / **Add Linked Form**.
  - The options paste panel's "Import (Replace)" / "Import (Append)" are now **Replace** / **Append**,
    like the timeslot panels; all three keep the upload/plus icons.
  - Paste from Spreadsheet has a clipboard icon (it had the copy icon).
- **One size per placement.**
  - All buttons in page content are the small size: Add Field and Add Root Form were larger, the
    tournaments list's copy-URL button smaller.
  - Icon-only buttons are squares of the same height.
  - Option rows are as compact as the timeslot rows.
  - Dialog buttons keep the normal size, with Cancel/Close first and the action last.
- **Rows are vertically centred** where text, chips and buttons share a row: the submissions tables and
  the tournaments list were top-aligned. Action buttons in a table cell no longer wrap onto two lines.
- The submissions picker shows the **Hidden** status correctly (it fell back to the Draft colour) and uses
  the translated status labels with their tooltips.

### Fixed
- Two icons never showed: Sort A–Z used `icon-arrow-down-a-z`, and View Summary / Form Link used
  `icon-external-link`. Neither exists in Joomla 5. The new-tab buttons show Atum's own new-tab glyph;
  Sort A–Z is text only.

### Added
- `media/css/admin.css` (asset `com_regforms.admin`), loaded on every admin screen.
- Tests: `tests/Unit/AdminUiTest.php` (no colour classes outside the map, no inline colours) and the
  browser gate `tests/browser/admin-ui.cjs` (contrast, row alignment and sizes on nine admin screens in
  Atum light and dark; new admin screens are added to it).
- Upgrades never delete files; nothing was removed in this release.

## [1.11.1] - 2026-12-09

### Fixed
- **The component no longer changes the admin and site templates' colours** (plan Phase 8, task 1). `vars.css` declared unprefixed CSS variables (`--success`, `--danger`, `--error`, `--border`, `--btn-bg`, …) that Atum and Cassiopeia also use, so on every page that loads it the template's own green and red buttons and badges took the public form's lighter colours (white on `#22c55e`: 2.3:1). All component tokens are now named `--rf-*` (`--bg` → `--rf-bg`, `--schedule-blocked` → `--rf-schedule-blocked`, …); stylesheets, the schedule widget's token reads and the field editor's inline drag-handle colour use the new names. Visible change: success/danger buttons and badges in the admin (Add Field, Add Option, Submitted, Open, Required, …) and on the public site now show the template's own colours. The component's own colours are unchanged, with one correction: on the public site in light mode Cassiopeia's `--success` and `--danger` had been overriding ours (it loads later), so the summary page's Delete button and "submitted" status were showing Cassiopeia's `#a51f18` / `#448344`. The light `--rf-danger` / `--rf-success` values are now those colours, so the public pages look exactly as before (the old `#d9534f` / `#22c55e` were only ever visible through the admin override, and white on `#d9534f` fails WCAG AA).
- Anyone with a template override or custom CSS that reads the old token names (`var(--accent)`, `var(--text)`, …) must switch to the `--rf-` names.

## [1.11.0] - 2026-12-08

Small features and clean-ups from the working-notes backlog (notes #7, #34, #68, #77; requests U2, U4, U5).

### Added
- **Saving takes you to the summary page** (notes #77). After a successful submit or edit the page opens the saved entry's summary — the new registration's own summary, a linked form's own summary, or the parent's when you came from there — instead of a "Thank you … you may close this page" message. If an email could not be sent, the dialog explaining it comes first. (Ported from the `future-enhancements` branch; its 3-second countdown was dropped.)
- **Copy button beside every email-template placeholder** (notes #7). Clicking the placeholder still inserts it; the new button copies it to the clipboard (`[[#each:…]]` blocks keep their line breaks).
- **Sortable submissions table** (U4). Click a column header in the admin Submissions view to sort ascending / descending / original order. Numbers sort naturally (9 < 10 < 100), blanks go last, **Linked sorts by the ratio completed ÷ total** (so 1/2 comes before 3/4 and 2/2, whatever the totals), expanded rows stay under their parent, and the sort is kept in the URL (`#sort=2.asc`) so a reload keeps it. Filtering is not part of this change.

### Changes
- **Linked column first** (U5). In the admin Submissions view the Linked badge is now the first column after the expand toggle, in the root table and in the nested sub-form tables.
- **Readable AJAX errors** (notes #77). `RegForms.parseJsonResponse` reads the response as text first, and every `fetch` in the public and admin JavaScript now goes through it (the submit form, the schedule widget, the summary page's Resend and Delete, the admin builder, field and email-template actions, and the admin submissions view). A server error page or a login redirect now shows "HTTP 500: <page title>" or "Expected a JSON response but received: <page title>" instead of "Unexpected token <". `form-app.js`, `form-builder.js` and `admin-submissions.js` declare `fetch-utils.js` as a dependency.
- **Self-schedule timeline fits its content** (U2). With a horizontal scrollbar showing (narrow screens, or a long day) the timeline grew a vertical scrollbar and cut off the last row of slots. The widget now grows by exactly the missing height, also when the window is resized.
- **Schedule widget colours come from `vars.css`** (notes #68). The slot, passing-time, busy-block and "Select" row colours were hex literals in `schedule-timeline.js`; they are now CSS variables with dark-mode values (new tokens `--schedule-blocked-border`, `--schedule-disabled-text`, `--schedule-full-border`, `--schedule-open-border`, `--schedule-passing-slot-bg`, `--schedule-passing-band`, `--schedule-passing-band-border`, `--schedule-select-row-bg`), and the DayPilot grid, headers and lines follow `--bg`, `--surface`, `--border` and `--text`. Light mode looks the same apart from slightly different greys in the grid; dark mode now has a dark grid instead of white cells with dark text on them. A missing token is an error in the console rather than silent default colours.
- **Summary tables and loading screen restyled** (notes #34). Tables use the page font at a readable size, a header row in `--accent`, the first column as plain bold text instead of another header colour, and the theme's zebra and hover colours; "Linked Forms" no longer looks like a page title. The loading overlay's message was unreadable in dark mode (dark text on `--bg`) and is now `--text` at a normal size. The stylesheet is `summary.css` (was `roster.css`); `--roster-primary` and `--roster-primary-hover` are gone from `vars.css` (the table header uses `--accent`).

### Removed
- **The roster view** (notes #34): `/registration/<slug>/roster?team=<uuid>`, its template, view, menu item type ("Team Roster") and `FormModel::getRosterData()`. It had been replaced by the summary page (`?edit=<uuid>`) and failed with an error on every request. The old URL is now a 404. A menu item of the "Team Roster" type, if one was created, must be removed.
- Upgrades never delete files: after updating, the old `media/com_regforms/css/roster.css`, `components/com_regforms/src/View/Roster/` and `components/com_regforms/tmpl/roster/` stay on disk and can be deleted; nothing loads them.

## [1.10.0] - 2026-12-08

Tournament status on the public site (notes N3, N4, B8, #90). The rules are in
`tech_docs/SECURITY.md` ("Tournament status").

### Added
- **Draft test mode** (B8): logged-in managers can use a draft tournament's forms fully — submit, linked forms, fields filled from the parent, schedule widgets, summary actions — so a tournament can be tested end to end before it opens. Emails are sent as normal, BCC list included. The page says "Draft — test mode: entries you submit are saved as test entries and emails are sent." These manager writes must carry the session's CSRF token (`X-CSRF-Token`); the public still gets 404 and cannot write. Managers are exempt from the per-IP write limit.
- **Test entries**: submissions made in draft are flagged (`is_test`), and entries later added under them inherit the flag. The admin Submissions view shows a **Test** badge; the tournament editor has a **Delete test entries (n)** button; saving a tournament as Open/Closed/Hidden while test entries remain shows a warning (their emailed links now reach a live tournament). The CSV export gets a first **Test entry** column ("Yes" on rows built from a test entry) only when the exported rows include test entries.
- **Admin delete**: a Delete button on every entry in the Submissions view (root registrations, sub-form entries, linked forms; any status; `core.delete`). The confirmation lists what will be removed ("1 × Team Registration, 3 × Student, …"); the entry is deleted with everything under it. Public delete (sub-form entries only) uses the same code, `SubmissionTree`.
- **`hidden` tournament status** (N4), for finished tournaments: every public page, summary and JSON endpoint returns 404 / is refused, for managers too (admins use the admin views). Database update `1.10.0.sql` adds the value to the `status` ENUM (and the `is_test` column); the tournaments list shows it as a dark badge.

### Changes
- **Closed tournaments show the form read-only** (N3). Root, edit and linked-form pages used to replace the form with a notice. They now show the notice ("Registration is closed — entries can be viewed but not changed") above the questions, rendered disabled with their stored values; the self-schedule widget shows the stored selection and its slots cannot be clicked. No Submit, Add or Remove buttons; edit pages get a Back button instead of Cancel. Disabled fields get a shaded background so they read as read-only; RANK lists show the stored order and cannot be dragged.
- **Draft forms no longer look live but fail on Submit** (B8): managers used to get a live-looking form that the server then rejected; see *Draft test mode* above. The schedule data endpoint now serves draft tournaments to managers (it refused them, so the widget could not load).
- **Summary pages always link to each entry** (N3, #90). The button says **View/Edit** while the tournament accepts changes (open, or draft test mode) and **View** when it is closed, opening the read-only form. Closed summaries used to hide the buttons entirely. Resend, Delete and Add appear only when changes are accepted; closed and test-mode summaries show the same notice as the form pages.
- **Status help in the admin** (U1). The tournament editor lists what each status does on the public site under the Status field, and the status badges in the tournaments list carry the same text as a tooltip (one set of language strings, `COM_REGFORMS_STATUS_*_DESC`). Status labels in the list are now translated (were `ucfirst()` of the stored value).
- **Status rules live in one place**: `site/src/Service/TournamentStatus.php` decides visibility, display mode (live / test / locked), writes and resend for every site page and endpoint, replacing nine scattered string comparisons. Unknown statuses fail closed (404, no writes).

## [1.9.1] - 2026-12-08

Fixes and small admin changes from the working-notes backlog.

### Fixes
- **Editing no longer shows your own limited option as Full** (notes #76). The edit page counted the edited submission's own answer against the option limit, so the holder of the last `S` saw it struck through. Counts now exclude the edited submission, matching the server-side check.
- **Passing-time overlaps are shown in the self-schedule widget** (notes #73). A slot overlapping a student's block-event passing time was tagged `warning`, a state the widget does not define, so neither the "Overlapping Passing-time" colour nor its tooltip ever appeared. Such slots now use the `passing` state, and selecting one shows a text warning under the widget ("Selected time 9:40 AM overlaps passing time for: <student> (<event>)"). The slot stays selectable.
- **Form definition Close returns to its tournament** (notes #10). Close/Cancel read `tournament_id` only from the URL, which edit links do not carry, so it always landed on the Tournaments list. It now falls back to the form's own tournament, and runs Joomla's standard cancel (token check, edit-session cleanup) first.
- **Field and email template Close also run Joomla's standard cancel** (token check, edit-session cleanup) before returning to the form definition. Previously, after a rejected Save, reopening the editor by its page URL (browser Back, reload) still showed the rejected input instead of the stored values.
- **Field editor no longer jumps to the last option on load** (notes #36). Every option row took focus as it was created, so opening a choice field scrolled to its last option. Only the Add Option button focuses the new row now.
- **Tournaments list: the Submissions count opens that tournament's submissions** (N5). The link passed `filter[tournament_id]`, which the Submissions view does not read (and the router dropped), so it opened the tournament picker.
- **Block-event paste panel shows the right column order** (notes #69). The hint and example said Day, Time, Teams; the parser reads Time, Teams, Day.

### Changes
- **Schedule widget files renamed** (N6): `schedule-mobiscroll.js`/`.css` → `schedule-timeline.js`/`.css`, asset names `com_regforms.schedule-timeline`. The widget is built on DayPilot, not Mobiscroll. Upgrading leaves the old `schedule-mobiscroll.*` files in `media/com_regforms/` (Joomla does not delete them); nothing loads them and they can be deleted.
- **Schedule configuration is collapsible, collapsed by default** (N2) in the form definition editor. Enabling the schedule opens it; a field inside that fails browser validation opens it so the error is visible.
- **Linked-form values dialog has a View/Edit button** (notes #46) in the admin Submissions view, opening the linked submission's public summary page (new tab), where it can be edited.
- **Tournaments list: the public URL is a link** (notes #31, N1), opening the registration page in a new tab; the copy button stays.
- **Removed the commented-out "(n left)" option markup** (notes #26) from the multiple-choice, checkbox and dropdown templates, with the unused `.optionRemaining` CSS. It was an HTML comment, so PHP still rendered it and every option's remaining count was readable in the page source.

## [1.9.0] - 2026-12-07

Security and correctness fixes from the December 2026 audit. The access model these changes
enforce is documented in `tech_docs/SECURITY.md`.

### Security
- **Child links no longer reveal their parent.** `?edit_form=<uuid>` pages no longer put the parent submission's UUID in `RegFormsConfig`; the schedule widget sends `edit_uuid` and the server resolves the parent. Previously a permission-slip link could be used to reach (view, edit, delete) the whole team registration.
- **Server checks that IDs in a request belong together**: form ∈ tournament, each answered field ∈ that form, parent submission ∈ the form's parent form (same tournament). Submissions into draft/closed tournaments via another tournament's ID, answers to foreign fields, and attaching entries to arbitrary submissions are rejected.
- Submission UUIDs must be RFC 4122 UUIDs (blocks stored XSS via client-chosen UUIDs); server-generated UUIDs now use `random_bytes()` instead of `mt_rand()`.
- Edits require an `open` tournament (were allowed in `draft`); public delete is limited to sub-form entries.
- Draft tournaments return 404 on the public site (except for users with `core.manage`); closed tournaments show a "registration is closed" notice instead of the form (summaries stay readable).
- Linked-form pages (`?linked_to=…&form=…`) only accept a form that is a child of the linked submission's form.
- Removed the unused `form.getStructure` endpoint (exposed any form's parent-chain values).
- Database-backed rate limits (`#__regforms_throttle`): 60 submit/update/delete per IP per hour, 20 resends per IP per hour, one resend per submission per 60 s (replaces the session-based 2 s cooldown, which did not limit clients without cookies). Write endpoints are POST-only.
- Optional captcha for new registrations (Options → Captcha; any Joomla captcha provider plugin). A configured-but-missing plugin shows "temporarily unavailable" and is logged.
- Unexpected errors return a generic message with a log reference (`administrator/logs/com_regforms.php`) instead of SQL/exception text.
- CSV export neutralises spreadsheet formulas (`=`, `@`, and `+`/`-` unless a plain number/phone).
- Escaped remaining unescaped admin output (submission detail view, tournaments list, submissions list); inline JSON in `<script>` uses `JSON_HEX_*` flags; schedule timeslot rows in the field editor no longer build HTML from pasted text.
- Added `access.xml` / `config.xml` (component permissions + Options); admin AJAX actions check `core.create` / `core.edit` / `core.delete`.

### Fixes
- **Single-select schedule capacity is enforced** (slot usage counted under `Mon 09:00:selected` never matched) — cherry-picked `e835a7c` from `schedule-limit-fix`.
- **Availability schedules ignore capacity** (a slot marked by one team, in any state, used to block every other team). Selections are validated per variant (allowed states; single-select = one slot). Timeslot capacity `0` now means unlimited, as documented.
- **Option limits apply on edit**, excluding the edited submission's own answer.
- **Capacity checks cannot be raced**: option and timeslot limits are checked and written under a per-tournament `GET_LOCK` (24 concurrent submissions previously stored 5 entries against a limit of 1).
- **GRID / CHECKBOX_GRID submissions work**: each row was sent as a separate answer for the same field and the insert failed on the `(submission_id, field_id)` unique key. Grids now send one value (`Row: Column | Row: Column`) and are pre-filled on edit.
- Server-side validation: required fields, email/phone/number(min/max)/date/time formats, choices, grid rows/columns, 10,000-char cap; sub-form `max_instances` and one linked submission per parent are enforced.
- Email failures are reported: submit/edit succeed with a `warnings` dialog; resend fails with the reason (send error or no valid recipient) instead of "Email sent successfully."; invalid recipient addresses are skipped and logged.
- **Tournament Duplicate button works** (the `tournament.duplicate` task did not exist; the click silently reloaded the page). Duplicate and import remap `schedule_config.fieldRefs` to the copied fields and run in one transaction; export format v2 carries field refs (v1 imports warn). Import defaults fixed (`max_instances` 1, `show_in_results` 1, `enabled` 1).
- Deleting a field with saved answers requires a second confirmation stating how many answers will be permanently deleted (the old prompt said they would be "orphaned").
- Field codes must be unique per form and form codes per tournament; tournament slugs are sanitised and must be unique.
- `schedule-mobiscroll.js`: fixed `=` vs `===` in `restoreSelection()`, removed debug `console.log`.
- Prefill no longer keys answers by field label (labels could collide with field codes).

### Fixes from the independent review of this release
- **Email placeholder injection**: submitted values echoed by `[[#each]]`/`[[#table]]`/`[[#list]]` were re-scanned for `[[placeholders]]`, so a child-link holder could have ancestor fields (e.g. `[[coach-email]]`) sent to their own address. Values now have `[`/`]` encoded.
- Sub-form entries added on a `?linked_to=` page are attached to the submission being created (were attached to the linked-to parent; with the new ownership checks such forms could not be submitted at all).
- Edits re-validate capacity only for newly added options/timeslots, so a holder of an overfilled option (limit lowered by an admin) can still edit other answers.
- Schedule data is not served for draft tournaments; digits-only tournament slugs are rejected and only digits-only values are treated as IDs (`/registration/2.0` used to load tournament 2); NUMBER inputs use `step="any"` with float min/max, matching the server; sub-form titles are set with `textContent`; a failing `RELEASE_LOCK` no longer masks the original error.
- `[[#list:ParentCode]]` shows the parent form's own values (showed the child's value when both forms had a field with the same code).
- Option capacity limits apply to MULTIPLE_CHOICE / CHECKBOX / LIST only; the field editor no longer saves limits for RANK (a ranking contains every option, so limits never applied).

### Maintenance
- Manifest version aligned to 1.9.0 (was 1.1.0); schema update `sql/updates/mysql/1.9.0.sql`.
- Removed unused `media/js/schedule.js`; moved DayPilot sources to `vendor/daypilot/` (with README on the local modification); `media/js/daypilot-scheduler.min.js` is now actually minified (`scripts/build-daypilot.sh`, 249 KB → 104 KB).
- Added `scripts/package.php`, `.gitignore`, removed committed `.DS_Store` files.
- Removed the unused `#__regforms_form_templates` table (dropped by the 1.9.0 schema update; nothing read or wrote it).
- Added tests: PHPUnit unit tests, HTTP integration tests and Playwright browser tests (`tests/README.md`).
- Docs: new `tech_docs/SECURITY.md`; updated endpoint table, schema (7 tables), data flow, admin and maintenance docs.

## [1.8.3] - 2026-04-14

### Fix CSV export error and surface child submission timestamps
- `SubmissionsModel::exportTournamentCsv()` selected `s.updated` which does not exist; changed to `s.modified` (matches schema)
- `buildLinkedFormStatus()` now returns `created`/`modified` for the linked submission
- Admin submissions accordion: nested sub-form table now includes Created/Modified columns; linked-forms list shows the submission's created/modified dates

### Constrain summary sub-form table to parent width
- Added `table-layout: fixed` and `overflow-wrap: anywhere` to `.summary-section .responsive-table` in `media/css/form.css`
- Tables now fit their container with equal-width columns and wrap long unbreakable strings (e.g. email addresses) instead of overflowing the window

### Documentation
- Updated all tech docs to reflect changes from v1.4.0–v1.8.3
- Added EmailService/ScheduleValidator service extraction, DayPilot schedule timeline, tournament export/import, CSS vars/dark mode, CSRF removal from frontend, linked form redirect, accessibility improvements, Cache-Control headers, and security hardening to docs
- Added tournament export/import and linked form redirect data flow diagrams
- Added schedule field state system refactor (4-type state model, per-variant state definitions, exclusive SELECTED rotation, cross_blocked same-student scoping, area overlays, summary display formatting)

## [1.8.2] - 2026-04-12

### Remove CSRF token checks from public frontend endpoints
- Removed `checkToken()` calls from all site FormController methods (submit, update, delete, resendEmail)
- Removed token from JS config in `default.php`, `default_summary.php`, and `roster/default.php` templates
- Removed `X-CSRF-Token` header and token body params from all frontend fetch calls
- Fixes "Unexpected token '<'" JSON parse error when users submit after their session expires

## [1.8.1] - 2026-04-08

### Disable SiteGround Dynamic Cache for all component responses
- Added `Cache-Control: no-cache, no-store, must-revalidate` header to all controller response points (AJAX endpoints, HTML views, file downloads)
- Prevents SiteGround's Dynamic Cache from serving stale data after form/field/submission edits

## [1.8.0] - 2026-04-08

### Fix ReferenceError for dialog functions on summary and roster pages
- Inline scripts in `default_summary.php` and `roster/default.php` called `constructSubmitDialog`, `openErrorDialog`, and `loadingScreen` as bare globals, but they are namespaced under `RegForms.Dialogs`
- Added destructuring of `RegForms.Dialogs` in both templates to resolve the references
- Exported `constructDialog` from `dialogs.js` so the summary page's `showSuccessDialog` can use it

### Fix case-sensitivity issue on Linux production servers
- Renamed all multi-word MVC classes to use Joomla's `ucfirst()` convention: `FormDefinition` → `Formdefinition`, `FormField` → `Formfield`, `EmailTemplate` → `Emailtemplate`
- Affects Controller, Model, Table, and View classes/files/directories
- Fixes "Invalid controller class: formdefinition" error on case-sensitive filesystems (Linux)

### Schedule timeslot field order
- Moved "Day" field to the end of timeslot rows in both the form definition editor (block events) and schedule field definition editor
- Paste from Spreadsheet now expects columns in order: Time, Teams/Capacity, Day (instead of Day, Time, Teams/Capacity)
- Paste supports 1 or 2 columns, leaving missing columns blank

### Tournament Export/Import
- **Export JSON** — toolbar button on tournament edit page downloads the full tournament definition (tournament settings, all form definitions, fields, and email templates) as a `.json` file
- **Import JSON** — toolbar button on tournaments list page opens a file picker to upload a previously exported `.json` file, creating a new tournament in `draft` status with all form definitions, fields, and email templates reconstructed
- Export preserves the full form tree hierarchy (parent/child relationships via index references) and all field configuration (options, validation rules, field_config, schedule_config)
- Import auto-appends "(Import)" to the title and ensures a unique slug; always imports as draft status
- Submissions are not included in export/import — only the tournament structure definition

## [1.7.1] - 2026-04-11

### Fix: `cross_blocked` state incorrectly disabling when affected by multiple widgets
- `cross_blocked` update previously only checked against the changed events when deciding whether to add or remove the state. When multiple widgets affected the same one, this could result in an event being un-blocked by one change when it should still be blocked by a different widget's event.
- It now checks against all events from all widgets with any of the same students, setting the blocked state when any of them is selected.
- This was a quick-and-dirty fix - it is extremely inefficient to compare every single event. Should be updated to track all selected events for each student, only comparing against that list. (maybe use a set on each widget to track other selected events, and update them on `CROSS_EVENT` listener before updating states)

### Fix: removed `:selected` tag from submission summary view
- Submission summary view now displays a selected timeslot in 12-hour `HH:mm a` format, without the 'selected' type identifier. 
- Only supports `single_select` variant - `availability` still shows raw text of submission value
- Should update selections to be stored as JSON (tracked as a js object in `schedule-mobiscroll.js`), and dynamically construct a summary view from that

## [1.7.0] - 2026-04-10

### Fix/Refactor: Schedule field refactored to improve state handling
- `cross_blocked` state only applies to events with the same students
- Initial state is set appropriately when editing an existing submission
- Passing time intervals converted to an "area" overlay to keep them aligned with their associated events
- Event state is tracked individually for each state, with a priority order for which displays in the case of multiple active states
- Available event states are defined individually for each schedule variant
- Event states split into 4 types: `BLOCKED` (cannot be selected), `SELECTED` (the type of selection), `WARNING` (non-blocking warning state), and `DEFAULT`.
- `SELECTED` states are exclusive, so only one can be active at a time. When clicked, an event will rotate through all available `SELECTED` states in priority order, turning off any other `SELECTED` state.
- `cross_blocked` update only checks events on widgets with the same students, and only against events that were changed
- Widget selected events are dynamically generated based on assigned states, rather than being tracked individually

## [1.6.6] - 2026-04-07

### Enhancement: Linked form counts now include entire submission hierarchy
- `bulkLoadChildCounts` now recursively traverses sub-form submissions to accumulate linked form completion counts from all levels of the hierarchy
- A root submission's linked count now includes linked forms from its sub-form entries (and deeper), not just its direct children
- Both `linkedCompleted` and `linkedExpected` are aggregated recursively

## [1.6.5] - 2026-04-07

### Fix: Schedule field now fully hides non-business hours
- Added `showNonBusiness` support to DayPilot Lite Scheduler source (`daypilot-scheduler.src.js`)
- When `showNonBusiness: false`, builds a virtual-to-real cell index mapping that excludes non-business cells, modifying `_cellCount`, `_getCell`, `getPixels`, and `_getCellFromTime` to skip hidden cells
- Schedule widget now uses `showNonBusiness: false` with `businessBeginsHour`/`businessEndsHour` to fully hide non-business hours instead of just shading them

## [1.6.4] - 2026-04-07

### Fix: Schedule slot states not restoring correctly after state changes
- Slot events now track all active states (e.g., `warning`, `cross-blocked`) in a `_states` Set rather than a single `_slotState` string
- A priority-based `resolveState()` function determines the correct display state from all active states
- Fixes the bug where unchecking a timeslot that overlaps passing time would reset to "available" instead of "warning"
- Fixes similar issues where removing `cross-blocked` would lose the underlying `warning` state

## [1.6.3] - 2026-04-07

### Fix: Schedule fields not loading on form edit pages
- When editing a linked form via `?edit_form=UUID`, the parent submission UUID (`fkValue`) was not being resolved from the database, causing schedule fields to fail loading (empty `parent_uuid` in AJAX call)
- Now resolves the parent submission UUID via `parent_submission_id` join when the `linked_to` URL parameter is absent

## [1.6.2] - 2026-04-07

### Linked Form Already-Submitted Redirect
- When loading a linked form URL that has already been submitted, automatically redirect to the linked form's own submission summary page instead of showing a blank form
- Only applies to `linked` relationship type form definitions — sub-form loads are unaffected
- Added `FormModel::getExistingLinkedSubmissionUuid()` method to check for existing linked submissions by parent UUID and form definition ID

## [1.6.1] - 2026-04-07

### Schedule Config: Separate Day and Start Time Fields
- Split combined `startTime` (e.g. "Mon 09:00") into separate `day` and `startTime` fields in schedule config JSON
- Applies to both `schedule_config` (form definition) block event timeslots and `field_config` (form field) timeslots
- `day` is optional — omit or leave empty for timeslots without a day
- Updated admin editors (form definition + form field) to serialize/deserialize the new format
- Updated `ScheduleValidator` to construct full time strings from separate fields via `fullStartTime()` helper
- Updated `parseScheduleTime()` (PHP) and `parseTime()` (JS) to handle time-only strings without a day prefix
- Frontend JS (`schedule.js`, `schedule-mobiscroll.js`) updated with day-optional `parseTime()` for compatibility

## [1.6.0] - 2026-04-07

### DayPilot Schedule Timeline
- Add alternate schedule field frontend using DayPilot Lite Scheduler (timeline view) instead of the custom DOM-based timeline
- New files: `schedule-mobiscroll.js` (DayPilot-based JS), `schedule-mobiscroll.css` (style overrides)
- Bundle DayPilot Lite vendor files (`daypilot-common.min.js`, `daypilot-scheduler.min.js`, `scheduler_white.css`) in `media/vendor/daypilot/`
- Register DayPilot vendor assets and schedule-mobiscroll assets in `joomla.asset.json`
- Redirect schedule field loading in `HtmlView.php` to use DayPilot version (original `schedule.js` preserved)
- DayPilot version uses same AJAX endpoint, hidden input contract, cross-event blocking, and selection persistence as the original

## [1.5.0] - 2026-04-07

### CSS Refactoring
- Create centralized `vars.css` with all colour tokens and CSS custom properties
- Add full light/dark mode support across all stylesheets via `prefers-color-scheme` and Joomla Atum `[data-bs-theme="dark"]`
- Replace all hard-coded colour values in `form.css`, `roster.css`, `admin-submissions.css`, and `form-builder.css` with CSS variables
- Replace hard-coded colour in inline style in `formfield/edit.php` with CSS variable
- Register `vars.css` in `joomla.asset.json` as a dependency for all style assets

## [1.4.0] - 2026-04-07

### Security Hardening
- HTML-escape user-submitted data in email template placeholder replacement to prevent XSS in emails
- Validate BCC email addresses with `filter_var` and reject addresses containing newlines
- Add 60-second rate limiting on the resend email endpoint
- Switch CSV export to use POST with POST token instead of GET

### Architecture Refactoring
- Extract `EmailService` from `FormModel` (~400 lines) into `site/src/Service/EmailService.php`
- Extract `ScheduleValidator` from `FormModel` (~400 lines) into `site/src/Service/ScheduleValidator.php`
- `FormModel` reduced from ~1760 to ~970 lines; delegates to services via lazy instantiation
- Extract 265 lines of inline JavaScript from admin form definition template into `media/js/form-definition-editor.js`

### Frontend Code Quality
- Wrap `validation.js`, `dialogs.js`, and `submit-responses.js` in `RegForms` namespace (IIFE pattern) to eliminate global scope pollution
- Create `fetch-utils.js` with `RegForms.fetch()` wrapper supporting AbortController-based timeouts
- Deduplicate 9 simple field templates (text, email, phone, number, date, datetime, time, duration, paragraph) into a shared `_input.php` partial
- Simplify fragile CSRF token selector in `form-builder.js` to use a single data-attribute lookup
- Replace inline `style` attributes with CSS classes (`.regforms-hidden`, `.ts-day-input`, `.ts-time-input`, `.be-paste-panel`) across admin templates and JS
- Pass base URL via `addScriptOptions()` to `form-builder.js` and `admin-submissions.js` instead of hardcoding `index.php?option=com_regforms`
- Extract timeslot default values (`DEFAULT_EVENT_LENGTH`, `DEFAULT_PASSING_TIME`) to named constants in JS and PHP

### Accessibility
- Add `aria-describedby` linking inputs to help text and error messages in all simple field templates
- Add `aria-invalid` attribute toggling in validation.js `markInvalid()`/`clearInvalid()`

### Performance
- Add instance-level memoization for `getTournament()`, `getFormDefinitions()`, and `getFormDefinitionById()` queries

### Bug Fixes
- Use Joomla's `RouteNotFoundException` for 404 errors in `HtmlView` to ensure correct HTTP status codes

## [1.3.2] - 2026-04-06

### Documentation
- Updated all tech docs to reflect changes from v1.1.0–v1.3.1
- Added NUMBER and SCHEDULE field types, self-scheduling capability, and submission summary page to docs
- Updated URL patterns: `?edit=UUID` is now summary page, `?edit_form=UUID` for editing
- Documented redesigned admin submissions view (tournament-based, hierarchical accordion, CSV checkbox tree)
- Added parent placeholder syntax `[[form-code:field-code]]`, placeholder/recipient validation to email docs
- Added linked form auto-fill, delete sub-form entry, and schedule row-based timeslot entry
- Added delete submission data flow diagram

## [1.3.1] - 2026-04-06

### Improved Schedule Configuration Admin UI
- **Field reference dropdowns** — Schedule config field connections (team number, student name, student events) now use grouped dropdowns showing all tournament fields by form, instead of raw numeric ID inputs
- **Updated defaults** — Event length defaults to 30 min (was 15) and passing time defaults to 10 min (was 0) for both self-schedule and block events
- **Row-based timeslot entry** — Timeslots are now entered as individual rows with separate Day (text), Time (time picker), and Teams/Capacity inputs, replacing the single textarea
- **Spreadsheet paste for timeslots** — Both field-level and block event timeslots support paste-from-spreadsheet with Replace/Append modes, matching the existing field options paste pattern

## [1.3.0] - 2026-04-06

### Redesigned Admin Submissions View
- **Tournament-based landing page** — Submissions view now shows a list of tournaments; click a tournament to drill into its submissions
- **Hierarchical accordion table** — Root submissions display all field values as columns; click to expand and see sub-form entries and linked form status, loaded on-demand via AJAX
- **Nested sub-form tables** — Sub-form groups render as nested tables with all field values, expandable recursively for deeper nesting
- **Linked form status** — Each linked form shows submitted/not-submitted badge; "View Values" button opens a modal dialog with all field label/value pairs
- **Mismatch highlighting** — Linked form completion counts show warning badges when incomplete (e.g., "1/2" in orange vs "2/2" in green)
- **Summary links** — Each submission row links to the frontend summary page (`?edit=UUID`) in a new tab
- **CSV export redesign** — Export button opens a dialog with a hierarchical checkbox tree to select which forms to include; columns are ordered hierarchically (root → linked → sub-form, recursive); parent data is repeated on every row for self-contained rows

## [1.2.3] - 2026-04-06

### Changed
- Linked form autofill now matches fields by field code (`name`) instead of label, making it resilient to label changes
- Form edit page (`?edit_form=UUID`) no longer shows sub-form fields — edits are scoped to the selected form only; sub-forms are managed separately via the summary page
- **Cancel button** on the edit form page — navigates back to the summary page (if `return_to` is set) or browser history
- **Delete sub-form entry** — each sub-form row on the summary page now has a Delete button (with confirmation dialog) that removes the entry and all its descendants
- **Add sub-form entry** — "Add [SubForm Title]" button below each sub-form table on the summary page links to a new submission form with the parent UUID pre-filled

## [1.2.2] - 2026-04-05

### Documentation
- Added maintenance guide for creating custom admin controller actions using the AJAX pattern (avoiding nested form pitfall)
- Updated admin and frontend docs to reflect email template AJAX action handlers

### Email template improvements
- **Parent placeholder syntax** — parent/ancestor field placeholders now use `[[form-code:field-code]]` syntax (e.g. `[[team-registration:coach-email]]`) to explicitly identify which form a field belongs to. The bare `[[field-code]]` syntax still works via parent chain resolution
- **Full parent chain placeholders** — placeholder sidebar now walks the full parent chain (parent, grandparent, etc.) instead of only the immediate parent, with one section per ancestor form
- **Placeholder validation** — on save, subject and body are scanned for `[[...]]` tokens that don't map to any real field; invalid placeholders are listed and must be fixed before saving. Validates inside `#each` blocks against child form fields
- **Duplicate email templates** — "Duplicate" button on each email template in the form definition editor creates a disabled copy with "(Copy)" in the subject
- **Recipient validation** — email templates cannot be saved without at least one recipient; shows an alert if none are selected
- **Accessible email fields only** — recipient field selector now only shows email fields from the current form and its parent chain (fields actually resolvable at send time), instead of all email fields in the tournament

## [1.2.1] - 2026-04-05

### Bug fixes
- Fixed Rank field not showing in field type selector
- Fixed Number and Phone field types not having consistent CSS
- Set `Required` fields default to true
- Removed option limit quantity on frontend form (i.e. `4 Left`)

## [1.2.0] - 2026-04-05

### Submission summary page (replaces edit + roster screens)
- **`?edit=UUID` now shows a submission summary** instead of the edit form — displays all submitted field values, subform entries in tables, and linked form submission status
- **Edit and Resend Email buttons** on the root form and each subform entry — Edit opens the form for that specific submission, Resend Email triggers `on_submit` email templates
- **Linked form status** shown inline for each entry — indicates whether linked forms (e.g. permission slips) have been submitted, without exposing linked form data
- **`?edit_form=UUID` is the new edit URL** — supports editing individual submissions (root or subform entries) with `&return_to=ROOT_UUID` to redirect back to the summary after saving
- Edit and resend buttons are hidden when the tournament is closed

### Bug fixes
- Fixed `updateSubmission()` not saving field changes — the edit payload sends fields inside `sections[]` but the model only checked `data['fields']`; now falls back to extracting fields from all sections
- Fixed dialog and loading overlay CSS not applying — styles were scoped under `.com-regforms` but these elements are appended to `document.body` by `dialogs.js`. Moved to global scope with `.regforms-dialog` class
- Fixed success message after resending email reusing the submit confirmation dialog (wrong title and extra button) — now uses a dedicated success dialog with just a Close button

## [1.1.1] - 2026-04-05

### New field type: Number
- **NUMBER** field type — `<input type="number">` with configurable Min and Max settings in `field_config`
- Admin editor shows a "Number Configuration" panel with min/max inputs when NUMBER type is selected
- Browser-native validation enforces min/max constraints

### Linked form auto-fill
- Linked forms now auto-fill fields whose labels match fields in the parent submission chain
- Walks up the full parent chain (parent, grandparent, etc.) so ancestor values are available
- Auto-filled fields remain fully editable
- Only applies to new linked form submissions (not edit mode, which uses its own saved values)

### Admin UI fixes
- **Save button behavior**: "Save" now stays on the current page, "Save & Close" returns to the parent page, "Cancel" returns to the parent page — previously "Save" incorrectly redirected away on FormDefinition, FormField, and EmailTemplate editors
- **Option sort**: "Sort A–Z" now uses natural sort order so numbers sort correctly (e.g. `2` before `19` instead of after)
- **Add Option auto-focus**: Clicking "Add Option" in the field options editor now auto-focuses the new option's text input

## [1.1.0] - 2026-04-04

### New feature: Self-scheduling for coaches
- **SCHEDULE field type** — interactive timeline-based scheduling for tournament events
- Coaches see student conflict timelines (blocked times from block schedule events labeled with abbreviations)
- Selectable timeslot row with conflict detection, capacity limits, and passing time warnings
- **Two variants**: "Single Timeslot Selection" (pick one slot) and "Availability Marking" (cycle through preferred/if-needed/unselected per slot)
- **Cross-event blocking**: selecting a timeslot for one event blocks overlapping slots for other SCHEDULE fields on the same form
- **Capacity limits**: timeslots can have a max number of teams; full slots are disabled with "(Full)" indicator
- **Passing time**: configurable per event; overlapping slots show a visual warning but remain selectable
- Server-side validation for timeslot existence, capacity (race-condition safe in transaction), and availability format

### Admin configuration
- **Schedule config on form definitions**: "Enable schedule configuration" checkbox adds a config section with variant toggle, field reference IDs, and block schedule event editor
- **Block schedule events**: define abbreviation, full name, length, passing time, and timeslots with team assignments
- **SCHEDULE field editor**: per-event configuration (full name, abbreviation, length, passing time, timeslots with capacity)
- Timeslot capacity column auto-hidden for "Availability Marking" variant

### Database
- Added `schedule_config` JSON column to `#__regforms_form_definitions` (migration: `admin/sql/updates/mysql/1.1.0.sql`)

### API
- New AJAX endpoint `form.getScheduleData` — returns student conflicts, timeslot usage counts, and cross-event intervals
- New model methods: `getScheduleContext()`, `getScheduleSlotUsageCounts()`, `validateScheduleSelection()`
- Schedule validation wired into both `submitForm()` and `updateSubmission()`

### Frontend
- New `schedule.php` field template with AJAX-loaded timeline UI
- New `schedule.js` — timeline rendering, single-select/availability interaction, cross-event blocking via custom DOM events
- Timeline CSS styles added to `form.css` with responsive support
- SCHEDULE value extraction added to `submit-responses.js`
- `schedule.js` registered in `joomla.asset.json` with `form-app` dependency

## [1.0.5] - 2026-04-04

### Documentation
- Updated all tech docs (`OVERVIEW.md`, `ARCHITECTURE.md`, `DATABASE.md`, `FRONTEND.md`, `ADMIN.md`, `DATA_FLOW.md`, `MAINTENANCE.md`) to reflect changes from v1.0.2–v1.0.4
- Replaced `form-renderer.js` references with server-rendered PHP templates and `form-app.js`
- Added RANK field type and option capacity limits documentation
- Updated email system references (removed `invitation` event, field codes instead of labels)
- Added paste-from-spreadsheet and form definition code to admin docs

## [1.0.4] - 2026-04-04

### New field type: Rank
- **RANK** field type — users drag-and-drop a list of options to order their preferences
- Numbered badges show current rank position, updating live as items are reordered
- Supports both mouse drag-and-drop and touch/mobile drag
- Stored as pipe-delimited values in ranked order (e.g. `Option B | Option A | Option C`)
- Edit mode restores previously saved order

### Option capacity limits
- **Per-option capacity limits** for choice fields (radio, checkbox, dropdown) — each option can have a maximum number of times it can be selected across all submissions. When the limit is reached, the option is disabled (not hidden) in the form
- Remaining capacity shown inline next to each limited option (e.g. "(3 left)" or "(Full)")
- Dropdown options append capacity info to the label text and are disabled when full
- Limit defaults to 0 (unlimited) — unlimited options display normally with no count
- **Server-side validation** prevents submissions that exceed option limits (race condition protection)
- Limits stored in `field_config.optionLimits` as an object keyed by option text

### Paste from spreadsheet
- **Paste Options from Spreadsheet** button in the admin field options editor
- Supports newline, comma, tab, semicolon, and pipe-separated option lists
- Configurable row separator and column separator dropdowns, with auto-detect as default
- Two-column paste support: second column sets the capacity limit for each option
- Import modes: Replace (clears existing options) or Append (adds to existing)

## [1.0.3] - 2026-04-03

### Email system overhaul
- **Placeholders now use field codes** instead of labels (e.g. `[[student-name]]` instead of `[[Student Name]]`)
- **Block placeholders now use form codes** — e.g. `[[#list:team-registration]]` instead of `[[#list Team Registration]]` (colon separator, form code instead of title)
- **Removed `invitation` event type** — use `on_submit` templates for all post-submission emails including linked form invitations
- **URL placeholders use actual frontend URLs** — `[[editURL]]` and `[[#linkedFormURL:...]]` now produce clean URLs like `yoursite.com/registration/slug?edit=uuid` instead of raw Joomla `index.php` URLs
- `[[baseURL]]` now resolves to the full registration page URL (`/registration/{slug}`)

### Admin UI improvements
- **Field code auto-generation** now matches tournament slug format (lowercase, hyphens, URL-safe via `OutputFilter::stringURLSafe`)
- **Form definition code** added — URL-safe identifier (`code` column) used in block placeholders, with same auto-gen/sanitization as field codes
- Field code input prevents spaces and uppercase characters; auto-generates from label when empty
- **Delete button** added to email templates in the Form Definition editor
- **Tournament list** now shows the full frontend registration URL instead of the slug, with a copy-to-clipboard button
- `resendInvitationEmail()` renamed to `resendSubmissionEmail()` — resends `on_submit` templates
- Field "Name" relabeled to "Field Code" with updated description

## [1.0.2] - 2026-04-03

### Bug fixes
- Fixed form CSS not applying — template was missing the `.com-regforms` wrapper div that all CSS rules are scoped under
- Fixed `constructSubmitDialog is not defined` and `loadingScreen has already been declared` console errors on form pages
- Fixed PHP deprecation warnings from `json_decode(null)` in `FormModel.php` for fields with no options or config
- Fixed form submission blocked when non-required checkbox/checkbox-grid questions had no selection — `setCustomValidity` was applied unconditionally, causing `form.checkValidity()` to fail
- Fixed missing UUID field on all forms — `getFormStructure()` never generated a UUID question, so `collectResponses` always sent empty UUIDs, causing "Missing form_definition_id or uuid in section" server error
- Fixed UUID/UUID-FK fields visible on sub-forms — changed from `type="text"` with CSS hiding to `type="hidden"` with `style="display: none"` on wrapper

### Frontend refactoring — server-rendered form fields
Replaced the JavaScript-heavy form rendering (ported from Google Apps Script) with PHP server-rendered templates:

- **Deleted `form-renderer.js`** (339 lines) — all form field rendering now handled by PHP partials
- **Created `site/tmpl/form/fields/`** — 17 PHP template files, one per field type (text, email, phone, dropdown, grid, scale, etc.) plus a `_render.php` dispatcher
- **Primary form fields** are now rendered as HTML in the initial page response — no AJAX fetch or JS DOM creation needed
- **Sub-form fields** use `<template>` elements rendered server-side; JavaScript clones them when users add entries
- **Edit mode** server-renders pre-filled sub-form entries with existing submission data
- **`submit-responses.js`** rewritten to collect data from `data-field-type` and `data-field-id` DOM attributes instead of tracking a global `sections` array
- **`form-app.js`** rewritten — handles only template cloning, validation event wiring, and submission; no longer creates DOM elements
- **`RegFormsConfig`** slimmed down to only orchestration metadata (no more full question definitions in JSON)
- Added `FormModel::getChildSubmissionStructures()` for loading pre-filled sub-form data in edit mode

## [1.0.1] - 2026-04-03

- Split `TECHNICAL_DOCS.md` into focused files: `ARCHITECTURE.md`, `DATABASE.md`, `EMAIL_SYSTEM.md`, `FRONTEND.md`, `ADMIN.md`, `DATA_FLOW.md`, `MAINTENANCE.md`
- Moved all documentation files (`OVERVIEW.md` and the new split files) into `tech_docs/` folder
- Updated `CLAUDE.md` with per-file descriptions and guidance on when to reference each

## [1.0.0] - 2026-04-03

- Initial release
