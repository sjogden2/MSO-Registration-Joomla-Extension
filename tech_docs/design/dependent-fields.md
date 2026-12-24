# Dependent fields: show a question only for some answers (#6)

**Status:** decided 2026-12-10 (decisions 7 and 10 in [README.md](README.md)); built in 1.23.0 (step 3a)
and 1.24.0 (step 3b, schedule questions and the Schedule Solver).
Decided earlier: show/hide by another answer; option lists that depend on an answer are a separate,
low-priority follow-up (not in this note).

## Today

Every question of a form is always shown, and `required` always applies. A question that only makes
sense for some answers ("Next school" only for grade 5) has to be optional for everyone.

## Proposal

### The rule

Each question can have one **Show only when** rule:

> Show only when **[source question]** **[is / is not / includes / does not include]** **[option]**

- **Source question** (decision 7): a question with a fixed option list — multiple choice or dropdown
  (`is`, `is not`) or checkboxes (`includes`, `does not include`) — that is either **in the same form**,
  before or after the question (N26, 1.41.0; until then it had to be earlier), or on **any parent form** (the
  form tree above this one). Never on a form below: that entry is filled after this one. The option is picked from the
  source's options — never typed (references are pickers, plan N19).
- **Stored** in the question's `field_config`:
  `"showWhen": {"fieldId": 42, "op": "is", "value": "5th grade"}`. The option is stored as its text
  (options have no ids); a stored option that is no longer in the list shows flagged in the editor and
  blocks save.
- **Chains** work: B depends on A, C on B. A hidden question counts as unanswered, so C hides with B.
  Rules are evaluated in **rule order**, not form order: each question after the question it depends on
  (`ShowRules::evaluationOrder()` and its JS twin), so a later source is decided before the question that
  uses it.
- **No cycles:** a rule may not depend on itself through others (A on B, B on A; or longer). The field
  save and its preview refuse it, naming the chain: *it depends on itself through "B" → "C"*. A cycle that
  arrives another way (an edited definition file on import, a change outside the admin) is flagged **Rule
  broken** like any other broken rule, and fails open on the public form: the questions on it are shown.
- **Where the parent's answer comes from:**
  - *Registration page* (sub-form entries under the team form, all unsaved): the team's answer is on
    the same page, so each student entry follows it live. The server evaluates the rule from the team
    section in the same request.
  - *Every other page* (a linked form, `?edit_form=` of a sub-form entry): the parent entry is stored.
    The **server** evaluates the rule from the stored answer and renders the question shown or hidden;
    the parent's answer itself is not put in the page (no new exposure; `SECURITY.md`, "No ancestor is
    ever exposed").
- **When a parent answer changes later** (the coach edits the team entry, an admin, an import),
  questions of descendant entries whose rule now hides them lose their stored answers in the same save
  (through `ValueWriter`, history `source = rule`). Done by the parent's save, which already has
  authority over its descendants.

### On the public form

- A hidden question is not shown, **not required** and **not submitted**. Showing it again restores
  what was typed in this page visit.
- Each sub-form entry applies its rules to its own answers (and to the team's answers on the same
  page).
- Closed (read-only) pages show and hide from the stored answers.
- Draft test mode behaves exactly like an open form.

### On the server (the rule is enforced, not just drawn)

`SubmissionValidator::normaliseAnswers()` works out which questions are shown from the submitted
answers and the parent answers (same request or stored), with the same rule:

- a hidden question's `required` is skipped;
- an answer sent for a hidden question is **dropped silently** (Stephen, 2026-12-10): not stored, not
  validated, no error;
- **on edit, a question that is now hidden loses its stored answer** (deleted through `ValueWriter`,
  recorded in history as `source = rule`). Otherwise an old answer would stay in the summary, the CSV
  and the emails. An option or timeslot it held is freed.

One rule, two implementations (PHP and JS): a shared JSON file of test cases is run by PHPUnit and by
the browser suite, so they cannot drift apart — the pattern `TeamList` / `team-list.js` use since
1.17.0 (`tests/Unit/team-list-cases.json`).

### In the admin

