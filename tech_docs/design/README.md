# Design notes

A design note is written and agreed **before** a feature is built. It records what the feature does,
the rules it follows and the decisions behind them. When the feature ships, the reference docs
(`DATABASE.md`, `ADMIN.md`, `SECURITY.md`, …) describe the result, and the note gets an **As built**
section listing every deviation.

## Phase 5 (plan: `.hermes/plans/2026-12-07_notes-backlog.md`)

Decided by Stephen on 2026-12-10 (below). Phase 4 (1.16–1.20) shipped first; the notes were revised
for it before the decisions.

| Note | Notes items | Status | Size |
|---|---|---|---|
| [tournament-sender.md](tournament-sender.md) | #30 sender per tournament | built (1.21.0) | S |
| [value-history.md](value-history.md) | #81 change history | built (1.22.0) | M |
| [dependent-fields.md](dependent-fields.md) | #6 show a question only for some answers | built (1.23.0; solver part 1.24.0) | L (with parent-form sources and the solver) |
| [parent-fields.md](parent-fields.md) | #78–80 *Fill from* an earlier form: Starting value, Display only, Write back | decided; revised 2026-12-11; built (1.26.0, 1.27.0) | M + L |
| [invitation-links.md](invitation-links.md) | — (found 2026-12-09; residue of audit S1) | decided: accepted, documented | — |

### Build order (decision 8)

One branch and PR per row, each a minor version.

1. **#30 sender** — independent and small.
2. **#81 history** — adds the one service that writes stored answers (`ValueWriter`), so the later
   items record their changes from the start: dependent fields clear answers, write-back changes a
   parent's answer.
3. **#6 dependent fields.**
4. **#79 Fill from (Starting value)** (revised 2026-12-11) — the "earlier form" picker, the by-id resolver,
   `DependencyCheck`, and the migration that replaces the code-matching autofill (plan N19 / R2).
5. **#78 Display only + #80 Write back** — the other two modes of *Fill from*; one read path for answers.

Every new admin screen or section joins the `tests/browser/admin-ui.cjs` gate and uses the colour map
in `ADMIN.md` ("Colours and actions"). Every new admin write goes through `TournamentLock`.

**Export format:** v3 is taken by 1.16.0 (recipients by field id). The Phase 5 items share **v4**: the
first one to ship bumps it, the others add to it. Files without the new keys (v1–v3) still import.
Item 5 above closes N19/R2 (the last reference matched by code).

### Decisions (Stephen, 2026-12-10)

| # | Question | Decided |
|---|---|---|
| 1 | #30 — what a tournament can set | Sender name, Reply-To, optional From (on the site's mail domains). Asked: does it work with a Google Workspace domain whose mail host is not the web server? Answer in `tournament-sender.md` ("Sending through Google Workspace") |
| 2 | #81 — history on upgrade | On for every tournament, existing ones included |
| 3 | #81 — who made a change | Kind of change + Joomla user; **no IP** |
| 4 | #78–80 — which parent forms a field can read from | Only forms whose entry is always saved before this form opens (as recommended) |
| 5 | #80 — write-back to an email that receives emails | **Allowed**, with a warning in the admin when the admin makes such a field writable. No warning on the public site: which parent fields are writable is the admin's responsibility |
| 6 | #80 — which field types can write back | **All** — the admin's responsibility |
| 7 | #6 — rule shape | One condition per question; the source **may be on a parent form** |
| 8 | Build order | As above |
| 9 | Invitation links | **Leave it** (option B): unlikely to be found while not visible, low data risk, and answer history (#81) records every change. `SECURITY.md` states what an invitation grants |
| 10 | #6 — SCHEDULE questions with a show rule | Allowed; the Schedule Solver follows the rule |

Calls made in the notes, as settled:
- **Write-back keeps one copy** (changed): the whole point is to keep the data synced. The family's
  form edits the parent's answer itself; nothing is stored on the child entry for that question.
- A parent's "on edit" emails are not sent for a write-back (confirmed).
- An answer posted for a hidden question is **dropped silently** (changed from "refused").
- Removing an option, or deleting a question, that a show rule depends on is **refused** (confirmed,
  and extended to deleting the source question).
- Write-back to the schedule's Team Number Field: **allowed with the same admin warning** as decision 5
  (changed from "refused", following decisions 5–6).
- The schedule reference fields (Team Number, Student Name, Student Events) cannot carry a show rule.
- *Fill from* fills unanswered questions on edit pages too (Stephen's `1574748`).

### Revised after Phase 4 (2026-12-10)

Phase 4 merged as 1.16–1.20 before these notes were decided. What changed in the notes:

| Phase 4 change | Effect on the notes |
|---|---|
| Export format v3 (1.16.0) | New references go in v4; the fill-from conversion also runs for v3 files |
| `script.php` + `RecipientFields::migrateDatabase()` (1.16.0) | The fill-from migration uses the same install/update hook |
| `MAINTENANCE.md` "References to fields, forms and options", `DefinitionReferences`, `[N19] guard rail` | `showWhen`, `fillFrom`, `sourceFieldId` follow its four steps |
| `EmailService::getChainValuesByFieldId()` (1.16.0) | It is the by-id resolver #78–80 need; moved to a shared service |
| Recipients stored as field ids | Decision 5's "is this a recipient" check is an exact lookup |
| Save preview for removed/renamed choices (`SaveImpact`, 1.18.0) | The show-rule option guard lives there; refused, not only listed (why: `dependent-fields.md`) |
| Shared PHP/JS case files (`team-list-cases.json`, 1.17.0) | Same pattern for the show-rule evaluator |
| Schedule Solver Apply writes answers (1.19.0) | It moves to `ValueWriter` and records history as `solver`; the schedule reference fields cannot carry a show rule |
| Stephen's current definition (`elementary-macomb-2026-v2.json`): optional *Arthropods Collection Check In* after a Yes/No question | The solver ignores the Yes/No answer and proposes a check-in to teams that said No; decision 10 lets the rule drive the solver |
| Stephen's `1574748` (autofill on linked-form edit), not ported by 1.19.0 | *Fill from* also fills an unanswered question on an edit page |
| Passing time a hard rule, block clashes, gaps (1.20.0) | No effect: the solver still decides participation from Student Events only |
| Public pages unchanged | Invitation finding re-reproduced on 1.19.0 |
