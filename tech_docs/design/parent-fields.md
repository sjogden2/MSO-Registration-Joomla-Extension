# Fields that use a parent form's answer (#78, #79–80)

**Status:** decided 2026-12-10 (decisions 4, 5, 6 and the one-copy write-back in [README.md](README.md));
build steps 4–5. **#78 built** (1.26.0): the type, the "earlier forms" rule and picker, the by-id resolver
(`ShownAnswers::chainTexts()`), and the checks (`DependencyCheck`, which also checks show rules).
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
delete preview, and added to the `[N19] guard rail` test. *As built (1.26.0):* deleting the question a `DISPLAY`
shows is **refused** with the question named (like a show rule's source, Stephen's "refuse deleting
dependencies"), not listed; a form save whose new parent or relationship breaks it is refused too. Its copy
test is `[#78] … duplicate, export and import` (the source is an id, so a code rename cannot affect it).

**Resolver:** the answers of the saved parent chain **by field id** (not by code).
`EmailService::getChainValuesByFieldId()` (1.16.0, used for recipients) already does this; it moves to
a shared site service and the form renderer uses it too. *As built (1.26.0):* `ShownAnswers::chainTexts()` —
the answers as the public views show them (1.25.0), so a hidden answer above shows as "—"; recipients keep
their own lookup until step 5's `Answers`. New entries resolve from the parent link's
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

Opt-in checkbox on a question with *Fill from*; off by default. **One copy** (Stephen, 2026-12-10:
"the whole point is to keep data synced"): a write-back question is the parent's answer, edited from the
family's form. Nothing is stored on the child entry for it.

**Behaviour**
- The question shows the parent's **current** answer, on new and edit pages alike, and renders and
  validates **as the parent question**: its type, choices, option limits and format rules (the child
  question's own label, help text and `required` are used for display). When the family saves and the
  answer differs, the parent entry's answer is set to it — in the same transaction and under the same
  tournament lock as the rest of the save, with option limits checked for the parent entry. If the
  check fails, the whole save fails with the reason.
- Since there is one value, a coach's later edit shows on the family's form too, and every reader sees
  the same answer: the child's summary, emails, CSV and the admin values dialog read the write-back
  question from the parent entry (see "Readers" below).
- Recorded in the **parent** entry's history (#81) as "changed via Student Information", with the
  child entry in `via_submission_id`.
- Two child forms writing the same parent question: the last save wins; history shows both.
- The parent form's "on edit" emails are **not** sent for a write-back (Stephen, confirmed); the child
  form's own emails go out as today, and a child template can notify the coach.
- *Fill from* without write-back is unchanged: a starting value copied into the child's own answer.

**Which questions can write back (decision 6):** all types. Which parent fields are writable is the
admin's responsibility.

**Readers.** One read path for answers, `site/src/Service/Answers.php`: the answers of given
submissions by field id, with write-back questions resolved to the parent entry's answer. The readers
that show an entry's answers switch to it: `FormModel` (edit pre-fill, summary page), `EmailService`
(replacement map, `#each`/`#table`/`#list`, recipients), `SubmissionsModel` (values dialog, CSV export),
`SubmissionModel` (admin submission view). Readers that only use the schedule's field references
(`ScheduleValidator`, `SchedulesolverModel`, `TeamRegistrations`) are unaffected: those references
point at team and student form fields (checked since 1.19.0), never at a write-back question on a
linked form. A unit gate, like the `ValueWriter` one, fails on a new direct read of
`#__regforms_submission_values` outside `Answers` and an allow-list of those schedule readers.

**Admin warning, not a refusal (decision 5).** The model says a link grants its entry and the entries
below it, never one above. (Invitation links already carry the parent entry's UUID —
[invitation-links.md](invitation-links.md), decision 9: accepted.) Write-back gives the holder of a child
link the right to change **that one parent answer**. Where the parent question is an email address that
**receives emails** (a recipient of any template of the tournament — an exact lookup since recipients
are field ids, 1.16.0), changing it redirects mail that carries the parent entry's own link, so the
family could reach the parent entry. Stephen's call: allowed — the admin decides. The field editor
shows a warning when write-back is turned on for such a question, and the email template editor when
such a question is added as a recipient, naming the other side: "Families using *Student Information*
can change *Parent Email*, which receives *Science Olympiad Registration for…*: they could redirect those
emails." The save goes through. Nothing is shown on the public site. The same warning for the schedule
configuration's **Team Number Field** ("families could move their team in the block schedule and the
Schedule Solver").
`SECURITY.md` gets a "Write-back" section stating all of this.

## Tests

- Unit: the "earlier forms" rule on the fixture tree (table above); the resolver by id.
- Integration (fixture definition): the `script.php` migration sets *Fill from* for the three Student →
  Student Information pairs and autofill still works; running it twice changes nothing; renaming one
  code changes nothing; v2 and v3 file imports convert the same way; duplicate/export→import remap to
  the new ids; the `[N19] guard rail` covers both references.
- Integration: an edit page fills an unanswered *Fill from* question from the parent (and leaves a
  stored answer alone), including a self-schedule entry created by the solver's Apply.
- Integration: write-back on submit and on edit changes the parent answer and writes parent history;
  nothing is stored on the child entry; a coach edit of the parent shows on the family's form; a value
  the parent question rejects (format, choice, option limit) fails the whole save; a question that is
  not opted in never touches the parent; the parent's on-edit emails are not sent.
- Integration: every reader (summary, emails, CSV, values dialog, admin submission view) shows the
  parent's answer for a write-back question; the `Answers` read gate fails on a new direct read.
- Integration: write-back on a recipient email and on the Team Number Field saves with the warning in
  the save response; the template editor warns when adding such a recipient.
- Integration: `DISPLAY` shows the current parent answer on new and edit pages, posts nothing, and the
  page source holds no parent UUID.
- Browser: the picker groups, flagged stale reference, opt-in checkbox and its warning; admin UI gate
  on the field editor with each setting, both themes.

## Docs when built

`SECURITY.md` (exposure note, Write-back), `DATABASE.md` (`DISPLAY`, `fillFrom`), `ADMIN.md` (field
editor), `EMAIL_SYSTEM.md` (renaming codes: autofill no longer affected), `DATA_FLOW.md` (submit/edit
with write-back), `MAINTENANCE.md` (rule from N19 now has no exception).
