# Fields that use a parent form's answer (#78, #79–80)

**Status:** proposed (2026-12-09). Decisions 4, 5 and 6 in [README.md](README.md).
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
at a question of an earlier form shows flagged and blocks save. The delete preview of a question
(N14) lists the questions that read from it.

**Resolver:** one server function returns the answers of the saved parent chain **by field id** (not
by code). New entries resolve from the parent link's entry; edit pages from the entry's own parent,
on the server — the parent's link is still never put in the page (`SECURITY.md`, "No ancestor is ever
exposed").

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
- Edit pages show the entry's own stored answer; they do not refill.
- **No code matching**, no fallback.

**Migration (no silent change on upgrade).** The update sets *Fill from* on every question that code
matching fills today: questions of linked forms, matched to the nearest parent question with the same
code — exactly today's behaviour. Pairs whose types differ are not converted; they are written to the
update log and listed in the changelog's upgrade note. The same conversion runs when an older
definition file (format v1/v2) is imported, so Stephen's tournament file keeps its three autofills.
Export format v3 carries `fillFrom` as a field reference and remaps it on import and duplicate, like
the schedule `fieldRefs`.

After this, renaming a code cannot break autofill: the rename dialog drops its autofill list
(`CodeRename`), and `SECURITY.md`'s exposure note changes from "questions whose code matches" to
"questions set to fill from an earlier form".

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
recipient while it accepts write-back). The server checks it again when saving either editor.
In Stephen's tournament this rules out write-back for Parent Email (it receives the Student emails);
Student Name and Parent Name are unaffected.
`SECURITY.md` gets a "Write-back" section stating all of this.

## Tests

- Unit: the "earlier forms" rule on the fixture tree (table above); the resolver by id.
- Integration (fixture definition): migration sets *Fill from* for the three Student → Student
  Information pairs and autofill still works; renaming one code changes nothing; a v2 file import
  converts the same way; duplicate/export→import remap to the new ids.
- Integration: write-back on submit and on edit changes the parent answer and writes history; a value
  the parent question rejects fails the whole save; a question that is not opted in never touches the
  parent; write-back to a recipient email is refused by both editors and the server.
- Integration: `DISPLAY` shows the current parent answer on new and edit pages, posts nothing, and the
  page source holds no parent UUID.
- Browser: the picker groups, flagged stale reference, opt-in checkbox and its refusal; admin UI gate
  on the field editor with each setting, both themes.

## Docs when built

`SECURITY.md` (exposure note, Write-back), `DATABASE.md` (`DISPLAY`, `fillFrom`), `ADMIN.md` (field
editor), `EMAIL_SYSTEM.md` (renaming codes: autofill no longer affected), `DATA_FLOW.md` (submit/edit
with write-back), `MAINTENANCE.md` (rule from N19 now has no exception).
