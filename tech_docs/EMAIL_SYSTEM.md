# Email Template System

---

## Placeholder Syntax

**Simple placeholders** — `[[field-code]]` or `[[form-code:field-code]]`
- Replaced in both subject and body.
- Uses the field's code (the `name` column), not the label.
- Resolves to the field value from this submission or its parent chain (child values take precedence).
- A question of the form that is hidden by a show rule, or not answered, resolves to nothing. A code no form on the
  path has stays as written, so a typo shows. Timeslots read as times (`09:00 AM`). Values come from
  `ShownAnswers` (`FRONTEND.md`, "Shown answers"), as on the summary page.
- **Parent placeholder syntax**: `[[form-code:field-code]]` explicitly identifies which form a field belongs to (e.g. `[[team-registration:coach-email]]`). The bare `[[field-code]]` syntax still works via parent chain resolution.
- System placeholders: `[[baseURL]]` (registration page URL), `[[editURL]]` (edit link for the submission).
- **A multi-column question** (1.61.0, plan Phase 13b): `[[code]]` is the row as shown (*Oakbrook Second — 30 —
  Alternate*); `[[code.column-code]]` (and `[[form-code:code.column-code]]`) is one cell — the table's current cell for
  the answer's key, or the cell it was stored with when the table lost that row. The editor lists one button per
  column. Renaming a column's code in the field editor rewrites them (the save dialog lists the changes); a field code
  rename keeps the column part; deleting the question names them among the references that break.

**Block placeholders** — body only:

| Syntax | Resolves To | Valid For |
|--------|-------------|-----------|
| `[[#each:form-code]]...[[/each]]` | Loop over child submissions matching form code. `[[field-code]]` inside resolves per child. | Sub-form children |
| `[[#table:form-code]]` | HTML `<table>` of child submissions: the summary page's table. A column for every question shown in at least one entry, in form order; blank where an entry hides it. | Sub-form children |
| `[[#list:form-code]]` | `<strong>Label:</strong> value<br>` for each field the entry shows (a hidden question is left out). | Own form or parent form |
| `[[#changes]]` | What this edit changed (1.50.0, N34): one line per changed answer, `Label: old → new` (as shown; `—` for no answer), in form order. Only the edited entry's own answers of questions it shows after the edit; answers a rule cleared or a Write back question changed are left out. Built from the edit itself, so it works with answer history off. Empty when nothing changed and in every email that is not an edit's (submit, resend, reminders, failure notices). Body only. | Any template (useful in On Edit) |
| `[[#linkedFormURL:form-code]]` | URL to the linked form submission page with FK reference. | Linked child forms |

---

## Replacement Resolution

`buildReplacementMap()` walks the submission's full parent chain recursively (parent, grandparent, etc.). Child values override parent values when codes collide. This means a template on a student form can reference `[[team-name]]` from the parent team submission, or use the explicit `[[team-registration:team-name]]` form to avoid ambiguity.

Inside `[[#each:form-code]] … [[/each]]` a bare `[[field-code]]` is looked up in that child form first; codes it does not have fall through to the template's own chain. The syntax has one definition, `site/src/Service/Placeholders.php`; the sender, the editor's validation and the admin checks all use it.

---

## Recipients

A template's recipients are **EMAIL fields**, chosen in the editor from the fields of the template's form and its ancestors, and stored by **field id** (`email_templates.recipient_fields`, `[{"field_id": 12}]`; `site/src/Service/RecipientFields.php`). The code and label in the editor are display only, so renaming a field, or giving another field its old code, never changes who is emailed. At send time each id is looked up in the answers of the submission and its parent submissions (`EmailService::getChainValuesByFieldId`, through `Answers`: a *Display only* or *Write back* question has the address above); an empty or invalid address is skipped, and a template with no usable recipient sends nothing (logged; a resend reports "no valid recipient").

