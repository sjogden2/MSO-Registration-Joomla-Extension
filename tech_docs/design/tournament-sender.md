# Sender per tournament (#30)

**Status:** decided 2026-12-10 (decision 1: sender name, Reply-To, optional From); built in 1.21.0 (PR #16).

## Today

Every email uses the site's Global Configuration → Server → Mail settings: *From email*, *From name*
and, if set, *Reply-To*. A tournament can only add BCC addresses (`bcc_emails`). Replies to a
confirmation email go to the site's `noreply`-style address, not to the tournament director.

## What decides the design: who may send "From" an address

Receiving mail servers check that the sending server is allowed to send for the domain in **From**
(SPF), and the domain's DMARC policy says what to do when it is not. DNS on 2026-12-09:

| Domain | Mail sent from the site's host passes? | DMARC policy | Result if used as From |
|---|---|---|---|
| `macombso.org` (the domain in Stephen's tournament data) | only when sent through Google or the macombso.org website host — see below | `p=none` | delivered; inbox placement depends on SPF/DKIM passing |
| `yahoo.com`, `aol.com` | no | `p=reject` | rejected |
| `icloud.com` | no | `p=quarantine` | spam folder |
| `gmail.com`, `outlook.com`, `hotmail.com` | no | `p=none` | often spam; Google's bulk-sender rules expect alignment |

So the site can safely send **From** its own domain only. A director's personal address works as
**Reply-To**: the email comes from the site, and "Reply" goes to the director. That is the Reply-To
fallback the plan asked to explore; it is not a fallback here, it is the rule.

## Sending through Google Workspace (Stephen's question, 2026-12-10)

> The sender will always be a macombso.org address, but the domain host does not host the web server.
> It is a Google organisation. Will that still work?

**Yes — when Joomla sends its mail through Google.** DNS for `macombso.org` (2026-12-10): mail is
Google Workspace (MX), SPF includes `_spf.google.com`, Google's DKIM key is published
(`google._domainkey`), DMARC is `p=none` with relaxed alignment. SPF also lists the macombso.org
website host (`+a` = 34.174.25.122, `+ip4:34.174.128.134`, both Google Cloud, plus the host's
smarthost); a registration server on another host is **not** listed, unless it is 34.174.128.134
(not known here).

| How Joomla sends (Global Configuration → Server → Mail) | SPF | DKIM for macombso.org | Result |
|---|---|---|---|
| **SMTP relay** `smtp-relay.gmail.com:587`, TLS (Admin console → Apps → Google Workspace → Gmail → Routing → **SMTP relay service**; Allowed senders **Only addresses in my domains**; authenticate by the server's IP and/or SMTP authentication) | pass | signed by Google | **Recommended.** Any macombso.org From works, so each tournament can have its own. Limits: 10,000 messages and 10,000 unique recipients per 24 h per user, 100 recipients per message (Google's relay documentation) |
| **Gmail SMTP** `smtp.gmail.com:587`, one macombso.org account + app password | pass | signed by Google | Works, but Gmail sends From the signed-in account: another From is replaced unless it is one of that account's **Send mail as** addresses. Each tournament From must be added there first. About 2,000 recipients per day |
| PHP mail / the web server's own SMTP | fail (server not in SPF) | none | Delivered under `p=none`, but likely spam. Not recommended |

Reply-To is never rewritten, in all three. BCC addresses count as recipients toward the limits.
Whichever is chosen, test it once: send a test email to a Gmail address and check *Show original* for
`SPF: PASS`, `DKIM: PASS` and `DMARC: PASS`.

So the per-tournament From needs nothing from the component beyond this note: the site's mail settings
decide whether a macombso.org From is delivered well. The allowed-domain rule below stops a From the
host can never send (yahoo.com).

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

## As built (1.21.0)

- As designed. `TournamentSender` (site namespace, used by the table check, the import and `EmailService`).
- Found while building: Joomla's `createMailer()` sets the site's From but never its Reply-To (only
  `Factory::getMailer()->sendMail()` does), so the site's Reply-To setting had never reached these emails.
  It is now applied when the tournament has no Reply-To (changelog: Fixed).
- A From is checked against the domain exactly: a subdomain (`mail.macombso.org`) is another domain and
  must be listed in Sender domains.
- The editor and import also remove line breaks from the three values, and refuse a sender name over
  100 characters.
