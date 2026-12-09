# Email Template System

---

## Placeholder Syntax

**Simple placeholders** — `[[field-code]]` or `[[form-code:field-code]]`
- Replaced in both subject and body.
- Uses the field's code (the `name` column), not the label.
- Resolves to the field value from this submission or its parent chain (child values take precedence).
- **Parent placeholder syntax**: `[[form-code:field-code]]` explicitly identifies which form a field belongs to (e.g. `[[team-registration:coach-email]]`). The bare `[[field-code]]` syntax still works via parent chain resolution.
- System placeholders: `[[baseURL]]` (registration page URL), `[[editURL]]` (edit link for the submission).

**Block placeholders** — body only:

| Syntax | Resolves To | Valid For |
|--------|-------------|-----------|
| `[[#each:form-code]]...[[/each]]` | Loop over child submissions matching form code. `[[field-code]]` inside resolves per child. | Sub-form children |
| `[[#table:form-code]]` | HTML `<table>` of child submissions. Columns = fields with `show_in_results=1`. | Sub-form children |
| `[[#list:form-code]]` | `<strong>Label:</strong> value<br>` for each visible field. | Own form or parent form |
| `[[#linkedFormURL:form-code]]` | URL to the linked form submission page with FK reference. | Linked child forms |

---

## Replacement Resolution

`buildReplacementMap()` walks the submission's full parent chain recursively (parent, grandparent, etc.). Child values override parent values when codes collide. This means a template on a student form can reference `[[team-name]]` from the parent team submission, or use the explicit `[[team-registration:team-name]]` form to avoid ambiguity.

Inside `[[#each:form-code]] … [[/each]]` a bare `[[field-code]]` is looked up in that child form first; codes it does not have fall through to the template's own chain. The syntax has one definition, `site/src/Service/Placeholders.php`; the sender, the editor's validation and the admin checks all use it.

---

## Renaming codes

Changing a **field code** or a **form code** in the admin rewrites the placeholders and recipients that use it, in every email template of the tournament (subject, body, recipients — including placeholders inside `href="…"` and `mailto:` links). Text outside `[[…]]` is never changed. The same rules decide what is rewritten as what the sender would resolve (`admin/src/Service/CodeRename.php`):

- **Field `x` of form `F` renamed to `y`:**
  - `[[F:x]]` is rewritten everywhere.
  - A bare `[[x]]`, and a recipient `x`, is rewritten where `F` is the only form on its lookup path with
    a field `x`. The path is the template's form and its parents; inside `#each:C` it is `C` first.
  - **Shared code:** where another form on that path also has a field `x` (e.g. `team-number` on both the
    team and the student form), the token is **not changed**. It is listed for you to check, because
    which value it shows depends on the entry.
- **Form code renamed:** `[[old:…]]`, `[[#list|#table|#each|#linkedFormURL:old]]` and recipients
  `old:…` are rewritten.
- **Refused:** a rename onto a code that an existing placeholder or recipient already uses, where that
  placeholder would then start to mean the renamed field or form. The save is refused with the template
  named; change that placeholder first.
- **Linked-form autofill** (a field with the same code as an ancestor's field is filled from it) is not
  rewritten; the save dialog lists the pairs a field rename breaks or creates.

---

## Validation

- **Placeholder validation** — On save, subject and body are scanned for `[[...]]` tokens that don't map to any real field code. Invalid placeholders are listed and must be fixed before saving. Validates inside `#each` blocks against child form fields.
- **Recipient validation** — Templates cannot be saved without at least one recipient field selected.
- **Accessible fields only** — The recipient field selector only shows email fields from the current form and its parent chain (fields actually resolvable at send time), not all email fields in the tournament.

---

## Email Sending

Email logic lives in `site/src/Service/EmailService.php` (extracted from `FormModel`). Emails are sent via Joomla's `MailerFactoryInterface`. BCC addresses from the tournament's `bcc_emails` field are added to every outgoing email. Sending failures are logged to `administrator/logs/com_regforms.php` and reported back: a submit/edit still succeeds but its response carries a `warnings` entry (shown to the user); a resend returns an error. Invalid recipient addresses are skipped and logged; a template with no recipient is logged and skipped.

URLs in email templates use the actual frontend SEF URLs (e.g. `yoursite.com/registration/slug?edit=uuid`).

---

## Security

- **HTML-escaping** — User-submitted data in email placeholder replacement is HTML-escaped to prevent XSS in emails.
- **BCC validation** — BCC email addresses are validated with `filter_var` and rejected if they contain newlines.
- **Rate limiting** — `form.resendEmail` allows one resend per submission per 60 seconds and 20 per client IP per hour; submissions are limited per IP as well (database-backed, see [SECURITY.md](SECURITY.md#abuse-limits)).

---

## Event Triggers

- `on_submit` — Fired for each created submission in `sendSubmissionEmails()`.
- `on_edit` — Fired in `sendEditEmails()` after `updateSubmission()`.
