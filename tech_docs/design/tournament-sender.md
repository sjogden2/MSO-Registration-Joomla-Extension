# Sender per tournament (#30)

**Status:** proposed (2026-12-09; revised after Phase 4, 2026-12-10). Decision 1 in [README.md](README.md).

## Today

Every email uses the site's Global Configuration → Server → Mail settings: *From email*, *From name*
and, if set, *Reply-To*. A tournament can only add BCC addresses (`bcc_emails`). Replies to a
confirmation email go to the site's `noreply`-style address, not to the tournament director.

## What decides the design: who may send "From" an address

Receiving mail servers check that the sending server is allowed to send for the domain in **From**
(SPF), and the domain's DMARC policy says what to do when it is not. DNS on 2026-12-09:

| Domain | Mail sent from the site's host passes? | DMARC policy | Result if used as From |
|---|---|---|---|
| `macombso.org` (the domain in Stephen's tournament data) | yes — SPF includes the web host (`+a`) and the host's smarthost | `p=none` | delivered |
| `yahoo.com`, `aol.com` | no | `p=reject` | rejected |
| `icloud.com` | no | `p=quarantine` | spam folder |
| `gmail.com`, `outlook.com`, `hotmail.com` | no | `p=none` | often spam; Google's bulk-sender rules expect alignment |

So the site can safely send **From** its own domain only. A director's personal address works as
**Reply-To**: the email comes from the site, and "Reply" goes to the director. That is the Reply-To
fallback the plan asked to explore; it is not a fallback here, it is the rule.

Not verified: that production runs on `macombso.org` and which mailer it uses (PHP mail or SMTP).
The domain check below does not depend on it.

## Proposal

**Tournament editor, next to BCC** (all optional; empty = today's behaviour):

| Field | Column | Rule |
|---|---|---|
| Sender name | `email_from_name` VARCHAR(100) | free text, no line breaks. Shown as the sender ("Macomb Elementary Tournament") |
| Reply-To | `email_reply_to` VARCHAR(255) | any valid address; replaces the global Reply-To for this tournament |
| From address | `email_from` VARCHAR(255) | must be on an **allowed sender domain**; otherwise the save is refused: "This site cannot send email as yahoo.com addresses — put the address in Reply-To instead." |

**Allowed sender domains:** component Options → "Sender domains" (comma-separated). Empty = the domain
of the Global Configuration From email. Configurable because the host may send for more than one domain.

**Sending** (`EmailService`): From address = tournament From or the global one; name = tournament
sender name or the global one; Reply-To = the tournament's, else the global one. Applies to every
email of the tournament: submit, edit, resend, test emails in a draft, and later the bulk resend (U8).

**Carried by** duplicate and definition export/import (export format v4; v1–v3 files import with the
three fields empty). The hidden-tournament lock covers it already (tournament table). The Schedule
Solver's Apply sends no emails, so it is not affected.

**Not done:** a DNS check at save time. SPF include chains and host changes make it unreliable; the
domain allow-list is a rule an admin can read and change.

## Tests

- Integration (the SMTP sink keeps headers): with nothing set, From/Reply-To are the global ones; with
  all three set they are the tournament's; a resend uses them too.
- Integration: saving a From address on another domain is refused with the message above; the
  allowed-domain option widens it.
- Admin UI gate: the tournament editor's email section in both themes.

## Docs when built

`DATABASE.md` (columns), `EMAIL_SYSTEM.md` ("Email Sending"), `ADMIN.md` (tournament editor, Options).
