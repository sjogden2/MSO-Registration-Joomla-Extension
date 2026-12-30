# Security Model

How the public (unauthenticated) side of com_regforms decides who may read or change what,
and the guards around it. Read this before changing a site controller, view, or the URL scheme.

---

## Access by capability link

Coaches and families have no Joomla accounts. Access is granted by **holding a submission UUID**,
delivered in email links:

| Link | Grants |
|------|--------|
| `/registration/{slug}` | Start a new registration (division) |
| `?edit={uuid}` | Read the summary of that submission **and its descendants** |
| `?edit_form={uuid}` | Edit that one submission |
| `?linked_to={uuid}&form={id}` | Add a child entry (linked form / sub-form) under that submission |

**An invitation link carries the parent entry's UUID.** `[[#linkedFormURL:…]]` renders
`?linked_to=<uuid of the entry the email is about>`, so whoever receives the invitation also holds that
entry: they can open its summary, edit it and, for a sub-form entry, delete it — e.g. a family invited
to *Student Information* can change or remove the coach's entry for that student. It does not reach the
entry's parent (rule below) or its siblings. Accepted (Stephen, 2026-12-10): the UUID is not shown on
the page and the data risk is low; answer history (#81, planned) will record every change. Design note:
`tech_docs/design/invitation-links.md`.

Rules that keep a link from granting more than its subtree:

- **No ancestor is ever exposed.** Pages reached with a UUID never print the UUID of a parent
  submission. In particular `?edit_form=` pages do not put the parent UUID in `RegFormsConfig`;
  the schedule widget sends `edit_uuid` and the server resolves the parent itself.
  (A parent holding a student link must not be able to climb to the team registration.)
- **UUIDs are unguessable.** Server-generated UUIDs use `random_bytes()` (`SubmissionValidator::newUuid()`);
  browser-generated ones use `crypto.randomUUID()`. Every UUID received is checked against
  `SubmissionValidator::UUID_PATTERN` before use, so a UUID can never carry markup.
- **IDs in one request must belong together.** For every submitted section the server checks:
  form ∈ tournament, every answered field ∈ that form, parent submission is of the form's parent
  form and in the same tournament. Divisions take no parent; sub-forms and linked forms require one.
- **Public deletion is limited to sub-form entries** (e.g. one student). Registrations (division entries)
  and linked forms cannot be deleted from the site.
- A linked form can be submitted **once** per parent submission; sub-form entries are capped at
  the form's `max_instances`.

**Intentional, limited exposure of ancestor/sibling data** (features depend on it):

- *Fill from an earlier form* (#79, 1.26.0; #78, #80, 1.27.0): a question set to fill from an ancestor question
  (Starting value, Display only or Write back) shows that ancestor's answer, so the holder of the child link sees
  the answers of the questions the admin picked (and only those): never the ancestor's UUID, never an answer a show
  rule hides. *Write back* also lets them change those answers - see "Write back" below. The question must be on an earlier form
  (`DependencyCheck`, checked on every save). Before 1.26.0 every question whose **code** matched an ancestor
  question was filled; the update converted exactly those to explicit settings, and code matching is gone.
- *Schedule data*: `form.getScheduleData` returns the team number and the names/event lists of the
  team's students to anyone holding the self-schedule link (needed to draw conflicts). For a paired question
  (1.60.0, plan Phase 13a, decided P4) it also returns the **paired team** as people read it (its number, or its
  multi-column row) and that team's **picked time** in that question — nothing else of the other team (no names, no
  link). Pairs are usually two teams of one school.
- Student conflict blocking (block events, cross-event overlaps) is enforced in the browser only; the
  server enforces timeslot existence, allowed states and capacity.

### Write back

A question in *Fill from* mode **Write back** (#80, 1.27.0) is one copy of an answer on an earlier form: the
holder of the child link (e.g. a family's *Student Information* link) can change **that one answer** of an entry
above theirs (e.g. the student's name on the team registration). This is the only way a link reaches an entry
above its own; it is opt-in per question, and only for the questions the admin sets.

- The answer is checked as the question above (choices, format rules, option limits for that entry), in the same
  lock and transaction as the family's save; any refusal fails the whole save. The entry above's history records
  it as a write-back via the family's entry. The earlier form's edit emails are not sent.
- **No ancestor is exposed:** the page gets the answer, never the entry's UUID; the server finds the entry above
  from the family's own entry.
- **Redirecting mail** (decision 5, Stephen 2026-12-10: allowed, the admin decides): if the question written back is
  an email address that receives emails (a recipient of any template), the family can redirect those emails —
  which carry the entry above's edit link. If it is the schedule's **Team number field**, the family can move its
  team in the block schedule and the Schedule Solver. The admin is **warned** (field editor, email template editor,
  and after saving either); nothing is refused and nothing is shown on the public site.
- **Display only** shows the answer read-only; an answer sent for it is refused.

## Tournament status

All site status checks go through `site/src/Service/TournamentStatus.php` (unit-tested for every
status × manager combination). *Manager* = a user logged in on the site with `core.manage` on
com_regforms. An unknown status is treated as not visible, with no writes.

| Status | Form pages (new / edit / linked) | Summary (`?edit=`) | Schedule data | Submit / edit / delete | Resend email |
|--------|----------------------------------|--------------------|---------------|------------------------|--------------|
| `draft` | 404. Managers: **test mode** — the live form with the notice "Draft — test mode: …"; submissions are stored as test entries and emails are sent (BCC list included) | 404. Managers: visible, same notice, **View/Edit**, Resend, Delete, Add | refused; served to managers | managers only, with the session token (below) | managers only, with the session token |
| `open` | normal | **View/Edit**, Resend, Delete, Add | served | allowed | allowed |
| `closed` | notice "Registration is closed — entries can be viewed but not changed"; questions rendered disabled with stored values; schedule widget read-only; no Submit / Add / Remove. Managers (N28, 1.44.0): the live form with the notice "Registration is closed — you are editing as a manager."; entries are real (not test entries), emails are sent, option limits and capacities apply | **View** buttons only (no Resend / Delete / Add). Managers: **View/Edit**, Resend, Delete, Add | served | managers only, with the session token (below) | allowed by the endpoint (no button); managers: Resend button |
| `hidden` | 404 for everyone, managers included (finished tournaments; admins use the admin views) | 404 | refused | refused | refused |

A closed form page shows the same stored values as the summary page for the same UUID, so the
read-only rendering exposes nothing new.

**Manager mode follows the public site's login** (N27, 1.43.0). The site decides "manager" from its own session,
and with Joomla's default settings an administrator login is a separate session the site never sees: a
backend-only admin gets the same 404 on a draft as anyone else. Two ways to be a manager on the site:

- **Shared Sessions** (System → Global Configuration → System → Session; recommended for sites without
  frontend logins). One login for both sides. What else it changes:
  - switching it on or off logs everyone out once (unsaved admin edits are lost);
  - it cannot be used with Force HTTPS = "Administrator only";
  - logging out on either side ends both, and one Session Lifetime applies to both;
  - an admin is logged in on the public site everywhere, and other site extensions see that account. With
    Front-end Editing = "Modules" (Joomla's default, Global Configuration → Site) pencil edit buttons appear on
    the site's modules for admins; Front-end Editing = None removes them;
  - frontend-only accounts still cannot use the administrator (`core.login.admin`);
  - families are not affected (they are not logged in).
  Global Configuration also generates a session name when the switch is turned on. Setting
  `$shared_session = true` by hand in `configuration.php` without one leaves each side on its own cookie, and the
  component treats it as off (`RegformsHelper::sharedSessions()`).
- **A frontend login** with a `core.manage` account (Joomla's Login Form module or `/component/users/login`).

While neither is in place, the admin says so where it matters, so the 404 (draft) or read-only page (closed) is
never a silent failure: the tournament editor and the Submissions page of a draft or closed tournament show a warning, and its public link on the
Tournaments list carries the same text as its tooltip (`RegformsHelper::managerViewHint()`). To see a page as a
family sees it, open it logged out or in a private window.

**Hidden is locked in the admin as well** (1.15.0). Nothing in a hidden tournament may be edited or
deleted until its status changes. The lock is enforced on the server (`site/src/Service/TournamentLock.php`):

| Where | What |
|---|---|
| Tables: Tournament, Formdefinition, Formfield, Emailtemplate | `store()` and `delete()` refuse when the row's tournament is hidden, or the tournament it would move to. Covers every editor save, the Tournaments list Delete, `saveField`, template duplicate |
| Tournament save | While hidden, the only save allowed changes the status away from hidden; a changed title, slug, description, BCC or form order in the same request is refused |
| AJAX and raw-SQL tasks | `assertEditable()` / `assertEditableFor()` first: `deleteField`, `saveField`, `deleteTemplate`, `duplicateTemplate`, `deleteForm`, `deleteEntry` and the two delete previews, `deleteTestEntries` |

Reads stay allowed: every screen, CSV and definition export, Duplicate and definition import (both
create a new tournament). The editors render read-only (`tech_docs/ADMIN.md`, "Hidden tournaments"),
but that is convenience; the server decides.

**Every new admin action that writes to a tournament's data must go through the lock** — e.g. the
Schedule Solver's Apply (it does, below), the CSV import (it does, below), a bulk resend that
records anything.
`tests/Unit/TournamentLockGateTest.php` enumerates the admin controllers' tasks (own and inherited) and
fails on a write task that neither calls `TournamentLock::` nor is listed as not writing; it also checks
that the four tables guard `store()` and `delete()`.

**Test entries.** Everything submitted in a draft is stored with `is_test = 1`, and anything later
added under a test entry inherits the flag. Their links (sent in the test emails) keep working once
the tournament opens, so: the admin Submissions view marks them **Test**, the tournament editor
offers **Delete test entries (n)**, and saving the tournament with a non-draft status while test
entries exist shows a warning.

## CSRF

Public endpoints (`form.submit`, `form.update`, `form.delete`, `form.resendEmail`) deliberately do
**not** use Joomla CSRF tokens: users submit long after their session expired. They are POST-only,
and the capability UUID in the request is what authorises the action. Admin endpoints always
check the CSRF token and an ACL permission (`core.create` / `core.edit` / `core.delete`).

Exception — **manager writes to a draft or closed tournament**: these rely on the logged-in session, so the same
endpoints accept them only with the session's CSRF token in an `X-CSRF-Token` header
(`FormController::isManagerWrite()`). Test-mode pages put the token in `RegFormsConfig.csrfToken`
/ `SummaryConfig.csrfToken`; open tournaments' pages carry no token. Without it another site could
make an admin's browser submit into a draft.

**Admin delete** (`submissions.deleteEntryPreview` / `submissions.deleteEntry`, and the tournament's
`tournament.deleteTestEntries`) needs `core.delete` and the token, and removes the entry with every
descendant (`site/src/Service/SubmissionTree.php`; `parent_submission_id` is `ON DELETE SET NULL`,
so descendants are deleted explicitly, never left as orphans).

## Abuse limits

Database-backed (`#__regforms_throttle`), so clients without cookies are limited too. Limits are
**per client IP address** and count requests: one Submit / Save Changes / Delete click is one write
however many sections and answers it carries (a team with 18 students is 1; each linked form,
added entry, edit or delete submitted later is another). Users with `core.manage` are exempt from
the write limit (testing drafts).

The client IP is `REMOTE_ADDR` unless Global Configuration → Server → **Behind Load Balancer** is
Yes (then `X-Forwarded-For`). Behind a reverse proxy or CDN with that setting off, every visitor
shares the proxy's address and the limits apply to all visitors together.


| Bucket | Limit |
|--------|-------|
| submit / update / delete per IP | 60 per hour |
| resend per IP | 20 per hour |
| resend per submission | 1 per 60 seconds |

Limits are constants at the top of `site/src/Controller/FormController.php`. The client IP comes from
`IpHelper::getIp()`; if the site is behind a proxy that hides client IPs, enable Joomla's
"Behind Load Balancer" option, otherwise all visitors share one bucket.

**Captcha** — new registrations (any request containing a division section) are checked by the
captcha plugin chosen in Components → Registration Forms → Options (default: Global Configuration →
Default Captcha). Joomla 5.4 ships no captcha plugin; install one (e.g. a Turnstile or hCaptcha
provider plugin). The widget is rendered inside `#regformsCaptchaContainer` and the value of its first
named input is sent as `captcha`. If the configured plugin cannot be loaded, registrations fail loudly
with a logged reference.

## Server-side validation

The browser validates for convenience only; `SubmissionValidator` re-checks everything:
required fields, email / phone / number (min/max) / date / time formats, choices against the
configured options, grid rows and columns, a 10,000-character cap per answer.
**Show rules** (#6) are enforced here, not only drawn: the server works out which questions are shown from the
submitted answers and the answers above the entry (same request or stored), skips `required` for hidden ones,
drops an answer sent for a hidden question without an error, and on edit removes a hidden question's stored
answer (recorded in the answer history). A rule whose source is a stored entry above is decided on the server:
the page gets the question shown or hidden, never that entry's answer (no ancestor is exposed).
Option capacity limits and schedule timeslot capacity are checked while holding a per-tournament
lock (`GET_LOCK`, `site/src/Service/TournamentMutex.php`), so concurrent submissions cannot overfill a
limit. The admin's Schedule Solver Apply writes under the same lock.
**Schedule conflicts** (1.32.0; ADMIN.md "Schedule conflicts") are checked here too, from the stored team, students
and block events — before 1.32.0 only the widget greyed them out. A new or changed pick that overlaps a student's block
event or another pick is refused unless its question allows conflicts and the request lists it in
`accepted_conflicts` (the picks the family confirmed in the submit dialog; at most 200 strings, 100 characters each).
The confirmation is a statement of intent, not an authorisation: it can only accept a conflict the question allows.
**The pair rule** (1.60.0, plan Phase 13a; `PairCheck::check()`): a new or changed pick in a paired question is
checked under the same lock against the paired team's stored pick (whichever team picks first is free). A pick that
breaks the rule is refused when the form's *Coaches may break the pair rule* is off, and otherwise unless the request
lists it in `accepted_pair_breaks` (the confirmation of the submit dialog; same limits as `accepted_conflicts`). The
CSV import counts every break as confirmed (an admin's action), but not when the setting is off. Stored breaks are not
checked again until that answer changes; the Schedule report and the Submissions page flag them.
**Block-event clashes** (1.46.0, N8): an events answer (a schedule configuration's Student Events Field) whose ticked
events have overlapping block-event times for the team is refused, naming both events, their times and the team, and
ending *Contact your tournament director to discuss your options.* Checked on submit, on edit when the events answer
changes (a stored clash is kept until then), for managers and in the CSV import alike (`ScheduleValidator::
checkBlockClashes()`, `BlockClash`). Overlap only; passing time is not checked. The accommodation is the director's: move
the team's slot in the block event. The page checks the same live (`block-clash.js`, the twin): the registration page
gets the block events with their team lists (block times are public anyway, decided N8b); a page whose team number is
stored above gets only that team's times, never the team number.

## Errors

Validation failures return their message to the user (`ValidationException`). Any other error is
logged to `administrator/logs/com_regforms.php` with a short reference, and the user sees a generic
message quoting that reference — no SQL or file paths reach the browser.
Email sending failures are reported back (submission saved, warning shown; resend returns an error).

## Email placeholders

Submitted values are inserted into the email body HTML-escaped **with `[` and `]` encoded**
(`EmailService::escapeValue()`), so a value can never become a `[[placeholder]]` for a later expansion
pass. Without this, a child-link holder could type `[[coach-email]]` into a field echoed by a block
placeholder and receive ancestor data at an address they control.

## Schedule Solver Apply

`schedulesolver.apply` (admin, POST) writes timeslots into every team's self-schedule entry, creating
entries that do not exist. It needs the form token and `core.edit`, is refused in a hidden tournament
(`TournamentLock`), and runs under the tournament's `GET_LOCK` (public submissions check capacity under
the same lock). The page keeps the solved proposal in the admin's session, keyed by a hash of every input
it depends on (teams, students' events, block events, settings, stored picks, held places). Inside the lock
Apply reads those inputs again and writes only when the hash still matches a solved proposal and the
fingerprint of its write plan matches the one the admin confirmed; any difference (a team edited its
picks, an entry was added, the schedule changed, another session) refuses the write and nothing is stored.
The search never runs inside the lock. The cache is cleared after an Apply, and its key includes the
solver's version, so a proposal from before an upgrade is solved again. It is also refused, and not offered, when the solve ran
out of time (it then returns no placements) or when the Team Number / Student Events fields cannot be read
or a schedule event name is not a choice (it would otherwise overwrite picks with *Will not participate*).
The hidden status is checked again inside the lock. Places held by entries the solver does not schedule
(test entries in a live tournament, teams without a number) count against capacity, as on the site.
The lock is held only while the inputs are read and the values written. Entries
it creates under a test entry are test entries. It sends no emails.
With shared timeslots (1.67.0) one Apply writes every self-schedule form solved together with the one posted: the
forms of one tournament (shared timeslots never cross tournaments, `SharedSlots`), read from the database, not from
the request. Same token, permission, lock and hash checks; the hash and the fingerprint cover every form of the run,
and a problem of any of them refuses the whole Apply.

**Pins** (1.34.0): `schedulesolver.pin`, `.unpin` and `.clearPins` are POST with the form token; the pin dialog's
`schedulesolver.options` is a GET carrying the session token (checked) that only reads. All four need `core.edit`
and refuse a hidden tournament, like Apply. A pin is checked against the proposal's data before it is stored: the
team entry is a scheduled team of that form, the field a SCHEDULE question of it the team needs, the time one of
its timeslots; otherwise it is refused. Pins are part of the proposal's input hash, so a pin added or removed after
the page was opened makes Apply refuse, as any other change does. Apply clears the form's pins and records the team
entries it wrote (`#__regforms_solver_applies`) in the same transaction.

## CSV import

The CSV import (1.29.0) writes entries and answers into an existing tournament, so it is held to what a public
submit or edit enforces, and more:

- Every step (upload, map, import) needs the form token, **Create and Edit**, and a tournament that is not hidden
  (`TournamentLock`, checked again inside the lock). The file stays in the admin's session; a 4 MB cap.
- One pass under the tournament's `GET_LOCK`, in one transaction, all or nothing. Never bypassed: UUID format, a UUID
  of another tournament or another form (refused; "Insert as new copies" gives new UUIDs), the parent entry (in
  the file or this tournament, of the parent form; entries are never moved), one linked entry per parent,
  Max entries of a sub-form, option limits, schedule checks (capacity; conflicts nothing allows — allowed ones need no
  confirmation in an admin's import), show rules (a hidden question's answer is dropped and
  stored ones are removed, as on an edit). **Import anyway** covers only Required questions left empty, answers that
  fail their question's check and unreadable Created/Modified times; they are listed first.
- Import commits only when the fingerprint of its writes equals the preview's, so nothing the admin did not see is
  written (an entry changed in between refuses the import).
- Display only and Write back columns are not imported (their answer is the earlier question's own column).
- Writes go through `ValueWriter` (history source *import*, the admin as user). **No emails are sent.**
- The formula guard of the export is undone exactly where the export added it (`CsvCells::unguard()`).

## Answer history

Every change to a submitted answer is recorded (#81, 1.22.0) while the tournament's **Record Answer
History** is on (default): before, after, when, how (public edit link, Schedule Solver Apply; later
write-back and rule clearing) and the Joomla user if one was logged in. **No IP addresses** — families have
no accounts, and an IP identifies nobody here. The history is admin-only (`core.manage`, Submissions view,
token-checked read); the public site never shows it. It lives exactly as long as the entry: deleting the
entry, a field, a form or the tournament deletes it (FK cascade). Only `ValueWriter` writes answers, so no
write path can skip the record (`ValueWriterGateTest`).

## Email log and reminders

The email log (1.31.0) keeps, per send attempt, the subject, the To addresses and the result — no body, no IP
address. Admin-only (`core.manage`, token-checked read); it goes with the entry (FK cascade). Reminders are an admin
action: `core.edit`, a POST with the form token, refused in a hidden tournament; each batch re-checks that every entry
still waits for the linked form and that every template is an invitation to it, so a crafted request can send nothing
else. The preview renders the template's HTML (admin-written, answers HTML-escaped as in the sent email) in an
`<iframe sandbox>` with no permissions: no scripts, no same-origin access. Sends after a submit or edit are never held
back by the hourly limit; reminders stop at it.

## Bounce check

The bounce check (1.38.0, [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md#bounces)) is the one site task that is not a public form
action: `index.php?option=com_regforms&task=bounces.check&format=json` (`site/src/Controller/BouncesController.php`).

- **Key.** It runs only with the Options' **Cron Key** in an `X-RegForms-Key` header (compared with `hash_equals`). A key
  shorter than 24 characters is treated as no key: the task does nothing. The key is never accepted in the URL (access
  logs keep URLs).
- **Guessing.** 10 wrong keys from one client IP within an hour block that IP for the rest of the hour, the right key
  included (checked before the key is compared; `#__regforms_throttle`, bucket `bounce_key`).
- **What it can do** with the key: read the bounce mailbox, store bounces and send the templates' failure notices for
  fresh bounces (1.39.0: to the addresses the template's section names, never the bounced one). It changes no entry and
  returns only counts and a one-line message, no addresses.
- **Check now** (1.40.0) runs the same check from the Submissions page: `submissions.checkBounces`, a POST with the form
  token, `core.edit` (it can send notices). Not offered on a hidden tournament; the check itself skips hidden
  tournaments' mail either way. The page shows the one-line result and the last error, never the password.
- **The mailbox is only read** (`ImapClient`: EXAMINE, `BODY.PEEK`; a unit gate fails on any writing command), over TLS
  with the certificate always verified.
- **Secrets.** The bounce user's app password and the Cron Key are stored in the component's params (as Joomla stores
  every extension setting). The Options page never carries them (a write-only field: blank keeps the saved value),
  error messages and `last_error` never contain the password, and neither is in any export.
- **Bounces stored** are tied to a logged send; they go with it, and so with the entry (FK cascade). Reports about other
  mail and about hidden tournaments' sends are not stored.

## Capacity on edit

Option limits and timeslot capacity are checked only for selections an edit **adds**. A selection the
submission already holds stays valid even if an admin later lowers the limit below the current count,
so holders can still edit their other answers.

## Known limitations

- Answers are stored as delimited strings: CHECKBOX/RANK options must not contain `|`, CHECKBOX_GRID
  columns must not contain `, `, grid rows must not contain ` | ` (such answers are rejected).
- Some third-party captcha plugins read their token from the request instead of the value passed to
  `checkAnswer()`; with the JSON submit body that can fail. Test a captcha plugin before enabling it.

## Output

- Templates escape all user data; JSON placed inside `<script>` uses
  `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`.
- CSV export prefixes cells that would be read as spreadsheet formulas with `'`
  (plain numbers and phone numbers such as `+1 555 …` / `-42` are left alone).

## CSV export

A CSV export with **Include import metadata** carries every exported entry's UUID, and a UUID is that entry's
capability link (view, edit, delete — "Access by capability link" above): the file grants whoever holds it the
same access as every family's email link. The option is off by default and the dialog says to keep the file
private. Without it the export has no UUIDs. Exports need the admin's access to the component; the submissions
screen shows the same UUIDs to the same admins.

The Schedule report's CSV (1.33.0, `schedulereport.export`) is a GET link in the report's toolbar carrying the session
token (checked; without it the request is refused). It is read-only — no entry UUIDs, every cell through `csvSafe()`
— so it stays available in a hidden tournament, like the other exports.
