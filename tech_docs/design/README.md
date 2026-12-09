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
| [dependent-fields.md](dependent-fields.md) | #6 show a question only for some answers | proposed | M–L |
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

**Overlap with Phase 4:** Phase 4 step N19/R1 (recipients by field id) also changes the tournament
export format. Whichever ships first takes format **v3**; the other extends it. Item 5 above closes
N19/R2.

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

Judgment calls made in the notes, open to veto: write-back keeps a copy in the child entry (no live
link), see `parent-fields.md`; a parent's "on edit" emails are not sent for a write-back; an answer
posted for a hidden question is refused; removing an option that a show-rule uses is refused.
