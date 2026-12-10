# Dependent fields: show a question only for some answers (#6)

**Status:** proposed (2026-12-09; revised after Phase 4, 2026-12-10). Decisions 7 and 10 in [README.md](README.md).
Decided earlier: show/hide by another answer; option lists that depend on an answer are a separate,
low-priority follow-up (not in this note).

## Today

Every question of a form is always shown, and `required` always applies. A question that only makes
sense for some answers ("Next school" only for grade 5) has to be optional for everyone.

## Proposal

### The rule

Each question can have one **Show only when** rule:

> Show only when **[earlier question]** **[is / is not / includes / does not include]** **[option]**

- **Source question:** an earlier question of the **same form** that has a fixed option list:
  multiple choice or dropdown (`is`, `is not`) or checkboxes (`includes`, `does not include`). The
  option is picked from the source's options — never typed (references are pickers, plan N19).
- **Stored** in the question's `field_config`:
  `"showWhen": {"fieldId": 42, "op": "is", "value": "5th grade"}`. The option is stored as its text
  (options have no ids); a stored option that is no longer in the list shows flagged in the editor and
  blocks save.
- **Chains** work: B depends on A, C on B. A hidden question counts as unanswered, so C hides with B.
  The source must be earlier in the form, so a rule can never loop.
- **Why same form only:** sub-form entries on the registration page are saved together with their
  parent, and each entry needs its own rules (student 1 in grade 5, student 2 not). Conditions on
  parent-form answers would need those answers on every page; not needed for the cases seen so far.

### On the public form

- A hidden question is not shown, **not required** and **not submitted**. Showing it again restores
  what was typed in this page visit.
- Each sub-form entry applies its rules to its own answers.
- Closed (read-only) pages show and hide from the stored answers.
- Draft test mode behaves exactly like an open form.

### On the server (the rule is enforced, not just drawn)

`SubmissionValidator::normaliseAnswers()` works out which questions are shown from the submitted
answers, with the same rule:

- a hidden question's `required` is skipped;
- an answer sent for a hidden question is **refused** ("The form has changed since this page was
  loaded. Please reload the page and try again."), like an answer for a display-only question today;
- **on edit, a question that is now hidden loses its stored answer** (deleted through `ValueWriter`,
  recorded in history as `source = rule`). Otherwise an old answer would stay in the summary, the CSV
  and the emails. An option or timeslot it held is freed.

One rule, two implementations (PHP and JS): a shared JSON file of test cases is run by PHPUnit and by
the browser suite, so they cannot drift apart — the pattern `TeamList` / `team-list.js` use since
1.17.0 (`tests/Unit/team-list-cases.json`).

### In the admin

- **Field editor:** a "Show only when" section (collapsed when no rule is set): source question,
  condition, option. Offers only earlier choice questions of this form.
- **Form definition editor:** the question's row shows a **Conditional** chip; its tooltip states the
  rule ("Shown when Student Grade is 5th grade").
- **Guards, all refused with the names involved:**
  - moving a question above its source (field reorder);
  - removing or renaming a source option that a rule uses — change the rule first. Checked in the
    field editor's save preview (`SaveImpact::field()`, which since 1.18.0 already detects removed and
    renamed choices for schedule event names). Schedule names are only *listed* there; a show rule is
    *refused*, because a rule whose option is gone hides its question, and the next edit of each entry
    would then delete that answer;
  - changing the source question to a type without options.
- **Not allowed to carry a rule:** the fields the schedule configuration points at (Team Number,
  Student Name, Student Events). The schedule widget and the Schedule Solver need them for every team.
- **Deleting a source question:** the delete preview (N14) lists the questions whose rule uses it
  (`DefinitionReferences::fieldDeletion()`); confirming removes those rules, so those questions become
  always shown. That is said in the preview.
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

Proposal (recommended): a SCHEDULE question may carry a rule whose source is a choice question of the
same self-schedule form ("show *Arthropods Collection Check In* only when *Will you be submitting…* is
Yes"). Then:
- the widget follows the rule like any question; a shown SCHEDULE question's `required` applies;
- the **solver** treats the event as not needed for a team whose entry hides it: no proposal, and
  Apply puts no pick there (if the entry still holds one, Apply removes it, as a public edit would,
  recorded as `rule`). A team with no self-schedule entry yet, or no answer to the source, counts as
  hidden;
- the source answers become solver inputs: they go into the proposal's input hash, so a team changing
  its answer after the solve makes Apply refuse, as for any other changed input;
- the solver grid shows such cells as "not needed (answered No)", distinct from *Will not participate*.

Alternative: SCHEDULE questions cannot carry a rule; the Arthropods case keeps today's workaround
(a non-required question the solver fills regardless of the answer). Size of the recommendation: the
rule evaluator is shared, so the solver part is the input read, the hash and the grid state — **M** on
top of this note.

### Results

A hidden question has no stored answer: the summary, CSV, admin values dialog and emails show it like
an unanswered optional question. Option limits count stored answers only, so hidden answers never use
capacity. Clearing goes through `ValueWriter` ([value-history.md](value-history.md)), so a cleared
answer is in the entry's history.

## Tests

- Unit: the shared case file (is / is not / includes / does not include, chains, empty source, hidden
  source).
- Integration: a required hidden question may be empty; an answer for a hidden question is refused;
  an edit that hides a question deletes its stored answer and writes a history row; a sub-form with two
  entries applies the rules per entry.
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
