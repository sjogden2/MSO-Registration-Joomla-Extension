# Invitation links grant the entry they hang under (residue of audit S1)

**Status:** decided 2026-12-10 — **left as it is** (decision 9, option B). Stephen: the chance that
someone works it out while it is not visible is low, the data risk is low, and answer history (#81)
records every change. `SECURITY.md` states what an invitation grants. Found while designing write-back
(#80); not part of the notes list.

## Finding (reproduced on the dev site on 1.15.0, 2026-12-09; again on 1.19.0, 2026-12-10)

Phase 4 (1.16–1.19) did not touch the public view, controller or link building; it only moved the
tournament lock into `TournamentMutex`.

`[[#linkedFormURL:<form>]]` renders `…?linked_to=<UUID of this entry>&form=<id>`
(`EmailService::resolveLinkedFormUrlPlaceholders`). A UUID is a full capability (`SECURITY.md`,
"Access by capability link"), so whoever receives the invitation also holds the entry it hangs under.

With Stephen's tournament shape (fixture `it-open`: linked form `permission` under the sub-form
`student`), using only the UUID from an invitation link:

| Request | Result |
|---|---|
| `?edit=<uuid>` | summary of the student entry (and below) |
| `?edit_form=<uuid>` | the coach's Student entry, editable, with Submit |
| `form.update` with that UUID | changed the student's name and events (then restored) |
| `form.delete` with that UUID | deleted the student entry and everything under it |

So each family, holding its child's invitation, can change or remove the coach's entry for that
child — name, events (which feed the self-schedule and event counts), or the whole student. It does not
reach other students or the team entry: since 1.9.0 edit pages no longer print the parent's UUID (the
minimum fix from audit S1). The audit's full fix — a separate token per invitation — was not built.

`SECURITY.md` describes `?linked_to=` as "add a child entry", which understates it.

## Why it matters now

Write-back (#80) is designed as "one narrow, opt-in right above the child's own entry". In Stephen's
tree the family already has more than that through the invitation. Either that is acceptable (then
write-back adds nothing new for the Student entry, and `SECURITY.md` must say what an invitation
grants), or it is not (then invitations need their own token, and write-back is the only way a family
changes the coach's data).

## Options

**A. Invitation tokens (recommended).** An invitation carries its own random token that opens or
creates only that linked form under that entry.
- New table `#__regforms_invitations` (token, parent submission, linked form); the token is created
  the first time an email renders the placeholder, and reused after.
- `?invite=<token>`: new linked entry, or redirect to its summary when already submitted. The page and
  the submit payload carry the token, never the parent UUID; the server resolves the parent.
- **Links already sent** carry the entry's UUID itself, so they keep full power until that UUID changes.
  Two ways to handle them:
  - *A1 — leave them.* New emails use tokens; links already sent keep working as before until the
    tournament is over. Nothing breaks. Simplest.
  - *A2 — rotate the entries invitations were sent for.* Every non-team entry whose form has a
    linked form under it (in Stephen's tournament: Student entries) gets a new UUID; the old one
    becomes an invitation token for each of those linked forms, so old invitations still open the
    linked form. The coach reaches the entry from the team summary as before. Team (root) entries are
    **not** rotated: their UUID is the coach's own edit link, and the self-schedule invitation goes to
    the coach. Breaks any email that sent such an entry's UUID as its edit link (`[[editURL]]` in that
    form's own templates); the update lists those templates. Run from `script.php` like the 1.16.0
    recipient migration.
- Size **M** (A2 adds a migration and its tests). Tests: each row of the table above refused with an
  invitation token; old links still open the linked form; with A2, the rotated entry is still
  reachable from the team summary and its old UUID no longer edits it.

**B. Accept and document.** `SECURITY.md` states that an invitation grants its parent entry (view,
edit, delete for sub-form entries). No code change.

Where in the order: before #80 if A, since write-back's security rules assume a child link cannot write
above itself.
