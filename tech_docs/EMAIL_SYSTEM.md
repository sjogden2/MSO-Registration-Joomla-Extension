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
- **Recipient validation** — Templates cannot be saved without at least one recipient field selected, nor with a flagged recipient. The server accepts only ids of EMAIL fields of the template's form or its ancestors.
- **Accessible fields only** — The recipient field selector only shows email fields from the current form and its parent chain (fields actually resolvable at send time), not all email fields in the tournament.

---

## Email Sending

Email logic lives in `site/src/Service/EmailService.php` (extracted from `FormModel`). Emails are sent via Joomla's `MailerFactoryInterface`. BCC addresses from the tournament's `bcc_emails` field are added to every outgoing email. Sending failures are logged to `administrator/logs/com_regforms.php` and reported back: a submit/edit still succeeds but its response carries a `warnings` entry (shown to the user); a resend returns an error. Invalid recipient addresses are skipped and logged; a template with no recipient is logged and skipped. Every attempt is recorded in the [email log](#email-log).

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
   - *Authentication*: **Require SMTP Authentication**. Add *Only accept mail from the specified IP
     addresses* too when the web server has a fixed public IP.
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

## Email log

Every attempt to send a template for an entry (1.31.0) is a row in `#__regforms_email_log`, written by
`EmailService` through `EmailLog::record()` only: when, how (`submit`, `edit`, `resend`, `reminder`), the subject as
sent, the To addresses (the tournament BCC is not listed), the result (`sent`, `failed` with the message shown and its
error-log reference, `no_recipient` when no recipient question held a valid address) and the Joomla user when one was
logged in (a public send has none). A failure to write the log is logged and never turns a sent email into an error.
The Submissions page shows an entry's log (envelope button) and flags entries whose last email failed; the reminders
page shows the last reminder. Rows go with the entry (FK cascade). Admin-only.

The **hourly limit** (Options → Email → Max Emails per Hour; 0 = none) counts `sent` rows of the last hour, site-wide,
and holds back reminders only.
