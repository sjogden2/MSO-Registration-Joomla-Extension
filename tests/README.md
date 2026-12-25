# Tests

| Suite | Path | Needs |
|-------|------|-------|
| Unit | `tests/Unit` (PHPUnit 11) | PHP 8.3, a Joomla 5 tree for its class libraries (`JOOMLA_ROOT`) |
| Integration | `tests/integration/run.php` | A running Joomla 5 site with the component installed, its database, an SMTP sink |
| Browser | `tests/browser/regforms.browser.cjs` | The same site + Node with Playwright (headless Chromium) |

Integration and browser tests seed their own tournaments (slugs `it-*`), deleting previous ones first.
Each integration test is tagged with the audit finding it covers (`[S1]`, `[B4]`, …).

## Unit

```bash
curl -sSLo tools/phpunit.phar https://phar.phpunit.de/phpunit-11.phar
JOOMLA_ROOT=/path/to/joomla5 php tools/phpunit.phar
```

`ImapClientTest` starts a scripted IMAP server over TLS (`tests/fake-imap/server.php`) as a subprocess on a free port,
with a certificate made for the run: it needs PHP's `openssl` extension and `proc_open`, nothing else. The server logs
every command and tracks `\Seen` flags, so the test shows the client never changes the mailbox.

## Integration

```bash
export SITE_URL=http://127.0.0.1:8080 DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME=joomla DB_PREFIX=jos_ \
       DB_USER=... DB_PASS=... MAIL_DIR=/path/to/smtp-sink/output ADMIN_USER=... ADMIN_PASS=... \
       SMTP_STOP_CMD='...' SMTP_START_CMD='...'
php tests/integration/run.php            # all tests
php tests/integration/run.php '[B4]'     # tests whose name contains the filter
php tests/integration/run.php --seed     # seed only, print fixture IDs as JSON
```

Site prerequisites: a menu item with alias `registration` for the component (see `tech_docs/FRONTEND.md`),
Joomla mail pointed at an SMTP sink that writes one `.eml` per message into `MAIL_DIR`, and the
`SMTP_STOP_CMD` / `SMTP_START_CMD` commands to stop/start that sink (email-failure test).
The bounce check tests (`[BX…]`) start `tests/fake-imap/server.php` with the certificate in `REGFORMS_FAKE_IMAP_CERT`
(certificate + key, CN `localhost`), which the site's PHP must trust (`openssl.cafile` = the system CAs plus that
certificate). The dev environment's `devenv/run-integration.sh` makes both.
The Shared Sessions test (`[N27]`) switches it on in the site's `configuration.php` and restores the file afterwards:
`JOOMLA_ROOT` must point at the site, and the file must be writable by the user running the tests (the test makes it
writable and restores its mode).
The tests write to the database directly and clear `#__regforms_throttle` between tests.

## Browser

```bash
npm i playwright && npx playwright install chromium
node tests/browser/regforms.browser.cjs
CAPTCHA_PLUGIN=<plugin> node tests/browser/regforms.browser.cjs   # with a captcha whose answer is "pass"
TEST_FILTER='admin: login|editors' node tests/browser/regforms.browser.cjs   # only tests whose name matches
```

Uses the same environment variables (it runs `run.php --seed` for its fixture).

The admin UI gate (`tests/browser/admin-ui.cjs`: contrast, row alignment and button/row sizes on every
listed admin screen, Atum light and dark) runs as part of the suite, or alone:
`node tests/browser/admin-ui.cjs` (`TEST_FILTER=<regex>` runs only the screens whose name matches). Disable Joomla's
Guided Tours system plugin on the test site: its auto-start tour navigates away from admin pages.
