# Security Model

How the public (unauthenticated) side of com_regforms decides who may read or change what,
and the guards around it. Read this before changing a site controller, view, or the URL scheme.

---

## Access by capability link

Coaches and parents have no Joomla accounts. Access is granted by **holding a submission UUID**,
delivered in email links:

| Link | Grants |
|------|--------|
| `/registration/{slug}` | Start a new registration (root form) |
| `?edit={uuid}` | Read the summary of that submission **and its descendants** |
| `?edit_form={uuid}` | Edit that one submission |
| `?linked_to={uuid}&form={id}` | Add a child entry (linked form / sub-form) under that submission |
| `/registration/{slug}/roster?team={uuid}` | Read-only roster of that submission's subtree |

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
  form and in the same tournament. Root forms take no parent; sub-forms and linked forms require one.
- **Public deletion is limited to sub-form entries** (e.g. one student). Registrations (root)
  and linked forms cannot be deleted from the site.
- A linked form can be submitted **once** per parent submission; sub-form entries are capped at
  the form's `max_instances`.

## Tournament status

| Status | Public pages | Submit / edit / delete | Resend email |
|--------|--------------|------------------------|--------------|
| `draft` | 404, except for users with `core.manage` on com_regforms (logged in on the site) | refused | refused |
| `open` | normal | allowed | allowed |
| `closed` | forms replaced by a "registration is closed" notice; summaries stay readable | refused | allowed |

## CSRF

Public endpoints (`form.submit`, `form.update`, `form.delete`, `form.resendEmail`) deliberately do
**not** use Joomla CSRF tokens: users submit long after their session expired. They are POST-only,
and the capability UUID in the request is what authorises the action. Admin endpoints always
check the CSRF token and an ACL permission (`core.create` / `core.edit` / `core.delete`).

## Abuse limits

Database-backed (`#__regforms_throttle`), so clients without cookies are limited too:

| Bucket | Limit |
|--------|-------|
| submit / update / delete per IP | 60 per hour |
| resend per IP | 20 per hour |
| resend per submission | 1 per 60 seconds |

Limits are constants at the top of `site/src/Controller/FormController.php`. The client IP comes from
`IpHelper::getIp()`; if the site is behind a proxy that hides client IPs, enable Joomla's
"Behind Load Balancer" option, otherwise all visitors share one bucket.

**Captcha** — new registrations (any request containing a root-form section) are checked by the
captcha plugin chosen in Components → Registration Forms → Options (default: Global Configuration →
Default Captcha). Joomla 5.4 ships no captcha plugin; install one (e.g. a Turnstile or hCaptcha
provider plugin). The widget is rendered inside `#regformsCaptchaContainer` and the value of its first
named input is sent as `captcha`. If the configured plugin cannot be loaded, registrations fail loudly
with a logged reference.

## Server-side validation

The browser validates for convenience only; `SubmissionValidator` re-checks everything:
required fields, email / phone / number (min/max) / date / time formats, choices against the
configured options, grid rows and columns, a 10,000-character cap per answer.
Option capacity limits and schedule timeslot capacity are checked while holding a per-tournament
lock (`GET_LOCK`), so concurrent submissions cannot overfill a limit.

## Errors

Validation failures return their message to the user (`ValidationException`). Any other error is
logged to `administrator/logs/com_regforms.php` with a short reference, and the user sees a generic
message quoting that reference — no SQL or file paths reach the browser.
Email sending failures are reported back (submission saved, warning shown; resend returns an error).

## Output

- Templates escape all user data; JSON placed inside `<script>` uses
  `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`.
- CSV export prefixes cells that would be read as spreadsheet formulas with `'`
  (plain numbers and phone numbers such as `+1 555 …` / `-42` are left alone).