- **Field editor:** a "Show only when" section (collapsed when no rule is set): source question,
  condition, option. Offers the choice questions of this form (before or after it) and of its parent forms,
  grouped by form like the schedule field references — except any whose own rule depends on this question
  (choosing it would close a cycle).
- **Form definition editor:** the question's row shows a **Conditional** chip; its tooltip states the
  rule ("Shown when Student Grade is 5th grade").
- **Guards, all refused with the names involved:**
  - a rule that would close a cycle (N26; until 1.41.0 moving a question above a same-form source was
    refused instead, and any field order is now fine);
  - removing or renaming a source option that a rule uses — change the rule first. Checked in the
    field editor's save preview (`SaveImpact::field()`, which since 1.18.0 already detects removed and
    renamed choices for schedule event names). Schedule names are only *listed* there; a show rule is
    *refused*, because a rule whose option is gone hides its question, and the next edit of each entry
    would then delete that answer;
  - changing the source question to a type without options;
  - **deleting the source question** (Stephen, 2026-12-10): the delete preview
    (`DefinitionReferences::fieldDeletion()`) names the questions whose rule uses it and the delete is
    refused until those rules are changed. The same for deleting a parent form that holds a source.
- **Not allowed to carry a rule:** the fields the schedule configuration points at (Team Number,
  Student Name, Student Events). The schedule widget and the Schedule Solver need them for every team.
- **Duplicate and export/import** remap `showWhen.fieldId` through the field id map, as
  `remapScheduleFieldRefs` and `RecipientFields::remap` do; an id that cannot be mapped becomes a
  flagged rule and an import warning (`MAINTENANCE.md`, "References to fields, forms and options").
  Export format v4 (v3 is taken by 1.16.0). Added to the `[N19] guard rail` test.

### SCHEDULE questions with a rule, and the Schedule Solver (decision 10)

Stephen's current definition (`elementary-macomb-2026-v2.json`) already needs this. The self-schedule
form asks *Will you be submitting an Arthropods collection?* (Yes / No, required), followed by the
**non-required** SCHEDULE question *Arthropods Collection Check In*. "Optional" stands in for "only if
Yes". Read in 1.19.0 (`SchedulesolverModel`, the Apply plan): a team takes part in an event when one
of its students has it in Student Events; the Yes/No answer is not read. So a team with an Amazing
Arthropods student that answered **No** still gets a check-in slot proposed (optional events are placed
in the time the required ones leave), and Apply writes it into the team's entry.