- **Flagged recipient:** when the field a row points at is deleted (or the row came from an old file/database and matched no field), the row is kept as `{"field_id": 0, "field_name": "<what it was>"}`. The editor shows it with a **Field not found** chip and blocks Save until it is replaced or removed; the server refuses it too (`EmailtemplateTable::check`). It sends nothing meanwhile.
- **Duplicate and import:** copies point at the copied fields (ids remapped like `schedule_config.fieldRefs`). Export format **v3** and later carry ids; v1/v2 files carry codes (`{"field_name": "…"}`, optionally prefixed `form-code:`), which the import resolves within each template's form and its ancestors — a code that matches nothing becomes a flagged row and an import warning.
- **Upgrade from before 1.16.0:** `script.php` converts stored codes to ids after every install/update (`RecipientFields::migrateDatabase`, repeatable): a bare code takes the nearest form's field (what the old sender did), `form-code:field` that form's field. Rows that match nothing stay flagged and are listed in the installer messages and the Joomla log.
- **Write back** (#80): when a *Write back* question lets families change an address a template sends to, the
  template editor shows a warning under that recipient, and saving shows it again; the save goes through
  ([SECURITY.md](SECURITY.md#write-back)).
- **To or BCC** (1.37.0, plan Phase 12 N38): each recipient question is sent as **To** or **BCC** (*Send as* in the
  editor; stored as `{"field_id": 12, "bcc": true}`, no `bcc` = To). Two boxes under the questions hold **fixed
  addresses** that receive every email of the template: *Fixed To* and *Fixed BCC* (`email_templates.fixed_to`,
  `fixed_bcc`). Separate them with commas, semicolons, spaces or line breaks; they are stored comma-separated, an address
  repeated in another case once (`site/src/Service/AddressList.php`, which also reads the tournament BCC list). An entry
  that is not an address is refused on save and left out on import, with a warning.
- **Someone must be in To.** A template needs at least one To recipient (a question sent as To, or a fixed To address);
  BCC is optional. At send time an entry with no To address gets no email at all, its BCC recipients and the tournament
  BCC included (`no_recipient` in the email log).
- Order and duplicates: To first (questions, then fixed To), then BCC (questions, fixed BCC, then the tournament BCC).
  An address in both is sent once, as To.
- Fixed addresses go out for every entry, so a Reminders send to 50 entries sends 50 emails to each fixed address. The
  Reminders page lists them in each row (BCC ones marked *BCC*) and in the preview.
- **Not recipients:** email-body placeholders (`[[…]]`) stay text and are rewritten on a code rename (below).

---

## Renaming codes

Changing a **field code** or a **form code** in the admin rewrites the placeholders that use it, in every email template of the tournament (subject and body — including placeholders inside `href="…"` and `mailto:` links). Recipients need no rewriting: they are stored by id (above). Text outside `[[…]]` is never changed. The same rules decide what is rewritten as what the sender would resolve (`admin/src/Service/CodeRename.php`):

- **Field `x` of form `F` renamed to `y`:**
  - `[[F:x]]` is rewritten everywhere.
  - A bare `[[x]]` is rewritten where `F` is the only form on its lookup path with
    a field `x`. The path is the template's form and its parents; inside `#each:C` it is `C` first.
  - **Shared code:** where another form on that path also has a field `x` (e.g. `team-number` on both the
    team and the student form), the token is **not changed**. It is listed for you to check, because
    which value it shows depends on the entry.
- **Form code renamed:** `[[old:…]]` and `[[#list|#table|#each|#linkedFormURL:old]]` are rewritten.
- **Refused:** a rename onto a code that an existing placeholder already uses, where that
  placeholder would then start to mean the renamed field or form. The save is refused with the template
  named; change that placeholder first.
- **Fill from** points at the question itself (by id), so a code rename does not affect it (1.26.0; before, linked
  forms were filled by matching codes and the save dialog listed the pairs a rename broke).

---

## Validation

- **Placeholder validation** — On save, subject and body are scanned for `[[...]]` tokens that don't map to any real field code. Invalid placeholders are listed and must be fixed before saving. Validates inside `#each` blocks against child form fields.
- **Recipient validation** — Templates cannot be saved without at least one To recipient (a recipient question sent as To, or a fixed To address), nor with a flagged recipient or a fixed address that is not an address. The server accepts only ids of EMAIL fields of the template's form or its ancestors.
- **Accessible fields only** — The recipient field selector only shows email fields from the current form and its parent chain (fields actually resolvable at send time), not all email fields in the tournament.

---

## Email Sending

Email logic lives in `site/src/Service/EmailService.php` (extracted from `FormModel`). Emails are sent via Joomla's `MailerFactoryInterface`. BCC addresses from the tournament's `bcc_emails` field are added to every outgoing email (read with `AddressList`: commas, semicolons, spaces or line breaks; an entry that is not an address is skipped). Sending failures are logged to `administrator/logs/com_regforms.php` and reported back: a submit/edit still succeeds but its response carries a `warnings` entry (shown to the user); a resend returns an error. Invalid recipient addresses are skipped and logged; a template with no recipient is logged and skipped. Every attempt is recorded in the [email log](#email-log).

URLs in email templates use the actual frontend SEF URLs (e.g. `yoursite.com/registration/slug?edit=uuid`).

### Sender

Each tournament can set its own **Sender Name**, **Reply-To Address** and **From Address** (tournament
editor, Settings; added in 1.21.0). Every email of the tournament uses them — submit, edit, resend, test
emails in a draft. An empty field uses the site's setting (Global Configuration → Server → Mail: From
email, From name, Reply-To).

- **From** must be on a domain the site's mail server may send for, or receiving servers mark it as spam
  or reject it (SPF/DKIM/DMARC). The allowed domains are Registration Forms → Options → Email →
  **Sender domains**, or, when that is empty, the domain of the site's From email. Another domain is
  refused on save, and a definition import leaves it out with a warning. A personal address (gmail.com,
  yahoo.com) belongs in **Reply-To**, which accepts any address.
- **Sending through Google Workspace**: see [Google Workspace SMTP relay](#google-workspace-smtp-relay) below.
- Before 1.21.0 the site's Reply-To setting was not applied to these emails (Joomla's mailer leaves it
  to the caller); now it is, when the tournament has none.

### Google Workspace SMTP relay

For a domain whose mail is Google Workspace while the website runs elsewhere. Google's relay sends as any
address on the Workspace domain, so every tournament can have its own From. Google's pages: *Route outgoing
SMTP relay messages through Google* and *Send email from a printer, scanner, or app*.

1. **Google Admin console** (needs the Gmail Settings admin privilege) → Apps → Google Workspace → Gmail →
   **Routing** → **SMTP relay service** → Configure (top-level organisation only):
   - *Allowed senders*: **Only addresses in my domains** (the From may be any address on the primary
     domain, mailbox or not).
   - *Authentication*: **Require SMTP Authentication**. Leave *Only accept mail from the specified IP
     addresses* off unless you need it: the app password is the real gate, and a hosting provider's
     outgoing address can differ from the one its dashboard shows or change on a server move (see
     [Troubleshooting](#troubleshooting-the-relay) for how to find the real one).
   - *Encryption*: **Require TLS encryption**.
   Save. Changes can take up to 24 hours (usually minutes).
2. **The sign-in account**: a Workspace user with Gmail, 2-Step Verification on, and an **app password**
   (Google Account → Security → App passwords). Workspace no longer accepts the normal password from apps.
3. **Joomla** → System → Global Configuration → Server → Mail: Mailer **SMTP**; From Email e.g.
   `registration@<domain>`; SMTP Host `smtp-relay.gmail.com`; Port **587**; Security **STARTTLS**;
   Authentication **Yes**; Username = the full address of that user; Password = the app password.
   Save, then **Send Test Mail**.
4. **Registration Forms → Options → Email → Sender domains**: the Workspace domain (empty works too when the
   site's From email is on it).
5. **Check**: send a test to a Gmail address → ⋮ → *Show original*: SPF, DKIM and DMARC should all say
   **PASS**, DKIM for the Workspace domain. DKIM needs Gmail → *Authenticate email* to show *Authenticating
   email* in the Admin console.

Limits: 10,000 messages per user per day, at most 100 recipients per message (To + BCC). Google suggests the
server present its own name, not `localhost`, in EHLO; a relay refusal that mentions HELO points there.

#### Troubleshooting the relay

- **"MAIL FROM command failed"** (Joomla's test mail shows it without Google's reason) means the connection,
  TLS and sign-in worked and Google refused the sender or the source. A wrong password fails earlier, with
  "Could not authenticate". Check, in order:
  1. **The IP restriction.** Test with it off: if the mail then goes through, the listed IP is not the one
     Google sees. The address a host's dashboard shows (on SiteGround: *IP and Name Servers*) is the site's
     *incoming* address; connections out can leave from another address, or over IPv6.
  2. **Allowed senders.** *Only registered Apps users in my domains* refuses a From that is not a real user
     (a group or alias); use *Only addresses in my domains*.
  3. **Authentication** set to *No* in Joomla while the relay requires it.
  4. **Not saved yet**: Google says up to 24 hours.
- **Finding the real outgoing IP**: with the restriction off, send a test mail to Gmail → ⋮ → *Show original*
  → the lowest `Received:` header, `from <host> ([x.x.x.x])`, is the address Google saw (an IPv6 address if it
  came over IPv6). Enter exactly that one. After a hosting migration the address may change and the same error
  returns; then repeat this.
- For the full reply, `swaks --server smtp-relay.gmail.com:587 -tls --auth LOGIN --auth-user <sign-in user>
  --from <From> --to <your address>` prints Google's `550 5.7.x` text. Do not paste the app password anywhere.

#### Separate inboxes per tournament (replies and bounces)

The component sends each email with the tournament's **From** as both the header From and the envelope sender, and
sets **Reply-To** only when one is configured. Replies go to Reply-To, or to From when there is none. Bounces (failed
deliveries) go to the envelope sender, which is From, never to Reply-To. A From address with nothing behind it
therefore loses both. Give each tournament an address that receives mail:

1. **Admin console** → Directory → Groups → create one group per tournament, e.g.
   `<tournament>@<domain>`. A group needs no licence.
2. Group settings: **Access type** *Collaborative inbox* (members read and reply in the Groups UI) or deliver to
   members' inboxes; **Who can post** *Anyone on the web*. Replies and bounce notices come from outside the
   domain, and a group that only takes posts from members drops them silently.
3. In the tournament's email settings set **From** to the group address. Leave Reply-To empty, or set it only when
   replies should go somewhere other than where bounces go.

The relay's *Only addresses in my domains* accepts a group as From. Tournaments running at once stay separate
because each has its own group.


---

## Security

- **HTML-escaping** — User-submitted data in email placeholder replacement is HTML-escaped to prevent XSS in emails.
- **BCC validation** — BCC email addresses are validated with `filter_var` and rejected if they contain newlines.
- **Sender validation** — the tournament's From and Reply-To are checked on save (valid address, no line breaks; From on an allowed sender domain); line breaks are removed from the sender name, so none of them can add a mail header.
- **Rate limiting** — `form.resendEmail` allows one resend per submission per 60 seconds and 20 per client IP per hour; submissions are limited per IP as well (database-backed, see [SECURITY.md](SECURITY.md#abuse-limits)).

---

## Event Triggers

- `on_submit` — Fired for each created submission in `sendSubmissionEmails()`.
- `on_edit` — Fired in `sendEditEmails()` after `updateSubmission()`.
- Resend (summary page) — the entry's `on_submit` emails again (`resendSubmissionEmail()`).
- Reminders (admin, 1.31.0) — the *invitations* to a linked form, sent again to the entries that have not submitted it
  (`sendReminder()`; [ADMIN.md](ADMIN.md#reminders-viewreminders)). An invitation is an enabled template of the
  linked form's parent form whose body has `[[#linkedFormURL:<code>]]`, found with the sender's own pattern
  (`Placeholders::LINKED_URL`), so renaming the code (which rewrites the token) keeps it an invitation.

## Bounces

A bounce is a delivery report sent back to the envelope sender, the tournament's From (see
[Separate inboxes per tournament](#separate-inboxes-per-tournament-replies-and-bounces)). The component reads them
from a bounce mailbox and ties each to the email and address it is about (plan Phase 12): the Message-ID and per-address
rows in the [email log](#email-log) since 1.36.0, reading and storing bounces since 1.38.0 ([Setting up
bounces](#setting-up-bounces)), the template's notice since 1.39.0 ([Failures and bounces](#failures-and-bounces)), and
on the Submissions page with **Check now** since 1.40.0 ([What the admin sees](#what-the-admin-sees)).

**Reading a report** (`site/src/Service/BounceReport.php`, no mail extension needed):

- **Which messages:** a `multipart/report`, a message with `X-Failed-Recipients`, or mail from a mail system
  (*mailer-daemon*, *postmaster*, *Mail Delivery Subsystem*), judged from the headers alone. Replies and out-of-office
  answers are left alone.
- **Google's relay** sends its own format: the delivery-status part is empty; the failed addresses are in
  `X-Failed-Recipients`, the reason is the heading (*Address not found*) plus Google's text after *The response was:*,
  and the original email's headers (Message-ID, subject) come in a `text/rfc822-headers` part.
- **Other servers** (a report sent after they accepted the email) use RFC 3464 status blocks: one per recipient with
  `Final-Recipient`, `Action`, `Status` and `Diagnostic-Code`. Where both exist the blocks win; the reason is Google's
  text when it names that address, else the diagnostic.
- **The email it is about:** the original Message-ID (from the returned headers, else `In-Reply-To`, else the last
  `References` entry), matched later against `email_log.message_id`.
- **Kinds:** *failure* (at least one recipient failed), *delay* (only delayed ones: ignored, Google sends a failure if it
  gives up), *unreadable* (from a mail system but no recipient could be read: kept for the admin to see, never dropped).
- A reason is one line of at most 500 characters. Quoted-printable and base64 text, other charsets, encoded subjects and
  either line ending are read.
- Tests: `tests/Unit/BounceReportTest.php` on `tests/Unit/fixtures/bounces/`, one of which is a real Google bounce with
  its addresses replaced.

**Reading the mailbox** (`site/src/Service/ImapClient.php`, pure PHP over TLS; the host has no `imap` extension, and
PHP 8.4 dropped it from core):

- **Read-only.** It sends LOGIN, EXAMINE (the folder opens read-only), UID SEARCH, UID FETCH with `BODY.PEEK` (nothing
  is marked read) and LOGOUT, nothing else: no message is ever deleted, moved or flagged. A unit test fails if a writing
  command appears in the source.
- **The server's certificate is always verified** (the system CA bundle); a caller cannot turn it off.
- **Position:** each message has a UID that only grows within the folder's UIDVALIDITY, so the reader can remember the
  last UID it handled and ask only for newer ones (`uidsFrom`), or start from a day (`uidsSince`). It reads headers
  first (`headers`: header block and size) and downloads a whole message (`message`) only when the headers say it is a
  report.
- **Sign-in:** the user and password are sent with IMAP LOGIN over the TLS connection; both must be plain ASCII (a Google
  app password is). Errors name the host and the server's reply, never the password; a refused sign-in reminds the admin
  that Gmail needs an app password and IMAP turned on.
- Tested against a scripted server (`tests/README.md`), and checked against `imap.gmail.com` (TLS, greeting, logout).

**A check** (`site/src/Service/BounceCheck.php`, 1.38.0; run by the cron URL):

- **Only while some tournament is not hidden.** With every tournament hidden it does not connect, and the position does
  not move.
- **Where it starts.** The mailbox position is the last UID handled, kept with the folder's UIDVALIDITY and the mailbox
  it belongs to (`user@host:port/folder`). The first read (or after the mailbox setting or the UIDVALIDITY changes)
  starts one day before the oldest logged send that a report could still be about: one with a Message-ID, of a
  tournament that is not hidden. Older mail is never read. With nothing to read it starts after the newest message.
- **What it downloads.** Headers first, in batches of 100; a whole message only when its headers say it is a delivery
  report (`BounceReport::isCandidate()`) and it is under 5 MB.
- **Which reports are stored** (`BounceMatch`, Joomla-free): one whose Message-ID names a logged send of a tournament that
  is not hidden. Each failed address becomes a row, tied to that send's recipient row with the same address (any
  case), or to none when the send did not go to it (listed, never dropped). An unreadable report of a logged send is one
  row without an address. Delay notices, reports about other mail (the bounce user also gets the groups' own mail) and
  reports about hidden tournaments' sends are counted, not stored.
- **Once.** A report is stored once (its own Message-ID, else a hash of it), also when it is read again after the position
  was reset.
- **When it arrived.** Each bounce keeps the time the bounce mailbox received the report: the IMAP server's own
  INTERNALDATE, not the report's Date header (written by the bouncing server, so not to be trusted).
- **Only fresh bounces notify** (decided 2026-12-21; [Failures and bounces](#failures-and-bounces)). A bounce is
  notified only when it was read within **48 hours** of arriving. Older ones (read after
  every tournament was hidden for a while, after a cron outage, on the first read of the mailbox, or a report that came
  days late) are stored and shown to the admin as *too old to notify*, and never emailed to anyone: a family must not get
  a notice about an email from months ago. A bounce without an arrival time is never notified. While every tournament is
  hidden the position does not move, so the backlog is read when one is shown again: admin flags only.
- **Limits.** One check at a time (a named database lock; a second one stops at once); about 20 seconds per run, the rest
  read by the next run. A run that cannot read the mailbox keeps the position and records why
  (`#__regforms_bounce_mailbox.last_error`); the cron URL answers HTTP 500 with the reason.
- **Check now** (1.40.0): the same check from the Submissions page, for an admin with Edit permission; the page then shows
  its one-line result. Site-wide like the cron URL (hidden tournaments' mail stays unread).

### Failures and bounces

Each email template has a **Failures and bounces** section (1.39.0, plan Phase 12 step 4b;
`site/src/Service/FailureNotice.php`). Off (the default): a failure is only recorded, for the Submissions page. On
(**Send a Notice**): a **notice** goes out, written like the template itself.

- **Its own subject, body and recipients:** recipient questions (To or BCC, like the email's), **Fixed To** and
  **Fixed BCC**. It needs a subject, a body and a To recipient while it is on (Save refuses it otherwise, naming the
  section); while it is off its text is kept and not required. A new template's section starts from a default text.
- **Placeholders:** everything the email can use (the entry's answers, `[[editURL]]`, blocks), plus four of its own,
  allowed only in the section: `[[failedAddress]]`, `[[failureReason]]`, `[[failedSubject]]` and `[[failedAt]]` (site
  time zone). Where a question has one of these codes, the notice's own value wins; such a question cannot be used in
  the email itself.
- **When:**
  - **The send fails** (the mail server refused it, the connection failed): the notice follows at once.
    `[[failedAddress]]` is the email's To addresses, `[[failureReason]]` names the error-log reference, nobody is left out.
  - **An address bounces** (read by the [bounce check](#bounces)): only an address that came from a **recipient
    question** (the entry's own); a fixed or BCC address is the tournament's and is only flagged. The bounced address
    is left out of every recipient list, the tournament BCC list included.
- **Never:**
  - for a bounce read more than **48 hours** after it arrived (`FailureNotice::MAX_AGE_HOURS`; *too old*);
  - twice for the same failure (another report of the same address and email: *duplicate*);
  - for a notice that failed or bounced (no notice of a notice);
  - when the template was deleted since (*no template*).
- **The tournament's BCC list** gets a copy, as with every email; the sender is the tournament's.
- **Recorded:** the notice is its own email-log row (`source` *notice*, `notice_for` = the email it is about), listed in
  the entry's emails. What became of it is kept with the failure: `email_log.notice` for a failed send,
  `email_bounces.notice` for a bounce (*sent*, *failed*, *no_recipient*, *off*, *too_old*, *duplicate*, *no_template*).
  A notice never sets or clears an entry's flag ([What the admin sees](#what-the-admin-sees)).
- A notice is sent while its section is on, whether or not the template itself is enabled (the email can have been
  turned off since).

### What the admin sees

The Submissions page (1.40.0, plan Phase 12 step 5; `site/src/Service/EmailState.php`) shows failures and bounces **per
entry and address**, not per entry:

- **The latest email of an entry to an address decides.** A send that failed, or that bounced at that address, flags it.
  It stays flagged until a later email of the same entry to the same address goes out without a bounce, or until the
  answer that gave the address no longer holds it (the family corrected it, or the question was deleted; read now
  through the answers). An email to **another** address (another template, another person) never clears it.
- **Notices never decide.** A delivered notice does not clear the failure it is about; a failed notice flags nothing
  by itself (its outcome shows on the failure it was for).
- **The tournament's own addresses** (a template's Fixed To/BCC, the tournament BCC list) that bounced are listed once on
  the stats card, flag no entry and are never notified; a later email to one that does not bounce clears it. A send that
  failed as a whole flags its fixed addresses with the entry (the whole email failed).
- **A report the component could not read**, or one naming an address the email did not go to, flags the entry
  (*Bounced*) until a later email of that entry goes out without any report; the Emails dialog lists it (open it in the
  bounce mailbox).
- Emails logged before 1.36.0 (no per-address rows) flag the entry as a whole until any later email of it is sent.

Where it shows:

- **Chips** on the entry (and its division row, for the entries below it): red **Email failed**, **Bounced** or
  **Notification failed** while nobody was told; amber **Email failed · notified** / **Bounced · notified** once the
  notice went out. The worst one names the chip; its tooltip lists every address with when, why and what became of the
  notice (*notice sent*, *not notified: the template's notice is off*, *… read more than 48 hours after it arrived*, *a
  tournament address* …).
- **Failures and bounces** card: the entries flagged; the tournament's own addresses that bounced; when bounces were
  last read, or why the last check failed; buttons for the rows by state; **Check now**. Shown while any row is flagged,
  a tournament address bounced, or reading bounces is on.
- **Emails** filter: *Failed*, *Bounced*, *Not notified*, *Notified* (a row matches when any of its addresses does).
- **Emails dialog:** each email lists its addresses (To or BCC, a fixed or tournament address) with a **Bounced** chip,
  the reason and what became of its notice; a failed send says what became of its notice; a notice names the email it
  is about.

### Setting up bounces

Needs 1.38.0 and the tournaments' From addresses set up as groups ([Separate inboxes per
tournament](#separate-inboxes-per-tournament-replies-and-bounces)).

1. **A bounce user** (Admin console → Directory → Users → Add new user), e.g. `bounces@<domain>`. It needs a licence with
   Gmail. Sign in as it once, turn on **2-Step Verification**, then create an **app password** (Google Account → Security
   → App passwords). Copy it now: Google shows it once.
2. **IMAP on** for it: Admin console → Apps → Google Workspace → Gmail → **End User Access** → *POP and IMAP access*:
   enable IMAP for the bounce user's organisational unit.
3. **Member of every tournament group**, with **Subscription** *Each email* (Admin console → Directory → Groups → the
   group → Members → Add members). Bounces come to the group's address; the group delivers them to its members. **A
   new tournament's group needs the bounce user added too**, or its bounces are never read.
4. **Options** (Components → Registration Forms → Options → **Bounce Mailbox**): *Read Bounces* Yes; *IMAP Server*
   `imap.gmail.com`, *Port* 993, *User* the bounce user's address, *App Password* the app password, *Folder* `INBOX`.
   The app password and the Cron Key are never shown again once saved: leave the box blank to keep them, type a new
   value to replace one.
5. **Cron Key** (same tab): a random value of at least 24 characters, e.g. from a password manager. Changing it stops
   the cron job until the job has the new key.
6. **Cron job** (SiteGround: Site Tools → Devs → **Cron Jobs**), every 15 minutes. The Bounce Mailbox tab shows this
   command with the site's address filled in (**Cron Job**, with a Copy button, since 1.76.0); put the Cron Key in:

   ```
   curl -sS --fail-with-body -H 'X-RegForms-Key: <the Cron Key>' 'https://<site>/index.php?option=com_regforms&task=bounces.check&format=json'
   ```

   The key goes in a header, so it stays out of the web server's access log. The answer is JSON: `success`, a one-line
   `message` (e.g. *Read 12 messages (1 delivery report): 1 bounce stored.*) and the counts. HTTP 500 when the mailbox
   could not be read (`--fail-with-body` then makes the job fail and show why), 403 for a missing or wrong key, 429 after
   10 wrong keys from one address within an hour.
7. **Try it:** in a draft tournament, submit a test entry whose email address is at a domain that does not exist (a typo
   of a real one). Google bounces it within a minute; **Check now** on the Submissions page (or the next cron run)
   reads it, and the entry shows **Bounced**.

## Email log

Every attempt to send a template for an entry (1.31.0) is a row in `#__regforms_email_log`, written by
`EmailService` through `EmailLog::record()` only: when, how (`submit`, `edit`, `resend`, `reminder`, `notice` for a
[failure notice](#failures-and-bounces), 1.39.0), the subject as
sent, the To addresses (the tournament BCC is not listed), the result (`sent`, `failed` with the message shown and its
error-log reference, `no_recipient` when no recipient question held a valid address) and the Joomla user when one was
logged in (a public send has none). Since 1.36.0 it also keeps the email's **Message-ID** and one row per address the
email went to, BCC included, with where the address came from and (1.37.0) whether it was To or BCC
(`#__regforms_email_log_recipients`): a bounce quotes the
Message-ID and names the failed address, so it can be matched to the entry (plan Phase 12; emails sent before 1.36.0
cannot be matched). A failure to write the log is logged and never turns a sent email into an error.
The Submissions page shows an entry's log (envelope button) and flags failed and bounced addresses ([What the admin
sees](#what-the-admin-sees)); the reminders page shows the last reminder. Rows go with the entry (FK cascade). Admin-only.

The **hourly limit** (Options → Email → Max Emails per Hour; 0 = none) counts `sent` rows of the last hour, site-wide,
and holds back reminders only.
