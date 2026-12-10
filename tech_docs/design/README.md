# Design notes

A design note is written and agreed **before** a feature is built. It records what the feature does,
the rules it follows and the decisions behind them. When the feature ships, the reference docs
(`DATABASE.md`, `ADMIN.md`, `SECURITY.md`, …) describe the result, and the note gets an **As built**
section listing every deviation.

## Phase 5 (plan: `.hermes/plans/2026-12-07_notes-backlog.md`)

| Note | Notes items | Status | Size |
|---|---|---|---|
| [tournament-sender.md](tournament-sender.md) | #30 sender per tournament | proposed | S |
| [value-history.md](value-history.md) | #81 change history | proposed | M |
| [dependent-fields.md](dependent-fields.md) | #6 show a question only for some answers | proposed | M–L (+ M for decision 10) |
| [parent-fields.md](parent-fields.md) | #78 display-only parent values, #79–80 fill from parent + write-back | proposed | M + L |
| [invitation-links.md](invitation-links.md) | — (found 2026-12-09; residue of audit S1) | finding + options | M |

### Proposed build order

One branch and PR per row, each a minor version.

1. **#30 sender** — independent and small.
2. **#81 history** — adds the one service that writes stored answers (`ValueWriter`), so the later
   items record their changes from the start: dependent fields clear answers, write-back changes a
   parent's answer.
3. **#6 dependent fields.**
4. **#78 display fields** — builds the "earlier form" field picker and the value resolver that #79–80
   reuse.
5. **#79–80 fill from parent + write-back** — replaces the code-matching autofill (plan N19 / R2) and
   migrates existing tournaments to explicit settings.

**Invitation links** (if decision 9 is A): first, ahead of item 1 — it is a security fix and does not
depend on the rest. At the latest before item 5, whose write-back rules assume a child link cannot
write above itself.

Every new admin screen or section joins the `tests/browser/admin-ui.cjs` gate and uses the colour map
in `ADMIN.md` ("Colours and actions"). Every new admin write goes through `TournamentLock`.

**Export format:** v3 is taken by 1.16.0 (recipients by field id). The Phase 5 items share **v4**: the
first one to ship bumps it, the others add to it. Files without the new keys (v1–v3) still import.
Item 5 above closes N19/R2 (the last reference matched by code).

### Revised after Phase 4 (2026-12-10)

Phase 4 steps 0–3 merged as 1.16–1.19 before these notes were decided. What changed in the notes:

| Phase 4 change | Effect on the notes |
|---|---|
| Export format v3 (1.16.0) | New references go in v4; the fill-from conversion also runs for v3 files |
| `script.php` + `RecipientFields::migrateDatabase()` (1.16.0) | The fill-from migration (and A2, if chosen) uses the same install/update hook |
| `MAINTENANCE.md` "References to fields, forms and options", `DefinitionReferences`, `[N19] guard rail` | `showWhen`, `fillFrom`, `sourceFieldId` follow its four steps |
| `EmailService::getChainValuesByFieldId()` (1.16.0) | It is the by-id resolver #78–80 need; moved to a shared service |
| Recipients stored as field ids | Decision 5's "is this a recipient" check is an exact lookup |
| Save preview for removed/renamed choices (`SaveImpact`, 1.18.0) | The show-rule option guard lives there; refused, not only listed (why: `dependent-fields.md`) |
| Shared PHP/JS case files (`team-list-cases.json`, 1.17.0) | Same pattern for the show-rule evaluator |
| Schedule Solver Apply writes answers (1.19.0) | It moves to `ValueWriter` and records history as `solver`; the schedule reference fields cannot carry a show rule; write-back to the Team Number Field is refused |
| Stephen's current definition (`elementary-macomb-2026-v2.json`): optional *Arthropods Collection Check In* after a Yes/No question | The solver ignores the Yes/No answer and proposes a check-in to teams that said No; decision 10 lets the rule drive the solver |
| Stephen's `1574748` (autofill on linked-form edit), not ported by 1.19.0 | *Fill from* also fills an unanswered question on an edit page |
| Public pages unchanged | Invitation finding re-reproduced on 1.19.0 |

Phase 4 steps 4–7 (#88 passing time as a hard constraint, #87, #89, U9) are still open and do not
touch these notes.

### Decisions needed (recommendation first)

1. **#30 — what a tournament can set:** sender name + Reply-To + an optional From address restricted
   to the site's own mail domains *(recommended)* / sender name + Reply-To only.
2. **#81 — history on upgrade:** recording on for every tournament, existing ones included
   *(recommended)* / on for new tournaments only.
3. **#81 — who made a change:** the kind of change + the Joomla user when someone is logged in, no IP
   address *(recommended)* / also store the IP address.
4. **#78–80 — which parent forms a field can read from:** only forms whose entry is always saved before
   this form opens *(recommended)* / any parent form, with a live copy while both are on one page.
5. **#80 — write-back to an email address that receives emails:** refused *(recommended)* / allowed
   with a warning. Effect in your tournament: Parent Email on the Student entry receives the Student
   emails, so a family could not correct it through write-back (student and parent name still can).
6. **#80 — which field types can write back:** typed-in answers only (text, email, phone, number,
   date, time) *(recommended)* / choice fields too.
7. **#6 — rule shape:** one condition per question, on an earlier choice question of the same form
   *(recommended)* / also conditions on parent-form answers / several conditions (all / any).
8. **Build order** as listed above *(recommended)* / another order.
9. **Invitation links** (reproduced: a family's invitation lets it edit or delete the coach's entry for
   its child): A — invitation tokens, with links already sent left as they are (A1) *(recommended)* or
   rotated (A2) / B — accept, and document what an invitation grants.
10. **#6 — SCHEDULE questions with a show rule** (your Arthropods check-in only for teams answering
   Yes): allowed, and the Schedule Solver follows the rule *(recommended)* / not allowed, keep the
   optional-question workaround.

Judgment calls made in the notes, open to veto:
- write-back keeps a copy in the child entry (no live link), see `parent-fields.md`;
- a parent's "on edit" emails are not sent for a write-back;
- write-back to the schedule's Team Number Field is refused (a family could move its team);
- an answer posted for a hidden question is refused;
- removing an option that a show-rule uses is refused (schedule event names are only listed);
- the schedule reference fields (Team Number, Student Name, Student Events) cannot carry a show rule;
- *Fill from* fills unanswered questions on edit pages too (Stephen's `1574748`).