Decided (decision 10): a SCHEDULE question may carry a rule. Its source is a choice question of the
same self-schedule form or a parent form (e.g. the team form) ("show *Arthropods Collection Check In* only when *Will you be submitting…* is
Yes"). Then:
- the widget follows the rule like any question; a shown SCHEDULE question's `required` applies;
- the **solver** treats the event as not needed for a team whose entry hides it: no proposal, and
  Apply puts no pick there (if the entry still holds one, Apply removes it, as a public edit would,
  recorded as `rule`). A team with no self-schedule entry yet, or no answer to the source, counts as
  hidden;
- the source answers (own form and parent forms) become solver inputs: they go into the proposal's input hash, so a team changing
  its answer after the solve makes Apply refuse, as for any other changed input;
- the solver grid shows such cells as "not needed (answered No)", distinct from *Will not participate*.

The rule evaluator is shared, so the solver part is the input read, the hash and the grid state.

### Results

A hidden question has no stored answer. Public views leave it out (Stephen, 2026-12-11: "Anywhere public-facing
should leave hidden questions out, including both of the email placeholders"): the summary page, `[[#list]]`,
`[[#table]]` and auto-fill through one service (`ShownAnswers`, 1.25.0); `[[code]]` and `[[#each]]` give nothing.
Admin views (Submissions, CSV, values dialog) show it blank. Option limits count stored answers only, so hidden answers never use
capacity. Clearing goes through `ValueWriter` ([value-history.md](value-history.md)), so a cleared
answer is in the entry's history.

## Tests

- Unit: the shared case file (is / is not / includes / does not include, chains, empty source, hidden
  source).
- Integration: a required hidden question may be empty; an answer for a hidden question is dropped
  (submit succeeds, nothing stored); an edit that hides a question deletes its stored answer and writes
  a history row; a sub-form with two entries applies the rules per entry; a student question ruled by a
  team answer in the same request; a linked form ruled by a stored parent answer, with that answer not
  in the page source; a team edit that hides descendant questions clears their answers.
- Integration: deleting a source question, or removing its option, is refused with the dependants
  named.
- Browser: show/hide while answering, per sub-form entry, on a closed page from stored answers; the
  shared case file run in the page.
- Admin: the editor section, the chip, each refused guard; admin UI gate on the field editor with a
  rule, both themes.
- Integration `[Solver]` (decision 10): on the v2 fixture definition, a team answering *No* gets no
  check-in proposal and Apply writes nothing there; *Yes* gets one; a team without an entry gets none;
  changing the answer after the solve makes Apply refuse. Admin UI gate on the grid's new cell state.

## Docs when built

`DATABASE.md` (`showWhen`), `FRONTEND.md`, `ADMIN.md` (field editor), `SECURITY.md`
("Server-side validation": the rule is enforced on the server), `DATA_FLOW.md` (edit flow).

## As built (1.23.0, step 3a)

- As designed, with these decisions made while building:
  - **An unanswered source hides the question for every condition**, *is not* and *does not include* included:
    a dependent question appears once its source is answered. A hidden source counts as unanswered (chains).
  - **A rule that does not fit** (incomplete, its question gone or not allowed) **shows its question** on the
    public form; the admin sees **Rule broken** and cannot save it until fixed. Failing open keeps a question from
    silently disappearing; the admin is the one who must notice.
  - **Every guard compares the rule problems before and after the change** (`ShowRuleCheck`): a question's own
    rule must fit; any other edit is refused only if it breaks a rule that worked. A rule already broken (an
    import) does not block unrelated saves.
  - Field editor: *Always shown* in the Question picker removes the rule (no separate button).
  - A refused drag-and-drop reorder says why and reloads the stored order. (Since 1.41.0, N26, no show rule
    refuses an order; since 1.42.0, N25, the order is saved with the form editor's Save.)
  - Schedule questions were refused a rule until step 3b (1.24.0).
  - Added on review (Stephen, 2026-12-11): checkbox conditions **matches exactly** / **does not match exactly**,
    whose value is a set of choices (`value` is a list; order does not matter).
- The `[N19] guard rail` test is unchanged: rules store question ids, so a code rename cannot reach them; the
  `[#6]` duplicate/import test covers the remap.

## As built (1.24.0, step 3b)

- As designed. Calls made while building:
  - **Hidden comes first.** A team whose answers hide the question gets no answer there at all — not
    *Will not participate*, even when no student has the event (a hidden question has no answer, as on the
    public form). The grid says **Not needed** with the rule. Confirmed (Stephen, 2026-12-11): an answer written there would be
    removed on the team's next edit.
  - **No answer yet to the deciding question: assumed shown** (Stephen, 2026-12-11: "Assume the worst-case - the
    field will be shown, and should be included", and flag it). This replaces the design's "counts as hidden".
    `ShowRules::plannedVisibility()` (shown / hidden / assumed); a question whose source is hidden is hidden for
    certain. Flagged **Assumed shown** in the grid only where it puts an event on the team's schedule (a team with no
    student in the event gets *Will not participate* either way).
  - **The input hash takes which questions are hidden or assumed, not the source answers.** A changed answer that
    does not change what is shown leaves the reviewed proposal valid.
  - Apply's removals of hidden picks are recorded as *rule*, not *solver* (the same change a public edit makes).
- **Structure (Stephen asked whether later solver rules, e.g. U10, get easier):** "does this team need this
  event" is now one function (`ScheduleSolver::need()`) instead of four copies; new rules of that kind go there.
  U10 is the other kind (which placements may go together); `MAINTENANCE.md` "Adding a Schedule Solver rule"
  lists where it must change. It is not built ahead of U10's design.
- Public form: a hidden schedule question's pick no longer blocks the student's other schedule questions
  (`regforms:ruleVisibility`, `FRONTEND.md`).
