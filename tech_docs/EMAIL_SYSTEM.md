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

---

## Validation

- **Placeholder validation** — On save, subject and body are scanned for `[[...]]` tokens that don't map to any real field code. Invalid placeholders are listed and must be fixed before saving. Validates inside `#each` blocks against child form fields.
- **Recipient validation** — Templates cannot be saved without at least one recipient field selected.
- **Accessible fields only** — The recipient field selector only shows email fields from the current form and its parent chain (fields actually resolvable at send time), not all email fields in the tournament.

---

## Email Sending

Email logic lives in `site/src/Service/EmailService.php` (extracted from `FormModel`). Emails are sent via Joomla's `MailerFactoryInterface`. BCC addresses from the tournament's `bcc_emails` field are added to every outgoing email. Sending failures are enqueued as Joomla warnings (non-fatal).

URLs in email templates use the actual frontend SEF URLs (e.g. `yoursite.com/registration/slug?edit=uuid`).

---

## Security

- **HTML-escaping** — User-submitted data in email placeholder replacement is HTML-escaped to prevent XSS in emails.
- **BCC validation** — BCC email addresses are validated with `filter_var` and rejected if they contain newlines.
- **Rate limiting** — The resend email endpoint (`form.resendEmail`) has a 60-second rate limit per submission.

---

## Event Triggers

- `on_submit` — Fired for each created submission in `sendSubmissionEmails()`.
- `on_edit` — Fired in `sendEditEmails()` after `updateSubmission()`.
