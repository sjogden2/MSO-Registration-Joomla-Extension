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

**Block placeholders** — body only:

| Syntax | Resolves To | Valid For |
|--------|-------------|-----------|
| `[[#each:form-code]]...[[/each]]` | Loop over child submissions matching form code. `[[field-code]]` inside resolves per child. | Sub-form children |
| `[[#table:form-code]]` | HTML `<table>` of child submissions: the summary page's table (fields with `show_in_results=1`). A column for every such question shown in at least one entry, in form order; blank where an entry hides it. | Sub-form children |
| `[[#list:form-code]]` | `<strong>Label:</strong> value<br>` for each field with `show_in_results=1` the entry shows (a hidden question is left out). | Own form or parent form |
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
[Separate inboxes per tournament](#separate-inboxes-per-tournament-replies-and-bounces)). The component will read them
from a bounce mailbox and tie each to the email and address it is about (plan Phase 12; the steps land over several
versions: the Message-ID and per-address rows in the [email log](#email-log) since 1.36.0, the report reader since this
section was added; the mailbox and the flags follow).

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

## Email log

Every attempt to send a template for an entry (1.31.0) is a row in `#__regforms_email_log`, written by
`EmailService` through `EmailLog::record()` only: when, how (`submit`, `edit`, `resend`, `reminder`), the subject as
sent, the To addresses (the tournament BCC is not listed), the result (`sent`, `failed` with the message shown and its
error-log reference, `no_recipient` when no recipient question held a valid address) and the Joomla user when one was
logged in (a public send has none). Since 1.36.0 it also keeps the email's **Message-ID** and one row per address the
email went to, BCC included, with where the address came from and (1.37.0) whether it was To or BCC
(`#__regforms_email_log_recipients`): a bounce quotes the
Message-ID and names the failed address, so it can be matched to the entry (plan Phase 12; emails sent before 1.36.0
cannot be matched). A failure to write the log is logged and never turns a sent email into an error.
The Submissions page shows an entry's log (envelope button) and flags entries whose last email failed; the reminders
page shows the last reminder. Rows go with the entry (FK cascade). Admin-only.

The **hourly limit** (Options → Email → Max Emails per Hour; 0 = none) counts `sent` rows of the last hour, site-wide,
and holds back reminders only.
