# Fields that use a parent form's answer (#78, #79–80)

**Status:** proposed (2026-12-09; revised after Phase 4, 2026-12-10). Decisions 4, 5 and 6 in [README.md](README.md).
Decided earlier: explicit "fill from parent field" selector with **no code-matching fallback** (plan
N19 / R2); write-back is **opt-in per field**; it is a change to the capability-link model and is
documented in `SECURITY.md`.

Use case (Stephen's tournament): the coach adds each student on the team registration (sub-form
*Student*: student name, parent name, parent email). Each family gets a link to the linked form
*Student Information*, which starts with the same three answers. The guardian corrects the student's
name, and the correction should reach the team registration.

## Today

- **Autofill by code** (`FormModel::getParentChainValuesByCode`): when a *linked* form opens for a new
  entry, every question whose code matches a question in any parent entry gets that answer; the nearest
  parent wins. Renaming either code stops it silently; renaming to a code another parent form uses fills
  the wrong value. The Phase 9c rename dialog can only list the pairs it breaks.
- **No way to show a parent's answer** without making it an editable copy.
- **No way back:** a correction in the family's form stays there; the coach's entry keeps the old name.

## The shared piece: "earlier forms"

All three features point a question at a question of a parent form. Which parent forms are allowed:

> A form can use the questions of a parent form whose entry is **always saved before this form opens**.

In the form tree that means: a parent form counts if there is a **linked** form on the way down from it
to this form (this form included). A linked form is filled in on its own page, after its parent entry
exists.

| Form (Stephen's tournament) | Can use questions of |
|---|---|
| Student Information (linked, under Student) | Student, Team Registration |
| Self-Scheduling (linked, under Team Registration) | Team Registration |
| Student (sub-form, filled in on the registration page) | — (its parent is saved in the same click) |

Why: on the registration page the team's answers are not saved yet, so a student entry cannot read
them from the server. The alternative (decision 4, not recommended) copies them live in the browser
while both are on one page — more code, and two ways for the same feature to behave.

**Picker:** a grouped dropdown like the schedule field references — one group per earlier form, each
option "Label (code / type)". The stored value is the **field id**. A stored id that no longer points
at a question of an earlier form shows flagged and blocks save. Both references (`sourceFieldId`,
`fillFrom`) follow the four steps of `MAINTENANCE.md` "References to fields, forms and options" (1.16.0):
picker + flagged, remap on duplicate/import, listed by `DefinitionReferences::fieldDeletion()` in the
delete preview, and added to the `[N19] guard rail` test.

**Resolver:** the answers of the saved parent chain **by field id** (not by code).
`EmailService::getChainValuesByFieldId()` (1.16.0, used for recipients) already does this; it moves to
a shared site service and the form renderer uses it too. New entries resolve from the parent link's
entry; edit pages from the entry's own parent, on the server — the parent's link is still never put
in the page (`SECURITY.md`, "No ancestor is ever exposed").

## #78 Show a parent's answer (new field type)

- New type **Answer from an earlier form** (`DISPLAY`), `field_config.sourceFieldId`.
- Renders the label and the parent's **current** answer as read-only text (checkboxes and rankings as
  the summary page shows them; "—" when empty), plus help text.
- Never submitted or stored: added to the display-only types (one shared constant, used by the
  validator and the admin Submissions model). Not in the summary, CSV or `#table/#list` emails —
  templates can already use the parent's answer directly with `[[form:code]]`.

## #79 Fill from an earlier form

- Any question can set **Fill from** = a question of an earlier form **of the same type** (so the
  value passes this question's checks). For choice questions the editor warns when the source has
  options this question lacks; such a value is not filled in.
- On a **new** entry the question starts with the parent's current answer and stays editable. It is
  stored as this entry's own answer, so the summary, CSV, emails and resend work unchanged.
- On an **edit** page a stored answer is shown as stored; a *Fill from* question with **no** stored
  answer starts with the parent's current answer. This is what Stephen's branch commit `1574748`
  ("allow linked field autofill on linked form edit") asked for; 1.19.0 did not port it and left it to
  this design. It covers questions added to a form after entries were made, answers left blank, and
  the self-schedule entries the Schedule Solver's Apply creates (they hold only schedule answers).
  The parent is resolved on the server from the entry itself, as above.
- **No code matching**, no fallback.

**Migration (no silent change on upgrade).** Run from `script.php` after every install and update,
like `RecipientFields::migrateDatabase()` (1.16.0), and repeatable: it sets *Fill from* on every
question that code matching fills today — questions of linked forms, matched to the nearest parent
question with the same code, exactly today's behaviour. Pairs whose types differ are not converted;
they are listed in the installer messages and the Joomla log. The same conversion runs when a
definition file without `fillFrom` (format v1–v3; v3 is the 1.16.0 format) is imported, so Stephen's
tournament file keeps its three autofills. Export format **v4** carries `fillFrom` and `sourceFieldId`
as field references and remaps them on import and duplicate.

After this, renaming a code cannot break autofill: the rename dialog drops its autofill list
(`CodeRename`, `ADMIN.md` save-impact table), `MAINTENANCE.md` drops autofill from its list of
references that are still text, and `SECURITY.md`'s exposure note changes from "questions whose code
matches" to "questions set to fill from an earlier form".

## #80 Write-back: "Changes here update the earlier form"

Opt-in checkbox on a question with *Fill from*; off by default.

**Behaviour**
- When the entry is submitted or edited and the answer differs from the parent's current answer, the
  parent entry's answer is set to it — in the same transaction and under the same tournament lock,
  checked against the **parent** question's rules (format, required not blank). If that check fails,
  the whole save fails with the reason.
- Recorded in the parent entry's history (#81) as "changed via Student Information".
- One-way, at the moment of saving: if the coach later edits the name, the family's copy keeps the old
  one. The parent always holds the latest write; history shows both. *Not chosen:* making the child
  question a live window onto the parent answer (no copy, never out of step) — every reader (summary,
  CSV, emails, admin values, import) would have to follow the pointer.
- Two child forms writing the same parent question: the last save wins; history shows both.
- The parent form's "on edit" emails are **not** sent for a write-back (the coach would get one per
  family form); the child form's own emails go out as today, and a child template can notify the coach.

**Which questions can write back (decision 6):** typed-in answers only — text, paragraph, email,
phone, number, date, date-time, time. Not choice questions (the parent may have option limits and
different options), not schedule, ranking or grid questions.

**Security (decision 5).** The model says a link grants its entry and the entries below it, never one
above. (Invitation links break that today: they carry the parent entry's UUID — see
[invitation-links.md](invitation-links.md), decision 9.) Write-back gives the holder of a child link
one narrow right above: changing **that one parent answer**, and only where the admin opted in. One
case would give more: if the parent question is an email address
that **receives the parent form's emails**, changing it redirects mail that carries the parent's own
link — the child link holder could climb to the parent entry. So write-back is **refused** for any
question used as an email recipient by a template of the tournament: in the field editor (opt-in
blocked, with the template named) and in the email template editor (that question cannot be added as a
recipient while it accepts write-back). The server checks it again when saving either editor. Since
1.16.0 recipients are stored as field ids (`RecipientFields`), so "is this question a recipient" is an
exact lookup, not a code match.
In Stephen's tournament this rules out write-back for Parent Email (it receives the Student emails);
Student Name and Parent Name are unaffected.

Also refused: write-back to the schedule configuration's **Team Number Field**. The team number decides
which block-event timeslots a team is in (ranges, 1.17.0) and how the Schedule Solver places it; a
family must not be able to move its team. (The solver's Apply would refuse a proposal whose inputs
changed, but the team would still have moved.) Student Name is only displayed by the schedule and may
write back.
`SECURITY.md` gets a "Write-back" section stating all of this.

## Tests

- Unit: the "earlier forms" rule on the fixture tree (table above); the resolver by id.
- Integration (fixture definition): the `script.php` migration sets *Fill from* for the three Student →
  Student Information pairs and autofill still works; running it twice changes nothing; renaming one
  code changes nothing; v2 and v3 file imports convert the same way; duplicate/export→import remap to
  the new ids; the `[N19] guard rail` covers both references.
- Integration: an edit page fills an unanswered *Fill from* question from the parent (and leaves a
  stored answer alone), including a self-schedule entry created by the solver's Apply.
- Integration: write-back on submit and on edit changes the parent answer and writes history; a value
  the parent question rejects fails the whole save; a question that is not opted in never touches the
  parent; write-back to a recipient email or to the Team Number Field is refused by the editors and
  the server.
- Integration: `DISPLAY` shows the current parent answer on new and edit pages, posts nothing, and the
  page source holds no parent UUID.
- Browser: the picker groups, flagged stale reference, opt-in checkbox and its refusal; admin UI gate
  on the field editor with each setting, both themes.

## Docs when built

`SECURITY.md` (exposure note, Write-back), `DATABASE.md` (`DISPLAY`, `fillFrom`), `ADMIN.md` (field
editor), `EMAIL_SYSTEM.md` (renaming codes: autofill no longer affected), `DATA_FLOW.md` (submit/edit
with write-back), `MAINTENANCE.md` (rule from N19 now has no exception).
