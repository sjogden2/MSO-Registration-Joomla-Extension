/**
 * Browser tests (Playwright, headless Chromium) for com_regforms on a running dev site.
 *
 * Env: SITE_URL, ADMIN_USER, ADMIN_PASS, plus everything tests/integration/run.php needs (it seeds fixtures).
 *      CAPTCHA_PLUGIN (optional): name of an enabled captcha plugin whose correct answer is "pass".
 * Usage: node tests/browser/regforms.browser.cjs
 */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');

const SITE = (process.env.SITE_URL || 'http://127.0.0.1:8080').replace(/\/$/, '');
const fixture = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--seed']).toString());

const results = [];
// TEST_FILTER=<regex>: run only matching tests (include 'admin: login' for admin tests)
const FILTER = process.env.TEST_FILTER ? new RegExp(process.env.TEST_FILTER) : null;
async function test(name, fn) {
    if (FILTER && !FILTER.test(name)) {
        results.push(['SKIP', name]);
        return;
    }
    try {
        await fn();
        results.push(['PASS', name]);
        console.log('PASS  ' + name);
    } catch (e) {
        results.push(['FAIL', name]);
        console.log('FAIL  ' + name + '\n      ' + (e && e.message ? e.message.split('\n')[0] : e));
    }
}
function assert(cond, msg) { if (!cond) throw new Error(msg); }

async function confirmDialog(page, buttonText = 'Submit') {
    const btn = page.locator('dialog[open] button', { hasText: buttonText });
    await btn.waitFor({ timeout: 10000 });
    await btn.click();
}

/** Set a fixture tournament's status (via the integration runner, which has the DB connection). */
/** Submissions (Phase 10): open an entry of the division table in the side panel; resolves when it has loaded */
async function openEntry(page, row) {
    await row.locator('.rf-open-entry').click();
    await page.locator('#entryPanel .rf-entry-part').first().waitFor({ timeout: 10000 });
}
/** Submissions: open an entry listed in the side panel (a linked form or a sub-form entry) by its id */
async function openInPanel(page, id) {
    const title = await page.locator('#entryPanelTitle').innerText();
    await page.locator(`#entryPanel tr[data-submission-id="${id}"] [data-entry-id]`).click();
    await page.waitForFunction((t) => document.getElementById('entryPanelTitle').textContent !== t || document.querySelectorAll('#entryPanelCrumbs li').length > 0, title, { timeout: 10000 });
    await page.locator('#entryPanel .rf-entry-part').first().waitFor({ timeout: 10000 });
}
/** Submissions: the filters behind More filters */
async function moreFilters(page) {
    if (await page.getAttribute('#filterMore', 'aria-expanded') !== 'true') await page.click('#filterMore');
}

function setStatus(slug, status) {
    execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--status', slug, status]);
}

/** After a successful submit the page redirects to the saved entry's summary (?edit=<uuid>). Returns that uuid. */
async function waitForSummary(page) {
    await page.waitForURL(/[?&]edit=[0-9a-f-]{36}/, { timeout: 15000 });
    await page.waitForSelector('.summary-section', { timeout: 15000 });
    return new URL(page.url()).searchParams.get('edit');
}

/**
 * The admin's message dialog (media/js/admin-dialog.js) replaced alert() and confirm(). This init script records each
 * one as it opens (window.__rfMessages: its title and body text) and answers it the way Playwright answers a native
 * dialog without a handler: dismissed (Close / Cancel), unless sessionStorage rfAnswer is 'accept' (set it with
 * answerMessages; it lasts across the tab's page loads). With 'manual', and for the save-impact dialog, the test
 * answers it itself.
 */
function ADMIN_MESSAGES() {
    window.__rfMessages = [];
    window.__rfFocused = [];   // the button that has the focus as each one opens
    document.addEventListener('regforms:message', (e) => {
        const d = e.detail.dialog;
        window.__rfFocused.push(document.activeElement ? document.activeElement.textContent.trim() : '');
        window.__rfMessages.push([...d.querySelectorAll('.dialog-header, .dialog-body')].map((el) => el.innerText.trim()).join('\n').replace(/\n{2,}/g, '\n'));
        const answer = sessionStorage.getItem('rfAnswer') || 'dismiss';
        if (d.id === 'saveImpactDialog' || answer === 'manual') return;
        queueMicrotask(() => ((answer === 'accept' && d.querySelector('[data-rf-ok]')) || d.querySelector('[data-rf-cancel]')).click());
    });
}
const answerMessages = (page, answer) => page.evaluate((a) => sessionStorage.setItem('rfAnswer', a), answer);

/**
 * A language key shown instead of its words (a key missing from the language file the page loads, or a script whose
 * keys the page did not register): reported as a console error, so the suite's "no JavaScript errors" test fails.
 * Text, and the title / placeholder / aria-label / alt attributes, as pages load and change.
 */
function RAW_KEYS() {
    const re = /COM_REGFORMS_[A-Z0-9_]{3,}/;
    const seen = new Set();
    const report = (where, text) => {
        const m = String(text).match(re);
        if (m && !seen.has(m[0])) {
            seen.add(m[0]);
            console.error('untranslated language key ' + m[0] + ' in ' + where + ' on ' + location.pathname + location.search);
        }
    };
    const ATTRS = ['title', 'placeholder', 'aria-label', 'alt'];
    const scan = (node) => {
        if (node.nodeType === Node.TEXT_NODE) {
            if (!node.parentElement || !node.parentElement.closest('script, style, template, textarea')) report('text', node.nodeValue);
            return;
        }
        if (node.nodeType !== Node.ELEMENT_NODE || node.closest('script, style, template')) return;
        ATTRS.forEach((a) => node.hasAttribute(a) && report(a, node.getAttribute(a)));
        node.querySelectorAll('*').forEach((el) => ATTRS.forEach((a) => el.hasAttribute(a) && report(a, el.getAttribute(a))));
        const walk = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
        for (let t = walk.nextNode(); t; t = walk.nextNode()) scan(t);
    };
    new MutationObserver((list) => list.forEach((m) => {
        if (m.type === 'attributes') report(m.attributeName, m.target.getAttribute(m.attributeName) || '');
        else if (m.type === 'characterData') scan(m.target);
        else m.addedNodes.forEach(scan);
    })).observe(document, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ATTRS });
    document.addEventListener('DOMContentLoaded', () => document.body && scan(document.body));
}

function collectErrors(page, sink) {
    page.on('pageerror', (e) => sink.push('pageerror: ' + e.message));
    page.on('console', (m) => { if (m.type() === 'error') sink.push('console: ' + m.text()); });
}

(async () => {
    const browser = await chromium.launch();
    // Every context records and answers the admin's message dialogs (ADMIN_MESSAGES)
    const newContext = browser.newContext.bind(browser);
    browser.newContext = async (options) => {
        const c = await newContext(options);
        await c.addInitScript(ADMIN_MESSAGES);
        await c.addInitScript(RAW_KEYS);
        return c;
    };
    const ctx = await browser.newContext();
    const page = await ctx.newPage();
    const jsErrors = [];
    collectErrors(page, jsErrors);
    const f = fixture;
    let rootUuid = null;
    let testTeamUuid = null;   // team submitted by a manager in draft test mode

    await test('new registration with sub-form entries and GRID answers', async () => {
        await page.goto(SITE + '/registration/it-open');
        rootUuid = await page.inputValue('#primaryQuestions input[name="uuid"]');
        await page.fill('#primary-q0', '900');
        await page.fill('#primary-q1', 'browser-coach@example.org');
        await page.check('input[name="primary-q3-r0"][value="Yes"]');
        await page.check('input[name="primary-q3-r1"][value="No"]');
        await page.fill('#primary-q5', 'note to delete later');
        // NUMBER with only min=0.5: whole numbers must be valid in the browser (server accepts them)
        await page.fill('#primary-q6', '2');
        assert(await page.$eval('#primary-q6', (el) => el.checkValidity()), 'NUMBER 2 rejected by browser with min=0.5');
        for (let i = 1; i <= 2; i++) {
            await page.click('#addSubFormBtn_' + f.student);
            await page.fill(`#sf${f.student}_${i}-q0`, 'Browser Student ' + i);
            await page.check(`input[name="sf${f.student}_${i}-q1"][value="Oral Argument"]`);
        }
        if (process.env.CAPTCHA_PLUGIN) await page.fill('#regformsCaptchaContainer input', 'pass');
        await page.click('#submitBtn');
        await confirmDialog(page);
        assert(await waitForSummary(page) === rootUuid, 'new registration did not redirect to its own summary');

        await page.goto(SITE + '/registration/it-open?edit=' + rootUuid);
        const html = await page.content();
        assert(html.includes('Morning: Yes | Afternoon: No'), 'grid answer not shown on summary');
        assert(html.includes('Browser Student 2'), 'students not on summary');
    });

    await test('edit a student from the summary; parent UUID not exposed', async () => {
        await page.goto(SITE + '/registration/it-open?edit=' + rootUuid);
        const editHref = await page.locator('table a.btn-edit').first().getAttribute('href');
        const studentUuid = new URL(editHref, SITE).searchParams.get('edit_form');
        // A link holder who only has the student's UUID (no return_to) must not learn the team's UUID
        await page.goto(SITE + '/registration/it-open?edit_form=' + studentUuid);
        await page.waitForSelector('#regForm');
        assert(!(await page.content()).includes(rootUuid), 'root UUID present on child edit page');
        // The coach's own path (from the summary, with return_to) edits and returns to the summary
        await page.goto(new URL(editHref, SITE).toString());
        await page.waitForSelector('#regForm');
        await page.fill(`#primary-q0`, 'Renamed Student');
        await page.click('#submitBtn');
        await confirmDialog(page);
        await page.waitForURL(/edit=/, { timeout: 15000 });
        assert((await page.content()).includes('Renamed Student'), 'edit not saved');
    });

    await test('self-schedule: widget loads, slot selection submits', async () => {
        await page.goto(`${SITE}/registration/it-open?linked_to=${rootUuid}&form=${f.sched}`);
        await page.waitForSelector('.schedule-container', { state: 'visible', timeout: 15000 });
        const events = page.locator('.schedule-container .scheduler_white_event');
        await events.first().waitFor({ timeout: 15000 });
        assert((await events.count()) >= 3, 'expected >=3 timeslot events, got ' + (await events.count()));
        await events.nth(1).click();
        const value = await page.inputValue('.schedule-value');
        assert(/^Mon 09:\d\d:selected$/.test(value), 'unexpected hidden value: ' + value);
        await page.click('#submitBtn');
        await confirmDialog(page);
        await waitForSummary(page);
    });

    await test('self-schedule edit: widget loads via edit_uuid and restores the selection', async () => {
        // revisiting the linked URL redirects to the submitted linked form's summary
        await page.goto(`${SITE}/registration/it-open?linked_to=${rootUuid}&form=${f.sched}`);
        await page.waitForURL(/edit=/, { timeout: 15000 });
        const editHref = await page.locator('a.btn-edit').first().getAttribute('href');
        await page.goto(new URL(editHref, SITE).toString());
        await page.waitForSelector('.schedule-container', { state: 'visible', timeout: 15000 });
        await page.locator('.schedule-container .scheduler_white_event').first().waitFor({ timeout: 15000 });
        await page.waitForFunction(() => /:selected$/.test(document.querySelector('.schedule-value').value), null, { timeout: 10000 });
        assert(!(await page.content()).includes(rootUuid), 'team UUID present on schedule edit page');
        await page.click('#submitBtn');
        await confirmDialog(page);
        // the edit link carries return_to, so a successful save returns to the summary
        await page.waitForURL((u) => u.searchParams.has('edit'), { timeout: 15000 });
        assert((await page.content()).includes('Mon 09:'), 'saved selection not on summary');
    });

    await test('self-schedule: slot overlapping passing time is marked and warns when selected', async () => {
        await page.goto(`${SITE}/registration/it-open?linked_to=${f.passing_team_uuid}&form=${f.passing}`);
        const slots = page.locator('.schedule-container .dp-evt-slot');
        await slots.first().waitFor({ timeout: 15000 });
        const passing = page.locator('.schedule-container .dp-evt-slot--passing');
        assert((await passing.count()) === 1, 'expected 1 passing-time slot, got ' + (await passing.count()));
        assert(/9:40/.test(await passing.innerText()), 'passing slot is not 9:40: ' + (await passing.innerText()));
        const warning = page.locator('.schedule-warning');
        assert(!(await warning.isVisible()), 'warning shown before any selection');
        await passing.click();
        assert(await page.inputValue('.schedule-value') === 'Mon 09:40:selected', 'passing slot not selectable');
        await warning.waitFor({ state: 'visible', timeout: 5000 });
        const text = await warning.innerText();
        assert(text.includes('Pat Passing') && text.includes('(WA)'), 'warning text wrong: ' + text);
        // choosing a clear slot removes the warning
        await page.locator('.schedule-container .dp-evt-slot', { hasText: '9:00' }).click();
        await warning.waitFor({ state: 'hidden', timeout: 5000 });
    });

    await test('closed: pages show stored values read-only, schedule slots cannot be clicked', async () => {
        setStatus('it-open', 'closed');
        try {
            await page.goto(SITE + '/registration/it-open');
            await page.waitForSelector('.regforms-status-notice--locked');
            assert(await page.locator('#submitBtn, [id^="addSubFormBtn_"]').count() === 0, 'write buttons on the closed root page');
            assert(await page.locator('#primary-q0').isDisabled(), 'closed root page input enabled');

            // RANK is reordered by drag (not a form control): the disabled fieldset alone does not stop it
            await page.goto(`${SITE}/registration/it-closed?edit_form=${f.closed_uuid}`);
            const ranks = page.locator('.rankList .rankItem');
            assert((await ranks.allInnerTexts()).map((t) => t.replace(/\W+/g, '')).join(',') === 'Gamma,Alpha,Beta', 'closed RANK order not shown');
            assert(await ranks.evaluateAll((els) => els.every((el) => !el.draggable)), 'closed RANK items still draggable');

            // the team's self-schedule: linked URL redirects to its summary, whose uuid opens the edit page
            await page.goto(`${SITE}/registration/it-open?linked_to=${rootUuid}&form=${f.sched}`);
            await page.waitForURL(/edit=/, { timeout: 15000 });
            const schedUuid = new URL(page.url()).searchParams.get('edit');
            await page.goto(`${SITE}/registration/it-open?edit_form=${schedUuid}`);
            const events = page.locator('.schedule-container .scheduler_white_event');
            await events.first().waitFor({ timeout: 15000 });
            await page.waitForFunction(() => /:selected$/.test(document.querySelector('.schedule-value').value), null, { timeout: 10000 });
            const before = await page.inputValue('.schedule-value');
            for (let i = 0; i < await events.count(); i++) await events.nth(i).click({ force: true });
            assert(await page.inputValue('.schedule-value') === before, 'clicking a slot changed the closed selection');
            assert(await page.locator('#submitBtn').count() === 0 && await page.locator('#backBtn').count() === 1, 'closed edit page: expected Back and no Submit');
        } finally {
            setStatus('it-open', 'open');
        }
    });

    await test('draft test mode (manager): submit a team, then its linked self-schedule built from the test team', async () => {
        const mctx = await browser.newContext();
        const mgr = await mctx.newPage();
        collectErrors(mgr, jsErrors);
        await mgr.goto(SITE + '/component/users/login');
        await mgr.fill('#username', process.env.ADMIN_USER);
        await mgr.fill('#password', process.env.ADMIN_PASS);
        await Promise.all([mgr.waitForNavigation(), mgr.click('#com-users-login__form button[type="submit"]')]);
        setStatus('it-open', 'draft');
        try {
            await mgr.goto(SITE + '/registration/it-open');
            await mgr.waitForSelector('.regforms-status-notice--test');
            testTeamUuid = await mgr.inputValue('#primaryQuestions input[name="uuid"]');
            await mgr.fill('#primary-q0', '777');
            await mgr.fill('#primary-q1', 'test-coach@example.org');
            await mgr.click('#addSubFormBtn_' + f.student);
            await mgr.fill(`#sf${f.student}_1-q0`, 'Test Student');
            await mgr.check(`input[name="sf${f.student}_1-q1"][value="Oral Argument"]`);
            if (process.env.CAPTCHA_PLUGIN) await mgr.fill('#regformsCaptchaContainer input', 'pass');
            await mgr.click('#submitBtn');
            await confirmDialog(mgr);
            await waitForSummary(mgr);

            // linked form: the schedule widget is built from the test team's students
            await mgr.goto(`${SITE}/registration/it-open?linked_to=${testTeamUuid}&form=${f.sched}`);
            await mgr.waitForSelector('.regforms-status-notice--test');
            const events = mgr.locator('.schedule-container .scheduler_white_event');
            await events.first().waitFor({ timeout: 15000 });
            assert((await mgr.locator('.schedule-container').innerText()).includes('Test Student'), 'schedule widget does not list the test team\'s student');
            await events.first().click();
            await mgr.click('#submitBtn');
            await confirmDialog(mgr);
            await waitForSummary(mgr);

            // summary: test mode keeps View/Edit and Resend
            await mgr.goto(`${SITE}/registration/it-open?edit=${testTeamUuid}`);
            assert(await mgr.locator('.summary-actions a.btn-edit', { hasText: 'View/Edit' }).count() >= 1, 'summary View/Edit missing in test mode');
        } finally {
            setStatus('it-open', 'open');
            await mctx.close();
        }
    });

    await test('closed (N28): a manager edits an entry and adds a team on the live page; both are saved', async () => {
        const mctx = await browser.newContext();
        const mgr = await mctx.newPage();
        const errs = [];
        collectErrors(mgr, errs);
        await mgr.goto(SITE + '/component/users/login');
        await mgr.fill('#username', process.env.ADMIN_USER);
        await mgr.fill('#password', process.env.ADMIN_PASS);
        await Promise.all([mgr.waitForNavigation(), mgr.click('#com-users-login__form button[type="submit"]')]);
        setStatus('it-open', 'closed');
        try {
            // A new team
            await mgr.goto(SITE + '/registration/it-open');
            await mgr.waitForSelector('.regforms-status-notice--manager');
            const team = await mgr.inputValue('#primaryQuestions input[name="uuid"]');
            await mgr.fill('#primary-q0', '783');
            await mgr.fill('#primary-q1', 'late-coach@example.org');
            await mgr.click('#addSubFormBtn_' + f.student);   // Submit needs an entry of the sub-form
            await mgr.fill(`#sf${f.student}_1-q0`, 'Late Student');
            await mgr.check(`input[name="sf${f.student}_1-q1"][value="Oral Argument"]`);
            if (process.env.CAPTCHA_PLUGIN) await mgr.fill('#regformsCaptchaContainer input', 'pass');
            await mgr.click('#submitBtn');
            await confirmDialog(mgr);
            await waitForSummary(mgr);
            // Its edit page: change the team number
            await mgr.goto(`${SITE}/registration/it-open?edit_form=${team}`);
            await mgr.waitForSelector('.regforms-status-notice--manager');
            assert(!(await mgr.locator('#primary-q0').isDisabled()), 'manager edit page: input disabled');
            await mgr.fill('#primary-q0', '784');
            await mgr.click('#submitBtn');
            await confirmDialog(mgr);
            await waitForSummary(mgr);
            assert((await mgr.locator('.summary-fields').first().innerText()).includes('784'), 'edit not shown on the summary');
            assert(errs.length === 0, 'JS errors: ' + errs.join('; '));
        } finally {
            setStatus('it-open', 'open');
            await mctx.close();
        }
    });

    await test('linked form with nested sub-form entries submits (entries attach to the new linked submission)', async () => {
        await page.goto(`${SITE}/registration/it-open?linked_to=${rootUuid}&form=${f.travel}`);
        await page.fill('#primary-q0', 'Browser Bus Co');
        await page.click('#addSubFormBtn_' + f.traveler);
        await page.fill(`#sf${f.traveler}_1-q0`, 'Traveler One');
        await page.click('#submitBtn');
        await confirmDialog(page);
        const linkedUuid = await waitForSummary(page);
        assert(linkedUuid !== rootUuid, 'linked form redirected to the parent summary');
        assert(/Travel/.test(await page.locator('#titleSection h1').innerText()), 'not the linked form\'s own summary');
    });

    await test('failed AJAX requests show a readable error, not a JSON parse error', async () => {
        const errorsBefore = jsErrors.length;
        // a server error page (HTML) instead of JSON
        await page.goto(SITE + '/registration/it-open');
        await page.fill('#primary-q0', '902');
        await page.fill('#primary-q1', 'ajax-error@example.org');
        await page.click('#addSubFormBtn_' + f.student);
        await page.fill(`#sf${f.student}_1-q0`, 'Ajax Student');
        if (process.env.CAPTCHA_PLUGIN) await page.fill('#regformsCaptchaContainer input', 'pass');
        await page.route('**/*task=form.submit*', (route) => route.fulfill({
            status: 500, contentType: 'text/html', body: '<html><head><title>Server Hiccup</title></head><body>oops</body></html>',
        }));
        await page.click('#submitBtn');
        await confirmDialog(page);
        const dlg = page.locator('dialog[open]');
        await dlg.waitFor({ timeout: 10000 });
        const text = await dlg.innerText();
        assert(text.includes('HTTP 500') && text.includes('Server Hiccup'), 'error text: ' + text.slice(0, 200));
        assert(!/Unexpected token|is not valid JSON/.test(text), 'raw JSON parse error shown: ' + text.slice(0, 200));
        await page.locator('dialog[open] button', { hasText: 'Close' }).click();
        await page.unroute('**/*task=form.submit*');
        // HTTP 200 with an HTML body
        await page.route('**/*task=form.submit*', (route) => route.fulfill({
            status: 200, contentType: 'text/html', body: '<html><head><title>Login Required</title></head></html>',
        }));
        await page.click('#submitBtn');
        await confirmDialog(page);
        const dlg2 = page.locator('dialog[open]');
        await dlg2.waitFor({ timeout: 10000 });
        const text2 = await dlg2.innerText();
        assert(text2.includes('Expected a JSON response') && text2.includes('Login Required'), 'error text: ' + text2.slice(0, 200));
        await page.unroute('**/*task=form.submit*');
        // the 500 above is the point of this test: drop the console errors it caused from the final "no JS errors" check
        jsErrors.splice(errorsBefore);
    });

    await test('resend email from the summary page', async () => {
        await page.goto(SITE + '/registration/it-open?edit=' + rootUuid);
        await page.locator('.summary-actions .btn-resend').first().click();
        await confirmDialog(page);
        await page.waitForSelector('dialog[open] >> text=Email sent successfully.', { timeout: 15000 });
        assert(await page.locator('dialog[open] h2').innerText() === 'Success', 'success dialog title: ' + await page.locator('dialog[open] h2').innerText());
        await page.locator('dialog[open] button', { hasText: 'Close' }).click();
        // immediate second resend hits the per-submission cooldown
        await page.locator('.summary-actions .btn-resend').first().click();
        await confirmDialog(page);
        await page.waitForSelector('dialog[open] >> text=Too many requests', { timeout: 15000 });
    });

    if (process.env.CAPTCHA_PLUGIN) {
        await test('captcha: wrong answer rejected, correct answer accepted', async () => {
            await page.goto(SITE + '/registration/it-open');
            await page.waitForSelector('#regformsCaptchaContainer input');
            await page.fill('#primary-q0', '901');
            await page.fill('#primary-q1', 'captcha@example.org');
            await page.click('#addSubFormBtn_' + f.student);
            await page.fill(`#sf${f.student}_1-q0`, 'Captcha Student');
            await page.fill('#regformsCaptchaContainer input', 'wrong');
            await page.click('#submitBtn');
            await confirmDialog(page);
            await page.waitForSelector('dialog[open] >> text=CAPTCHA', { timeout: 15000 });
            await page.locator('dialog[open] button', { hasText: 'Close' }).click();
            await page.fill('#regformsCaptchaContainer input', 'pass');
            await page.click('#submitBtn');
            await confirmDialog(page);
            await waitForSummary(page);
        });
    }

    // ── admin ──
    const admin = await ctx.newPage();
    collectErrors(admin, jsErrors);
    await test('admin: login', async () => {
        await admin.goto(SITE + '/administrator/');
        await admin.fill('#mod-login-username', process.env.ADMIN_USER);
        await admin.fill('#mod-login-password', process.env.ADMIN_PASS);
        await Promise.all([admin.waitForNavigation(), admin.click('#btn-login-submit')]);
        assert(await admin.locator('#mod-login-username').count() === 0, 'still on the login form');
    });

    await test('admin: "Show hidden tournaments" (N29) reloads the Tournaments list with hidden ones, and back', async () => {
        setStatus('it-closed', 'hidden');
        try {
            const url = `${SITE}/administrator/index.php?option=com_regforms&view=tournaments&list[limit]=0`;
            await admin.goto(url + '&show_hidden=0');
            const listed = () => admin.locator('#tournamentList', { hasText: 'IT Closed' }).count();
            assert(await listed() === 0, 'hidden listed with the switch off');
            await Promise.all([admin.waitForNavigation(), admin.locator('#showHiddenTournaments').check()]);
            assert(await listed() === 1 && await admin.locator('#showHiddenTournaments').isChecked(), 'switch on: hidden not listed');
            await Promise.all([admin.waitForNavigation(), admin.locator('#showHiddenTournaments').uncheck()]);
            assert(await listed() === 0 && !(await admin.locator('#showHiddenTournaments').isChecked()), 'switch off again: still listed');
        } finally {
            setStatus('it-closed', 'closed');
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=tournaments&show_hidden=0`);
        }
    });

    await test('admin: Submissions toolbar (N32) opens the tournament\'s Schedule Solver and Schedule Report', async () => {
        const subs = `${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${f.t}`;
        for (const [btn, view, heading] of [['#toolbar-calendar', 'schedulesolver', 'Schedule Solver'], ['#toolbar-list', 'schedulereport', 'Schedule Report']]) {
            await admin.goto(subs);
            await Promise.all([admin.waitForNavigation(), admin.locator(`a${btn}`).click()]);
            const u = new URL(admin.url());
            assert(u.searchParams.get('view') === view && u.searchParams.get('id') === String(f.t), `${view}: landed on ${admin.url()}`);
            assert((await admin.locator('.page-title').innerText()).includes(heading), `${view}: title ` + await admin.locator('.page-title').innerText());
        }
    });

    await test('admin: Duplicate toolbar button creates a draft copy', async () => {
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=tournament.edit&id=${f.t}`);
        await admin.locator('#toolbar-copy button, button.button-copy').first().click();
        await admin.waitForSelector('text=Tournament duplicated as a draft.', { timeout: 20000 });
        await admin.locator('#toolbar-cancel button, button.button-cancel').first().click();
    });

    await test('admin: deleting a question with saved answers asks once, stating the answers that go (P48)', async () => {
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formdefinition.edit&id=${f.team}`);
        const row = admin.locator(`.field-row[data-field-id="${f.f_notes}"]`);
        // Dismissed: nothing is deleted. The red Delete question does not have the focus (Enter must not delete)
        await admin.evaluate(() => { window.__rfMessages.length = 0; window.__rfFocused.length = 0; });
        await row.locator('.field-delete-btn').click();
        await admin.waitForFunction(() => window.__rfMessages.length > 0, null, { timeout: 10000 });
        await admin.waitForTimeout(300);
        assert(await row.count() === 1, 'deleted although the dialog was dismissed');
        assert(JSON.stringify(await admin.evaluate(() => window.__rfFocused)) === '["Cancel"]', 'focus: ' + JSON.stringify(await admin.evaluate(() => window.__rfFocused)));
        await answerMessages(admin, 'accept');
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        await row.locator('.field-delete-btn').click();
        await row.waitFor({ state: 'detached', timeout: 15000 });
        await answerMessages(admin, 'dismiss');
        const prompts = await admin.evaluate(() => window.__rfMessages);
        assert(prompts.length === 1, 'expected 1 confirmation, got ' + prompts.length + ': ' + JSON.stringify(prompts));
        // The count is the server's (the integration test [P48 messages] checks it); earlier tests may have answered it
        assert(/^Delete the question “Notes”\?\n(No entry has answered it yet|Its 1 saved answer in an entry is deleted with it|Its \d+ saved answers in entries are deleted with it)\.\n/.test(prompts[0])
            && prompts[0].includes('It is deleted at once, not with Save. This cannot be undone.'), 'prompt wrong: ' + JSON.stringify(prompts[0]));
        await admin.locator('#toolbar-cancel button, button.button-cancel').first().click().catch(() => {});
    });

    // Run a toolbar task and wait for the resulting page
    const toolbar = (task) => Promise.all([admin.waitForNavigation(), admin.evaluate((t) => Joomla.submitbutton(t), task)]);
    const onTournament = (url) => /view=tournament&layout=edit&id=/.test(url) && new URL(url).searchParams.get('id') === String(f.t);

    await test('admin: form definition Close returns to its tournament (direct and after a field Save & Close)', async () => {
        const openFromTournament = async () => {
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=tournament.edit&id=${f.t}`);
            await Promise.all([admin.waitForNavigation(), admin.locator(`a[href*="task=formdefinition.edit&id=${f.team}"]`).first().click()]);
        };
        await openFromTournament();
        await toolbar('formdefinition.cancel');
        assert(onTournament(admin.url()), 'direct Close landed on ' + admin.url());

        await openFromTournament();
        await Promise.all([admin.waitForNavigation(), admin.locator(`a[href*="task=formfield.edit&id=${f.f_team_number}"]`).first().click()]);
        await admin.fill('#jform_help_text', 'Saved by the Close-path test');   // Save & Close needs a change
        await toolbar('formfield.save');
        assert(/view=formdefinition/.test(admin.url()), 'field Save & Close landed on ' + admin.url());
        await toolbar('formdefinition.cancel');
        assert(onTournament(admin.url()), 'Close after field edit landed on ' + admin.url());
        await toolbar('tournament.cancel');
    });

    await test('admin: question and form order (N25) - a drag makes the editor dirty, also when released outside the list; Save stores it, Close discards it, a delete keeps the editor clean', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--rules-fixture', 'order-browser']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const ectx = await browser.newContext();
        const ed = await ectx.newPage();
        const errs = [];
        collectErrors(ed, errs);
        try {
            await ed.goto(SITE + '/administrator/');
            await ed.fill('#mod-login-username', process.env.ADMIN_USER);
            await ed.fill('#mod-login-password', process.env.ADMIN_PASS);
            await Promise.all([ed.waitForNavigation(), ed.click('#btn-login-submit')]);
            ed.on('dialog', (d) => d.accept());   // leaving a page (the browser's own prompt)
            await answerMessages(ed, 'accept');   // delete confirmations
            const state = (ctrl) => ed.evaluate((c) => ['apply', 'save'].map((a) => document.querySelector(`joomla-toolbar-button[task="${c}.${a}"]`).disabled ? 'clean' : 'dirty').join(','), ctrl);
            const expect = async (ctrl, want, ctx) => {
                await ed.waitForTimeout(200);
                const got = await state(ctrl);
                assert(got === `${want},${want}`, `${ctx}: Save buttons ${got}, expected ${want}`);
            };
            // A drag as the browser sends it, released outside the list: dragstart, dragover a row (the list moves), dragend, no drop
            const drag = (list, attr, from, before) => ed.evaluate(([list, attr, from, before]) => {
                const c = document.getElementById(list);
                const row = (id) => c.querySelector(`.rf-item-row[data-${attr}="${id}"]`);
                const dt = new DataTransfer();
                const src = row(from);
                const r = row(before).getBoundingClientRect();
                src.dispatchEvent(new DragEvent('dragstart', { bubbles: true, dataTransfer: dt }));
                row(before).dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: dt, clientX: r.left + 5, clientY: r.top + 1 }));
                src.dispatchEvent(new DragEvent('dragend', { bubbles: true, dataTransfer: dt }));
            }, [list, attr, from, before]);
            const order = (list, attr) => ed.locator(`#${list} .rf-item-row[data-${attr}]`).evaluateAll((rs, a) => rs.map((r) => parseInt(r.getAttribute('data-' + a), 10)), attr);
            const fields = () => order('formFieldsList', 'field-id');
            const openForm = async () => { await ed.goto(`${A}&task=formdefinition.edit&id=${x.student}`); await ed.waitForTimeout(800); };

            await openForm();
            const before = await fields();
            await expect('formdefinition', 'clean', 'form editor on load');
            await drag('formFieldsList', 'field-id', x.f_seat, before[0]);
            const moved = await fields();
            assert(moved[0] === x.f_seat, 'fixture: the drag did not move the row: ' + JSON.stringify(moved));
            await expect('formdefinition', 'dirty', 'after a drag released outside the list');
            await drag('formFieldsList', 'field-id', x.f_seat, before[before.indexOf(x.f_seat) + 1]);
            assert(JSON.stringify(await fields()) === JSON.stringify(before), 'drag back did not restore the order');
            await expect('formdefinition', 'clean', 'dragged back');

            // Close discards the order
            await drag('formFieldsList', 'field-id', x.f_seat, before[0]);
            await Promise.all([ed.waitForNavigation(), ed.evaluate(() => Joomla.submitbutton('formdefinition.cancel'))]);
            await openForm();
            assert(JSON.stringify(await fields()) === JSON.stringify(before), 'Close stored the order');

            // Save stores it; the reloaded editor lists it and is clean
            await drag('formFieldsList', 'field-id', x.f_seat, before[0]);
            await Promise.all([ed.waitForNavigation(), ed.locator('#toolbar-apply button').click()]);
            await ed.locator('joomla-alert[type="success"], .alert-success').first().waitFor({ timeout: 10000 });
            await ed.waitForTimeout(800);
            assert(JSON.stringify(await fields()) === JSON.stringify(moved), 'saved order not shown: ' + JSON.stringify(await fields()));
            await expect('formdefinition', 'clean', 'after Save');

            // Deleting a question is saved at once: the editor stays clean
            await ed.locator(`.field-row[data-field-id="${x.f_window}"] .field-delete-btn`).click();
            await ed.locator(`.field-row[data-field-id="${x.f_window}"]`).waitFor({ state: 'detached', timeout: 10000 });
            await expect('formdefinition', 'clean', 'after a question delete');

            // The forms on the tournament editor: Rules Travel above Rules Student
            await ed.goto(`${A}&task=tournament.edit&id=${x.t}`);
            await ed.waitForTimeout(800);
            await expect('tournament', 'clean', 'tournament editor on load');
            await drag('formDefinitionsList', 'form-def-id', x.travel, x.student);
            await expect('tournament', 'dirty', 'after a form drag');
            await Promise.all([ed.waitForNavigation(), ed.locator('#toolbar-apply button').click()]);
            await ed.locator('joomla-alert[type="success"], .alert-success').first().waitFor({ timeout: 10000 });
            await ed.waitForTimeout(800);
            const forms = await order('formDefinitionsList', 'form-def-id');
            assert(JSON.stringify(forms) === JSON.stringify([x.team, x.travel, x.student, x.perm]), 'saved form order not shown: ' + JSON.stringify(forms));
            await expect('tournament', 'clean', 'tournament editor after Save');
            // Deleting a form is saved at once: the editor stays clean
            await ed.locator(`.form-def-delete-btn[data-form-def-id="${x.travel}"]`).click();
            await ed.locator('#deleteFormConfirmInput').waitFor({ state: 'visible', timeout: 10000 });
            await ed.fill('#deleteFormConfirmInput', 'Rules Travel');
            await ed.locator('#deleteFormConfirm').click();
            await ed.locator(`.form-def-row[data-form-def-id="${x.travel}"]`).waitFor({ state: 'detached', timeout: 10000 });
            await expect('tournament', 'clean', 'after a form delete');
            assert(errs.length === 0, 'JS errors: ' + errs.join('; '));
        } finally {
            await ectx.close();
        }
    });

    await test('admin: Save is enabled only with unsaved changes in all four editors; reverting makes the form clean again', async () => {
        const json = JSON.stringify;
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const ectx = await browser.newContext();
        const ed = await ectx.newPage();
        collectErrors(ed, jsErrors);
        try {
            await ed.goto(SITE + '/administrator/');
            await ed.fill('#mod-login-username', process.env.ADMIN_USER);
            await ed.fill('#mod-login-password', process.env.ADMIN_PASS);
            await Promise.all([ed.waitForNavigation(), ed.click('#btn-login-submit')]);
            ed.on('dialog', (d) => d.accept());   // leaving a dirty editor between cases (the browser's own prompt)
            await answerMessages(ed, 'accept');
            // [apply, save] states: 'clean' (blocked, with the reason) or 'dirty'
            const state = (ctrl) => ed.evaluate((c) => ['apply', 'save'].map((a) => {
                const tb = document.querySelector(`joomla-toolbar-button[task="${c}.${a}"]`);
                const b = tb.querySelector('button');
                const clean = tb.disabled && b.getAttribute('aria-disabled') === 'true' && b.title === 'No changes to save' && !b.disabled;
                const dirty = !tb.disabled && b.getAttribute('aria-disabled') === 'false' && !b.title;
                return clean ? 'clean' : dirty ? 'dirty' : 'mixed';
            }).join(','), ctrl);
            const expect = async (ctrl, want, ctx) => {
                await ed.waitForTimeout(150);
                const got = await state(ctrl);
                assert(got === `${want},${want}`, `${ctx}: Save buttons ${got}, expected ${want}`);
            };
            const cases = [
                { name: 'tournament', ctrl: 'tournament', url: `${A}&task=tournament.edit&id=${f.t}`, edits: [
                    [(p) => p.fill('#jform_title', 'IT Open edited'), (p) => p.fill('#jform_title', 'IT Open')],
                    [(p) => p.selectOption('#jform_status', 'closed'), (p) => p.selectOption('#jform_status', 'open')],
                ] },
                { name: 'form definition (schedule JSON)', ctrl: 'formdefinition', url: `${A}&task=formdefinition.edit&id=${f.sched}`, edits: [
                    [async (p) => { await p.evaluate(() => { document.getElementById('scheduleConfigDetails').open = true; }); await p.locator('.be-length').first().fill('30'); },
                        (p) => p.locator('.be-length').first().fill('20')],
                    [(p) => p.locator('.timeslot-row .ts-teams').first().fill('101,102'), (p) => p.locator('.timeslot-row .ts-teams').first().fill('101')],
                ] },
                { name: 'field (options)', ctrl: 'formfield', url: `${A}&task=formfield.edit&id=${f.f_shirt}&form_definition_id=${f.team}`, edits: [
                    [(p) => p.locator('.option-row').nth(2).locator('button').click(),                                // remove L
                        async (p) => { await p.locator('#addOptionBtn').click(); await p.locator('.option-row .option-input').last().fill('L'); }],
                    [(p) => p.locator('#sortOptionsBtn').click(),                                                        // L, M, S
                        async (p) => { await p.locator('#togglePasteBtn').click(); await p.fill('#pasteInput', 'S\t1\nM\nL'); await p.locator('#pasteReplaceBtn').click(); await p.locator('#pasteReplaceBtn').click(); }],
                    [(p) => p.locator('.option-row .option-limit').nth(1).fill('4'), (p) => p.locator('.option-row .option-limit').nth(1).fill('0')],
                ] },
                { name: 'email template (TinyMCE body, recipients)', ctrl: 'emailtemplate', url: `${A}&task=emailtemplate.edit&id=${f.tpl_team_edit}&form_definition_id=${f.team}`, edits: [
                    [async (p) => { const b = p.frameLocator('#jform_body_ifr').locator('body'); await b.click(); await p.keyboard.press('End'); await p.keyboard.type(' more'); },
                        async (p) => { for (let i = 0; i < 5; i++) await p.keyboard.press('Backspace'); }],
                    // an empty recipient row is not a change; choosing its field is
                    [async (p) => { await p.locator('#addRecipientBtn').click(); await expect('emailtemplate', 'clean', 'empty recipient row'); await p.locator('#recipientRows tr').last().locator('select.recipient-field').selectOption({ index: 1 }); },
                        (p) => p.locator('#recipientRows tr').last().locator('button').click()],
                    // To / BCC and the fixed boxes are changes too
                    [(p) => p.locator('#recipientRows .recipient-header').first().selectOption('bcc'), (p) => p.locator('#recipientRows .recipient-header').first().selectOption('to')],
                    [(p) => p.fill('#jform_fixed_to', 'office@example.org'), (p) => p.fill('#jform_fixed_to', '')],
                    [(p) => p.fill('#jform_fixed_bcc', 'audit@example.org'), (p) => p.fill('#jform_fixed_bcc', '')],
                    [(p) => p.locator('label[for="jform_enabled0"]').click(), (p) => p.locator('label[for="jform_enabled1"]').click()],
                ] },
            ];
            for (const c of cases) {
                await ed.goto(c.url);
                await ed.waitForLoadState('load');
                await ed.waitForTimeout(1500);   // rich-text editors settle after load
                await expect(c.ctrl, 'clean', `${c.name} on load`);
                // a clean Save does nothing
                const before = ed.url();
                await ed.evaluate((t) => Joomla.submitbutton(t), c.ctrl + '.apply');
                await ed.waitForTimeout(1000);
                assert(ed.url() === before && await ed.locator('joomla-alert[type="success"], .alert-success').count() === 0, `${c.name}: a clean Save was sent`);
                for (const [i, [change, revert]] of c.edits.entries()) {
                    await change(ed);
                    await expect(c.ctrl, 'dirty', `${c.name} edit ${i + 1}`);
                    await revert(ed);
                    await expect(c.ctrl, 'clean', `${c.name} edit ${i + 1} reverted`);
                }
                await Promise.all([ed.waitForNavigation(), ed.evaluate((t) => Joomla.submitbutton(t), c.ctrl + '.cancel')]);
            }

            // Saving a change works and the reloaded form is clean
            await ed.goto(`${A}&task=formfield.edit&id=${f.f_lottery}&form_definition_id=${f.team}`);
            await ed.waitForTimeout(800);
            await ed.fill('#jform_help_text', 'Saved by the save-state test');
            await expect('formfield', 'dirty', 'field after edit');
            await Promise.all([ed.waitForNavigation(), ed.locator('#toolbar-apply button').click()]);
            await ed.locator('joomla-alert[type="success"], .alert-success').first().waitFor({ timeout: 10000 });
            await ed.waitForTimeout(800);
            await expect('formfield', 'clean', 'field after save');

            // A rejected save redisplays the posted values: the form starts dirty
            await ed.fill('#jform_name', 'team-number');   // duplicate code in this form
            await Promise.all([ed.waitForNavigation(), ed.evaluate(() => Joomla.submitform('formfield.apply', document.getElementById('adminForm')))]);
            assert(await ed.inputValue('#jform_name') === 'team-number', 'save was not rejected (precondition)');
            await ed.waitForTimeout(800);
            await expect('formfield', 'dirty', 'field redisplayed after a rejected save');
            await Promise.all([ed.waitForNavigation(), ed.evaluate(() => Joomla.submitbutton('formfield.cancel'))]);

            // A new record starts clean and saves once something is entered
            await ed.goto(`${A}&task=formfield.add&form_definition_id=${f.travel}`);
            await ed.waitForTimeout(800);
            await expect('formfield', 'clean', 'new field on load');
            await ed.fill('#jform_label', 'Save state probe');
            await expect('formfield', 'dirty', 'new field with a label');
            await Promise.all([ed.waitForNavigation(), ed.locator('#toolbar-save button').click()]);
            assert(/view=formdefinition/.test(ed.url()), 'new field Save & Close landed on ' + ed.url());
            const probe = ed.locator('.field-row', { hasText: 'Save state probe' });
            assert(await probe.count() === 1, 'new field not saved');
            await probe.locator('.field-delete-btn').click();   // clean up (the dialog handler accepts)
            await probe.waitFor({ state: 'detached', timeout: 10000 });
        } finally {
            await ectx.close();
        }
    });

    await test('admin: leaving an editor with unsaved changes asks first (links, reload, Duplicate); Close does not', async () => {
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const lctx = await browser.newContext();
        const lp = await lctx.newPage();
        collectErrors(lp, jsErrors);
        const dialogs = [];
        let answer = 'dismiss';
        lp.on('dialog', async (d) => { dialogs.push([d.type(), d.message()]); await (answer === 'accept' ? d.accept() : d.dismiss()); });
        try {
            await lp.goto(SITE + '/administrator/');
            await lp.fill('#mod-login-username', process.env.ADMIN_USER);
            await lp.fill('#mod-login-password', process.env.ADMIN_PASS);
            await Promise.all([lp.waitForNavigation(), lp.click('#btn-login-submit')]);

            // In-page link (Add Question) on a dirty form definition
            await lp.goto(`${A}&task=formdefinition.edit&id=${f.team}`);
            await lp.waitForTimeout(800);
            await lp.fill('#jform_title', 'Team Registration (unsaved)');
            await lp.locator('a', { hasText: 'Add Question' }).click();
            await lp.waitForTimeout(800);
            const leaveText = 'Leave without saving?\nThis page has changes that are not saved. They are lost if you leave.';
            let asked = await lp.evaluate(() => window.__rfMessages);
            assert(dialogs.length === 0 && asked.length === 1 && asked[0] === leaveText, 'link: ' + JSON.stringify([dialogs, asked]));
            assert(/task=formdefinition.edit|view=formdefinition/.test(lp.url()) && await lp.inputValue('#jform_title') === 'Team Registration (unsaved)', 'dismissed link left the page');
            await answerMessages(lp, 'accept');
            await Promise.all([lp.waitForNavigation(), lp.locator('a', { hasText: 'Add Question' }).click()]);
            await answerMessages(lp, 'dismiss');
            assert(/view=formfield|task=formfield.add/.test(lp.url()), 'accepted link did not navigate: ' + lp.url());
            await Promise.all([lp.waitForNavigation(), lp.evaluate(() => Joomla.submitbutton('formfield.cancel'))]);

            // Reload with changes: the browser's own leave-page prompt
            dialogs.length = 0;
            answer = 'dismiss';
            await lp.goto(`${A}&task=tournament.edit&id=${f.t}`);
            await lp.waitForTimeout(800);
            await lp.fill('#jform_title', 'IT Open (unsaved)');
            await lp.evaluate(() => { setTimeout(() => location.reload(), 0); });
            await lp.waitForTimeout(1500);
            assert(dialogs.some(([type]) => type === 'beforeunload'), 'no beforeunload prompt: ' + JSON.stringify(dialogs));
            assert(await lp.inputValue('#jform_title') === 'IT Open (unsaved)', 'page reloaded although the prompt was dismissed');

            // A toolbar action that leaves the page (Duplicate) asks; dismissed, nothing happens
            dialogs.length = 0;
            await lp.evaluate(() => { window.__rfMessages.length = 0; Joomla.submitbutton('tournament.duplicate'); });
            await lp.waitForTimeout(1000);
            asked = await lp.evaluate(() => window.__rfMessages);
            assert(dialogs.length === 0 && asked.length === 1 && asked[0] === leaveText && await lp.inputValue('#jform_title') === 'IT Open (unsaved)', 'Duplicate: ' + JSON.stringify([dialogs, asked]));

            // Close discards without asking
            dialogs.length = 0;
            await lp.evaluate(() => { window.__rfMessages.length = 0; });
            await Promise.all([lp.waitForNavigation(), lp.evaluate(() => Joomla.submitbutton('tournament.cancel'))]);
            assert(dialogs.length === 0 && /view=tournaments/.test(lp.url()), 'Close: ' + JSON.stringify(dialogs) + ' ' + lp.url());
        } finally {
            await lctx.close();
        }
    });

    await test('admin: saves that rewrite, break or refuse show the impact dialog first (field, form, tournament)', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--ren-fixture', 'browser']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const ictx = await browser.newContext();
        const ip = await ictx.newPage();
        collectErrors(ip, jsErrors);
        ip.on('dialog', (d) => d.accept());
        const dialog = ip.locator('#saveImpactDialog[open]');
        const save = async () => { await ip.locator('#toolbar-apply button').click(); await dialog.waitFor({ timeout: 10000 }); return (await dialog.innerText()).replace(/\s+/g, ' '); };
        const saved = () => ip.locator('joomla-alert[type="success"], .alert-success').first().waitFor({ timeout: 10000 });
        try {
            await ip.goto(SITE + '/administrator/');
            await ip.fill('#mod-login-username', process.env.ADMIN_USER);
            await ip.fill('#mod-login-password', process.env.ADMIN_PASS);
            await Promise.all([ip.waitForNavigation(), ip.click('#btn-login-submit')]);

            // Field: refusal (no way to save), then a rename with rewrites (Cancel keeps it unsaved, Save anyway saves)
            await ip.goto(`${A}&task=formfield.edit&id=${x.f_student_name}&form_definition_id=${x.student}`);
            await ip.waitForTimeout(600);
            await ip.fill('#jform_name', 'team-name');
            let text = await save();
            assert(/This cannot be saved/.test(text) && /\[\[team-name\]\]/.test(text) && await dialog.locator('#saveImpactConfirm').count() === 0, 'refusal dialog: ' + text);
            await dialog.locator('button', { hasText: 'Close' }).click();
            await ip.fill('#jform_name', 'student-name');
            await Promise.all([ip.waitForNavigation(), ip.evaluate(() => Joomla.submitbutton('formfield.cancel'))]);

            await ip.goto(`${A}&task=formfield.edit&id=${x.f_team_number}&form_definition_id=${x.team}`);
            await ip.waitForTimeout(600);
            await ip.fill('#jform_name', 'team-id');
            text = await save();
            for (const part of ['Before you save', 'Registered - [[team-name]]', '[[team-number]] → [[team-id]]', 'check these by hand', 'Self Scheduling']) {
                assert(text.includes(part), `rename dialog lacks "${part}": ${text}`);
            }
            await dialog.locator('button', { hasText: 'Cancel' }).click();
            await ip.waitForTimeout(500);
            assert(await ip.inputValue('#jform_name') === 'team-id' && await ip.evaluate(() => RegForms.DirtyForm.isDirty()), 'Cancel lost the edit');
            await save();
            await Promise.all([ip.waitForNavigation(), dialog.locator('#saveImpactConfirm').click()]);
            await saved();
            assert(await ip.inputValue('#jform_name') === 'team-id', 'rename not saved');
            await Promise.all([ip.waitForNavigation(), ip.evaluate(() => Joomla.submitbutton('formfield.cancel'))]);

            // A save with nothing to warn about goes straight through
            await ip.goto(`${A}&task=formfield.edit&id=${x.f_slot}&form_definition_id=${x.sched}`);
            await ip.waitForTimeout(600);
            await ip.fill('#jform_help_text', 'no impact');
            await Promise.all([ip.waitForNavigation(), ip.locator('#toolbar-apply button').click()]);
            await saved();
            await Promise.all([ip.waitForNavigation(), ip.evaluate(() => Joomla.submitbutton('formfield.cancel'))]);

            // Form code rename
            await ip.goto(`${A}&task=formdefinition.edit&id=${x.student}`);
            await ip.waitForTimeout(600);
            await ip.fill('#jform_code', 'pupil');
            text = await save();
            assert(text.includes('[[#each:student]] → [[#each:pupil]]'), 'form rename dialog: ' + text);
            await Promise.all([ip.waitForNavigation(), dialog.locator('#saveImpactConfirm').click()]);
            await saved();
            assert(await ip.inputValue('#jform_code') === 'pupil', 'form code not saved');
            await Promise.all([ip.waitForNavigation(), ip.evaluate(() => Joomla.submitbutton('formdefinition.cancel'))]);

            // Tournament: status to Hidden
            await ip.goto(`${A}&task=tournament.edit&id=${x.t}`);
            await ip.waitForTimeout(600);
            await ip.selectOption('#jform_status', 'hidden');
            text = await save();
            assert(/to Hidden/.test(text) && /cannot be deleted/.test(text), 'status dialog: ' + text);
            await Promise.all([ip.waitForNavigation(), dialog.locator('#saveImpactConfirm').click()]);
            await saved();
            assert(await ip.inputValue('#jform_status') === 'hidden', 'status not saved');
            await Promise.all([ip.waitForNavigation(), ip.evaluate(() => Joomla.submitbutton('tournament.cancel'))]);
        } finally {
            await ictx.close();
        }
    });

    await test('admin: choice field editor does not focus an option on load; Add Option does', async () => {
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formfield.edit&id=${f.f_shirt}&form_definition_id=${f.team}`);
        await admin.waitForSelector('.option-row .option-input');
        await admin.waitForLoadState('load');
        const state = await admin.evaluate(() => ({ focused: document.activeElement.classList.contains('option-input'), y: window.scrollY }));
        assert(!state.focused && state.y === 0, 'on load: ' + JSON.stringify(state));
        await admin.locator('button', { hasText: 'Add Option' }).click();
        const addedFocused = await admin.evaluate(() => {
            const inputs = document.querySelectorAll('.option-row .option-input');
            return document.activeElement === inputs[inputs.length - 1];
        });
        assert(addedFocused, 'new option input not focused after Add Option');
        await toolbar('formfield.cancel');
    });

    await test('admin: field and email template editors (scripts in media/js, classes not inline styles) keep their behaviour', async () => {
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const saved = () => admin.locator('#system-message-container .alert-success, joomla-alert[type="success"]').first().waitFor({ timeout: 10000 });
        const apply = async () => { await Promise.all([admin.waitForNavigation(), admin.locator('#toolbar-apply button').click()]); await saved(); };
        const json = JSON.stringify;

        // Field editor: stored options load with their limits (limits come through addScriptOptions)
        const rows = () => admin.$$eval('.option-row', (rs) => rs.map((r) => [r.querySelector('.option-input').value, r.querySelector('.option-limit').value]));
        const shown = () => admin.evaluate(() => ['optionsSection', 'numberSection', 'gridSection', 'scaleSection', 'mediaSection', 'scheduleSection']
            .filter((id) => getComputedStyle(document.getElementById(id)).display !== 'none'));
        const original = [['Ticket', '1'], ['None', '0']];
        await admin.goto(`${A}&task=formfield.edit&id=${f.f_lottery}&form_definition_id=${f.team}`);
        await admin.waitForSelector('.option-row');
        assert(json(await rows()) === json(original), 'options on load: ' + json(await rows()));
        assert(json(await shown()) === '["optionsSection"]', 'sections on load: ' + json(await shown()));
        await admin.selectOption('#jform_field_type', 'NUMBER');
        assert(json(await shown()) === '["numberSection"]', 'sections for NUMBER: ' + json(await shown()));
        await admin.selectOption('#jform_field_type', 'MULTIPLE_CHOICE');
        assert(json(await shown()) === '["optionsSection"]', 'sections back on MULTIPLE_CHOICE: ' + json(await shown()));

        // Paste panel opens and closes; Append, Sort A–Z, Save keep the options and limits
        const panel = admin.locator('#pastePanel');
        assert(!(await panel.isVisible()), 'paste panel open on load');
        await admin.locator('#togglePasteBtn').click();
        assert(await panel.isVisible(), 'paste panel did not open');
        await admin.fill('#pasteInput', 'Alpha\t2\nBeta');
        await admin.locator('#pasteAppendBtn').click();
        assert(!(await panel.isVisible()), 'paste panel still open after Append');
        await admin.locator('#sortOptionsBtn').click();
        const sorted = [['Alpha', '2'], ['Beta', '0'], ['None', '0'], ['Ticket', '1']];
        assert(json(await rows()) === json(sorted), 'after append + sort: ' + json(await rows()));
        const limitWidth = await admin.locator('.option-limit').first().evaluate((el) => el.getBoundingClientRect().width);
        assert(Math.round(limitWidth) === 90, 'option limit input width ' + limitWidth);
        await apply();
        await admin.waitForSelector('.option-row');
        assert(json(await rows()) === json(sorted), 'after save: ' + json(await rows()));
        // Replace restores the fixture's options; with options listed it asks first, on the button (P24)
        await admin.locator('#togglePasteBtn').click();
        await admin.fill('#pasteInput', 'Ticket\t1\nNone');
        await admin.locator('#pasteReplaceBtn').click();
        assert(/^Replace 4 options$/.test((await admin.locator('#pasteReplaceBtn').innerText()).trim()) && await admin.locator('#pasteReplaceWarning').isVisible()
            && await admin.locator('.option-row').count() === 4, 'Replace did not ask first: ' + await admin.locator('#pasteReplaceBtn').innerText());
        await admin.locator('#pasteReplaceBtn').click();
        await apply();
        await admin.waitForSelector('.option-row');
        assert(json(await rows()) === json(original), 'after Replace + save: ' + json(await rows()));
        await toolbar('formfield.cancel');

        // Schedule field: timeslot inputs keep their widths (stored rows and an added one)
        await admin.goto(`${A}&task=formfield.edit&id=${f.f_oral}&form_definition_id=${f.sched}`);
        await admin.locator('#addSchedTimeslotBtn').click();
        const widths = await admin.$$eval('#schedTimeslotList .timeslot-row', (rs) => rs.map((r) => ['.ts-time', '.ts-capacity']
            .map((s) => Math.round(r.querySelector(s).getBoundingClientRect().width)).join()));
        assert(widths.length >= 2 && widths.every((w) => w === '140,100'), 'timeslot input widths: ' + json(widths));
        assert(await admin.locator('#schedTimeslotList .ts-day').count() === 0, 'a Day input (P15)');
        await toolbar('formfield.cancel');

        // Email template: recipients load and Add Recipient adds a row; an unknown placeholder blocks Save
        // (validation sets come through addScriptOptions); a valid save keeps the recipients
        const recipients = () => admin.$$eval('#recipientRows .recipient-field', (ss) => ss.map((s) => s.options[s.selectedIndex].textContent));
        await admin.goto(`${A}&task=emailtemplate.edit&id=${f.tpl_team_edit}&form_definition_id=${f.team}`);
        assert(json(await recipients()) === '["Coach Email (coach-email)"]', 'recipients on load: ' + json(await recipients()));
        await admin.locator('#addRecipientBtn').click();
        assert((await recipients()).length === 2, 'Add Recipient did not add a row');
        const sendAs = await admin.$$eval('#recipientRows .recipient-header', (ss) => ss.map((s) => s.value));
        assert(json(sendAs) === '["to","to"]', 'a new recipient row does not default to To: ' + json(sendAs));
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        await admin.fill('#jform_subject', 'Updated [[no-such-field]]');
        await admin.evaluate(() => Joomla.submitbutton('emailtemplate.apply'));
        const alerts = await admin.evaluate(() => window.__rfMessages);
        assert(alerts.length === 1 && /\[\[no-such-field\]\]/.test(alerts[0]), 'validation message: ' + json(alerts));
        await admin.fill('#jform_subject', 'Updated [[team:team-number]]');
        await apply();
        assert(json(await recipients()) === '["Coach Email (coach-email)"]', 'recipients after save: ' + json(await recipients()));
        assert(await admin.inputValue('#jform_subject') === 'Updated [[team:team-number]]', 'subject not saved');
        await admin.fill('#jform_subject', 'Updated [[team-number]]');
        await apply();
        await toolbar('emailtemplate.cancel');

        // To or BCC (N38): per recipient question, and the Fixed To / Fixed BCC boxes. Someone must be in To: a question
        // sent as BCC alone blocks Save; a fixed To address alone is enough. The choices survive a save.
        const headers = () => admin.$$eval('#recipientRows .recipient-header', (ss) => ss.map((s) => s.value));
        await admin.goto(`${A}&task=emailtemplate.edit&id=${f.tpl_team_edit}&form_definition_id=${f.team}`);
        assert(json(await headers()) === '["to"]', 'stored recipient not To: ' + json(await headers()));
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        await admin.locator('#recipientRows .recipient-header').first().selectOption('bcc');
        await admin.fill('#jform_fixed_bcc', 'audit@example.org');
        await admin.evaluate(() => { Joomla.submitbutton('emailtemplate.apply'); });
        const noTo = await admin.evaluate(() => window.__rfMessages);
        assert(noTo.length === 1 && /at least one To recipient/.test(noTo[0]), 'BCC only: ' + json(noTo));
        await admin.fill('#jform_fixed_to', 'office@example.org; Office@Example.org');
        await apply();
        assert(json(await headers()) === '["bcc"]' && await admin.inputValue('#jform_fixed_to') === 'office@example.org'
            && await admin.inputValue('#jform_fixed_bcc') === 'audit@example.org',
            'after save: ' + json([await headers(), await admin.inputValue('#jform_fixed_to'), await admin.inputValue('#jform_fixed_bcc')]));
        await admin.locator('#recipientRows .recipient-header').first().selectOption('to');
        await admin.fill('#jform_fixed_to', '');
        await admin.fill('#jform_fixed_bcc', '');
        await apply();
        assert(json(await headers()) === '["to"]' && await admin.inputValue('#jform_fixed_to') === '', 'restored');
        await toolbar('emailtemplate.cancel');

        // Failures and bounces (step 4b): the section opens with its switch and starts from the default text; Save
        // checks it as the server does (a To recipient while on; its placeholders only in it); a notice recipient row,
        // a placeholder inserted into the notice subject and the fixed BCC survive a save
        await admin.goto(`${A}&task=emailtemplate.edit&id=${f.tpl_team_edit}&form_definition_id=${f.team}`);
        assert(!(await admin.locator('#failureFields').isVisible()), 'notice fields shown while Send a Notice is off');
        assert(await admin.inputValue('#jform_failure_subject') === 'Email not delivered: [[failedSubject]]', 'default notice subject: ' + await admin.inputValue('#jform_failure_subject'));
        await admin.locator('label[for="jform_failure_enabled1"]').click();
        assert(await admin.locator('#failureFields').isVisible(), 'notice fields hidden after turning it on');
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        const noticeAlerts = async () => { const a = await admin.evaluate(() => window.__rfMessages); await admin.evaluate(() => { window.__rfMessages.length = 0; }); return a; };
        await admin.evaluate(() => { Joomla.submitbutton('emailtemplate.apply'); });
        let a = await noticeAlerts();
        assert(a.length === 1 && a[0].includes('\nFailures and bounces: add at least one To recipient'), 'notice without To: ' + json(a));
        await admin.locator('#addFailureRecipientBtn').click();
        await admin.locator('#failureRecipientRows .recipient-field').first().selectOption({ label: 'Coach Email (coach-email)' });
        assert(await admin.locator('#failureRecipientRows .recipient-header').first().inputValue() === 'to', 'a new notice recipient row does not default to To');
        await admin.fill('#jform_subject', 'Updated [[failedAt]]');
        await admin.evaluate(() => { Joomla.submitbutton('emailtemplate.apply'); });
        a = await noticeAlerts();
        assert(a.length === 1 && a[0].includes('\n[[failedAt]] is only for the Failures and bounces section. Use it in that section\'s subject or body.\n'), 'notice placeholder in the email: ' + json(a));
        await admin.fill('#jform_subject', 'Updated [[team-number]]');
        await admin.fill('#jform_failure_subject', 'Bounced ');
        await admin.locator('#jform_failure_subject').focus();
        await admin.evaluate(() => { const i = document.getElementById('jform_failure_subject'); i.selectionStart = i.selectionEnd = i.value.length; });
        await admin.locator('#failurePlaceholders .placeholder-btn', { hasText: 'failedAt' }).click();
        assert(await admin.inputValue('#jform_failure_subject') === 'Bounced [[failedAt]]', 'placeholder into the notice subject: ' + await admin.inputValue('#jform_failure_subject'));
        await admin.fill('#jform_failure_fixed_bcc', 'audit@example.org');
        await apply();
        assert(await admin.locator('#failureFields').isVisible() && await admin.inputValue('#jform_failure_subject') === 'Bounced [[failedAt]]'
            && await admin.inputValue('#jform_failure_fixed_bcc') === 'audit@example.org', 'notice not saved');
        assert(json(await admin.$$eval('#failureRecipientRows .recipient-field', (ss) => ss.map((s) => s.options[s.selectedIndex].textContent))) === '["Coach Email (coach-email)"]',
            'notice recipients after save');
        assert(json(await recipients()) === '["Coach Email (coach-email)"]', 'the email\'s own recipients changed');
        // Off again: the fields hide, the text is kept, and the template saves without a notice recipient
        await admin.locator('#failureRecipientRows tr').first().locator('button').click();
        await admin.locator('label[for="jform_failure_enabled0"]').click();
        await apply();
        assert(!(await admin.locator('#failureFields').isVisible()) && await admin.inputValue('#jform_failure_subject') === 'Bounced [[failedAt]]', 'turned off');
        await toolbar('emailtemplate.cancel');

        // Recipients are field ids: a stored recipient whose field is gone shows flagged, blocks Save until
        // it is replaced or removed, and the stored value then holds ids only
        const rc = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--ren-fixture', 'rcptui']).toString());
        const setRecipients = (json) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--recipients', String(rc.tpl_team), json]);
        setRecipients(JSON.stringify([{ field_id: rc.f_coach_email }, { field_id: 0, field_name: 'gone' }, { field_id: 999999 }]));
        await admin.goto(`${A}&task=emailtemplate.edit&id=${rc.tpl_team}&form_definition_id=${rc.team}`);
        assert(json(await recipients()) === json(['Head Coach Email (head-coach-email)', '⚠ gone (question not found)', '⚠ question #999999 (question not found)']), 'flagged recipients: ' + json(await recipients()));
        assert(await admin.locator('#recipientRows .recipient-missing').count() === 2, 'flagged chips');
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        await admin.fill('#jform_subject', 'Updated [[team-number]] again');   // Save is only enabled for a changed form
        const urlBefore = admin.url();
        await admin.evaluate(() => { Joomla.submitbutton('emailtemplate.apply'); });
        const flaggedAlert = await admin.evaluate(() => window.__rfMessages);
        assert(flaggedAlert.length === 1 && /gone/.test(flaggedAlert[0]) && /#999999/.test(flaggedAlert[0]) && admin.url() === urlBefore, 'flagged recipients did not block Save: ' + json(flaggedAlert));
        // Replace one by choosing a field, remove the other
        await admin.locator('#recipientRows tr').nth(1).locator('select.recipient-field').selectOption({ label: 'Head Coach Email (head-coach-email)' });
        await admin.locator('#recipientRows tr').nth(2).locator('button').click();
        assert(await admin.locator('#recipientRows .recipient-missing').count() === 0, 'replaced or removed rows still flagged');
        await apply();
        assert(json(await recipients()) === json(['Head Coach Email (head-coach-email)', 'Head Coach Email (head-coach-email)']), 'recipients after fixing: ' + json(await recipients()));
        await toolbar('emailtemplate.cancel');

        // Tournament editor: the form tree indents by depth (--rf-depth); the list's import form stays hidden
        await admin.goto(`${A}&task=tournament.edit&id=${f.t}`);
        const indent = await admin.evaluate((ids) => ids.map((id) => parseFloat(getComputedStyle(document.querySelector(`.form-def-row[data-form-def-id="${id}"]`)).marginLeft)), [f.team, f.student, f.permission]);
        const rem = await admin.evaluate(() => parseFloat(getComputedStyle(document.documentElement).fontSize));
        assert(json(indent) === json([0, 2 * rem, 4 * rem]), `tree indent ${json(indent)} (1rem = ${rem}px)`);
        await toolbar('tournament.cancel');
        assert(!(await admin.locator('#importForm').isVisible()), 'import form visible on the tournaments list');
    });

    await test('admin: fields, email templates and the form tree share one row design; template Duplicate/Delete work from the rows', async () => {
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const json = JSON.stringify;
        // [chips text, title] per row, and the row heights
        const rowsOf = (list) => admin.$$eval(`${list} > .rf-item-row`, (rs) => rs.map((r) => ({
            chips: [...r.querySelectorAll('.rf-chip')].map((c) => c.textContent.trim()),
            title: r.querySelector('.rf-item-title')?.textContent.trim(),
            h: Math.round(r.getBoundingClientRect().height),
        })));

        await admin.goto(`${A}&task=formdefinition.edit&id=${f.team}`);
        const fields = await rowsOf('#formFieldsList');
        const templates = await rowsOf('#emailTemplatesList');
        assert(fields.length >= 5 && templates.length >= 2, `rows: ${fields.length} fields, ${templates.length} templates`);
        assert(await admin.locator('#emailTemplatesList table, #formFieldsList table').count() === 0, 'a list is still a table');
        const constant = /^[A-Z]+(_[A-Z]+)+$|^[a-z]+_[a-z]+$|^(Yes|No)$/;   // MULTIPLE_CHOICE, on_submit, Yes/No
        for (const r of [...fields, ...templates]) {
            assert(r.title, 'row without a title: ' + json(r));
            assert(!r.chips.some((c) => constant.test(c)), 'chip shows a stored value, not a word: ' + json(r));
        }
        assert(fields.some((r) => r.chips[0] === 'Radio (single select)'), 'field type label missing: ' + json(fields.map((r) => r.chips)));
        const team = templates.find((r) => r.title === 'Updated [[team-number]]');
        assert(team && json(team.chips) === '["On Edit","Enabled"]', 'template row chips: ' + json(team));
        const heights = new Set([...fields, ...templates].map((r) => r.h));
        assert(heights.size === 1, 'row heights differ: ' + json([...heights]));

        // Duplicate from the row opens the copy; saved as disabled it shows "Disabled"; Delete removes the row
        await Promise.all([admin.waitForNavigation(), admin.locator('#emailTemplatesList > .rf-item-row', { hasText: 'Updated [[team-number]]' }).locator('.email-template-duplicate-btn').click()]);
        assert(/task=emailtemplate.edit|view=emailtemplate/.test(admin.url()), 'Duplicate landed on ' + admin.url());
        await admin.fill('#jform_subject', 'N15 copy [[team-number]]');
        await admin.locator('label[for="jform_enabled0"]').click();
        await toolbar('emailtemplate.save');
        assert(/view=formdefinition/.test(admin.url()), 'Save & Close landed on ' + admin.url());
        const copy = (await rowsOf('#emailTemplatesList')).find((r) => r.title === 'N15 copy [[team-number]]');
        assert(copy && json(copy.chips) === '["On Edit","Disabled"]', 'copy row: ' + json(copy));
        await answerMessages(admin, 'accept');
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        const copyRow = admin.locator('#emailTemplatesList > .rf-item-row', { hasText: 'N15 copy' });
        await copyRow.locator('.email-template-delete-btn').click();
        await copyRow.waitFor({ state: 'detached', timeout: 10000 });
        await answerMessages(admin, 'dismiss');
        const asked = await admin.evaluate(() => window.__rfMessages);
        assert(asked.length === 1 && asked[0] === 'Delete the email template “N15 copy [[team-number]]”?\nEmails it has already sent stay in the entries\' email log.\nIt is deleted at once, not with Save. This cannot be undone.',
            'delete confirmation: ' + JSON.stringify(asked));
        assert((await rowsOf('#emailTemplatesList')).length === templates.length, 'template count after delete');
        await toolbar('formdefinition.cancel');

        // Tournament form tree: same row parts, same height as the definition editor's rows
        await admin.goto(`${A}&task=tournament.edit&id=${f.t}`);
        const tree = await rowsOf('#formDefinitionsList');
        // N51: the first chip is the form's role
        assert(tree.length >= 5 && tree.every((r) => r.title && ['Division', 'Students', 'Family form', 'Self-scheduling', 'Sub-form', 'Linked form'].includes(r.chips[0])), 'form tree rows: ' + json(tree.slice(0, 3)));
        assert(tree.every((r) => r.h === [...heights][0]), `form tree row heights ${json([...new Set(tree.map((r) => r.h))])}, editor rows ${[...heights][0]}`);
        await toolbar('tournament.cancel');
    });

    await test('admin: delete form - dialog lists what goes and what breaks, Delete needs the typed title, rows beneath go too; refused while hidden', async () => {
        const json = JSON.stringify;
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--del-fixture', 'browser']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const titles = () => admin.$$eval('#formDefinitionsList .form-def-row .rf-item-title', (ts) => ts.map((t) => t.textContent.trim()));
        const dialog = admin.locator('#deleteFormDialog');
        const confirmBtn = admin.locator('#deleteFormConfirm');
        const openFor = async (formId) => {
            await admin.locator(`.form-def-row[data-form-def-id="${formId}"] .form-def-delete-btn`).click();
            await dialog.locator('#deleteFormDialogBody p').first().waitFor();
            await admin.waitForFunction(() => !document.querySelector('#deleteFormDialogBody').textContent.includes('Loading'));
        };

        await admin.goto(`${A}&task=tournament.edit&id=${x.t}`);
        assert(json(await titles()) === '["Del Root","Del Kid","Del Slip","Del Schedule"]', 'tree: ' + json(await titles()));
        await openFor(x.kid);
        const text = (await dialog.locator('#deleteFormDialogBody').innerText()).replace(/\s+/g, ' ');
        for (const part of ['Del Kid and the 1 form beneath it', 'Del Kid, Del Slip', '3 questions, 2 email templates', '2 entries with all their answers (and 1 test entry)',
            'Student name field', '[[#each:kid]]', '[[kid:kid-name]]', 'This cannot be undone']) {
            assert(text.includes(part), `dialog lacks "${part}": ${text}`);
        }
        assert(await dialog.locator('.delete-form-references li').count() === 5, 'reference count');
        assert(await confirmBtn.isDisabled(), 'Delete enabled before typing');
        await admin.fill('#deleteFormConfirmInput', 'Del Ki');
        assert(await confirmBtn.isDisabled(), 'Delete enabled for a partial title');
        await admin.fill('#deleteFormConfirmInput', 'Del Kid');
        assert(await confirmBtn.isEnabled(), 'Delete still disabled for the exact title');
        await confirmBtn.click();
        await dialog.waitFor({ state: 'hidden' });
        assert(json(await titles()) === '["Del Root","Del Schedule"]', 'tree after delete: ' + json(await titles()));
        await admin.reload();
        assert(json(await titles()) === '["Del Root","Del Schedule"]', 'tree after reload: ' + json(await titles()));

        // Hidden after the page was opened: the preview is refused, the dialog says why, nothing can be
        // confirmed; once reloaded, the locked editor has no Delete at all
        await toolbar('tournament.cancel');
        await admin.goto(`${A}&task=tournament.edit&id=${x.t}`);
        setStatus('it-del-browser', 'hidden');
        try {
            await openFor(x.sched);
            const msg = await dialog.locator('.alert-danger').innerText();
            assert(/hidden/i.test(msg), 'hidden message: ' + msg);
            assert(await confirmBtn.isDisabled() && !(await admin.locator('#deleteFormConfirmInput').isVisible()), 'hidden: confirm possible');
            await dialog.locator('.dialog-footer [data-dialog-close]').click();
            await admin.reload();
            assert(await admin.locator('.form-def-delete-btn').count() === 0, 'locked editor still offers Delete form');
            await toolbar('tournament.cancel');
        } finally {
            setStatus('it-del-browser', 'draft');
        }
    });

    await test('admin: a hidden tournament opens read-only everywhere; only Status can change, and saving a new status unlocks it', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--del-fixture', 'browser-lock', 'hidden']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const notice = async () => (await admin.locator('#system-message-container').innerText()).replace(/\s+/g, ' ');
        const toolbarTasks = () => admin.$$eval('#toolbar joomla-toolbar-button[task]', (bs) => bs.map((b) => b.getAttribute('task')));
        const json = JSON.stringify;

        // Tournament editor: only Status editable; Save waits for a status change and says why
        await admin.goto(`${A}&task=tournament.edit&id=${x.t}`);
        await admin.waitForTimeout(600);
        assert((await notice()).includes('only its status can change'), 'tournament notice: ' + await notice());
        for (const id of ['#jform_title', '#jform_slug', '#jform_notes', '#jform_email_from_name', '#jform_email_reply_to', '#jform_email_from', '#jform_bcc_emails']) {
            assert(await admin.locator(id).getAttribute('readonly') !== null, id + ' editable');
        }
        assert(await admin.locator('#jform_track_history0').isDisabled() && await admin.locator('#jform_track_history1').isDisabled(), 'Record answer history editable');
        assert(await admin.locator('#jform_status').isEnabled(), 'status disabled');
        assert(await admin.locator('.form-def-delete-btn, .drag-handle, a[href*="formdefinition.add"]').count() === 0, 'tree write controls shown');
        assert(await admin.locator('.form-def-row[draggable="true"]').count() === 0, 'tree rows draggable');
        assert(await admin.locator('.form-def-row a[title="View form"] .icon-eye').count() === 4, 'View links');
        const tasks = await toolbarTasks();
        assert(tasks.includes('tournament.duplicate') && tasks.includes('tournament.export') && !tasks.includes('tournament.deleteTestEntries'), 'toolbar: ' + json(tasks));
        assert(await admin.locator('#toolbar-apply button').getAttribute('title') === 'Hidden tournament: only the status can change', 'Save tooltip');

        // Child editors: everything disabled, Close only; Close still works
        const child = async (url, back, extra = async () => {}) => {
            await admin.goto(url);
            await admin.waitForTimeout(600);
            assert((await notice()).includes('nothing in it can be changed'), url + ' notice: ' + await notice());
            assert(await admin.locator('#adminForm fieldset.rf-locked[disabled]').count() === 1, url + ': not locked');
            assert(json(await toolbarTasks()) === json([back]), url + ' toolbar: ' + json(await toolbarTasks()));
            await extra();
            await Promise.all([admin.waitForNavigation(), admin.locator('#toolbar-cancel button').click()]);
        };
        await child(`${A}&task=formdefinition.edit&id=${x.kid}`, 'formdefinition.cancel', async () => {
            assert(await admin.locator('.field-delete-btn, .email-template-delete-btn, .email-template-duplicate-btn, a[href*="formfield.add"], a[href*="emailtemplate.add"], #formFieldsList .drag-handle').count() === 0, 'form editor write controls shown');
            assert(await admin.locator('#formFieldsList a[title="View question"]').count() === 2, 'question View links');
        });
        await child(`${A}&task=formfield.edit&id=${x.f_kid_events}&form_definition_id=${x.kid}`, 'formfield.cancel', async () => {
            assert(await admin.locator('#addOptionBtn').isDisabled() && await admin.locator('#jform_label').getAttribute('readonly') !== null, 'field editor editable');
        });
        await child(`${A}&task=emailtemplate.edit&id=${x.tpl_kid}&form_definition_id=${x.kid}`, 'emailtemplate.cancel', async () => {
            await admin.waitForFunction(() => window.tinymce && tinymce.get('jform_body'));
            assert(await admin.evaluate(() => tinymce.get('jform_body').mode.isReadOnly()), 'email body editable');
            assert(await admin.locator('#addRecipientBtn').isDisabled(), 'recipients editable');
        });

        // Entries: viewable, not deletable
        await admin.goto(`${A}&view=submissions&tournament_id=${x.t}`);
        assert((await notice()).includes('entries cannot be deleted'), 'submissions notice');
        await openEntry(admin, admin.locator('#divisionSubmissionsTable tr.submission-row[data-submission-id]').first());
        assert(await admin.locator('#entryPanel .rf-sub-table').count() > 0 && await admin.locator('.delete-entry-btn').count() === 0, 'Delete entry shown');

        // The way out: a new status, saved alone
        await admin.goto(`${A}&task=tournament.edit&id=${x.t}`);
        await admin.waitForTimeout(600);
        await admin.selectOption('#jform_status', 'open');
        // N51: the fixture has setup warnings, so opening asks first
        await admin.locator('#toolbar-apply button').click();
        const opening = admin.locator('#saveImpactDialog[open]');
        await opening.waitFor();
        assert(/Opening with \d+ setup warning/.test(await opening.innerText()), 'opening dialog: ' + await opening.innerText());
        await Promise.all([admin.waitForNavigation(), opening.locator('#saveImpactConfirm').click()]);
        await admin.waitForTimeout(600);
        assert(!(await notice()).includes('locked') && await admin.locator('#jform_title').getAttribute('readonly') === null, 'still locked after the status change');
        assert(await admin.locator('.form-def-delete-btn').count() === 4 && await admin.locator('a[href*="formdefinition.add"]').count() > 0, 'write controls not back');
        await toolbar('tournament.cancel');
    });

    await test('admin: pasted text is kept as typed in every paste panel (quotes and markup are not parsed)', async () => {
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const json = JSON.stringify;
        const tricky = `"q" <img src=x onerror="window.__pwned=1"> & 'x'`;
        const values = (sel, cls) => admin.$$eval(sel, (rs, cls) => rs.map((r) => cls.map((c) => r.querySelector(c).value)), cls);
        const clean = () => admin.evaluate(() => ({ imgs: document.querySelectorAll('#adminForm img').length, pwned: !!window.__pwned }));
        const check = async (where, got, want) => {
            assert(json(got) === json(want), `${where}: ${json(got)}, pasted ${json(want)}`);
            const c = await clean();
            assert(c.imgs === 0 && !c.pwned, `${where}: pasted markup was parsed ${json(c)}`);
        };

        // Form definition: block-event timeslots (Time, Teams; P15: no Day, a third column is not read)
        await admin.goto(`${A}&task=formdefinition.edit&id=${f.sched}`);
        await admin.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
        const card = admin.locator('.block-event-entry').first();
        await card.locator('.toggle-be-paste-btn').click();
        await card.locator('.be-paste-input').fill(`09:00\t101,${tricky}\tMon ${tricky}`);
        await card.locator('.be-paste-replace-btn').click();
        await check('block-event timeslot', await values('.block-event-entry:first-child .timeslot-row', ['.ts-time', '.ts-teams']),
            [['09:00', `101,${tricky}`]]);
        assert(await card.locator('.timeslot-row').first().getAttribute('data-day') === '' && await card.locator('.ts-day').count() === 0, 'day kept from the paste');
        // Time keeps its width, Teams takes the rest
        const w = await card.locator('.timeslot-row').first().evaluate((r) => ['.ts-time', '.ts-teams'].map((s) => Math.round(r.querySelector(s).getBoundingClientRect().width)));
        assert(w[0] === 140 && w[1] > 300, 'block-event timeslot widths ' + json(w));
        await toolbar('formdefinition.cancel');

        // Field editor: options paste (text + capacity)
        await admin.goto(`${A}&task=formfield.edit&id=${f.f_lottery}&form_definition_id=${f.team}`);
        await admin.locator('#togglePasteBtn').click();
        await admin.fill('#pasteInput', `${tricky}\t3`);
        await admin.locator('#pasteReplaceBtn').click();
        await admin.locator('#pasteReplaceBtn').click();   // P24: the second click replaces the options listed
        await check('option paste', await values('.option-row', ['.option-input', '.option-limit']), [[tricky, '3']]);
        await toolbar('formfield.cancel');

        // Field editor: schedule timeslot paste (Time, Capacity, Day)
        await admin.goto(`${A}&task=formfield.edit&id=${f.f_oral}&form_definition_id=${f.sched}`);
        await admin.locator('#toggleSchedPasteBtn').click();
        await admin.fill('#schedPasteInput', `09:30\t2\t${tricky}`);
        await admin.locator('#schedPasteReplaceBtn').click();
        // P15: Time and Capacity; a third column is not read (no Day)
        await check('schedule timeslot paste', await values('#schedTimeslotList .timeslot-row', ['.ts-time', '.ts-capacity']), [['09:30', '2']]);
        await toolbar('formfield.cancel');
    });

    await test('admin: schedule configuration is collapsed by default and Save still works', async () => {
        const open = () => admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formdefinition.edit&id=${f.sched}`);
        const details = admin.locator('details#scheduleConfigDetails');
        await open();
        assert(!(await details.evaluate((d) => d.open)), 'schedule configuration open on load');
        assert(!(await admin.locator('#schedRefTeamNumber').isVisible()), 'team number ref visible while collapsed');
        await details.locator('summary').click();
        assert(await admin.locator('#schedRefTeamNumber').isVisible(), 'expanding did not show the field refs');
        await details.locator('summary').click();

        // Native validation of a field inside the collapsed section opens it (so the error is visible)
        await admin.locator('.be-length').first().evaluate((el) => { el.value = '0'; el.form.reportValidity(); });
        assert(await details.evaluate((d) => d.open), 'invalid field did not open the section');
        await admin.locator('.be-length').first().fill('25');   // stored 20: Save needs a change
        await details.locator('summary').click();

        // Save keeps the config and reloads collapsed
        await Promise.all([admin.waitForNavigation(), admin.locator('#toolbar-apply button').click()]);
        await admin.locator('#system-message-container .alert-success, joomla-alert[type="success"]').first().waitFor({ timeout: 10000 });
        assert(!(await details.evaluate((d) => d.open)), 'open after save');
        assert(await admin.locator('#schedRefTeamNumber').inputValue() === String(f.f_team_number), 'field ref lost on save');
        assert(await admin.locator('.be-length').first().inputValue() === '25', 'block event length lost on save');
        await toolbar('formdefinition.cancel');

        // Turning Self-scheduling on for a form without one shows the section expanded (P13)
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formdefinition.edit&id=${f.travel}`);
        await admin.locator('label[for="jform_self_scheduling1"]').click();
        assert(await admin.locator('#schedRefTeamNumber').isVisible(), 'enabling did not show the field refs');
        await toolbar('formdefinition.cancel');
    });

    await test('show rules (#6): questions follow their source live, per sub-form entry and from the team section; hidden ones do not block submit', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--rules-fixture', 'browser']).toString());
        const p = await ctx.newPage();
        const errs = [];
        collectErrors(p, errs);
        await p.goto(`${SITE}/registration/${x.slug}`);
        const q = (scope, id) => scope.locator(`.question[data-field-id="${id}"]`);
        const shown = async (scope, id) => !(await q(scope, id).evaluate((e) => e.hasAttribute('data-rule-hidden') || e.classList.contains('regforms-hidden')));
        const main = p.locator('#primaryQuestions');
        assert(!(await shown(main, x.f_company)), 'Bus company shown before an answer');
        await q(main, x.f_bus).locator('input[value="Yes, by bus"]').check();
        assert(await shown(main, x.f_company), 'Bus company not shown for Yes');
        await q(main, x.f_company).locator('input').fill('Blue Bird');
        await q(main, x.f_bus).locator('input[value="No bus"]').check();
        assert(!(await shown(main, x.f_company)), 'Bus company still shown for No');
        await q(main, x.f_bus).locator('input[value="Yes, by bus"]').check();
        assert(await q(main, x.f_company).locator('input').inputValue() === 'Blue Bird', 'typed answer lost when hidden and shown again');
        await q(main, x.f_bus).locator('input[value="No bus"]').check();
        await q(main, x.f_name).locator('input').fill('Rules Browser Team');

        // Two students: each applies its own Events; the seat follows the team's answer
        const add = p.locator(`#addSubFormBtn_${x.student}`);
        await add.click();
        await add.click();
        const s1 = p.locator('.sub-form-entry').nth(0);
        const s2 = p.locator('.sub-form-entry').nth(1);
        assert(!(await shown(s1, x.f_partner)) && !(await shown(s1, x.f_seat)), 'student rules not applied on add');
        await q(s1, x.f_events).locator('input[value="Pair Event"]').check();
        await q(s2, x.f_events).locator('input[value="Solo Event"]').check();
        assert(await shown(s1, x.f_partner) && !(await shown(s2, x.f_partner)), 'Partner per entry');
        // matches exactly (Pair Event only): shown for exactly that box, hidden once another is ticked too
        assert(await shown(s1, x.f_pair_only), 'Pair-only note hidden for exactly Pair Event');
        await q(s1, x.f_events).locator('input[value="Solo Event"]').check();
        assert(!(await shown(s1, x.f_pair_only)) && await shown(s1, x.f_partner), 'Pair-only note shown for Pair + Solo');
        await q(s1, x.f_events).locator('input[value="Solo Event"]').uncheck();
        await q(main, x.f_bus).locator('input[value="Yes, by bus"]').check();
        assert(await shown(s1, x.f_seat) && await shown(s2, x.f_seat), 'seat does not follow the team section');
        await q(main, x.f_bus).locator('input[value="No bus"]').check();
        assert(!(await shown(s1, x.f_seat)), 'seat stays for No bus');
        await q(s1, x.f_student).locator('input').fill('Ann');
        await q(s1, x.f_partner).locator('input').fill('Ben');
        await q(s2, x.f_student).locator('input').fill('Cid');

        // Hidden required questions (Bus company, Cid's Partner) do not block Submit
        if (process.env.CAPTCHA_PLUGIN) await p.fill('#regformsCaptchaContainer input', 'pass');
        await p.locator('#submitBtn').click();
        await confirmDialog(p);
        const uuid = await waitForSummary(p);
        assert(uuid, 'not submitted');
        assert(errs.length === 0, 'JS errors: ' + errs.join('; '));

        // Closed: the student's page is read-only and still shows/hides from the stored answers
        const studs = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--uuids', x.slug, String(x.student)]).toString());
        setStatus(x.slug, 'closed');
        try {
            for (const [u, partnerShown] of [[studs[0], true], [studs[1], false]]) {
                await p.goto(`${SITE}/registration/${x.slug}?edit_form=${u}`);
                const m = p.locator('#primaryQuestions');
                await m.waitFor();
                assert(await shown(m, x.f_partner) === partnerShown, `closed page: Partner shown=${!partnerShown}`);
                assert(!(await shown(m, x.f_seat)), 'closed page: seat shown for a No bus team');
            }
        } finally {
            setStatus(x.slug, 'open');
        }
        await p.close();
    });

    await test('show rules (#6) on a schedule question: hidden, its pick stops blocking the other events and returns when shown again', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--solver-rules-fixture']).toString());
        const p = await ctx.newPage();
        const errs = [];
        collectErrors(p, errs);
        await p.goto(`${SITE}/registration/${x.slug}?linked_to=${x.team}&form=${x.sched}`);
        const q = (id) => p.locator(`.question[data-field-id="${id}"]`);
        const slot = (id, time) => q(id).locator('.schedule-container .dp-evt-slot', { hasText: time });
        await slot(x.f_oral, '9:00').waitFor({ timeout: 15000 });
        assert(await q(x.f_rocks).evaluate((e) => e.hasAttribute('data-rule-hidden')), 'Rocks shown before an answer');
        const blocked = async () => (await slot(x.f_oral, '9:00').getAttribute('class')).includes('cross_blocked');

        await q(x.f_bring).locator('input[value="Yes"]').check();
        await slot(x.f_rocks, '9:00').waitFor({ state: 'visible', timeout: 5000 });
        await slot(x.f_rocks, '9:00').click();
        assert(await q(x.f_rocks).locator('.schedule-value').inputValue() === '09:00:selected', 'Rocks pick not taken');
        assert(await blocked(), 'Oral 9:00 not blocked by the Rocks pick');

        await q(x.f_bring).locator('input[value="No"]').check();
        assert(!(await blocked()), 'a hidden Rocks pick still blocks Oral 9:00');
        await slot(x.f_oral, '9:00').click();
        assert(await q(x.f_oral).locator('.schedule-value').inputValue() === '09:00:selected', 'Oral 9:00 not selectable once Rocks is hidden');

        await slot(x.f_oral, '9:20').click();
        await q(x.f_bring).locator('input[value="Yes"]').check();
        assert(await q(x.f_rocks).locator('.schedule-value').inputValue() === '09:00:selected', 'Rocks pick lost while hidden');
        assert(await blocked(), 'Rocks shown again: Oral 9:00 not blocked');
        assert(errs.length === 0, 'JS errors: ' + errs.join('; '));
        await p.close();
    });

    await test('show rules (#6) nested on the page: hiding a question hides the ones that depend on it, though its answer still says show', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--rules-fixture', 'chain']).toString());
        const p = await ctx.newPage();
        const errs = [];
        collectErrors(p, errs);
        await p.goto(`${SITE}/registration/${x.slug}`);
        const main = p.locator('#primaryQuestions');
        const q = (scope, id) => scope.locator(`.question[data-field-id="${id}"]`);
        const shown = async (scope, id) => !(await q(scope, id).evaluate((e) => e.hasAttribute('data-rule-hidden')));
        await p.locator(`#addSubFormBtn_${x.student}`).click();
        const s1 = p.locator('.sub-form-entry').nth(0);
        // 1 (team: by bus) shows 2 (Seat side), 2 (Window) shows 3 (Window note)
        await q(main, x.f_bus).locator('input[value="Yes, by bus"]').check();
        await q(s1, x.f_side).locator('input[value="Window"]').check();
        assert(await shown(s1, x.f_side) && await shown(s1, x.f_window), 'chain not shown');
        await q(s1, x.f_window).locator('input').fill('cold');
        // 1 changes: 2 hidden, and 3 hidden too though "Window" is still ticked in 2
        await q(main, x.f_bus).locator('input[value="No bus"]').check();
        assert(!(await shown(s1, x.f_side)), 'Seat side shown for No bus');
        assert(await q(s1, x.f_side).locator('input[value="Window"]').isChecked(), 'fixture: Window no longer ticked in the background');
        assert(!(await shown(s1, x.f_window)), 'Window note shown below a hidden Seat side');
        // back: both return with what was entered
        await q(main, x.f_bus).locator('input[value="Yes, by bus"]').check();
        assert(await shown(s1, x.f_side) && await shown(s1, x.f_window), 'chain not shown again');
        assert(await q(s1, x.f_window).locator('input').inputValue() === 'cold', 'typed answer lost');
        assert(errs.length === 0, 'JS errors: ' + errs.join('; '));
        await p.close();
    });

    await test('show rules (N26) on a later question: the page decides a question after the later one it depends on, and hiding that one hides it too', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--rules-fixture', 'later-page']).toString());
        const p = await ctx.newPage();
        const errs = [];
        collectErrors(p, errs);
        await p.goto(`${SITE}/registration/${x.slug}`);
        const main = p.locator('#primaryQuestions');
        const q = (id) => main.locator(`.question[data-field-id="${id}"]`);
        const shown = async (id) => !(await q(id).evaluate((e) => e.hasAttribute('data-rule-hidden')));
        const ids = await main.locator('.question[data-field-id]').evaluateAll((qs) => qs.map((e) => parseInt(e.dataset.fieldId, 10)));
        assert(ids.indexOf(x.f_driver) < ids.indexOf(x.f_shuttle), 'fixture: Driver is not before Shuttle? on the page');
        assert(!(await shown(x.f_shuttle)) && !(await shown(x.f_driver)), 'shown before any answer');
        // Bus: Shuttle? shown; Shuttle? Yes: Driver (above it) shown
        await q(x.f_bus).locator('input[value="Yes, by bus"]').check();
        assert(await shown(x.f_shuttle) && !(await shown(x.f_driver)), 'Bus: Shuttle? not shown, or Driver shown before Shuttle? is answered');
        await q(x.f_shuttle).locator('input[value="Yes"]').check();
        assert(await shown(x.f_driver), 'Driver not shown for Shuttle? Yes');
        await q(x.f_driver).locator('input').fill('Zed');
        // No bus: Shuttle? hidden, and Driver with it though Shuttle? still says Yes. One change event = one pass over
        // the rules (check() also fires input, and a second pass would hide Driver even in form order)
        await q(x.f_bus).locator('input[value="No bus"]').evaluate((e) => { e.checked = true; e.dispatchEvent(new Event('change', { bubbles: true })); });
        assert(!(await shown(x.f_shuttle)), 'Shuttle? shown for No bus');
        assert(await q(x.f_shuttle).locator('input[value="Yes"]').isChecked(), 'fixture: Yes no longer ticked in the background');
        assert(!(await shown(x.f_driver)), 'Driver shown below a hidden Shuttle?');
        // Back: both return with what was entered
        await q(x.f_bus).locator('input[value="Yes, by bus"]').check();
        assert(await shown(x.f_shuttle) && await shown(x.f_driver), 'not shown again');
        assert(await q(x.f_driver).locator('input').inputValue() === 'Zed', 'typed answer lost');
        assert(errs.length === 0, 'JS errors: ' + errs.join('; '));
        await p.close();
    });

    await test('admin: P10 descriptions only where families see them - the tournament and every form have Notes, a sub-form no Description; a new form swaps both with its type (no audience chips)', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--block-clash-fixture', 'n41'));
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const shown = (sel) => admin.locator(sel).isVisible();
        try {
            await admin.goto(`${A}&task=tournament.edit&id=${x.t}`);
            assert(await admin.locator('#jform_description').count() === 0 && await shown('#jform_notes'), 'tournament notes');
            // The question editor: no chip; the Help Text's help says where it shows
            await admin.goto(`${A}&task=formfield.edit&id=${x.f_number}&form_definition_id=${x.team}`);
            assert(await admin.locator('#adminForm .rf-audience').count() === 0 && /Shown under the question on the form/.test(await admin.locator('#jform_help_text-desc, #jform_help_text + .form-text, .control-group:has(#jform_help_text) .form-text').first().innerText()), 'help text');
            await admin.goto(`${A}&task=formdefinition.edit&id=${x.team}`);
            assert(await shown('#jform_description') && await shown('#jform_notes') && await admin.locator('#adminForm .rf-audience').count() === 0, 'division');
            await admin.goto(`${A}&task=formdefinition.edit&id=${x.student}`);
            assert(!await shown('#jform_description') && await shown('#jform_notes'), 'sub-form');
            // A new form: the Description, Attached to, Max Entries, Team field and the type's help line follow the type
            await admin.goto(`${A}&task=formdefinition.add&tournament_id=${x.t}&parent_form_id=${x.team}&relationship_type=linked`);
            const help = () => admin.locator('#formTypeHelp span:not(.regforms-hidden)').innerText();
            assert(await shown('#jform_description') && /^Linked form:/.test(await help()), 'new linked');
            await admin.selectOption('#jform_relationship_type', 'sub_form');
            assert(!await shown('#jform_description') && await shown('#jform_max_instances') && /^Sub-form:/.test(await help()), 'swapped to sub-form');
            await admin.selectOption('#jform_relationship_type', 'division');
            assert(await shown('#jform_description') && !await shown('#jform_parent_form_id') && await shown('#jform_team_field_id') && /^Division:/.test(await help()), 'swapped to division');
            await admin.goto(`${A}&view=tournaments`);
        } finally {
            run('--block-clash-fixture', 'n41', 'delete');
        }
    });

    await test('summary page: Table / List (N30) shows sub-form entries either way, remembered in this browser; table by default', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--block-clash-fixture', 'n30'));
        const p = await ctx.newPage();
        const errs = [];
        collectErrors(p, errs);
        const shown = (sel) => p.locator(sel).first().isVisible();
        try {
            await p.goto(`${SITE}/registration/${x.slug}?edit=${x.stored_team}`);
            const sw = p.locator('.summary-view-switch');
            assert(await sw.isVisible() && await sw.getAttribute('aria-label') === 'Show entries as', 'no switch');
            assert(await shown('table.summary-view-table') && !(await shown('.summary-view-list')), 'default is not the table');
            assert(await sw.locator('[data-view="table"]').getAttribute('aria-pressed') === 'true', 'Table not pressed');

            await sw.locator('[data-view="list"]').click();
            assert(!(await shown('table.summary-view-table')) && await shown('.summary-view-list'), 'List did not switch');
            const entry = p.locator('.summary-entry').first();
            assert(await entry.locator('h3').innerText() === 'Stored Kid', 'entry heading: ' + await entry.locator('h3').innerText());
            const dl = (await entry.locator('dl').innerText()).replace(/\s+/g, ' ');
            assert(dl.includes('Student Name Stored Kid') && dl.includes('Events Birds | Rockets'), 'entry list: ' + dl);
            assert(await entry.locator('.btn-edit').count() === 1 && await entry.locator('.btn-delete').count() === 1, 'entry actions');
            assert(await sw.locator('[data-view="list"]').getAttribute('aria-pressed') === 'true', 'List not pressed');

            // Remembered: a reload opens as a list
            await p.reload();
            assert(await shown('.summary-view-list') && !(await shown('table.summary-view-table')), 'List not remembered');
            await p.locator('.summary-view-switch [data-view="table"]').click();
            assert(await shown('table.summary-view-table') && await p.evaluate(() => localStorage.getItem('regforms.summaryView')) === 'table', 'back to Table');
            assert(errs.length === 0, 'JS errors: ' + errs.join('; '));
        } finally {
            await p.evaluate(() => localStorage.removeItem('regforms.summaryView')).catch(() => {});
            run('--block-clash-fixture', 'n30', 'delete');
            await p.close();
        }
    });

    await test('block-event clashes (N8): the page checks exactly as the server does (shared cases)', async () => {
        const json = JSON.stringify;
        const cases = JSON.parse(require('fs').readFileSync(path.join(__dirname, '../Unit/block-clash-cases.json'), 'utf8'));
        await page.goto(`${SITE}/registration/it-open`);
        const got = await page.evaluate((c) => ({
            blocksFor: c.blocksFor.map((x) => RegForms.BlockClash.blocksFor(x.blockEvents, x.team)),
            find: c.find.map((x) => RegForms.BlockClash.find(x.blocks, x.events)),
            message: c.message.map((x) => RegForms.BlockClash.message(x.clashes, x.team)),
        }), cases);
        cases.blocksFor.forEach((c, i) => assert(json(got.blocksFor[i]) === json(c.blocks), `blocksFor "${c.name}": ${json(got.blocksFor[i])}`));
        cases.find.forEach((c, i) => assert(json(got.find[i]) === json(c.clashes), `find "${c.name}": ${json(got.find[i])}`));
        cases.message.forEach((c, i) => assert(got.message[i] === c.message, `message ${i}: ${got.message[i]}`));
    });

    await test('block-event clashes (N8) on the page: ticking two overlapping events for the typed team refuses Submit with the message; fixing it clears it', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--block-clash-fixture', 'browser'));
        const p = await ctx.newPage();
        const errs = [];
        collectErrors(p, errs);
        const msg = '“Rockets” (Sat 9:00 AM) and “Birds” (Sat 9:15 AM) overlap for team 4701, so a student cannot take both. Contact your tournament director to discuss your options.';
        try {
            await p.goto(`${SITE}/registration/${x.slug}`);
            await p.fill('#primary-q0', '4701');
            await p.click('#addSubFormBtn_' + x.student);
            const kid = p.locator(`#sf${x.student}_1`);
            await p.fill(`#sf${x.student}_1-q0`, 'Kid');
            const events = kid.locator(`.question[data-field-id="${x.f_events}"]`);
            const error = () => events.locator('.questionError').innerText();
            await events.locator('input[value="Rockets"]').check();
            await events.locator('input[value="Birds"]').check();
            assert(await events.evaluate((q) => q.classList.contains('invalid')) && await error() === msg, 'no clash message: ' + await error());
            // Submit is refused on the page: no confirmation dialog
            if (process.env.CAPTCHA_PLUGIN) await p.fill('#regformsCaptchaContainer input', 'pass');
            await p.click('#submitBtn');
            await p.waitForTimeout(800);
            assert(await p.locator('dialog[open]').count() === 0, 'Submit went on with a clash');
            // Another team number (no Birds slot): cleared
            await p.fill('#primary-q0', '4702');
            assert(!(await events.evaluate((q) => q.classList.contains('invalid'))), 'clash kept for team 4702');
            await p.fill('#primary-q0', '4701');
            assert(await error() === msg, 'clash not back for team 4701');
            // Untick Birds: cleared, and the entry submits
            await events.locator('input[value="Birds"]').uncheck();
            assert(!(await events.evaluate((q) => q.classList.contains('invalid'))), 'clash kept after unticking Birds');
            await p.click('#submitBtn');
            await confirmDialog(p);
            await waitForSummary(p);

            // A student's own page (team stored above, "your team"): a stored clash is left alone until its events change
            await p.goto(`${SITE}/registration/${x.slug}?edit_form=${x.stored_kid}`);
            const own = p.locator(`#primaryQuestions .question[data-field-id="${x.f_events}"]`);
            await own.waitFor();
            assert(!(await own.evaluate((q) => q.classList.contains('invalid'))), 'unchanged stored clash flagged');
            await own.locator('input[value="Fish"]').check();
            assert(await own.locator('.questionError').innerText() === '“Rockets” (Sat 9:00 AM) and “Birds” (Sat 9:15 AM) overlap for your team, so a student cannot take both. '
                + '“Birds” (Sat 9:15 AM) and “Fish” (Sat 9:30 AM) overlap for your team, so a student cannot take both. Contact your tournament director to discuss your options.',
                'changed clash on the student page: ' + await own.locator('.questionError').innerText());
            await own.locator('input[value="Fish"]').uncheck();
            assert(!(await own.evaluate((q) => q.classList.contains('invalid'))), 'back to the stored answer: still flagged');
            await p.fill('#primary-q0', 'Stored Kid renamed');
            await p.click('#submitBtn');
            await confirmDialog(p);
            await p.waitForURL(/edit=/, { timeout: 15000 });
            assert(errs.length === 0, 'JS errors: ' + errs.join('; '));
        } finally {
            run('--block-clash-fixture', 'browser', 'delete');
            await p.close();
        }
    });

    await test('show rules (#6): the page evaluates rules exactly as the server does (shared cases)', async () => {
        const json = JSON.stringify;
        const cases = JSON.parse(require('fs').readFileSync(path.join(__dirname, '../Unit/show-rule-cases.json'), 'utf8'));
        await page.goto(`${SITE}/registration/it-open`);
        const got = await page.evaluate((c) => ({
            rule: c.rule.map((x) => RegForms.ShowRules.rule(x.config)),
            matches: c.matches.map((x) => RegForms.ShowRules.matches(x.rule, x.answer)),
            visibility: c.visibility.map((x) => RegForms.ShowRules.visibility(x.fields, x.answers)),
        }), cases);
        cases.rule.forEach((c, i) => assert(json(got.rule[i]) === json(c.rule), `rule "${c.name}": ${json(got.rule[i])}`));
        cases.matches.forEach((c, i) => assert(got.matches[i] === c.shown, `matches ${json(c)}`));
        cases.visibility.forEach((c, i) => assert(json(got.visibility[i]) === json(c.shown), `visibility "${c.name}": ${json(got.visibility[i])}`));
    });

    await test('admin: show rules (#6) - the field editor picks the question, condition and choice; a rule whose choice is gone is flagged and blocks Save', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--rules-fixture', 'editor']).toString());
        const stored = () => JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--field-config', String(x.f_photo_name)]).toString());
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formfield.edit&id=${x.f_photo_name}&form_definition_id=${x.perm}`);
        assert(await admin.inputValue('#showRuleSource') === String(x.f_photo), 'stored question not selected');
        const groups = await admin.locator('#showRuleSource optgroup').evaluateAll((gs) => gs.map((g) => g.label));
        assert(JSON.stringify(groups) === JSON.stringify(['Rules Permission', 'Rules Student', 'Rules Team']), 'groups: ' + groups.join(' | '));
        // Switch to the team's bus question: the conditions and choices follow
        await admin.selectOption('#showRuleSource', String(x.f_bus));
        const ops = await admin.locator('#showRuleOp option').allInnerTexts();
        assert(JSON.stringify(ops) === JSON.stringify(['is', 'is not']), 'conditions: ' + ops.join(' | '));
        await admin.selectOption('#showRuleOp', 'is_not');
        await admin.selectOption('#showRuleValue', 'No bus');
        await toolbar('formfield.apply');
        const rule = stored().showWhen;
        assert(rule && rule.fieldId === x.f_bus && rule.op === 'is_not' && rule.value === 'No bus', 'saved rule: ' + JSON.stringify(rule));

        // Checkboxes: "matches exactly" takes several choices (a multi-select); back to "includes" keeps one
        await admin.selectOption('#showRuleSource', String(x.f_events));
        const cops = await admin.locator('#showRuleOp option').allInnerTexts();
        assert(JSON.stringify(cops) === JSON.stringify(['includes', 'does not include', 'matches exactly', 'does not match exactly']), 'checkbox conditions: ' + cops.join(' | '));
        await admin.selectOption('#showRuleOp', 'matches');
        assert(await admin.locator('#showRuleValue').evaluate((s) => s.multiple), 'Choice not a multi-select for matches exactly');
        assert(await admin.locator('#showRuleValueHint').isVisible(), 'no "choose several" hint');
        await admin.selectOption('#showRuleValue', ['Pair Event', 'Solo Event']);
        await toolbar('formfield.apply');
        const set = stored().showWhen;
        assert(set && set.op === 'matches' && JSON.stringify(set.value) === JSON.stringify(['Pair Event', 'Solo Event']), 'saved set rule: ' + JSON.stringify(set));
        assert(await admin.locator('#showRuleValue').evaluate((s) => s.multiple && s.selectedOptions.length === 2), 'set rule not shown back');
        await admin.selectOption('#showRuleOp', 'includes');
        assert(await admin.locator('#showRuleValue').evaluate((s) => !s.multiple && s.value === 'Pair Event'), 'one choice not kept when switching to includes');
        await admin.selectOption('#showRuleOp', 'is_not').catch(() => {});
        await admin.selectOption('#showRuleSource', String(x.f_bus));
        await admin.selectOption('#showRuleOp', 'is_not');
        await admin.selectOption('#showRuleValue', 'No bus');
        await toolbar('formfield.apply');

        // A stored choice that is gone: flagged, Save blocked with the reason
        execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--field-config', String(x.f_photo_name),
            JSON.stringify({ showWhen: { fieldId: x.f_bus, op: 'is', value: 'Gone choice' } })]);
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=formfield&layout=edit&id=${x.f_photo_name}&form_definition_id=${x.perm}`);
        assert(await admin.locator('#showRuleValue + .rf-rule-missing, .rf-event-select .rf-rule-missing').count() === 1, 'no "Not a choice" chip');
        await admin.fill('#jform_help_text', 'changed');
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        await admin.evaluate(() => { Joomla.submitbutton('formfield.apply'); });
        await admin.waitForTimeout(500);
        const alerts = await admin.evaluate(() => window.__rfMessages);
        assert(alerts.some((a) => a.includes('“Gone choice” is not a choice of that question')), 'Save not blocked: ' + JSON.stringify(alerts));
        await toolbar('formfield.cancel');
        // Choosing "Always shown" removes the rule
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formfield.edit&id=${x.f_photo_name}&form_definition_id=${x.perm}`);
        await admin.selectOption('#showRuleSource', '');
        await toolbar('formfield.apply');
        assert(!('showWhen' in stored()), 'rule not removed: ' + JSON.stringify(stored()));
        await toolbar('formfield.cancel');
    });

    await test('admin: Fill from (#79) - the picker offers the earlier forms\' questions of the same type; a change saves; one that is not available is flagged and blocks Save; a choice question warns about missing choices', async () => {
        const run = (args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run(['--fill-fixture', 'editor']));
        const fill = (id) => JSON.parse(run(['--field-config', String(id)])).fillFrom;
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        await admin.goto(`${A}&task=formfield.edit&id=${x.p_student}&form_definition_id=${x.perm}`);
        assert(await admin.inputValue('#fillFromSource') === String(x.f_student), 'stored question not selected');
        const groups = await admin.locator('#fillFromSource optgroup').evaluateAll((gs) => gs.map((g) => g.label));
        assert(JSON.stringify(groups) === JSON.stringify(['Rules Student', 'Rules Team']), 'groups: ' + groups.join(' | '));
        assert(await admin.locator(`#fillFromSource option[value="${x.f_name}"]`).innerText() === 'Team Name (team-name)', 'option text');
        assert(await admin.locator(`#fillFromSource option[value="${x.f_bus}"]`).count() === 0, 'a question of another type offered');
        assert(await admin.inputValue('#fillFromMode') === 'start', 'mode');
        await admin.selectOption('#fillFromSource', String(x.f_name));
        await toolbar('formfield.apply');
        assert(JSON.stringify(fill(x.p_student)) === JSON.stringify({ fieldId: x.f_name, mode: 'start' }), 'saved: ' + JSON.stringify(fill(x.p_student)));

        // Another type: the questions follow it; the stored Text question is flagged and blocks Save until "No Fill from"
        await admin.selectOption('#jform_field_type', 'CHECKBOX');
        assert(await admin.locator(`#fillFromSource option[value="${x.f_events}"]`).count() === 1 && await admin.locator(`#fillFromSource option[value="${x.f_student}"]`).count() === 0, 'questions do not follow the type');
        assert(await admin.locator('#fillFromSection .rf-rule-missing').innerText() === 'Not available', 'no "Not available" chip');
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        await admin.evaluate(() => { Joomla.submitbutton('formfield.apply'); });
        await admin.waitForTimeout(500);
        const alerts = await admin.evaluate(() => window.__rfMessages);
        assert(alerts.some((a) => a.includes('Prefill: that question is not available')), 'Save not blocked: ' + JSON.stringify(alerts));
        await toolbar('formfield.cancel');
        await admin.goto(`${A}&task=formfield.edit&id=${x.p_student}&form_definition_id=${x.perm}`);
        await admin.selectOption('#fillFromSource', '');
        await toolbar('formfield.apply');
        assert(fill(x.p_student) === undefined, 'Fill from not removed: ' + JSON.stringify(fill(x.p_student)));
        await toolbar('formfield.cancel');

        // A checkbox question with fewer choices than its source: the editor says which answers are not filled in
        await admin.goto(`${A}&task=formfield.edit&id=${x.p_events}&form_definition_id=${x.perm}`);
        const hint = await admin.locator('#fillFromHint').innerText();
        assert(await admin.locator('#fillFromHint').isVisible() && hint.includes('"Solo Event"'), 'choice hint: ' + hint);
        await toolbar('formfield.cancel');
    });

    await test('Display only and Write back (#78, #80): the family\'s page shows the earlier answers; a changed Write back answer reaches the team and student entries; Display only answers are not sent', async () => {
        const run = (args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run(['--one-copy-fixture', 'page']));
        const p = await browser.newPage();
        const errs = [];
        collectErrors(p, errs);
        const q = (id) => p.locator(`.question[data-field-id="${id}"]`);
        await p.goto(`${SITE}/registration/${x.slug}?linked_to=${x.student}&form=${x.perm}`);
        await p.waitForSelector('#regForm');
        assert(await q(x.d_team).locator('.displayAnswer').innerText() === 'Team B', 'Display only answer');
        assert(await q(x.d_team).locator('input, textarea, select').count() === 0, 'Display only has a control');
        assert(await q(x.w_student).locator('input').inputValue() === 'Ann', 'Write back answer');
        assert(await q(x.w_bus).locator('input[value="Yes, by bus"]').isChecked(), 'Write back choice');
        await q(x.f_photo).locator('input[value="No photos"]').check();
        await q(x.f_bus_ok).locator('input').fill('signed');
        await q(x.w_student).locator('input').fill('Annabel');
        await q(x.w_bus).locator('input[value="No bus"]').check();
        await p.click('#submitBtn');
        await confirmDialog(p);
        await waitForSummary(p);
        const student = JSON.parse(run(['--answers', x.student]));
        const team = JSON.parse(run(['--answers', x.root]));
        assert(student[x.f_student] === 'Annabel', 'student name not written back: ' + JSON.stringify(student));
        assert(team[x.f_bus] === 'No bus' && !(x.f_company in team), 'bus not written back (or company kept): ' + JSON.stringify(team));
        const text = await p.locator('dl.summary-fields').innerText();
        assert(text.includes('Annabel') && text.includes('Team B'), 'summary: ' + text);
        assert(errs.length === 0, 'JS errors: ' + errs.join('; '));
        await p.close();
    });

    await test('admin: Fill from modes (#80) - Display only turns off Required; a Write back to an address that receives emails shows the warning, in the field editor and the email template editor', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--one-copy-fixture', 'editor']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        await admin.goto(`${A}&task=formfield.edit&id=${x.w_coach}&form_definition_id=${x.perm}`);
        const modes = await admin.locator('#fillFromMode option').allInnerTexts();
        assert(JSON.stringify(modes) === JSON.stringify(['Starting value', 'Display only', 'Write back']), 'modes: ' + modes.join(' | '));
        assert(await admin.inputValue('#fillFromMode') === 'writeback', 'stored mode');
        const warning = admin.locator('#fillFromWarning');
        assert(await warning.isVisible() && (await warning.innerText()).includes('they could redirect those emails'), 'no Write back warning');
        await admin.selectOption('#fillFromMode', 'display');
        assert(!(await warning.isVisible()), 'warning shown for Display only');
        assert(await admin.locator('input[name="jform[required]"]').first().isDisabled() && await admin.locator('#fillFromRequiredNote').isVisible(), 'Required not turned off');
        await admin.selectOption('#fillFromMode', 'start');
        assert(!(await admin.locator('input[name="jform[required]"]').first().isDisabled()), 'Required stays off');
        await toolbar('formfield.cancel');
        await admin.goto(`${A}&task=emailtemplate.edit&id=${x.tpl_team}&form_definition_id=${x.team}`);
        const rw = admin.locator('.recipient-writeback:visible');
        assert(await rw.count() === 1 && (await rw.innerText()).includes('“Coach email (check)” writes back to it'), 'no recipient warning');
        await toolbar('emailtemplate.cancel');
    });

    await test('admin: the editor parses team lists exactly as the server does (shared cases)', async () => {
        const json = JSON.stringify;
        const cases = JSON.parse(require('fs').readFileSync(path.join(__dirname, '../Unit/team-list-cases.json'), 'utf8'));
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formdefinition.edit&id=${f.sched}`);
        const got = await admin.evaluate((c) => ({
            parse: c.parse.map((x) => RegForms.TeamList.parse(x.in)),
            key: c.key.map(([k]) => RegForms.TeamList.key(k)),
        }), cases);
        cases.parse.forEach((c, i) => {
            const teams = typeof c.teams === 'string' ? got.parse[i].teams.length === parseInt(c.teams, 10) : json(got.parse[i].teams) === json(c.teams);
            assert(teams && json(got.parse[i].errors) === json(c.errors), `"${c.in}": ${json(got.parse[i])}`);
        });
        cases.key.forEach(([k, want], i) => assert(got.key[i] === want, `key("${k}") = ${got.key[i]}`));
        await toolbar('formdefinition.cancel');
    });

    await test('admin: block-event team lists show registered counts; a duplicate or bad range blocks Save', async () => {
        const json = JSON.stringify;
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--team-fixture', 'browser']).toString());
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formdefinition.edit&id=${x.sched}`);
        await admin.locator('details#scheduleConfigDetails summary').click();
        const cards = admin.locator('.block-event-entry');
        const chips = (card) => cards.nth(card).locator('.timeslot-row').evaluateAll((rows) => rows.map((r) => {
            const c = r.querySelector('.ts-teams-chip');
            return c ? c.className.replace('badge rf-chip ts-teams-chip ', '') + ': ' + c.textContent : '';
        }));
        const summary = (card) => cards.nth(card).locator('.be-team-summary').innerText();
        await admin.waitForFunction(() => /registered for/.test(document.querySelector('.be-team-summary').textContent), null, { timeout: 10000 });
        // WA: 9:00 "100-105, 12-B" (101 and 12-B registered), 10:00 "106" (registered for Rocks only); 63 registered but unlisted
        assert(json(await chips(0)) === json(['rf-tag: 2 of 7 registered', 'rf-tag: 0 of 1 registered']), 'WA chips: ' + json(await chips(0)));
        assert(await summary(0) === '2 of 8 listed teams have a student registered for Written Advocacy. Registered but in no timeslot: 63.', 'WA summary: ' + await summary(0));
        const title = await cards.nth(0).locator('.ts-teams-chip').first().getAttribute('title');
        assert(/Not registered: 100, 102, 103, 104, 105\./.test(title), 'hover list: ' + title);
        assert(json(await chips(1)) === json(['rf-tag: 0 of 3 registered']), 'Rocks chips (001-003,): ' + json(await chips(1)));

        // Typing updates the counts; a team in two slots marks both rows and blocks Save with the server's wording
        const teams = (card, row) => cards.nth(card).locator('.timeslot-row').nth(row).locator('.ts-teams');
        await teams(0, 1).fill('104, 63');
        await admin.waitForFunction(() => document.querySelectorAll('.ts-teams-chip.rf-error').length === 2, null, { timeout: 5000 });
        assert(await teams(0, 0).evaluate((el) => el.classList.contains('is-invalid')), 'first row not marked');
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        const url = admin.url();
        await admin.evaluate(() => { Joomla.submitbutton('formdefinition.apply'); });
        let alerts = await admin.evaluate(() => window.__rfMessages);
        assert(alerts.length === 1 && alerts[0].includes('Team 104 is in Written Advocacy at 9:00 and 10:00.') && admin.url() === url, 'duplicate: ' + json(alerts));
        // A range that runs backwards, too
        await teams(0, 1).fill('63');
        await teams(1, 0).fill('3-1');
        await admin.evaluate(() => { window.__rfMessages.length = 0; Joomla.submitbutton('formdefinition.apply'); });
        alerts = await admin.evaluate(() => window.__rfMessages);
        assert(alerts.length === 1 && alerts[0].includes('Rocks at 11:00: “3-1” is a range that runs backwards; write it as 1-3.'), 'reversed: ' + json(alerts));
        // Fixed: saves, the range is stored as typed, and 63 now counts in its slot
        await teams(1, 0).fill('1-3');
        await Promise.all([admin.waitForNavigation(), admin.evaluate(() => { Joomla.submitbutton('formdefinition.apply'); })]);
        await admin.locator('joomla-alert[type="success"], .alert-success').first().waitFor({ timeout: 10000 });
        await admin.locator('details#scheduleConfigDetails summary').click();
        assert(await teams(1, 0).inputValue() === '1-3' && await teams(0, 1).inputValue() === '63', 'not stored as typed');
        await admin.waitForFunction(() => /registered for/.test(document.querySelector('.be-team-summary').textContent), null, { timeout: 10000 });
        assert(await summary(0) === '3 of 8 listed teams have a student registered for Written Advocacy.', 'after save: ' + await summary(0));

        // Without the Student Events Field there are no counts, and the summary says why
        await admin.locator('#schedRefStudentEvents').selectOption('0');
        await admin.waitForFunction(() => /not shown/.test(document.querySelector('.be-team-summary').textContent), null, { timeout: 10000 });
        assert(/Set the Student Events Field/.test(await summary(0)) && json(await chips(0)) === json(['rf-tag: 7 teams', 'rf-tag: 1 team']), 'no ref: ' + await summary(0) + ' ' + json(await chips(0)));
        await toolbar('formdefinition.cancel');
    });

    await test('self-schedule blocked slots (N45) say what they clash with: in the tooltip, and in a line under the widget when tapped; the tap picks nothing', async () => {
        const json = JSON.stringify;
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--conflict-fixture', 'n45'));
        const p = await ctx.newPage();
        const errs = [];
        collectErrors(p, errs);
        const slot = (field, time) => p.locator(`.schedule-question[data-field-id="${field}"] .dp-evt-slot`, { hasText: time });
        const value = (field) => p.inputValue(`.schedule-question[data-field-id="${field}"] .schedule-value`);
        const note = (field) => p.locator(`.schedule-question[data-field-id="${field}"] .schedule-blocked-note`);
        try {
            await p.goto(`${SITE}/registration/${x.slug}?linked_to=${x.team_uuid}&form=${x.sched}`);
            await slot(x.f_oral, '9:00 AM').waitFor({ timeout: 15000 });
            // A block event: Ann's Written Advocacy at 9:00 blocks Oral Argument 9:00
            assert(await slot(x.f_oral, '9:00 AM').getAttribute('title') === 'Not available: the block event Written Advocacy (WA) at 9:00 AM (Ann)',
                'block tooltip: ' + json(await slot(x.f_oral, '9:00 AM').getAttribute('title')));
            assert(!(await note(x.f_oral).isVisible()), 'note shown before a tap');
            await slot(x.f_oral, '9:00 AM').click();
            assert(await note(x.f_oral).innerText() === '9:00 AM is not available: it overlaps the block event Written Advocacy (WA) at 9:00 AM for Ann.',
                'block note: ' + json(await note(x.f_oral).innerText()));
            assert(await value(x.f_oral) === '', 'a blocked slot was picked');
            // Another question's pick: Ben's Mock Trial at 9:30 blocks Oral Argument 9:30
            await slot(x.f_mock, '9:30 AM').click();
            assert(/dp-evt-slot--cross_blocked/.test(await slot(x.f_oral, '9:30 AM').getAttribute('class')), 'Oral 9:30 not blocked by the Mock Trial pick');
            assert(await slot(x.f_oral, '9:30 AM').getAttribute('title') === 'Not available: “Mock Trial” at 9:30 AM (Ben)',
                'cross tooltip: ' + json(await slot(x.f_oral, '9:30 AM').getAttribute('title')));
            await slot(x.f_oral, '9:30 AM').click();
            assert(await note(x.f_oral).innerText() === '9:30 AM is not available: it overlaps “Mock Trial” at 9:30 AM for Ben.',
                'cross note: ' + json(await note(x.f_oral).innerText()));
            assert(await value(x.f_oral) === '', 'a cross-blocked slot was picked');
            // A free slot: picked, and the note goes away
            await slot(x.f_oral, '10:00 AM').click();
            assert(await value(x.f_oral) === 'Mon 10:00:selected' && !(await note(x.f_oral).isVisible()), 'free slot not picked or the note stayed');
            // The Mock Trial pick undone: Oral 9:30 free again, with its plain tooltip
            await slot(x.f_mock, '9:30 AM').click();
            assert(!/cross_blocked/.test(await slot(x.f_oral, '9:30 AM').getAttribute('class')) && !/Not available/.test(await slot(x.f_oral, '9:30 AM').getAttribute('title') || ''),
                'Oral 9:30 still blocked after the Mock Trial pick was undone');
            assert(errs.length === 0, 'JS errors: ' + errs.join('; '));
        } finally {
            run('--conflict-fixture', 'n45', 'delete');
            await p.close();
        }
    });

    await test('self-schedule conflicts (U10): refused where the question does not allow them; allowed ones are amber, clickable, noted, listed on submit ("Go back" keeps the page) and saved with "Submit anyway"', async () => {
        const json = JSON.stringify;
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--conflict-fixture', 'browser'));
        const url = `${SITE}/registration/${x.slug}?linked_to=${x.team_uuid}&form=${x.sched}`;
        const slot = (field, time) => page.locator(`.schedule-question[data-field-id="${field}"] .dp-evt-slot`, { hasText: time });
        const value = (field) => page.inputValue(`.schedule-question[data-field-id="${field}"] .schedule-value`);
        try {
            // Not allowed: Ann's block event greys out Oral Argument at 9:00, and a click does nothing
            await page.goto(url);
            await slot(x.f_oral, '9:00 AM').waitFor({ timeout: 15000 });
            assert(/dp-evt-slot--conflicted/.test(await slot(x.f_oral, '9:00 AM').getAttribute('class')), 'not conflicted: ' + await slot(x.f_oral, '9:00 AM').getAttribute('class'));
            await slot(x.f_oral, '9:00 AM').click();
            assert(await value(x.f_oral) === '', 'a conflicted slot was picked');

            // Allowed: amber and clickable, with a note per conflict; Mock Trial at 9:00 conflicts for Ben (allowed: Oral allows it)
            const config = JSON.parse(run('--field-config', String(x.f_oral)));
            run('--field-config', String(x.f_oral), json({ ...config, allowConflicts: true }));
            await page.goto(url);
            await slot(x.f_oral, '9:00 AM').waitFor({ timeout: 15000 });
            const cls = await slot(x.f_oral, '9:00 AM').getAttribute('class');
            assert(/dp-evt-slot--conflict_allowed/.test(cls) && /Conflict — allowed: the block event Written Advocacy \(WA\) at 9:00 AM \(Ann\)/.test(await slot(x.f_oral, '9:00 AM').getAttribute('title')),
                'allowed slot: ' + cls + ' ' + await slot(x.f_oral, '9:00 AM').getAttribute('title'));
            assert((await page.locator('.dp-schedule-legend').first().innerText()).includes('Conflict — allowed'), 'legend');
            await slot(x.f_oral, '9:00 AM').click();
            assert(await value(x.f_oral) === 'Mon 09:00:selected', 'allowed slot not picked: ' + await value(x.f_oral));
            assert(/dp-evt-slot--conflict_allowed/.test(await slot(x.f_mock, '9:00 AM').getAttribute('class')), 'Mock Trial 9:00 not an allowed conflict: ' + await slot(x.f_mock, '9:00 AM').getAttribute('class'));
            await slot(x.f_mock, '9:00 AM').click();
            const note = (field) => page.locator(`.schedule-question[data-field-id="${field}"] .schedule-conflict-note`).innerText();
            assert(await note(x.f_oral) === 'Selected time 9:00 AM overlaps the block event Written Advocacy (WA) at 9:00 AM for Ann. Allowed; you confirm it when you submit.\nSelected time 9:00 AM overlaps “Mock Trial” at 9:00 AM for Ben. Allowed; you confirm it when you submit.',
                'Oral note: ' + json(await note(x.f_oral)));
            assert(await note(x.f_mock) === 'Selected time 9:00 AM overlaps “Oral Argument” at 9:00 AM for Ben. Allowed; you confirm it when you submit.', 'Mock note: ' + json(await note(x.f_mock)));

            // Submit: the dialog lists them once each, in question order; Go back keeps the page
            await page.click('#submitBtn');
            const dialog = page.locator('dialog[open]');
            await dialog.waitFor({ timeout: 10000 });
            assert(await dialog.locator('h2').innerText() === 'Submit with schedule conflicts?', 'title: ' + await dialog.locator('h2').innerText());
            const items = await dialog.locator('ul.schedule-conflict-list li').allInnerTexts();
            assert(json(items) === json(['“Oral Argument” at 9:00 AM overlaps the block event Written Advocacy (WA) at 9:00 AM for Ann', '“Oral Argument” at 9:00 AM overlaps “Mock Trial” at 9:00 AM for Ben']), 'items: ' + json(items));
            await dialog.locator('button', { hasText: 'Go back' }).click();
            assert(!(await page.locator('dialog[open]').count()) && page.url() === url, 'Go back left the page');
            // Submit anyway: saved with both picks
            await page.click('#submitBtn');
            await confirmDialog(page, 'Submit anyway');
            const uuid = await waitForSummary(page);
            const stored = JSON.parse(run('--answers', uuid));
            assert(stored[x.f_oral] === 'Mon 09:00:selected' && stored[x.f_mock] === 'Mon 09:00:selected', 'stored: ' + json(stored));

            // Without conflicts the dialog is the usual one
            await page.goto(`${SITE}/registration/${x.slug}?edit=${uuid}`);
            await page.locator('a.btn-edit').first().click();
            await slot(x.f_oral, '9:30 AM').waitFor({ timeout: 15000 });
            await page.waitForFunction((id) => /:selected$/.test(document.querySelector(`.schedule-question[data-field-id="${id}"] .schedule-value`).value), x.f_oral, { timeout: 10000 });
            await slot(x.f_oral, '10:00 AM').click();
            await slot(x.f_mock, '9:30 AM').click();
            await page.click('#submitBtn');
            await page.locator('dialog[open]').waitFor({ timeout: 10000 });
            assert(await page.locator('dialog[open] h2').innerText() === 'Are you sure you want to submit?' && !(await page.locator('dialog[open] ul.schedule-conflict-list').count()), 'dialog without conflicts');
            await confirmDialog(page, 'Submit');
            await page.waitForURL((u) => u.searchParams.has('edit'), { timeout: 15000 });
            const after = JSON.parse(run('--answers', uuid));
            assert(after[x.f_oral] === 'Mon 10:00:selected' && after[x.f_mock] === 'Mon 09:30:selected', 'edit: ' + json(after));
        } finally {
            run('--conflict-fixture', 'browser', 'delete');
        }
    });

    await test('site: paired event - the note, a time that breaks the rule marked and picked with a warning, the dialog, Submit anyway; greyed out when coaches may not break it; the JS rule matches the server\'s cases', async () => {
        const json = JSON.stringify;
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--pair-fixture', 'browser'));
        const slot = (time) => page.locator(`.schedule-question[data-field-id="${x.f_bridge}"] .dp-evt-slot`, { hasText: time });
        const q = (sel) => page.locator(`.schedule-question[data-field-id="${x.f_bridge}"] ${sel}`);
        try {
            // Main team 3; its alternate (team 4) picked 10:20
            await page.goto(`${SITE}/registration/${x.slug}?linked_to=${x.uuid['3']}&form=${x.sched}`);
            await slot('11:40 AM').waitFor({ timeout: 15000 });

            // The JS twin of the rule on the server's case file
            const cases = JSON.parse(require('fs').readFileSync(path.join(__dirname, '../Unit/pair-rule-cases.json'), 'utf8'));
            const got = await page.evaluate((c) => ({
                scenarios: c.scenarios.map((x) => RegForms.PairRule.scenario(x.main[0], x.main[1], x.alt[0], x.alt[1], x.length)),
                allow: c.allow.map((x) => RegForms.PairRule.allow(x.stored)),
            }), cases);
            cases.scenarios.forEach((c, i) => assert(got.scenarios[i] === c.scenario, `${c.name}: ${got.scenarios[i]}`));
            cases.allow.forEach((c, i) => assert(json(got.allow[i]) === json(c.allow), `allow ${i}: ${json(got.allow[i])}`));

            assert(await q('.schedule-pair-note').innerText() === 'Paired event: team 4 picked 10:20 AM. Your time must overlap 10:20 AM by at least a quarter of the event; other times are marked; you can still pick one, but you must then move team 4.',
                'note: ' + json(await q('.schedule-pair-note').innerText()));
            for (const t of ['10:00 AM', '10:20 AM', '10:40 AM']) {
                assert(!/pair_break/.test(await slot(t).getAttribute('class')), t + ' marked: ' + await slot(t).getAttribute('class'));
            }
            assert(/dp-evt-slot--pair_break/.test(await slot('11:40 AM').getAttribute('class')) && await slot('11:40 AM').getAttribute('title') === 'Breaks the pair rule with team 4 (10:20 AM)',
                '11:40: ' + await slot('11:40 AM').getAttribute('class') + ' ' + await slot('11:40 AM').getAttribute('title'));
            const legend = await q('.dp-schedule-legend').innerText();
            assert(legend.includes('Breaks the pair rule') && !legend.includes('Not allowed (paired event)'), 'legend: ' + legend);
            assert(await q('.schedule-pair-break-note').isHidden(), 'break note before a pick');

            await slot('11:40 AM').click();
            assert(await page.inputValue(`.schedule-question[data-field-id="${x.f_bridge}"] .schedule-value`) === '11:40:selected', 'not picked');
            assert(await q('.schedule-pair-break-note').innerText() === 'This time breaks the pair rule with team 4 (10:20 AM). You must change team 4\'s time so both times follow the rule.',
                'break note: ' + json(await q('.schedule-pair-break-note').innerText()));

            await page.click('#submitBtn');
            const dialog = page.locator('dialog[open]');
            await dialog.waitFor({ timeout: 10000 });
            assert(await dialog.locator('h2').innerText() === 'Submit with a broken pair rule?', 'title: ' + await dialog.locator('h2').innerText());
            assert(json(await dialog.locator('ul.schedule-pair-break-list li').allInnerTexts()) === json(['“Bridge” at 11:40 AM breaks the pair rule with team 4 (10:20 AM)']), 'items');
            await confirmDialog(page, 'Submit anyway');
            const uuid = await waitForSummary(page);
            assert(JSON.parse(run('--answers', uuid))[x.f_bridge] === '11:40:selected', 'not stored');

            // The alternate's own page: the main team has picked 11:40 now (10:20 is "apart, alternate before": marked)
            await page.goto(`${SITE}/registration/${x.slug}?edit_form=${x.alt_entry}`);
            await slot('10:20 AM').waitFor({ timeout: 15000 });
            assert((await q('.schedule-pair-note').innerText()).startsWith('Paired event: team 3 picked 11:40 AM. Your time must overlap 11:40 AM'), 'alternate note');
            // 10:00 and 10:20 are apart and before it; the stored pick (10:20) shows as Selected, with the warning under the grid
            assert(/pair_break/.test(await slot('10:00 AM').getAttribute('class')) && !/pair_break/.test(await slot('11:40 AM').getAttribute('class')), 'alternate slots');
            assert(/--selected/.test(await slot('10:20 AM').getAttribute('class')), 'stored pick: ' + await slot('10:20 AM').getAttribute('class'));
            await page.waitForFunction((id) => !document.querySelector(`.schedule-question[data-field-id="${id}"] .schedule-pair-break-note`).hidden, x.f_bridge, { timeout: 10000 });
            assert((await q('.schedule-pair-break-note').innerText()).startsWith('This time breaks the pair rule with team 3 (11:40 AM).'), 'stored break note');
        } finally {
            run('--pair-fixture', 'browser', 'delete');
        }

        // Coaches may not break the rule: greyed out, a tap says why and picks nothing
        const y = JSON.parse(run('--pair-fixture', 'browser-nobreak', 'nobreak'));
        const slot2 = (time) => page.locator(`.schedule-question[data-field-id="${y.f_bridge}"] .dp-evt-slot`, { hasText: time });
        try {
            await page.goto(`${SITE}/registration/${y.slug}?linked_to=${y.uuid['3']}&form=${y.sched}`);
            await slot2('11:40 AM').waitFor({ timeout: 15000 });
            const q2 = (sel) => page.locator(`.schedule-question[data-field-id="${y.f_bridge}"] ${sel}`);
            assert((await q2('.schedule-pair-note').innerText()).endsWith('other times are greyed out. To move both teams: first move one to a time that still follows the rule with the other\'s, then move the other.'), 'note');
            assert(/dp-evt-slot--pair_blocked/.test(await slot2('11:40 AM').getAttribute('class')), 'not greyed out');
            await slot2('11:40 AM').click();
            assert(await page.inputValue(`.schedule-question[data-field-id="${y.f_bridge}"] .schedule-value`) === '', 'a greyed-out time was picked');
            assert(await q2('.schedule-blocked-note').innerText() === '11:40 AM is not allowed with team 4\'s 10:20 AM (paired event).', 'blocked note: ' + await q2('.schedule-blocked-note').innerText());
            // The alternate's page when the main team has not picked
            await page.goto(`${SITE}/registration/${y.slug}?edit_form=${y.alt_entry}`);
            await slot2('10:00 AM').waitFor({ timeout: 15000 });
            assert(await q2('.schedule-pair-note').innerText() === 'Paired event: your main team is team 3. Your time must overlap theirs by at least a quarter of the event. Whichever team picks first can pick any time.',
                'free note: ' + await q2('.schedule-pair-note').innerText());
        } finally {
            run('--pair-fixture', 'browser-nobreak', 'delete');
        }

        // Only "no overlap, alternate after main": the alternate's page with the main team at 10:00 - 10:40 and 11:40
        // are open, 10:00 and 10:20 (overlapping) greyed out
        const z = JSON.parse(run('--pair-fixture', 'browser-apart', 'apart'));
        const slot3 = (time) => page.locator(`.schedule-question[data-field-id="${z.f_bridge}"] .dp-evt-slot`, { hasText: time });
        try {
            await page.goto(`${SITE}/registration/${z.slug}?linked_to=${z.uuid['4']}&form=${z.sched}`);
            await slot3('10:40 AM').waitFor({ timeout: 15000 });
            const states = {};
            for (const t of ['10:00 AM', '10:20 AM', '10:40 AM', '11:40 AM']) states[t] = /pair_blocked/.test(await slot3(t).getAttribute('class'));
            assert(json(states) === json({ '10:00 AM': true, '10:20 AM': true, '10:40 AM': false, '11:40 AM': false }), 'alternate after and apart: ' + json(states));
            assert((await page.locator(`.schedule-question[data-field-id="${z.f_bridge}"] .schedule-pair-note`).innerText())
                .startsWith('Paired event: team 3 picked 10:00 AM. Your time must start after 10:00 AM and share less than a quarter of the event with it;'), 'apart note');
        } finally {
            run('--pair-fixture', 'browser-apart', 'delete');
        }
    });

    await test('admin: Submissions conflict chips carry the conflicts as text in their titles (quotes and markup in a name)', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--conflict-fixture', 'titles', 'hostile'));
        try {
            let alerted = false;
            admin.once('dialog', (d) => { alerted = true; d.dismiss(); });
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`);
            await openEntry(admin, admin.locator(`#divisionSubmissionsTable tr[data-submission-id="${x.team_id}"]`));
            await admin.locator('#entryPanel .regforms-conflict').first().waitFor({ timeout: 10000 });
            const want = '“Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for Ann "A" <img src=x onerror=alert(1)> (allowed)';
            const titles = await admin.locator('.regforms-conflict').evaluateAll((els) => els.map((e) => e.title));
            assert(JSON.stringify(titles) === JSON.stringify([want, want]), 'titles: ' + JSON.stringify(titles));
            assert(!(await admin.locator('#divisionSubmissionsTable img[src="x"], #entryPanel img[src="x"]').count()) && !alerted, 'markup from a name was rendered');
        } finally {
            run('--conflict-fixture', 'titles', 'delete');
        }
    });

    await test('admin: Schedule Solver pins (U11): a time opens the dialog with what each time breaks; Pin solves again around it; Remove pin and Clear pins; Keep teams\' own picks', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--pins-fixture', 'browser-pins'));
        try {
            const url = `${SITE}/administrator/index.php?option=com_regforms&view=schedulesolver&solve=1&id=${x.t}`;
            await admin.goto(url);
            const cell = (team, field) => admin.locator(`.schedulesolver-table tr[data-team="${team}"] td[data-event="${field}"]`);
            assert((await cell(1, x.f_oral).locator('.ss-slot').innerText()) === 'Mon 10:00', 'free proposal');
            await cell(1, x.f_oral).locator('.ss-pick').click();
            await admin.locator('#pinDialogTimes:not([hidden])').waitFor({ timeout: 30000 });
            assert(await admin.locator('#pinDialogTitle').innerText() === 'Team 1: Oral Argument', 'title');
            const first = admin.locator('.schedulesolver-pin-time').first();
            assert((await first.innerText()).includes('Breaks a rule: “Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy at Mon 09:00 for Ann.'), 'the rule: ' + await first.innerText());
            assert(await admin.locator('.schedulesolver-pin-time input[value="Mon 10:00"]').isChecked(), 'the proposal starts chosen');
            assert(await admin.locator('#pinDialogRemove').isHidden(), 'nothing to remove yet');
            await first.locator('input').check();
            await Promise.all([admin.waitForNavigation(), admin.click('#pinDialogPin')]);
            assert((await cell(1, x.f_oral).innerText()).replace(/\s+/g, ' ').startsWith('Mon 09:00'), 'pinned: ' + await cell(1, x.f_oral).innerText());
            assert(await cell(1, x.f_oral).locator('.rf-error').getAttribute('title') === '“Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy at Mon 09:00 for Ann.', 'Breaks a rule');
            assert(await admin.locator('#solverPins tbody tr').count() === 1, 'Pinned times');
            // N22: open while a pin breaks a rule, the count in its heading
            assert(await admin.locator('#solverPins').evaluate((d) => d.open) && (await admin.locator('#solverPins > summary').innerText()).replace(/\s+/g, ' ').trim() === 'Pinned times (1) 1 breaks a rule', 'Pinned times heading: ' + await admin.locator('#solverPins > summary').innerText());
            // Remove from the dialog
            await cell(1, x.f_oral).locator('.ss-pick').click();
            await admin.locator('#pinDialogRemove:not([hidden])').waitFor({ timeout: 30000 });
            await Promise.all([admin.waitForNavigation(), admin.click('#pinDialogRemove')]);
            assert(await admin.locator('#solverPins').count() === 0 && (await cell(1, x.f_oral).locator('.ss-slot').innerText()) === 'Mon 10:00', 'removed');
            // Pin team 2's Mock Trial, then Clear pins through its dialog
            await cell(2, x.f_mock).locator('.ss-pick').click();
            await admin.locator('#pinDialogTimes:not([hidden])').waitFor({ timeout: 30000 });
            await admin.locator('.schedulesolver-pin-time input[value="Mon 09:00"]').check();
            await Promise.all([admin.waitForNavigation(), admin.click('#pinDialogPin')]);
            assert((await cell(1, x.f_mock).locator('.ss-slot').innerText()) === 'Mon 09:30' && (await cell(2, x.f_mock).locator('.ss-slot').innerText()) === 'Mon 09:00', 'team 1 moves out of the pinned place');
            // N22: a pin that breaks nothing leaves the list closed; it opens on a click
            assert(!(await admin.locator('#solverPins').evaluate((d) => d.open)) && (await admin.locator('#solverPins > summary').innerText()).trim() === 'Pinned times (1)', 'closed list');
            assert(!(await admin.locator('#clearPinsBtn').isVisible()), 'Clear pins shown in the closed list');
            await admin.locator('#solverPins > summary').click();
            await admin.click('#clearPinsBtn');
            await Promise.all([admin.waitForNavigation(), admin.click('#clearPinsDialog button[type=submit]')]);
            assert(await admin.locator('#solverPins').count() === 0, 'cleared');
            // Keep teams' own picks: the switch reloads with keep=1, the stored pick is kept and breaks a rule
            await Promise.all([admin.waitForNavigation(), admin.click('#keepOwnPicks')]);
            assert(admin.url().includes('keep=1') && await admin.locator('#keepOwnPicks').isChecked(), 'keep on: ' + admin.url());
            assert((await cell(1, x.f_oral).innerText()).includes("Team's pick") && await admin.locator('#solverPins tbody tr').count() === 1, 'own pick kept and listed');
        } finally {
            run('--pins-fixture', 'browser-pins', 'delete');
        }
    });

    await test('admin: Schedule report (U7): the Show filter hides teams and Flags lines without the flag; chips carry the lines; the toolbar downloads both CSV files', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--report-fixture', 'browser-report', 'gate'));
        try {
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=schedulereport&id=${x.t}`);
            const visible = (sel) => admin.locator(sel).evaluateAll((els) => els.filter((e) => !e.hidden).map((e) => e.innerText.trim().split(/\s+/)[0]));
            assert(await admin.locator('#reportShowing').innerText() === 'Showing 3 of 3', 'all');
            await admin.selectOption('#reportFilter', 'conflict');
            assert(JSON.stringify(await visible('#scheduleReportTable tbody tr')) === '["1"]' && JSON.stringify(await visible('#reportFlags tbody tr')) === '["1"]', 'conflict filter');
            assert(await admin.locator('#reportShowing').innerText() === 'Showing 1 of 3', 'showing: ' + await admin.locator('#reportShowing').innerText());
            await admin.selectOption('#reportFilter', 'not_submitted');
            assert(JSON.stringify(await visible('#scheduleReportTable tbody tr')) === '["2"]' && !(await visible('#reportFlags tbody tr')).length, 'not submitted filter');
            await admin.selectOption('#reportFilter', 'any');
            assert(JSON.stringify(await visible('#scheduleReportTable tbody tr')) === '["1","3"]' && (await visible('#reportFlags tbody tr')).length === 5, 'any flag');
            assert(await admin.locator(`#scheduleReportTable td[data-col="f${x.f_mock}"] [data-flag="passing"]`).getAttribute('title')
                === '“Oral Argument” at Mon 09:00 and “Mock Trial” at Mon 09:30 are 15 min apart for Ben; passing time needs 20 min', 'chip title');
            for (const [label, type, lines] of [['Export Schedule by Team', 'teams', 4], ['Export Schedule by Student', 'students', 5]]) {
                const [dl] = await Promise.all([admin.waitForEvent('download'), admin.locator('#toolbar a', { hasText: label }).click()]);
                const text = require('fs').readFileSync(await dl.path(), 'utf8');
                assert(dl.suggestedFilename() === `schedule-it-conflicts-browser-report-schedule-${type}.csv` && text.trim().split('\n').length === lines, type + ': ' + dl.suggestedFilename() + ' ' + text);
            }
        } finally {
            run('--report-fixture', 'browser-report', 'delete');
        }
    });

    await test('admin: the schedule field editor stores "Allow conflicts" (Save follows the box)', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--conflict-fixture', 'editor'));
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const saveAndWait = (task) => Promise.all([admin.waitForNavigation(), admin.evaluate((t) => { Joomla.submitbutton(t); }, task)]);
        try {
            await admin.goto(`${A}&task=formfield.edit&id=${x.f_oral}&form_definition_id=${x.sched}`);
            await admin.locator('#schedAllowConflicts').waitFor({ timeout: 10000 });
            assert(!(await admin.locator('#schedAllowConflicts').isChecked()), 'ticked at first');
            await admin.check('#schedAllowConflicts');
            await saveAndWait('formfield.apply');
            assert(JSON.parse(run('--field-config', String(x.f_oral))).allowConflicts === true, 'not stored: ' + run('--field-config', String(x.f_oral)));
            assert(await admin.locator('#schedAllowConflicts').isChecked(), 'not ticked after Save');
            await admin.uncheck('#schedAllowConflicts');
            await saveAndWait('formfield.apply');
            assert(!('allowConflicts' in JSON.parse(run('--field-config', String(x.f_oral)))), 'not removed: ' + run('--field-config', String(x.f_oral)));
            await toolbar('formfield.cancel');
        } finally {
            run('--conflict-fixture', 'editor', 'delete');
        }
    });

    await test('admin: a negative passing time blocks Save in the field editor and the form editor, with the server\'s wording', async () => {
        const json = JSON.stringify;
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--n9-fixture', 'passing']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const trySave = (task) => admin.evaluate((t) => { window.__rfMessages.length = 0; Joomla.submitbutton(t); return window.__rfMessages; }, task);

        await admin.goto(`${A}&task=formfield.edit&id=${x.f_oral}&form_definition_id=${x.sched}`);
        await admin.locator('#schedEventFullName').selectOption('Oral Argument');
        await admin.fill('#schedEventPassing', '-5');
        let alerts = await trySave('formfield.apply');
        assert(alerts.length === 1 && alerts[0].includes('Passing Time: the passing time cannot be negative (-5). Enter 0 or more minutes.'), 'field save not blocked: ' + json(alerts));
        await toolbar('formfield.cancel');

        await admin.goto(`${A}&task=formdefinition.edit&id=${x.sched}`);
        await admin.locator('details#scheduleConfigDetails summary').click();
        await admin.locator('.block-event-entry:nth-child(2) .be-fullName').selectOption('Rocks');
        await admin.locator('.block-event-entry:nth-child(1) .be-passingTime').fill('-10');
        alerts = await trySave('formdefinition.apply');
        assert(alerts.length === 1 && alerts[0].includes('Block event 1 (WA): the passing time cannot be negative (-10). Enter 0 or more minutes.'), 'form save not blocked: ' + json(alerts));
        await toolbar('formdefinition.cancel');
    });

    await test('admin: schedule event names are choices of the Student Events Field; a name that is not one is flagged and blocks Save', async () => {
        const json = JSON.stringify;
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--n9-fixture', 'browser']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const optionTexts = (sel) => admin.locator(sel).evaluate((s) => Array.from(s.options).map((o) => o.textContent));
        const saveAndWait = (task) => Promise.all([admin.waitForNavigation(), admin.evaluate((t) => { Joomla.submitbutton(t); }, task)]);

        // SCHEDULE field: stored "Oral argument" (not a choice) shown flagged; no raw JSON box (P25)
        await admin.goto(`${A}&task=formfield.edit&id=${x.f_oral}&form_definition_id=${x.sched}`);
        assert(json(await optionTexts('#schedEventFullName')) === json(['— Select event —', '⚠ Oral argument (not a choice)', 'Oral Argument', 'Written Advocacy', 'Rocks']), 'field options: ' + json(await optionTexts('#schedEventFullName')));
        assert(await admin.locator('#scheduleSection .rf-event-missing').count() === 1, 'no chip on the stale name');
        assert(await admin.locator('#rawConfigDetails').count() === 0 && await admin.locator('#jform_field_config').getAttribute('type') === 'hidden', 'raw JSON box shown');
        await admin.fill('#jform_label', 'Oral (edited)');
        let alerts = await admin.evaluate(() => { window.__rfMessages.length = 0; Joomla.submitbutton('formfield.apply'); return window.__rfMessages; });
        assert(alerts.length === 1 && alerts[0].includes('Full Event Name: “Oral argument” is not a choice of the Student Events Field “Events”.'), 'field save not blocked: ' + json(alerts));
        await admin.locator('#schedEventFullName').selectOption('Oral Argument');
        assert(await admin.locator('#scheduleSection .rf-event-missing').count() === 0, 'chip kept after picking a choice');
        await saveAndWait('formfield.apply');
        await admin.locator('joomla-alert[type="success"], .alert-success').first().waitFor({ timeout: 10000 });
        assert(await admin.locator('#schedEventFullName').inputValue() === 'Oral Argument', 'choice not stored');
        await toolbar('formfield.cancel');

        // Block events: the select lists the choices of the Student Events Field selected on the page
        await admin.goto(`${A}&task=formdefinition.edit&id=${x.sched}`);
        await admin.locator('details#scheduleConfigDetails summary').click();
        const be = (i) => `.block-event-entry:nth-child(${i}) .be-fullName`;
        assert(json(await optionTexts(be(1))) === json(['— Select event —', 'Oral Argument', 'Written Advocacy', 'Rocks']) && await admin.locator(be(1)).inputValue() === 'Written Advocacy', 'block event 1: ' + json(await optionTexts(be(1))));
        assert((await optionTexts(be(2)))[1] === '⚠ Rock Hound (not a choice)' && await admin.locator('.block-event-entry .rf-event-missing').count() === 1, 'block event 2 not flagged: ' + json(await optionTexts(be(2))));
        await admin.locator('.be-abbreviation').first().fill('WA2');   // a change, so Save is enabled
        alerts = await admin.evaluate(() => { window.__rfMessages.length = 0; Joomla.submitbutton('formdefinition.apply'); return window.__rfMessages; });
        assert(alerts.length === 1 && alerts[0].includes('Block event 2 (R): “Rock Hound” is not a choice of the Student Events Field “Events”.'), 'form save not blocked: ' + json(alerts));
        // Without a Student Events Field there is nothing to choose; the names stay, flagged
        await admin.locator('#schedRefStudentEvents').selectOption('0');
        assert((await optionTexts(be(1)))[0] === '— Set the Student Events Field first —' && await admin.locator('.block-event-entry .rf-event-missing').count() === 2, 'no ref: ' + json(await optionTexts(be(1))));
        await admin.locator('#schedRefStudentEvents').selectOption(String(x.f_events));
        assert(await admin.locator(be(1)).inputValue() === 'Written Advocacy' && await admin.locator('.block-event-entry .rf-event-missing').count() === 1, 'ref restored: names lost');
        // A new block event offers the choices; fixing block event 2 lets the save through
        await admin.locator('#addBlockEventBtn').click();
        assert(json(await optionTexts(be(3))) === json(['— Select event —', 'Oral Argument', 'Written Advocacy', 'Rocks']), 'new block event: ' + json(await optionTexts(be(3))));
        await admin.locator(be(2)).selectOption('Rocks');
        await saveAndWait('formdefinition.apply');
        await admin.locator('joomla-alert[type="success"], .alert-success').first().waitFor({ timeout: 10000 });
        await admin.locator('details#scheduleConfigDetails summary').click();
        assert(await admin.locator(be(2)).inputValue() === 'Rocks' && await admin.locator('.block-event-entry').count() === 2, 'after save: ' + await admin.locator(be(2)).inputValue());
        await toolbar('formdefinition.cancel');
    });

    await test('admin: a multi-column Team Number Field - pair and cutoff inputs suggest its rows, a pair shows its rows (or Not a row), a timeslot picks its teams from the rows', async () => {
        const json = JSON.stringify;
        const run = path.join(__dirname, '../integration/run.php');
        const x = JSON.parse(execFileSync('php', [run, '--pair-fixture', 'browser-rows', 'rows']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const chip = (i, which) => admin.locator('.pair-row').nth(i).locator('.pr-' + which + '-row');
        try {
            await admin.goto(`${A}&task=formdefinition.edit&id=${x.sched}`);
            await admin.locator('details#scheduleConfigDetails summary').click();
            // Suggestions: the key column, each labelled with its row
            const options = await admin.locator('#teamRowsList option').evaluateAll((os) => os.map((o) => o.value + '=' + o.label));
            assert(json(options) === json(['1=School 1 — 1', '2=School 2 — 2', '3=School 3 — 3', '4=School 4 — 4', '5=School 5 — 5', '6=School 6 — 6', '7 B=School 7 — 7 B']), 'suggestions: ' + json(options));
            await admin.locator('#addSolverCutoffBtn').click();   // an added row gets them too
            for (const sel of ['.pr-main', '.pr-alt', '.sc-maxTeam']) {
                const lists = await admin.locator(sel).evaluateAll((els) => els.map((e) => e.getAttribute('list')));
                assert(lists.length > 0 && lists.every((l) => l === 'teamRowsList'), sel + ' list: ' + json(lists));
            }
            // The stored pair shows its rows; a number the table lacks is flagged, and the chip follows typing
            assert(await chip(0, 'main').textContent() === 'School 3 — 3' && await chip(0, 'alt').textContent() === 'School 4 — 4', 'pair rows');
            await admin.locator('.pair-row').first().locator('.pr-alt').fill('99');
            assert(await chip(0, 'alt').textContent() === 'Not a row' && /rf-pending/.test(await chip(0, 'alt').getAttribute('class')), 'not a row: ' + await chip(0, 'alt').textContent());
            await admin.locator('.pair-row').first().locator('.pr-alt').fill('6');
            assert(await chip(0, 'alt').textContent() === 'School 6 — 6', 'typed: ' + await chip(0, 'alt').textContent());
            await admin.locator('.solver-cutoff-row .remove-solver-row-btn').click();
            await admin.locator('#addPairBtn').click();
            assert(await admin.locator('.pair-row').nth(1).locator('.pr-main').getAttribute('list') === 'teamRowsList' && await chip(1, 'main').count() === 0, 'an added empty pair');

            // Pick teams: ticked = the slot's list; a key with a space cannot be listed; OK writes the ticked keys in table order
            const slot = admin.locator('.timeslot-row').first();
            await slot.locator('.ts-pick').click();
            const dialog = admin.locator('.rf-team-pick-dialog');
            assert(await dialog.evaluate((d) => d.open), 'the dialog is not open');
            const boxes = () => dialog.locator('.form-check').evaluateAll((els) => els.map((e) => (e.querySelector('input').disabled ? '(-) ' : e.querySelector('input').checked ? '[x] ' : '[ ] ') + e.querySelector('label').textContent));
            assert(json(await boxes()) === json(['[x] School 1 — 1', '[ ] School 2 — 2', '[x] School 3 — 3', '[ ] School 4 — 4', '[ ] School 5 — 5', '[ ] School 6 — 6',
                '(-) School 7 — 7 B (its key holds a space or comma: not usable in a team list)']), 'boxes: ' + json(await boxes()));
            await dialog.locator('.form-check-input').nth(0).uncheck();
            await dialog.locator('.form-check-input').nth(4).check();
            if (process.env.SHOT_13B4) await admin.screenshot({ path: process.env.SHOT_13B4 + '-dialog.png' });
            await dialog.locator('.rf-team-pick-ok').click();
            assert(await slot.locator('.ts-teams').inputValue() === '3, 5' && !(await dialog.evaluate((d) => d.open)), 'picked: ' + await slot.locator('.ts-teams').inputValue());
            await slot.locator('.ts-pick').click();
            await dialog.locator('.rf-team-pick-cancel').click();
            assert(await slot.locator('.ts-teams').inputValue() === '3, 5' && !(await dialog.evaluate((d) => d.open)), 'cancel changed the list or left the dialog open');
            if (process.env.SHOT_13B4) await admin.locator('#scheduleConfigDetails').screenshot({ path: process.env.SHOT_13B4 + '-settings.png' });

            // Another Team Number Field (not multi-column): no suggestions, chips or Pick buttons
            await admin.locator('#schedRefTeamNumber').selectOption(String(x.f_name));
            assert(await admin.locator('.pr-main').first().getAttribute('list') === null && await admin.locator('.pr-main-row, .pr-alt-row, .ts-pick').count() === 0, 'decorations left');
            await admin.locator('#schedRefTeamNumber').selectOption(String(x.f_number));
            assert(await admin.locator('.ts-pick').count() === 1 && await chip(0, 'main').textContent() === 'School 3 — 3', 'decorations not back');
            await toolbar('formdefinition.cancel');
        } finally {
            execFileSync('php', [run, '--pair-fixture', 'browser-rows', 'delete']);
        }
    });

    await test('admin: paired teams and solver settings — rows, the form\'s Schedule questions, allowed combinations; Save blocked with the server\'s wording', async () => {
        const json = JSON.stringify;
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--solver-fixture', 'browser-settings', 'settings']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const pairEvents = () => admin.locator('#pairEvents .form-check').evaluateAll((els) => els.map((e) => (e.querySelector('input').checked ? '[x] ' : '[ ] ') + e.querySelector('label').textContent.trim()));
        const allow = () => admin.locator('#pairAllow .pair-allow').evaluateAll((els) => els.map((e) => (e.checked ? '[x] ' : '[ ] ') + e.value));
        const pairs = () => admin.locator('.pair-row').evaluateAll((rows) => rows.map((r) => r.querySelector('.pr-main').value + '+' + r.querySelector('.pr-alt').value));
        const tryApply = () => admin.evaluate(() => { window.__rfMessages.length = 0; Joomla.submitbutton('formdefinition.apply'); return window.__rfMessages; });
        const saveAndWait = () => Promise.all([admin.waitForNavigation(), admin.evaluate(() => { Joomla.submitbutton('formdefinition.apply'); })]);

        await admin.goto(`${A}&task=formdefinition.edit&id=${x.sched}`);
        await admin.locator('details#scheduleConfigDetails summary').click();
        assert(await admin.locator('.solver-cutoff-row .sc-maxTeam').inputValue() === '40' && await admin.locator('.solver-cutoff-row .sc-latestStart').inputValue() === '12:30', 'stored cutoff not shown');
        assert(json(await pairs()) === json(['3+4']), 'stored pair: ' + json(await pairs()));
        assert(json(await pairEvents()) === json(['[ ] Oral Argument', '[x] Rocks']), 'paired events: ' + json(await pairEvents()));
        assert(json(await allow()) === json(['[x] overlapAfter', '[ ] apartAfter', '[x] overlapBefore']) && await admin.locator('#pairCloserElsewhere').isChecked(), 'allowed combinations: ' + json(await allow()));

        // Nothing ticked with a pair and a paired event blocks Save with the server's message
        await admin.locator('#pairAllow-overlapAfter').uncheck();
        await admin.locator('#pairAllow-overlapBefore').uncheck();
        let alerts = await tryApply();
        assert(alerts.length === 1 && alerts[0].includes('Paired events: tick at least one allowed combination of times.'), 'not blocked: ' + json(alerts));
        await admin.locator('#pairAllow-apartAfter').check();

        // A half-filled cutoff and a team paired with itself block Save; an empty added row does not
        await admin.locator('#addSolverCutoffBtn').click();
        await admin.locator('.solver-cutoff-row').nth(1).locator('.sc-maxTeam').fill('12');
        await admin.locator('#addPairBtn').click();
        await admin.locator('.pair-row').nth(1).locator('.pr-main').fill('007');
        await admin.locator('.pair-row').nth(1).locator('.pr-alt').fill('7');
        await admin.locator('#addPairBtn').click();   // stays empty
        alerts = await tryApply();
        assert(alerts.length === 1 && alerts[0].includes('Cutoff rule 2: enter both the highest team number and the latest start time.') && alerts[0].includes('Pair 2: a team cannot be paired with itself.'), 'not blocked: ' + json(alerts));
        await admin.locator('.solver-cutoff-row').nth(1).locator('.remove-solver-row-btn').click();
        await admin.locator('.pair-row').nth(1).locator('.pr-alt').fill('8');
        await admin.locator('#pairEvents input').first().check();
        await admin.locator('#pairCloserElsewhere').uncheck();
        assert(await admin.locator('#pairCoachesMayBreak').isChecked(), 'coaches may break the rule: on by default');
        await admin.locator('#pairCoachesMayBreak').uncheck();

        await saveAndWait();
        await admin.locator('joomla-alert[type="success"], .alert-success').first().waitFor({ timeout: 10000 });
        await admin.locator('details#scheduleConfigDetails summary').click();
        assert(json(await pairEvents()) === json(['[x] Oral Argument', '[x] Rocks']), 'after save: ' + json(await pairEvents()));
        assert(json(await pairs()) === json(['3+4', '007+8']), 'pairs after save: ' + json(await pairs()));
        assert(json(await allow()) === json(['[ ] overlapAfter', '[x] apartAfter', '[ ] overlapBefore']) && !(await admin.locator('#pairCloserElsewhere').isChecked()), 'allowed combinations after save: ' + json(await allow()));
        assert(!(await admin.locator('#pairCoachesMayBreak').isChecked()), 'coaches may break the rule after save');
        assert(await admin.locator('.solver-cutoff-row').count() === 1, 'removed cutoff row came back');
        await toolbar('formdefinition.cancel');
    });

    await test('admin: schedule solver — the tournament toolbar opens it; Apply shows what it writes, then writes it', async () => {
        const x = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--solver-fixture', 'browser-apply']).toString());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        await admin.goto(`${A}&task=tournament.edit&id=${x.t}`);
        await Promise.all([admin.waitForNavigation(), admin.locator('#toolbar a:has-text("Schedule Solver"), #toolbar button:has-text("Schedule Solver")').first().click()]);
        assert(admin.url().includes('view=schedulesolver') && admin.url().includes('id=' + x.t), 'toolbar link went to ' + admin.url());
        // Q4: opened, the page shows the stored picks; Solve proposes (P37: the status says how long it took)
        assert(await admin.locator('#solveBtn').isVisible() && await admin.locator('#applyProposalBtn').count() === 0
            && await admin.locator('.ss-cell.ss-assigned, .ss-cell.ss-infeasible').count() === 0, 'solved on opening');
        assert((await admin.locator('#solverSummary').innerText()).includes("the picks stored in the teams' entries"), 'stored status');
        await Promise.all([admin.waitForNavigation(), admin.click('#solveBtn')]);
        assert(admin.url().includes('solve=1'), 'Solve went to ' + admin.url());
        assert(/^Solved in \d+\.\d seconds\. /.test((await admin.locator('#solverSummary').innerText()).trim())
            && (await admin.locator('#solverSummary').innerText()).includes('Nothing is saved until you Apply.'), 'solved status: ' + await admin.locator('#solverSummary').innerText());
        assert(await admin.locator('tr[data-team]').count() === 4, 'teams in the grid: ' + await admin.locator('tr[data-team]').count());
        assert(await admin.locator('.ss-cell.ss-infeasible').count() === 1 && await admin.locator('.ss-cell.ss-absent').count() === 3, 'cells: infeasible/absent');
        // N21: the cell that could not be placed is tinted as an error; one that differs from the stored pick is a notice
        assert(await admin.locator('.ss-cell.ss-infeasible.ss-sev-error').count() === 1, 'error tint');
        const notice = admin.locator('.ss-cell.ss-mismatch').first();
        assert(await notice.count() === 1 && await notice.evaluate((c) => getComputedStyle(c).backgroundColor) === await admin.locator('.ss-cell.ss-assigned:not(.ss-mismatch)').first().evaluate((c) => getComputedStyle(c).backgroundColor)
            && await notice.evaluate((c) => getComputedStyle(c, '::after').borderRightStyle) === 'solid', 'the notice is not tinted, and has its mark');
        assert(await admin.locator('.badge.rf-chip.rf-pending', { hasText: 'Partial' }).count() === 1, 'no Partial chip');

        await admin.locator('#applyProposalBtn').click();
        const dialog = admin.locator('#applyProposalDialog[open]');
        await dialog.waitFor({ timeout: 5000 });
        const summary = (await dialog.locator('#applyProposalSummary').innerText()).replace(/\s+/g, ' ');
        assert(summary.startsWith('4 timeslots, 1 of them replacing a different pick') && summary.includes('3 events set to “Will not participate”') && summary.includes('3 new self-schedule entries'), 'dialog: ' + summary);
        await dialog.locator('button[data-dialog-close]').last().click();   // Cancel
        assert(!(await admin.locator('#applyProposalDialog').evaluate((d) => d.open)), 'Cancel did not close');

        await admin.locator('#applyProposalBtn').click();
        await Promise.all([admin.waitForNavigation(), admin.locator('#applyProposalConfirm').click()]);
        const msg = await admin.locator('joomla-alert[type="success"], .alert-success').first().innerText();
        assert(msg.includes('Proposal applied to 4 teams') && msg.includes('No emails were sent.'), 'message: ' + msg);
        // Back on the stored picks; solved again, nothing is left to apply
        assert(await admin.locator('#solveBtn').isVisible(), 'after Apply: the stored picks');
        await Promise.all([admin.waitForNavigation(), admin.click('#solveBtn')]);
        assert(await admin.locator('#applyProposalBtn').count() === 0 && await admin.locator('text=Nothing to apply').count() === 1, 'Apply still offered');

        // P38 at phone width: the page title wraps instead of widening the page; the team column stays in view
        const size = admin.viewportSize();
        await admin.setViewportSize({ width: 390, height: 900 });
        try {
            for (const view of ['schedulesolver&solve=1', 'schedulereport']) {
                await admin.goto(`${A}&view=${view}&id=${x.t}`);
                const m = await admin.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
                assert(m.sw <= m.cw, `${view}: the page is ${m.sw} px wide at ${m.cw}`);
                const wrap = admin.locator('.schedulesolver-table-wrap');
                await wrap.evaluate((w) => { w.scrollLeft = w.scrollWidth; });
                const [w, th] = await Promise.all([wrap.boundingBox(), admin.locator('tbody th.ss-sticky-col').first().boundingBox()]);
                assert(Math.abs(th.x - w.x) <= 2, `${view}: the team column scrolled away (${th.x} vs ${w.x})`);
            }
        } finally {
            await admin.setViewportSize(size);
        }
        assert(await admin.locator('.ss-cell.ss-mismatch').count() === 0, 'differences left after applying');
    });

    await test('admin: field and email template Close discard a rejected save (standard cancel runs)', async () => {
        const cases = [
            { name: 'field', ctrl: 'formfield', id: f.f_shirt, input: '#jform_label', stored: 'Shirt',
              reject: () => admin.fill('#jform_name', 'team-number') },          // duplicate code
            { name: 'template', ctrl: 'emailtemplate', id: f.tpl_team_edit, input: '#jform_subject', stored: 'Updated [[team-number]]',
              reject: () => admin.fill('#jform_subject', 'REJECTED [[#editURL]]') }, // block tag in subject
        ];
        for (const c of cases) {
            const url = `${SITE}/administrator/index.php?option=com_regforms&task=${c.ctrl}.edit&id=${c.id}&form_definition_id=${f.team}`;
            await admin.goto(url);
            if (c.name === 'field') await admin.fill(c.input, 'REJECTED label');
            await c.reject();
            // submitform skips the editor's client-side checks, so the server rejects the save
            await Promise.all([admin.waitForNavigation(), admin.evaluate((t) => Joomla.submitform(t, document.getElementById('adminForm')), c.ctrl + '.apply')]);
            assert(/REJECTED/.test(await admin.inputValue(c.input)), `${c.name}: save was not rejected (precondition)`);
            await toolbar(c.ctrl + '.cancel');
            assert(/view=formdefinition/.test(admin.url()), `${c.name}: Close landed on ${admin.url()}`);
            // Reopen by the editor's page URL (what browser Back or a reload uses); the Edit task
            // clears saved input itself, so it would hide the leftover
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=${c.ctrl}&layout=edit&id=${c.id}&form_definition_id=${f.team}`);
            const shown = await admin.inputValue(c.input);
            assert(shown === c.stored, `${c.name}: reopened editor shows "${shown}", stored value is "${c.stored}"`);
            await admin.goto(url);
            await toolbar(c.ctrl + '.cancel');
        }
    });

    await test('admin: tournaments list Submissions link opens that tournament\'s submissions', async () => {
        // Every tournament on one page (list[limit]=0, kept in the session): fixtures share a creation time, so a
        // 20-per-page list puts the seeded ones on page 1 or 2 by tie order
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=tournaments&list[limit]=0`);
        const row = admin.locator('tr', { has: admin.locator(`a[href*="task=tournament.edit&id=${f.t}"]`) });
        await Promise.all([admin.waitForNavigation(), row.locator('a[href*="view=submissions"]').click()]);
        await admin.waitForSelector('#btnExportCsv', { timeout: 10000 });
        const title = await admin.locator('.page-title').innerText();
        assert(title.includes('IT Open'), 'page title does not name the tournament: ' + title);
    });

    await test('admin: Export CSV adds the import metadata only when its checkbox is ticked (off by default)', async () => {
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${f.t}`);
        const openDialog = async () => {
            await admin.click('#btnExportCsv');
            await admin.locator('#exportDialog[open] .form-tree-checkbox').first().waitFor({ timeout: 10000 });
            return admin.locator('#includeMetadataCheckbox');
        };
        const firstLine = async () => {
            const [dl] = await Promise.all([admin.waitForEvent('download'), admin.click('#btnDownloadCsv')]);
            return require('fs').readFileSync(await dl.path(), 'utf8').split('\n')[0];
        };
        const box = await openDialog();
        assert(!(await box.isChecked()), 'metadata checkbox is ticked by default');
        assert(/private edit link/.test(await admin.locator('#exportDialog .form-check').innerText()), 'no privacy warning beside the checkbox');
        const plain = await firstLine();
        assert(!/uuid:/.test(plain), 'metadata in a default export: ' + plain.slice(0, 120));
        await admin.evaluate(() => document.getElementById('exportDialog').close());
        await (await openDialog()).check();
        const meta = await firstLine();
        // a leading Test entry column (code "test") is there when the tournament holds test entries
        assert(/^(test,)?uuid:team,created:team,modified:team,field:team:/.test(meta), 'codes row: ' + meta.slice(0, 120));
        await admin.evaluate(() => document.getElementById('exportDialog').close());
    });

    await test('admin: Import CSV: upload, map, preview, Import; Import waits for "Import anyway" when answers have problems', async () => {
        // A tournament of its own: the import writes answer history, which the change-history test counts on IT Sort
        const cli = (...args) => JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--import-fixture', 'browser', ...args]).toString());
        const x = cli();
        try {
            const subs = `${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`;
            // The tournament's metadata export (plain values, no commas or quotes), as rows of cells
            await admin.goto(subs);
            await admin.click('#btnExportCsv');
            await admin.locator('#exportDialog[open] .form-tree-checkbox').first().waitFor({ timeout: 10000 });
            await admin.check('#includeMetadataCheckbox');
            const [dl] = await Promise.all([admin.waitForEvent('download'), admin.click('#btnDownloadCsv')]);
            const original = require('fs').readFileSync(await dl.path(), 'utf8');
            const cells = original.trimEnd().split('\n').map((l) => l.split(','));
            const codes = cells[0];
            const col = (code) => codes.indexOf(code);
            assert(col('field:team:team-number') >= 0 && col('created:team') >= 0, 'codes row: ' + codes.join(','));
            // Team "9": one row (no students)
            const at = cells.findIndex((r, i) => i >= 3 && r[col('field:team:team-number')] === '9');
            assert(at >= 3, 'no team 9 row');
            const withCell = (code, value) => cells.map((r, i) => (i === at ? r.map((c, j) => (j === col(code) ? value : c)) : r)).map((r) => r.join(',')).join('\n');
            const upload = async (text, copies = false) => {
                await admin.goto(subs);
                await admin.click('#btnImportCsv');
                await admin.locator('#importDialog[open] #importFileInput').setInputFiles({ name: 'entries.csv', mimeType: 'text/csv', buffer: Buffer.from(text) });
                if (copies) await admin.check('#importCopies');
                await Promise.all([admin.waitForNavigation(), admin.click('#importUploadBtn')]);
                assert(/layout=map/.test(admin.url()), 'upload landed on ' + admin.url());
                await Promise.all([admin.waitForNavigation(), admin.click('#importPreviewBtn')]);
                assert(/layout=preview/.test(admin.url()), 'Preview landed on ' + admin.url());
            };
            const message = async () => admin.locator('#system-message-container').innerText();

            await upload(withCell('field:team:team-number', '9b'));
            const changes = await admin.locator('#importChanges tbody tr').allInnerTexts();
            assert(changes.length === 1 && /Team Number\s+9\s+9b/.test(changes[0]), 'changes: ' + JSON.stringify(changes));
            await Promise.all([admin.waitForNavigation(), admin.click('#importCommitBtn')]);
            assert(/view=submissions/.test(admin.url()), 'Import landed on ' + admin.url());
            assert(/0 new entries, 1 changed/.test(await message()), 'import message: ' + await message());

            // A Created time that is not one (new copies): listed, and Import waits for "Import anyway"
            await upload(withCell('created:team', 'yesterday'), true);
            assert(/Created “yesterday” is not a date and time/.test(await admin.locator('#importProblems').innerText()), 'problem not listed');
            const btn = admin.locator('#importCommitBtn');
            assert(await btn.isDisabled(), 'Import enabled before "Import anyway"');
            await admin.check('#importBypass');
            assert(!(await btn.isDisabled()), 'Import still disabled after "Import anyway"');
            await Promise.all([admin.waitForNavigation(), admin.locator('#toolbar-cancel button, button.button-cancel').first().click()]);
            assert(/view=submissions/.test(admin.url()), 'Cancel landed on ' + admin.url());

            // The original file puts the number back
            await upload(original);
            await Promise.all([admin.waitForNavigation(), admin.click('#importCommitBtn')]);
            assert(/0 new entries, 1 changed/.test(await message()), 'restore: ' + await message());
        } finally {
            cli('delete');
        }
    });

    await test('admin: N51 tournament editor: the Add menu opens a preset, the setup check ignores a warning in place, saving as Open asks first', async () => {
        const cli = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--n51-fixture', 'browser', ...args]).toString();
        const x = JSON.parse(cli());
        const edit = `${SITE}/administrator/index.php?option=com_regforms&task=tournament.edit&id=${x.t}`;
        try {
            // Add ▾ on the division: presets first; Students opens the new-form page with its starting values
            await admin.goto(edit);
            const row = admin.locator(`.form-def-row[data-form-def-id="${x.team}"]`);
            await row.locator('.dropdown-toggle').click();
            const menu = row.locator('.dropdown-menu.show');
            assert(await menu.isVisible(), 'Add menu did not open');
            const items = await menu.locator('a.dropdown-item').evaluateAll((as) => as.map((a) => a.dataset.preset || a.dataset.type));
            assert(JSON.stringify(items) === JSON.stringify(['students', 'self_scheduling', 'sub_form', 'linked']), 'menu items: ' + JSON.stringify(items));
            await Promise.all([admin.waitForNavigation(), menu.locator('a[data-preset="students"]').click()]);
            assert(await admin.locator('#formPresetNote').isVisible(), 'no preset note');
            assert(await admin.inputValue('#jform_relationship_type') === 'sub_form' && await admin.inputValue('#jform_title') === 'Student', 'preset values');
            assert(await admin.locator('#jform_max_instances').evaluate((i) => i.required && i.value === ''), 'Max Entries not empty and required');
            await admin.selectOption('#jform_relationship_type', 'linked');
            assert(!await admin.locator('#jform_max_instances').evaluate((i) => i.required), 'Max Entries still required on a linked form');
            await Promise.all([admin.waitForNavigation(), admin.evaluate(() => Joomla.submitbutton('formdefinition.cancel'))]);

            // Setup check: Ignore moves the warning to the ignored list, saved at once (kept after a reload); Stop ignoring brings it back
            await admin.goto(edit);
            const shown = admin.locator('#setupCheckShown > li');
            assert(await shown.count() === 6 && await admin.locator('#setupCheckIgnored').isHidden(), 'shown: ' + await shown.count());
            await admin.locator('#setupCheckShown li[data-key="questions:family"] .rf-setup-toggle').click();
            await admin.locator('#setupCheckIgnored li[data-key="questions:family"]').waitFor({ state: 'attached' });
            assert(await shown.count() === 5 && await admin.innerText('#setupCheckCount') === '5 things' && await admin.innerText('#setupCheckIgnoredCount') === '1 ignored warning', 'after Ignore');
            await admin.reload();
            assert(await admin.locator('#setupCheckIgnored li[data-key="questions:family"]').count() === 1 && await shown.count() === 5, 'ignore not saved');
            await admin.locator('#setupCheckIgnored summary').click();
            await admin.locator('#setupCheckIgnored li[data-key="questions:family"] .rf-setup-toggle').click();
            await admin.locator('#setupCheckShown li[data-key="questions:family"]').waitFor({ state: 'attached' });
            assert(await shown.count() === 6 && await admin.locator('#setupCheckIgnored').isHidden(), 'after Stop ignoring');

            // Saving as Open with warnings: the save-impact dialog lists them; Cancel keeps it a draft
            await admin.selectOption('#jform_status', 'open');
            await admin.evaluate(() => { Joomla.submitbutton('tournament.apply'); });
            const dialog = admin.locator('#saveImpactDialog[open]');
            await dialog.waitFor();
            const text = await dialog.innerText();
            assert(/Opening with 6 setup warnings/.test(text) && /N51 Family has no questions yet\./.test(text), 'dialog: ' + text);
            await dialog.getByRole('button', { name: 'Cancel' }).click();
            await admin.locator('#saveImpactDialog[open]').waitFor({ state: 'detached', timeout: 5000 });
            await admin.selectOption('#jform_status', 'draft');   // nothing left unsaved
        } finally {
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=tournaments`).catch(() => {});
            cli('delete');
        }
    });

    await test('admin: N24 form editor: Self-scheduling Yes shows the configuration and No asks first on save (P13); a new timeslot has labels and no Day (P15); the summary follows; no sideways scroll at 390 px (P16); a move asks first (P11)', async () => {
        const cli = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--n51-fixture', 'n24f', ...args]).toString();
        const x = JSON.parse(cli());
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        try {
            await admin.goto(`${A}&task=formdefinition.edit&id=${x.sched}`);
            const summary = admin.locator('#scheduleSummary');
            assert(await summary.innerText() === 'Single timeslot · 2 of 3 field references set · no block events', 'summary: ' + await summary.innerText());
            await admin.locator('#scheduleConfigDetails summary').click();
            await admin.locator('#addBlockEventBtn').click();
            await admin.locator('label[for="schedVariantAvail"]').click();
            assert(await summary.innerText() === 'Availability · 2 of 3 field references set · 1 block event', 'summary after changes: ' + await summary.innerText());
            const card = admin.locator('.block-event-entry').last();
            await card.locator('.add-timeslot-btn').click();
            const row = card.locator('.timeslot-row').last();
            assert(await row.locator('.ts-time').getAttribute('aria-label') === 'Start time' && await row.locator('.ts-teams').getAttribute('aria-label') === 'Teams'
                && await row.locator('.ts-day').count() === 0 && await card.getByText('Teams: numbers and ranges').isVisible(), 'timeslot row');
            await admin.setViewportSize({ width: 390, height: 900 });
            await admin.waitForTimeout(200);
            assert(await admin.evaluate(() => document.documentElement.scrollWidth - window.innerWidth) <= 0, 'sideways scroll at 390 px');
            await admin.setViewportSize({ width: 1280, height: 720 });
            await toolbar('formdefinition.cancel');

            // No: the save dialog says what goes; Cancel keeps everything
            await admin.goto(`${A}&task=formdefinition.edit&id=${x.sched}`);
            await admin.locator('label[for="jform_self_scheduling0"]').click();
            assert(!await admin.locator('#scheduleConfigSection').isVisible(), 'section still shown');
            await admin.locator('#toolbar-apply button').click();
            const dialog = admin.locator('#saveImpactDialog[open]');
            await dialog.waitFor();
            assert(/Turning Self-scheduling off:[\s\S]*The schedule configuration is removed: no block events with no timeslots, no pairs, no cutoff rules\./.test(await dialog.innerText()), 'dialog: ' + await dialog.innerText());
            await dialog.getByRole('button', { name: 'Cancel' }).click();
            await admin.locator('label[for="jform_self_scheduling1"]').click();
            assert(await admin.locator('#scheduleConfigSection').isVisible(), 'Yes does not show the section');
            await toolbar('formdefinition.cancel');

            // P11: a form with no entries moves after the dialog names what moves with it
            await admin.goto(`${A}&task=formdefinition.edit&id=${x.student}`);
            assert(await admin.locator('#formTypeFixed').isVisible() && await admin.locator('select#jform_relationship_type').count() === 0, 'type not fixed');
            await admin.selectOption('#jform_parent_form_id', String(x.sched));
            await admin.locator('#toolbar-apply button').click();
            await dialog.waitFor();
            assert(/Attaching “N51 Student” to “N51 Sched”:[\s\S]*These attached forms move with it: “N51 Family”\./.test(await dialog.innerText()), 'move dialog: ' + await dialog.innerText());
            await Promise.all([admin.waitForNavigation(), dialog.locator('#saveImpactConfirm').click()]);
            assert(await admin.inputValue('#jform_parent_form_id') === String(x.sched), 'not moved');
            await toolbar('formdefinition.cancel');
        } finally {
            await admin.setViewportSize({ width: 1280, height: 720 }).catch(() => {});
            await admin.goto(`${A}&view=tournaments`).catch(() => {});
            cli('delete');
        }
    });

    await test('admin: N24 email template editor: the no-To line follows the recipients (P29), recipient selects are labelled (P30), a refused save lists every problem', async () => {
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        await admin.goto(`${A}&task=emailtemplate.add&form_definition_id=${f.team}`);
        const line = () => admin.locator('#recipientNoTo').isVisible();
        assert(await line(), 'no line on a new template');
        await admin.locator('#addRecipientBtn').click();
        const row = admin.locator('#recipientRows tr').first();
        assert(await row.locator('.recipient-field').getAttribute('aria-label') === 'Question' && await row.locator('.recipient-header').getAttribute('aria-label') === 'Send as', 'labels');
        assert(await line(), 'an empty row hid the line');
        await row.locator('.recipient-field').selectOption({ label: 'Coach Email (coach-email)' });
        assert(!await line(), 'a To question did not hide the line');
        await row.locator('.recipient-header').selectOption('bcc');
        assert(await line(), 'BCC only hid the line');
        await admin.fill('#jform_fixed_to', 'office@example.org');
        assert(!await line(), 'a fixed To address did not hide the line');
        await admin.fill('#jform_fixed_to', '');
        assert(await line(), 'line not back');
        // Save: one refusal listing the missing To and the unknown placeholder, in the server's words
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        await admin.fill('#jform_subject', 'Hi [[no-such-code]]');
        await admin.evaluate(() => { Joomla.submitbutton('emailtemplate.apply'); });
        const a = await admin.evaluate(() => window.__rfMessages);
        assert(a.length === 1 && a[0].includes('\nAdd at least one To recipient: a recipient question sent as To, or a fixed To address.\n')
            && a[0].includes('\nSubject: [[no-such-code]] is not a placeholder this email can use.\n'), 'refusal: ' + JSON.stringify(a));
        // The notice's line only while Send a Notice is on
        assert(!await admin.locator('#failureNoTo').isVisible(), 'notice line shown while off');
        await admin.locator('label[for="jform_failure_enabled1"]').click();
        assert(await admin.locator('#failureNoTo').isVisible(), 'notice line hidden while on and empty');
        await toolbar('emailtemplate.cancel');
    });

    await test('admin: N24 question editor: Prefill off when nothing fits, Conditional asks for a question first (P20); Required leaves for a section header and Display only (P22); a Schedule timeslot keeps its stored day without a Day input (P15)', async () => {
        const php = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(php('--n51-fixture', 'n24q'));
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const shown = (sel) => admin.locator(sel).isVisible();
        try {
            php('--field-config', String(x.relay), JSON.stringify({ fullName: 'Relay', abbreviation: 'R', length: 30, passingTime: 0, timeslots: [{ day: 'Sat', startTime: '09:00', capacity: 2 }] }));
            // A new question on the division: no form above it, so nothing to prefill from
            await admin.goto(`${A}&task=formfield.add&form_definition_id=${x.team}`);
            assert(await admin.locator('#fillFromSource').isDisabled() && /^No earlier form has a Text question$/.test(await admin.locator('#fillFromSource option:checked').innerText())
                && await admin.locator('#fillFromMode').isDisabled(), 'Prefill not off: ' + await admin.locator('#fillFromSource option:checked').innerText());
            assert(await admin.locator('#showRuleOp').isDisabled() && await admin.locator('#showRuleOp option:checked').innerText() === 'Choose a question first'
                && await admin.locator('#showRuleValue option:checked').innerText() === 'Choose a question first', 'Conditional does not ask for a question first');
            assert(await shown('#requiredGroup'), 'Required hidden for Text');
            await admin.selectOption('#jform_field_type', 'SECTION_HEADER');
            assert(!await shown('#requiredGroup'), 'Required shown for a section header');
            await admin.selectOption('#jform_field_type', 'TEXT');
            assert(await shown('#requiredGroup'), 'Required not back');
            await toolbar('formfield.cancel');

            // The schedule question: Time and Capacity labelled, no Day; a save after another change keeps the stored day
            await admin.goto(`${A}&task=formfield.edit&id=${x.relay}&form_definition_id=${x.sched}`);
            const row = admin.locator('#schedTimeslotList .timeslot-row').first();
            assert(await row.locator('.ts-day').count() === 0 && await row.getAttribute('data-day') === 'Sat' && await row.locator('.ts-capacity').getAttribute('aria-label') === 'Capacity', 'timeslot row');
            await admin.locator('#addSchedTimeslotBtn').click();
            await admin.locator('#schedTimeslotList .timeslot-row').last().locator('.ts-time').fill('09:30');
            await toolbar('formfield.apply');
            const slots = JSON.parse(php('--field-config', String(x.relay))).timeslots;
            assert(JSON.stringify(slots) === JSON.stringify([{ day: 'Sat', startTime: '09:00', capacity: 2 }, { day: '', startTime: '09:30', capacity: 1 }]), 'saved slots: ' + JSON.stringify(slots));
            await toolbar('formfield.cancel');
        } finally {
            await admin.goto(`${A}&view=tournaments`).catch(() => {});
            php('--n51-fixture', 'n24q', 'delete');
        }
    });

    await test('admin: N24 tournament editor: the draft notice dismissed for good, Copy puts the public address on the clipboard', async () => {
        const cli = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--n51-fixture', 'n24', ...args]).toString();
        const x = JSON.parse(cli());
        const edit = `${SITE}/administrator/index.php?option=com_regforms&task=tournament.edit&id=${x.t}`;
        try {
            await admin.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: SITE });
            await admin.goto(edit);
            await admin.evaluate(() => Object.keys(localStorage).filter((k) => k.startsWith('regforms.managerHint.')).forEach((k) => localStorage.removeItem(k)));
            await admin.reload();

            // P2: one line; How shows the instructions; the dismiss keeps it away after a reload
            const hint = admin.locator('#managerViewHint');
            assert(await hint.isVisible() && /^Draft: you can open its public page only after logging in on the site/.test(await hint.innerText()), 'notice: ' + await hint.innerText());
            const how = hint.locator('details');
            assert(!await how.evaluate((d) => d.open) && /turn on Shared Sessions/.test(await how.textContent()), 'instructions open before How');
            await hint.locator('summary').click();
            assert(await how.evaluate((d) => d.open), 'How does not show the instructions');
            await hint.locator('[data-dismiss]').click();
            assert(await hint.count() === 0, 'not dismissed');
            await admin.reload();
            assert(await admin.locator('#managerViewHint').count() === 0, 'dismissed notice back after a reload');

            // P7: Copy
            await admin.locator('#publicUrl [data-copy]').click();
            await admin.waitForTimeout(200);
            const copied = await admin.evaluate(() => navigator.clipboard.readText());
            assert(copied === `${SITE}/registration/it-n51-n24`, 'clipboard: ' + copied);
            assert(/Copied/.test(await admin.locator('#publicUrl [data-copy]').innerText()), 'button does not say Copied');
        } finally {
            await admin.evaluate(() => Object.keys(localStorage).filter((k) => k.startsWith('regforms.managerHint.')).forEach((k) => localStorage.removeItem(k))).catch(() => {});
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=tournaments`).catch(() => {});
            cli('delete');
        }
    });

    await test('admin: tournaments list public URL is a link (new tab) and keeps its copy button', async () => {
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=tournaments&list[limit]=0`);
        const row = admin.locator('tr', { has: admin.locator(`a[href*="task=tournament.edit&id=${f.t}"]`) });
        const link = row.locator('a[href$="/registration/it-open"]');
        assert((await link.count()) === 1, 'public URL is not a link');
        assert(await link.getAttribute('target') === '_blank' && /noopener/.test(await link.getAttribute('rel') || ''), 'link must open a new tab with rel=noopener');
        assert((await row.locator('.copy-url-btn').count()) === 1, 'copy button missing');
    });

    await test('admin: tournaments list on a phone and with the menu open at 1024 px is cards with named cells, no sideways scroll, 24 px targets; select all still works (P4)', async () => {
        const url = `${SITE}/administrator/index.php?option=com_regforms&view=tournaments&list[limit]=0`;
        const size = admin.viewportSize();
        const state = () => admin.evaluate(() => {
            const row = document.querySelector('#tournamentList tbody tr');
            const box = (e) => { const r = e.getBoundingClientRect(); return [Math.round(r.width), Math.round(r.height)]; };
            return {
                scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                row: getComputedStyle(row).display,
                headers: [...document.querySelectorAll('#tournamentList thead th')].filter((th) => getComputedStyle(th).display !== 'none').length,
                names: [...row.querySelectorAll('.rf-card-meta')].map((td) => getComputedStyle(td, '::before').content),
                checkAll: getComputedStyle(document.querySelector('#tournamentList thead td'), '::after').content,
                check: box(row.querySelector('input[type=checkbox]')),
                count: box(row.querySelector('.rf-list-count')),
            };
        });
        try {
            for (const width of [390, 1024]) {
                await admin.setViewportSize({ width, height: 900 });
                await admin.goto(url);
                const s = await state();
                assert(s.scroll <= 0, `${width}: page scrolls sideways by ${s.scroll} px`);
                assert(s.row !== 'table-row' && s.headers === 0, `${width}: not cards: ` + JSON.stringify(s));
                assert(JSON.stringify(s.names) === JSON.stringify(['"Forms "', '"Entries "', '"Created "', '"ID "']), `${width}: cell names ` + JSON.stringify(s.names));
                assert(s.checkAll === '"Check All Items"', `${width}: select-all label ` + s.checkAll);
                assert(s.check[0] >= 24 && s.check[1] >= 24 && s.count[0] >= 24 && s.count[1] >= 24, `${width}: targets ` + JSON.stringify(s));
            }
            const boxes = admin.locator('#tournamentList tbody input[type=checkbox]');
            await admin.locator('#tournamentList thead input[name=checkall-toggle]').check();
            assert(await boxes.count() > 1 && await admin.locator('#tournamentList tbody input[type=checkbox]:not(:checked)').count() === 0, 'select all did not tick every card');
            await admin.locator('#tournamentList thead input[name=checkall-toggle]').uncheck();
            await admin.setViewportSize({ width: 1440, height: 900 });
            await admin.goto(url);
            const wide = await state();
            assert(wide.row === 'table-row' && wide.headers === 6 && wide.scroll <= 0, 'at 1440 px the list is not the table: ' + JSON.stringify(wide));
            assert(await admin.locator('#tournamentList thead th').allInnerTexts().then((t) => t.map((x) => x.trim()).join('|')) === 'Title|Status|Forms|Entries|Created|ID', 'column names');
        } finally {
            await admin.setViewportSize(size);
        }
    });

    await test('admin: the page title in the header wraps between words, clear of the gear and the header buttons, without sideways scroll, with the menu open or folded; below 1400 px the buttons show icons and keep their names (Phase 10)', async () => {
        const size = admin.viewportSize();
        const long = 'Schedule Report: Elementary Team Registration Macomb County 2026';
        // The menu as this session left it, and as a new session has it (Atum remembers it per browser)
        const fctx = await browser.newContext();
        const fresh = await fctx.newPage();
        collectErrors(fresh, jsErrors);
        await fresh.goto(SITE + '/administrator/');
        await fresh.fill('#mod-login-username', process.env.ADMIN_USER);
        await fresh.fill('#mod-login-password', process.env.ADMIN_PASS);
        await Promise.all([fresh.waitForNavigation(), fresh.click('#btn-login-submit')]);
        const state = (p) => p.evaluate((text) => {
            const title = document.querySelector('.header .page-title');
            const node = [...title.childNodes].reverse().find((n) => n.nodeType === Node.TEXT_NODE && n.nodeValue.trim() !== '');
            node.nodeValue = ' ' + text;
            const range = document.createRange();
            const split = [];
            const cs = getComputedStyle(title);
            const room = title.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
            for (const m of node.nodeValue.matchAll(/\S+/g)) {
                range.setStart(node, m.index);
                range.setEnd(node, m.index + m[0].length);
                const rects = [...range.getClientRects()];
                const width = rects.reduce((w, r) => w + r.width, 0);
                // a word breaks only when it is wider than the title's whole line
                if (new Set(rects.map((r) => Math.round(r.top))).size > 1 && width <= room + 1) split.push(m[0]);
            }
            range.selectNodeContents(node);
            const words = range.getBoundingClientRect();
            const shown = (el) => el && getComputedStyle(el).display !== 'none' && el.getBoundingClientRect().width > 0;
            const gear = document.querySelector('.toggler-toolbar');
            const items = document.querySelector('.header-items');
            const inRow = items && getComputedStyle(items).position !== 'fixed';
            // the words of the header's buttons (the menu of more items is hidden, so it counts none)
            const labels = [...document.querySelectorAll('.header-items :is(a, button) > .header-item-text')]
                .filter((el) => el.textContent.trim() !== '' && !el.closest('.header-more'));
            return {
                scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                split,
                words: [Math.round(words.left), Math.round(words.right)],
                logo: Math.round(document.querySelector('.header .logo').getBoundingClientRect().width),
                gear: shown(gear) ? Math.round(gear.getBoundingClientRect().left) : null,
                clearOfGear: !shown(gear) || words.right <= gear.getBoundingClientRect().left,
                clearOfItems: !inRow || words.right <= items.getBoundingClientRect().left,
                labels: labels.length,
                labelsShown: labels.filter((el) => el.getBoundingClientRect().width > 1).length,
            };
        }, long);
        try {
            for (const [who, p] of [['this session', admin], ['a new session', fresh]]) {
                for (const width of [320, 390, 768, 1024, 1440]) {
                    await p.setViewportSize({ width, height: 800 });
                    await p.goto(`${SITE}/administrator/index.php?option=com_regforms&view=tournaments`);
                    // Atum folds its menu away after load on narrow screens, and its logo shrinks in a 0.3 s transition:
                    // measure once the page has settled
                    await p.waitForFunction(() => document.querySelector('.header .logo').getAnimations().length === 0
                        && document.documentElement.scrollWidth <= document.documentElement.clientWidth, null, { timeout: 3000 }).catch(() => {});
                    const s = await state(p);
                    const at = `${who}, ${width}`;
                    assert(s.scroll <= 0, `${at}: page scrolls sideways by ${s.scroll} px`);
                    assert(s.split.length === 0, `${at}: words broken across lines: ` + s.split.join(', '));
                    assert(s.clearOfGear && s.clearOfItems, `${at}: title under a header button: ` + JSON.stringify(s));
                    assert(s.logo >= 40, `${at}: the Joomla logo is squeezed to ${s.logo} px`);
                    if (width >= 768) {
                        assert(s.labels > 0 && s.labelsShown === (width >= 1400 ? s.labels : 0), `${at}: header button words ` + JSON.stringify(s));
                    }
                }
            }
        } finally {
            await admin.setViewportSize(size);
            await fctx.close();
        }
    });

    await test('admin: status help lists every status; Hidden saves and its list badge explains it', async () => {
        try {
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=tournament.edit&id=${f.t_closed}`);
            const help = admin.locator('#statusHelp li');
            assert(await help.count() === 4, 'status help items: ' + await help.count());
            assert(/Hidden: Gone from the site for everyone/.test(await help.nth(3).innerText()), 'Hidden help text wrong');
            await admin.selectOption('#jform_status', 'hidden');
            // moving to Hidden shows the save-impact dialog first
            await admin.evaluate(() => { Joomla.submitbutton('tournament.save'); });   // returns a promise that waits for the dialog
            await Promise.all([admin.waitForNavigation(), admin.locator('#saveImpactDialog[open] #saveImpactConfirm').click()]);
            // The list leaves it out (N29) until "Show hidden tournaments" is on
            const row = admin.locator('tr', { has: admin.locator(`a[href*="task=tournament.edit&id=${f.t_closed}"]`) });
            assert(await row.count() === 0 && await admin.locator('#showHiddenTournaments').isVisible(), 'hidden tournament listed with the switch off');
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=tournaments&show_hidden=1`);
            const badge = row.locator('span.badge.rf-hidden');
            assert(await badge.innerText() === 'Hidden', 'list badge: ' + await row.locator('span.badge').first().innerText());
            assert(/^Gone from the site for everyone/.test(await badge.getAttribute('title') || ''), 'badge tooltip: ' + await badge.getAttribute('title'));
        } finally {
            setStatus('it-closed', 'closed');
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=tournaments&show_hidden=0`);
        }
    });

    await test('admin: test entries are flagged; Delete lists what goes and removes the whole tree', async () => {
        assert(testTeamUuid, 'no test team from the draft test-mode test');
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${f.t}`);
        const row = admin.locator(`tr.submission-row[data-uuid="${testTeamUuid}"]`);
        assert(await row.locator('.regforms-test-badge').count() === 1, 'Test badge missing on the test team');
        assert(await admin.locator(`tr.submission-row[data-uuid="${rootUuid}"] .regforms-test-badge`).count() === 0, 'real team flagged as test');
        // The panel: the entry's Test chip, and its students carry it too
        await openEntry(admin, row);
        assert(await admin.locator('#entryPanelEyebrow .regforms-test-badge').count() === 1, 'no Test chip in the panel head');
        await admin.locator('#entryPanel table[data-kind="sub-form"] .regforms-test-badge').first().waitFor({ timeout: 10000 });

        // Delete names the entry (P41) and lists what goes
        await admin.locator('#entryPanel .rf-entry-actions .delete-entry-btn').click();
        const body = admin.locator('#deleteDialogBody .delete-summary');
        await body.waitFor({ timeout: 10000 });
        const summary = await body.innerText();
        assert(/1 × Team Registration/.test(summary) && /1 × Student/.test(summary) && /1 × Self Schedule/.test(summary), 'delete summary: ' + summary);
        const named = await admin.locator('#deleteDialogTitle').innerText();
        assert(/^Delete (.+ )?“.+”\?$/.test(named) && (await admin.locator('#deleteDialogBody p').first().innerText()).includes(named.slice(7, -1)), 'delete dialog does not name the entry: ' + named);
        await Promise.all([admin.waitForNavigation(), admin.click('#deleteDialogConfirm')]);
        assert(await admin.locator(`tr.submission-row[data-uuid="${testTeamUuid}"]`).count() === 0, 'test team still listed after delete');
    });

    await test('admin: Delete test entries toolbar button removes a draft\'s test entries', async () => {
        const mctx = await browser.newContext();
        const mgr = await mctx.newPage();
        collectErrors(mgr, jsErrors);
        await mgr.goto(SITE + '/component/users/login');
        await mgr.fill('#username', process.env.ADMIN_USER);
        await mgr.fill('#password', process.env.ADMIN_PASS);
        await Promise.all([mgr.waitForNavigation(), mgr.click('#com-users-login__form button[type="submit"]')]);
        await mgr.goto(SITE + '/registration/it-draft');
        await mgr.fill('#primary-q0', 'Toolbar Cleanup');
        await mgr.click('#addSubFormBtn_' + f.draft_student);
        await mgr.fill(`#sf${f.draft_student}_1-q0`, 'Cleanup Kid');
        if (process.env.CAPTCHA_PLUGIN) await mgr.fill('#regformsCaptchaContainer input', 'pass');
        await mgr.click('#submitBtn');
        await confirmDialog(mgr);
        await waitForSummary(mgr);
        await mctx.close();

        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=tournament.edit&id=${f.t_draft}`);
        const btn = admin.locator('joomla-toolbar-button#toolbar-delete-test-entries button, #toolbar-delete-test-entries button').first();
        assert(/Delete \d+ test entr/.test(await btn.innerText()), 'toolbar button: ' + await btn.innerText());
        // Joomla 5 confirms in its own <joomla-dialog>, not window.confirm
        await btn.click();
        const yes = admin.locator('joomla-dialog.joomla-dialog-confirm [data-button-ok]');
        await yes.waitFor({ timeout: 10000 });
        assert(/Delete all \d+ test entries|Delete the 1 test entry/.test(await admin.locator('joomla-dialog .joomla-dialog-body').innerText()), 'confirm text wrong');
        await Promise.all([admin.waitForNavigation(), yes.click()]);
        assert(/test entr(y|ies) deleted/.test(await admin.locator('#system-message-container').innerText()), 'no deleted message');
        assert(await admin.locator('#toolbar-delete-test-entries').count() === 0, 'button still shown with no test entries left');
        await admin.locator('#toolbar-cancel button').click();
    });

    await test('admin: the side panel opens a linked entry (breadcrumbs under the title, the head keeps its height); its Open summary page links to the linked entry\'s summary', async () => {
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${f.t}`);
        await openEntry(admin, admin.locator(`tr.submission-row[data-uuid="${rootUuid}"]`));
        const head = await admin.locator('.rf-entry-panel-head').boundingBox();
        assert(await admin.locator('#entryPanelCrumbs li').count() === 0, 'breadcrumbs on a division entry');
        const linked = admin.locator('#entryPanel table[data-kind="linked"] tr[data-submission-id]:not([data-submission-id=""])').first();
        await openInPanel(admin, await linked.getAttribute('data-submission-id'));
        const head2 = await admin.locator('.rf-entry-panel-head').boundingBox();
        assert(Math.abs(head2.height - head.height) < 1, `the head changed height: ${head.height} -> ${head2.height}`);
        assert(await admin.locator('#entryPanelCrumbs li').count() === 2 && (await admin.locator('#entryPanelEyebrow').innerText()).startsWith('Linked to'), 'crumbs / eyebrow');
        const link = admin.locator('#entryPanel .rf-entry-actions a', { hasText: 'Open summary page' });
        const href = await link.getAttribute('href');
        const m = /\/registration\/it-open\?edit=([0-9a-f-]{36})$/.exec(href || '');
        assert(m && m[1] !== rootUuid, 'summary href wrong: ' + href);
        assert(await link.getAttribute('target') === '_blank', 'Open summary page does not open a new tab');
        // The first crumb goes back to the team
        await admin.locator('#entryPanelCrumbs [data-entry-id]').first().click();
        await admin.waitForFunction(() => document.querySelectorAll('#entryPanelCrumbs li').length === 0, null, { timeout: 10000 });
        await admin.keyboard.press('Escape');
        assert(await admin.locator('#entryPanel').isHidden() && !new URL(admin.url()).hash.includes('entry='), 'Escape did not close the panel');
    });

    await test('self-schedule timeline fits its content: no vertical scrollbar, last lane visible (real scrollbars)', async () => {
        // Playwright hides scrollbars by default; the bug only exists with real ones.
        // It shows when the widget is BUILT with a horizontal scrollbar present (a resize re-measures correctly).
        const sb = await chromium.launch({ ignoreDefaultArgs: ['--hide-scrollbars'] });
        const measure = (p) => p.evaluate(() => [...document.querySelectorAll('.schedule-container')].map((c) => {
            const sc = c.querySelector('.scheduler_white_scrollable');
            const slotBottom = Math.max(...[...c.querySelectorAll('.dp-evt-slot')].map((e) => e.getBoundingClientRect().bottom));
            const r = sc.getBoundingClientRect();
            const hBar = sc.offsetHeight - sc.clientHeight;
            return {
                overflow: sc.scrollHeight - sc.clientHeight,
                vBar: sc.offsetWidth - sc.clientWidth,
                hidden: Math.round(slotBottom - (r.bottom - hBar)),
                hasHBar: sc.scrollWidth > sc.clientWidth,
                slack: sc.offsetHeight - hBar - sc.scrollHeight,
            };
        }));
        const check = (ms, what) => ms.forEach((m) => assert(m.overflow <= 0 && m.vBar === 0 && m.hidden <= 0, `${what}: ${JSON.stringify(m)}`));
        try {
            // [form, label, widths to resize through afterwards]
            for (const [form, label, resizes] of [[f.dense, 'dense', [600]], [f.dense_narrow, 'dense-narrow', [1060, 390, 1060]], [f.sched, 'plain', []]]) {
                for (const startWidth of [390, 1060]) {
                    const sctx = await sb.newContext({ viewport: { width: startWidth, height: 900 } });
                    const sp = await sctx.newPage();
                    await sp.goto(`${SITE}/registration/it-open?linked_to=${f.passing_team_uuid}&form=${form}`);
                    await sp.locator('.schedule-container .dp-evt-slot').first().waitFor({ timeout: 15000 });
                    await sp.waitForTimeout(400);
                    const built = await measure(sp);
                    if (label === 'dense' || (label === 'dense-narrow' && startWidth === 390)) {
                        assert(built.some((m) => m.hasHBar), `${label} built at ${startWidth}px has no horizontal scrollbar (test would prove nothing)`);
                    }
                    check(built, `${label} built at ${startWidth}px`);
                    // the scrollbar comes and goes with the width: no clipping, and no blank gap once it is gone
                    for (const width of resizes) {
                        await sp.setViewportSize({ width, height: 900 });
                        await sp.waitForTimeout(500);
                        const ms = await measure(sp);
                        check(ms, `${label} resized from ${startWidth}px to ${width}px`);
                        ms.forEach((m) => assert(m.hasHBar || m.slack <= 1, `${label} at ${width}px: gap under the grid ${JSON.stringify(m)}`));
                    }
                    await sctx.close();
                }
            }
        } finally {
            await sb.close();
        }
    });

    await test('self-schedule colours come from vars.css tokens and follow the dark theme', async () => {
        const src = require('fs').readFileSync(path.join(__dirname, '../../media/js/schedule-timeline.js'), 'utf8');
        assert(!/#[0-9a-fA-F]{3,8}\b|rgba?\(/.test(src), 'schedule-timeline.js still contains a colour literal');
        // state -> background token, from SLOT_CONFIG
        const slotTokens = Object.fromEntries([...src.matchAll(/^\s*(\w+):\s*\{.*tokens: \['(--[\w-]+)'/gm)].map((m) => [m[1], m[2]]));
        const read = async (theme) => {
            const tctx = await browser.newContext({ viewport: { width: 1060, height: 900 } });
            await tctx.addInitScript((t) => {
                if (t !== 'dark') return;
                const set = () => document.documentElement.setAttribute('data-bs-theme', 'dark');
                if (document.documentElement) set();
                else new MutationObserver((_, o) => { if (document.documentElement) { set(); o.disconnect(); } }).observe(document, { childList: true });
            }, theme);
            const tp = await tctx.newPage();
            await tp.goto(`${SITE}/registration/it-open?linked_to=${f.passing_team_uuid}&form=${f.passing}`);
            await tp.locator('.schedule-container .dp-evt-slot--passing').first().waitFor({ timeout: 15000 });
            const out = await tp.evaluate((slotTokens) => {
                const token = (v) => {
                    const d = document.createElement('div');
                    d.style.background = `var(${v})`;
                    document.body.append(d);
                    const c = getComputedStyle(d).backgroundColor;
                    d.remove();
                    return c;
                };
                const bg = (el) => getComputedStyle(el).backgroundColor;
                const inner = (cls) => bg(document.querySelector(`.${cls} .scheduler_white_event_inner`));
                const busy = [...document.querySelectorAll('.scheduler_white_event_inner')].find((e) => e.textContent.trim() === 'WA' && bg(e) !== 'rgba(0, 0, 0, 0)');
                const selectHeader = [...document.querySelectorAll('.scheduler_white_rowheader_inner')].find((e) => e.textContent.trim() === 'Select');
                return {
                    html: document.documentElement.getAttribute('data-bs-theme'),
                    open: [inner('dp-evt-slot--open'), token('--rf-accent-light')],
                    passing: [inner('dp-evt-slot--passing'), token('--rf-schedule-passing-slot-bg')],
                    busy: [bg(busy), token('--rf-schedule-blocked')],
                    selectRow: [selectHeader.parentElement.style.backgroundColor, token('--rf-schedule-select-row-bg')],
                    swatch: [bg(document.querySelector('.dp-schedule-legend-swatch')), token('--rf-schedule-full')],
                    // every legend swatch: [state, its colour, its SLOT_CONFIG token's colour]
                    swatches: [...document.querySelectorAll('.dp-schedule-legend-swatch')].map((el) => {
                        const state = [...el.classList].find((c) => c.startsWith('dp-schedule-legend-swatch--')).slice(27);
                        return [state, bg(el), token(slotTokens[state])];
                    }),
                };
            }, slotTokens);
            await tctx.close();
            return out;
        };
        const light = await read('light');
        const dark = await read('dark');
        assert(dark.html === 'dark' && light.html === null, 'theme attribute not applied');
        for (const [name, theme] of [['light', light], ['dark', dark]]) {
            for (const k of ['open', 'passing', 'busy', 'selectRow', 'swatch']) {
                assert(theme[k][0] === theme[k][1], `${name} ${k}: widget uses ${theme[k][0]}, token is ${theme[k][1]}`);
            }
            assert(theme.swatches.length >= 5, `${name}: legend has ${theme.swatches.length} swatches`);
            for (const [state, colour, expected] of theme.swatches) {
                assert(colour === expected, `${name} legend swatch ${state}: ${colour}, token is ${expected}`);
            }
        }
        assert(light.open[0] !== dark.open[0] && light.passing[0] !== dark.passing[0] && light.selectRow[0] !== dark.selectRow[0], 'dark theme looks like light');
    });

    await test('summary tables and loading screen use vars.css tokens in light and dark', async () => {
        for (const theme of ['light', 'dark']) {
            const tctx = await browser.newContext();
            await tctx.addInitScript((t) => {
                if (t !== 'dark') return;
                const set = () => document.documentElement.setAttribute('data-bs-theme', 'dark');
                if (document.documentElement) set();
                else new MutationObserver((_, o) => { if (document.documentElement) { set(); o.disconnect(); } }).observe(document, { childList: true });
            }, theme);
            const tp = await tctx.newPage();
            await tp.goto(SITE + '/registration/it-open?edit=' + rootUuid);
            await tp.waitForSelector('.com-regforms-summary table thead th');
            const r = await tp.evaluate(() => {
                const token = (v, prop) => {
                    const d = document.createElement('div');
                    d.style[prop] = `var(${v})`;
                    document.body.append(d);
                    const c = getComputedStyle(d)[prop];
                    d.remove();
                    return c;
                };
                const th = document.querySelector('.com-regforms-summary thead th');
                RegForms.Dialogs.loadingScreen.setLoading(true, 'Working');
                const text = document.querySelector('.loadingText');
                return {
                    head: [getComputedStyle(th).backgroundColor, token('--rf-accent', 'backgroundColor')],
                    headText: [getComputedStyle(th).color, token('--rf-text-white', 'color')],
                    loadText: [getComputedStyle(text).color, token('--rf-text', 'color')],
                    loadBox: [getComputedStyle(text).backgroundColor, token('--rf-bg', 'backgroundColor')],
                    rosterCss: !!document.querySelector('link[href*="roster"]'),
                };
            });
            await tctx.close();
            for (const k of ['head', 'headText', 'loadText', 'loadBox']) {
                assert(r[k][0] === r[k][1], `${theme} ${k}: ${r[k][0]} is not its token ${r[k][1]}`);
            }
            assert(r.loadText[0] !== r.loadBox[0], `${theme}: loading text is the same colour as its box`);
            assert(!r.rosterCss, 'roster stylesheet still loaded');
        }
    });

    await test('admin: placeholder buttons are labelled without the form code; the exact placeholder is in the tooltip and is what gets inserted and copied', async () => {
        await ctx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: SITE });
        const json = JSON.stringify;
        const buttons = () => admin.$$eval('.placeholder-btn', (bs) => bs.map((b) => ({
            label: b.textContent.trim(), ph: b.dataset.placeholder, title: b.title,
            section: b.closest('fieldset').querySelector('legend').textContent.replace(/\s+/g, ' ').trim(),
        })));
        const firstLine = (ph) => ph.split('\n')[0];

        // New template on Permission Slip: Attached to = Student, Further up = Team
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=emailtemplate.add&form_definition_id=${f.permission}`);
        await admin.waitForSelector('.placeholder-copy-btn');
        let bs = await buttons();
        const inherited = bs.filter((b) => /^(Attached to:|Further up:)/.test(b.section));
        assert(inherited.some((b) => b.section.startsWith('Attached to:')) && inherited.some((b) => b.section.startsWith('Further up:')), 'parent/ancestor sections missing: ' + json([...new Set(bs.map((b) => b.section))]));
        for (const b of inherited) {
            assert(!b.label.includes(':'), `${b.section}: label "${b.label}" still carries the form code`);
            assert(b.title.startsWith(firstLine(b.ph)), `${b.section}: title "${b.title}" does not start with ${firstLine(b.ph)}`);
        }
        const coachEmail = inherited.find((b) => b.ph === '[[team:coach-email]]');
        assert(coachEmail && coachEmail.label === 'coach-email' && coachEmail.section.startsWith('Further up:'), 'ancestor field button: ' + json(coachEmail));
        assert(inherited.filter((b) => b.ph.startsWith('[[#list:')).every((b) => b.label === '#list'), 'ancestor #list labels: ' + json(inherited.filter((b) => b.ph.startsWith('[[#list:'))));
        // insert and copy still use the full placeholder
        await admin.fill('#jform_subject', '');
        await admin.click('#jform_subject');
        await admin.locator('.placeholder-btn[data-placeholder="[[team:coach-email]]"]').click();
        assert(await admin.inputValue('#jform_subject') === '[[team:coach-email]]', 'inserted: ' + await admin.inputValue('#jform_subject'));
        await admin.locator('.placeholder-btn[data-placeholder="[[team:coach-email]]"] + .placeholder-copy-btn').click();
        assert(await admin.evaluate(() => navigator.clipboard.readText()) === '[[team:coach-email]]', 'copied text wrong');
        await toolbar('emailtemplate.cancel');

        // Team template: own #list, child #table/#each drop the code; #linkedFormURL keeps it; every title starts with the placeholder
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=emailtemplate.edit&id=${f.tpl_team_edit}&form_definition_id=${f.team}`);
        await admin.waitForSelector('.placeholder-copy-btn');
        bs = await buttons();
        for (const b of bs) {
            assert(b.title.startsWith(firstLine(b.ph)), `title "${b.title}" does not start with ${firstLine(b.ph)}`);
        }
        const labelsOf = (prefix) => [...new Set(bs.filter((b) => b.ph.startsWith(prefix)).map((b) => b.label))];
        assert(json(labelsOf('[[#list:')) === '["#list"]', '#list labels ' + json(labelsOf('[[#list:')));
        assert(json(labelsOf('[[#table:')) === '["#table"]', '#table labels ' + json(labelsOf('[[#table:')));
        assert(json(labelsOf('[[#each:')) === '["#each"]', '#each labels ' + json(labelsOf('[[#each:')));
        const linked = bs.filter((b) => b.ph.startsWith('[[#linkedFormURL:'));
        assert(linked.length >= 2 && linked.every((b) => b.label === b.ph.slice(2, -2)), '#linkedFormURL labels changed: ' + json(linked));
        await toolbar('emailtemplate.cancel');
    });

    await test('admin: email template placeholders have a copy button; clicking the placeholder still inserts it', async () => {
        await ctx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: SITE });
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=emailtemplate.edit&id=${f.tpl_team_edit}&form_definition_id=${f.team}`);
        await admin.waitForSelector('.placeholder-copy-btn');
        const counts = await admin.evaluate(() => ({
            insert: document.querySelectorAll('.placeholder-btn').length,
            copy: document.querySelectorAll('.placeholder-copy-btn').length,
            paired: document.querySelectorAll('.placeholder-group > .placeholder-btn + .placeholder-copy-btn').length,
        }));
        assert(counts.insert > 5 && counts.copy === counts.insert && counts.paired === counts.insert, 'copy buttons: ' + JSON.stringify(counts));
        // a placeholder whose text has line breaks ([[#each:...]]) is copied intact
        for (const sel of ['.placeholder-btn[data-placeholder="[[team-number]]"]', '.placeholder-btn[data-placeholder^="[[#each:"]']) {
            const insertBtn = admin.locator(sel).first();
            const want = await insertBtn.getAttribute('data-placeholder');
            const copyBtn = insertBtn.locator('xpath=following-sibling::button[contains(@class,"placeholder-copy-btn")]');
            await copyBtn.click();
            const copied = await admin.evaluate(() => navigator.clipboard.readText());
            assert(copied === want, `copied ${JSON.stringify(copied)}, expected ${JSON.stringify(want)}`);
            assert(await copyBtn.locator('.icon-check').count() === 1 && (await copyBtn.getAttribute('title')) === 'Copied', 'no Copied state after copying');
        }
        // insert-on-click is unchanged
        await admin.fill('#jform_subject', '');
        await admin.click('#jform_subject');
        await admin.locator('.placeholder-btn[data-placeholder="[[team-number]]"]').first().click();
        assert((await admin.inputValue('#jform_subject')).includes('[[team-number]]'), 'placeholder not inserted into the subject');
        await toolbar('emailtemplate.cancel');
    });

    await test('admin: submissions table - the ID column (no team field: the first question), a column per linked form; the side panel lists the students with their family form', async () => {
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${f.t_sort}`);
        const heads = (await admin.locator('#divisionSubmissionsTable thead th').allInnerTexts()).map((t) => t.trim());
        assert(heads.slice(0, 3).join(' | ') === 'Team Number | Sort Permission | Sort Travel' && heads[heads.length - 1] === 'Modified'
            && !heads.some((h) => ['Expand', 'Flags', 'Sub-forms', 'Created', 'Actions'].includes(h)), 'header order: ' + heads.join(' | '));
        // Team 10: one student without a permission slip (a count), its travel form (Submitted / Not submitted)
        const row = admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row', { has: admin.locator('.rf-entry-id', { hasText: /^10$/ }) });
        const cells = (await row.locator('td').allInnerTexts()).map((t) => t.trim());
        assert(cells[0] === '0 of 1 submitted' && cells[1] === 'Submitted', 'linked cells: ' + cells.slice(0, 2).join(' | '));
        await openEntry(admin, row);
        const kids = admin.locator('#entryPanel table[data-kind="sub-form"]');
        const nHeads = (await kids.locator('thead th').allInnerTexts()).map((t) => t.trim());
        assert(nHeads.slice(0, 3).join(' | ') === 'Student Name | Sort Permission | Modified', 'students header: ' + nHeads.join(' | '));
        assert((await kids.locator('tbody tr td').nth(1).innerText()).trim() === 'Not submitted', 'student permission cell');
        // Icon actions on the listed entries: Open, Open summary page, Delete
        const acts = await kids.locator('tbody tr').first().locator('.rf-sub-actions > *').evaluateAll((els) => els.map((e) => e.getAttribute('aria-label')));
        assert(acts.join(' | ') === 'Open | Open summary page | Delete entry', 'student actions: ' + acts.join(' | '));
        await admin.keyboard.press('Escape');
    });

    await test('admin: change history (#81) - the panel\'s Change history button only on changed entries; the dialog lists the changes; a changed answer is marked', async () => {
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${f.t_sort}`);
        const row = admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row', { has: admin.locator('.rf-entry-id', { hasText: /^10$/ }) });
        await openEntry(admin, row);
        await admin.locator('#entryPanel .history-btn').click();
        await admin.locator('#historyDialog[open] .rf-history-table tbody tr').first().waitFor({ timeout: 10000 });
        const cells = (await admin.locator('#historyDialog .rf-history-table tbody tr').first().locator('td').allInnerTexts()).map((t) => t.trim());
        assert(/^\d{1,2} \w{3} \d{4}, \d\d:\d\d$/.test(cells[0]) && cells[1] === 'Team Number' && cells[2] === '01' && cells[3] === '10' && cells[4] === 'Public edit link', 'root history row: ' + cells.join(' | '));
        await admin.locator('#historyDialogCloseBtn').click();
        // The student whose name changed
        const kid = admin.locator('#entryPanel table[data-kind="sub-form"] tbody tr', { has: admin.locator('.rf-sub-name', { hasText: /^Sorted Kid$/ }) });
        await openInPanel(admin, await kid.getAttribute('data-submission-id'));
        await admin.locator('#entryPanel .history-btn').click();
        await admin.locator('#historyDialog[open] .rf-history-table tbody tr').first().waitFor({ timeout: 10000 });
        const sub = (await admin.locator('#historyDialog .rf-history-table tbody tr').first().locator('td').allInnerTexts()).map((t) => t.trim());
        assert(sub[2] === 'Sorted Kidd' && sub[3] === 'Sorted Kid', 'sub-form history row: ' + sub.join(' | '));
        await admin.locator('#historyDialogCloseBtn').click();
        // The linked entry: its changed answer marked, its history (no answer before = dash)
        await admin.locator('#entryPanelCrumbs [data-entry-id]').first().click();
        await admin.waitForFunction(() => document.querySelectorAll('#entryPanelCrumbs li').length === 0, null, { timeout: 10000 });
        const linked = admin.locator('#entryPanel table[data-kind="linked"] tbody tr', { has: admin.locator('[data-entry-id]') }).first();
        await openInPanel(admin, await linked.getAttribute('data-submission-id'));
        assert(await admin.locator('#entryPanel .rf-entry-answers dt', { hasText: 'Bus Company' }).locator('.badge', { hasText: 'changed' }).count() === 1, 'no "changed" chip');
        await admin.locator('#entryPanel .history-btn', { hasText: 'Change history (1)' }).click();
        await admin.locator('#historyDialog[open] .rf-history-table tbody tr').first().waitFor({ timeout: 10000 });
        const lrow = (await admin.locator('#historyDialog .rf-history-table tbody tr').first().locator('td').allInnerTexts()).map((t) => t.trim());
        assert(lrow[2] === '\u2014' && lrow[3] === 'Blue Bird', 'linked history row: ' + lrow.join(' | '));
        await admin.locator('#historyDialogCloseBtn').click();
        await admin.keyboard.press('Escape');
    });

    await test('admin: submissions table sorts by header click (natural order, URL hash); the panel\'s row stays marked; the panel\'s tables sort too', async () => {
        const url = `${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${f.t_sort}`;
        await admin.goto(url);
        const teamCol = async () => (await admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row').evaluateAll(
            (rows) => rows.map((r) => r.cells[0].dataset.sort)));
        const original = await teamCol();
        assert(original.slice().sort().join() === ['', '10', '100', '9'].join(), 'unexpected rows: ' + original.join(','));
        const th = admin.locator('#divisionSubmissionsTable thead th', { hasText: 'Team Number' });
        await th.locator('.sort-btn').click();
        assert((await teamCol()).join() === '9,10,100,', 'ascending (natural, blank last): ' + (await teamCol()).join());
        assert(await th.getAttribute('aria-sort') === 'ascending', 'aria-sort not ascending');
        assert(new URL(admin.url()).hash === '#sort=0.asc', 'hash: ' + new URL(admin.url()).hash);
        await th.locator('.sort-btn').click();
        assert((await teamCol()).join() === '100,10,9,', 'descending (blank still last): ' + (await teamCol()).join());
        await th.locator('.sort-btn').click();
        assert((await teamCol()).join() === original.join() && new URL(admin.url()).hash === '', 'third click does not restore the original order');
        // A linked form's column sorts Not submitted before Submitted (ascending): 9 and blank have no travel form
        const linkedTh = admin.locator('#divisionSubmissionsTable thead th', { hasText: 'Sort Travel' });
        await linkedTh.locator('.sort-btn').click();
        const byLinked = (await teamCol());
        assert(byLinked.slice(0, 2).sort().join() === ',9' && byLinked.slice(2).sort().join() === '10,100', 'Sort Travel ascending: ' + byLinked.join(','));
        await linkedTh.locator('.sort-btn').click();
        const byLinkedDesc = (await teamCol());
        assert(byLinkedDesc.slice(0, 2).sort().join() === '10,100' && byLinkedDesc.slice(2).sort().join() === ',9', 'Sort Travel descending: ' + byLinkedDesc.join(','));
        // The row the panel shows stays marked while the table sorts; the panel stays
        await th.locator('.sort-btn').click();   // Team Number ascending: 9, 10, 100, blank
        await openEntry(admin, admin.locator('tr.submission-row', { has: admin.locator('.rf-entry-id', { hasText: /^10$/ }) }));
        await th.locator('.sort-btn').click();   // descending: 100, 10, 9, blank
        const marked = await admin.locator('#divisionSubmissionsTable > tbody > tr.rf-current').evaluateAll((rows) => rows.map((r) => r.cells[0].dataset.sort));
        assert(marked.join() === '10' && await admin.locator('#entryPanel').isVisible(), 'marked row: ' + marked.join());
        // The panel's student table sorts by its headers (not remembered)
        const names = () => admin.locator('#entryPanel table[data-kind="sub-form"] tbody tr .rf-sub-name').allInnerTexts();
        const before = await names();
        assert(before.join() === before.slice().sort((a, b) => a.localeCompare(b)).join(), 'students not by name at first: ' + before.join());
        const hash = new URL(admin.url()).hash;
        await admin.locator('#entryPanel table[data-kind="sub-form"] thead th', { hasText: 'Student Name' }).locator('.sort-btn').click();
        assert((await names()).join() === before.slice().reverse().join() || before.length < 2, 'student table descending: ' + (await names()).join());
        assert(new URL(admin.url()).hash === hash, 'the panel\'s sort went into the hash: ' + new URL(admin.url()).hash);
        await admin.keyboard.press('Escape');
        // The hash survives a reload
        await admin.goto(url + '#sort=0.desc');
        await admin.reload();
        assert((await teamCol()).join() === '100,10,9,', 'hash not applied on load: ' + (await teamCol()).join());
        assert(await admin.locator('#divisionSubmissionsTable thead th', { hasText: 'Team Number' }).getAttribute('aria-sort') === 'descending', 'aria-sort after reload');
    });

    await test('admin: Edited (N40) - chip on the team and on the student, the filter in the URL', async () => {
        const cli = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--overview-fixture', 'n40b', ...args]).toString();
        const x = JSON.parse(cli('edited'));
        try {
            const url = `${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`;
            await admin.goto(url);
            const rows = () => admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row:not(.regforms-hidden)[data-submission-id]').evaluateAll((rs) => rs.map((r) => Number(r.dataset.submissionId)));
            const chip = admin.locator(`#divisionSubmissionsTable > tbody > tr[data-submission-id="${x.alpha}"] th.rf-col-id .regforms-edited`);
            assert(await chip.innerText() === 'Edited' && /^Last edited by the family 2 Mar 2026/.test(await chip.getAttribute('title')), 'team chip');
            await moreFilters(admin);
            await admin.selectOption('#filterEdited', 'yes');
            assert((await rows()).join() === String(x.alpha) && new URL(admin.url()).hash.includes('edited=yes'), 'Edited: ' + (await rows()).join());
            await admin.selectOption('#filterEdited', 'no');
            assert(!(await rows()).includes(x.alpha) && (await rows()).length === 4, 'Not edited: ' + (await rows()).join());
            await admin.goto(url + '#edited=yes');
            await admin.reload();
            assert((await rows()).join() === String(x.alpha), 'from the hash: ' + (await rows()).join());
            assert((await admin.locator('#filterMoreCount').innerText()).trim() === '1', 'More filters does not count the active filter');
            await admin.click('#filterClear');
            assert(await admin.locator('#filterMoreCount').isHidden(), 'More filters count after Clear');
            // The student the family edited has its own chip in the side panel, the other one none
            await openEntry(admin, admin.locator(`#divisionSubmissionsTable > tbody > tr[data-submission-id="${x.alpha}"]`));
            await admin.locator(`#entryPanel tr[data-submission-id="${x.alpha_kid1}"] .regforms-edited`).waitFor({ timeout: 10000 });
            assert(await admin.locator(`#entryPanel tr[data-submission-id="${x.alpha_kid2}"] .regforms-edited`).count() === 0, 'unedited student marked');
            await admin.keyboard.press('Escape');
        } finally {
            cli('delete');
        }
    });

    await test('admin: Problems (N36) - collapsed panel, Show clears hiding filters and points at the row, Problem filter and card in the URL, Block clash on the student', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--block-clash-fixture', 'n36b'));
        try {
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`);
            const panel = admin.locator('#problemsPanel');
            assert(!(await panel.evaluate((d) => d.open)) && !(await admin.locator('#problemsTable').isVisible()), 'panel not collapsed');
            await admin.click('#problemsPanel > summary');
            assert(await admin.locator('#problemsTable tbody tr').count() === 1, 'panel rows');

            // A search that hides the row: Show clears it and points at the row
            await admin.fill('#filterSearch', 'nothing matches this');
            const row = admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row[data-problems]');
            assert(!(await row.isVisible()), 'search did not hide the row');
            await admin.locator('#problemsTable .problem-jump').click();
            await admin.waitForTimeout(600);
            assert(await row.isVisible() && await admin.inputValue('#filterSearch') === '', 'Show did not clear the filters');
            assert(await row.evaluate((tr) => tr.classList.contains('rf-row-target')), 'row not highlighted');
            const box = await row.boundingBox();
            assert(box.y >= 0 && box.y + box.height <= admin.viewportSize().height, 'row not in view');

            // The card's button: Any problem, in the URL; the filter by kind
            await admin.locator('#problemsStat .stat-filter-btn').click();
            assert(await admin.inputValue('#filterProblem') === 'any' && new URL(admin.url()).hash.includes('problem=any'), 'card button: ' + new URL(admin.url()).hash);
            assert(await admin.locator('#filterCount').innerText() === 'Showing 1 of 1', 'count: ' + await admin.locator('#filterCount').innerText());
            await moreFilters(admin);
            await admin.selectOption('#filterProblem', 'block-clash');
            assert(await row.isVisible(), 'kind filter hides the row');
            await admin.click('#filterClear');

            // The side panel: the team's problem in words; the student's own chip, and its problem in words
            await openEntry(admin, row);
            assert(/Block clash.*overlap for team 4701/s.test(await admin.locator('#entryPanel .rf-problem-line').first().innerText()), 'team problem line');
            const kid = admin.locator('#entryPanel table[data-kind="sub-form"] tbody tr').first();
            const title = await kid.locator('.regforms-block-clash').getAttribute('title');
            assert(/^“(Birds|Rockets)” \(.+\) and “(Birds|Rockets)” \(.+\) overlap for team 4701\.$/.test(title), 'student chip: ' + title);
            await openInPanel(admin, await kid.getAttribute('data-submission-id'));
            assert((await admin.locator('#entryPanel .rf-problem-line').innerText()).includes(title), 'student problem line');
            await admin.keyboard.press('Escape');
        } finally {
            run('--block-clash-fixture', 'n36b', 'delete');
        }
    });

    await test('admin: submissions table layout (N37, Phase 10) - open buttons in line in the pinned ID column, chips under the ID; the panel opens over the page and nothing in the table moves; a cut answer opens the panel at it (click and keyboard)', async () => {
        const cli = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--overview-fixture', 'n37b', ...args]).toString();
        const x = JSON.parse(cli());
        try {
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`);
            const rowOf = (id) => admin.locator(`#divisionSubmissionsTable > tbody > tr.submission-row[data-submission-id="${id}"]`);
            // The open button sits at the same place on every row, the test entry's included; the admin's square icon button
            const offsets = await admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row .rf-open-entry').evaluateAll(
                (btns) => btns.map((b) => Math.round(b.getBoundingClientRect().left - b.closest('th').getBoundingClientRect().left)));
            assert(new Set(offsets).size === 1, 'buttons not in line: ' + offsets.join(','));
            const size = await admin.locator('#divisionSubmissionsTable .rf-open-entry').first().boundingBox();
            assert(size.width >= 29 && Math.abs(size.width - size.height) < 0.5, 'open button: ' + JSON.stringify(size));
            assert(await rowOf(x.beta).locator('th.rf-col-id .rf-chips .regforms-test-badge').count() === 1, 'Test chip not under the ID');

            // Opening the panel moves nothing in the table
            // Positions in the page (a click may scroll the window; the layout is what must not change)
            const boxes = () => admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row').evaluateAll((rows) => rows.map((r) => { const b = r.getBoundingClientRect(); return [b.x + window.scrollX, b.y + window.scrollY, b.width, b.height].map(Math.round).join(); }));
            const before = await boxes();
            await openEntry(admin, rowOf(x.alpha));
            const after = await boxes();
            assert(after.join('|') === before.join('|'), 'the table moved when the panel opened: ' + before.map((b, i) => b === after[i] ? '' : `${i}: ${b} -> ${after[i]}`).filter(Boolean).join('; '));
            // Below the header and the toolbar, at the right
            const pos = await admin.evaluate(() => ({ panel: document.getElementById('entryPanel').getBoundingClientRect().toJSON(),
                toolbar: document.getElementById('subhead-container').getBoundingClientRect().bottom, vw: document.documentElement.clientWidth }));
            assert(Math.abs(pos.panel.top - pos.toolbar) <= 1 && Math.abs(pos.panel.right - pos.vw) <= 1, 'panel position: ' + JSON.stringify(pos));
            await admin.evaluate(() => window.scrollBy(0, 400));
            await admin.waitForTimeout(200);
            const pos2 = await admin.evaluate(() => [document.getElementById('entryPanel').getBoundingClientRect().top, document.getElementById('subhead-container').getBoundingClientRect().bottom]);
            assert(Math.abs(pos2[0] - pos2[1]) <= 1, 'the panel does not follow the toolbar: ' + pos2.join());
            await admin.evaluate(() => window.scrollTo(0, 0));
            await admin.keyboard.press('Escape');

            // Gamma's long note is cut (a button); a short answer is not
            const note = rowOf(x.gamma).locator('td.rf-answer.rf-cut > .rf-clamp');
            assert(await note.count() === 1 && await note.getAttribute('role') === 'button' && await note.getAttribute('tabindex') === '0', 'long note not marked cut');
            assert(await rowOf(x.gamma).locator('td.rf-answer.rf-cut').count() === 1, 'a short answer is marked cut');
            const box = await note.boundingBox();
            const lh = await note.evaluate((e) => parseFloat(getComputedStyle(e).lineHeight));
            assert(box.height <= 2 * lh + 1, `cut cell taller than 2 lines: ${box.height} (line ${lh})`);

            // Click: the panel opens at the note, in full and highlighted; every answer of the entry in form order
            await note.click();
            const target = admin.locator('#entryPanel .rf-answer-item.rf-answer-target');
            await target.waitFor({ timeout: 10000 });
            assert(await target.locator('dt').innerText() === 'Notes' && (await target.locator('dd').innerText()).endsWith('so early slots would help.'), 'target: ' + await target.innerText());
            const labels = await admin.locator('#entryPanel .rf-entry-answers dt').allInnerTexts();
            assert(labels.join(' | ') === 'Team Name | Size | Tags | Notes', 'answers: ' + labels.join(' | '));
            assert(await rowOf(x.gamma).locator('.rf-open-entry').getAttribute('aria-expanded') === 'true', 'aria-expanded');
            const dd = await target.locator('dd').boundingBox();
            const vp = admin.viewportSize();
            assert(dd.y >= 0 && dd.y + dd.height <= vp.height && dd.x >= 0 && dd.x + dd.width <= vp.width, 'answer off screen: ' + JSON.stringify(dd));

            // Keyboard: Enter on the cut note opens the panel at it again
            await admin.keyboard.press('Escape');
            await note.focus();
            await admin.keyboard.press('Enter');
            await admin.locator('#entryPanel .rf-answer-item.rf-answer-target').waitFor({ timeout: 10000 });

            // Headers: 3 lines at most, answer columns no narrower than 7rem
            const head = await admin.locator('#divisionSubmissionsTable thead th.rf-col-answer .rf-th-text').first().evaluate((e) => [getComputedStyle(e).webkitLineClamp, parseFloat(getComputedStyle(e).minWidth) / parseFloat(getComputedStyle(document.documentElement).fontSize)]);
            assert(head[0] === '3' && head[1] === 7, 'header clamp / width: ' + head.join(' '));
            await admin.keyboard.press('Escape');

            // A narrower window (still a table, not cards) scrolls the table sideways in its box: the ID column stays pinned
            await admin.setViewportSize({ width: 1100, height: vp.height });
            try {
                const scroller = admin.locator('.rf-sub-box');
                await scroller.evaluate((b) => { b.scrollLeft = b.scrollWidth; });
                await admin.waitForTimeout(200);
                assert(await scroller.evaluate((b) => b.scrollLeft) > 0, 'the table does not scroll at 1100 px: ' + JSON.stringify(await scroller.evaluate((b) => [b.scrollWidth, b.clientWidth])));
                const [sb, idb] = await Promise.all([scroller.boundingBox(), rowOf(x.alpha).locator('th.rf-col-id').boundingBox()]);
                assert(Math.abs(idb.x - sb.x) <= 2, `ID column not pinned: ${JSON.stringify(idb)} in ${JSON.stringify(sb)}`);
                assert(await admin.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), 'the page scrolls sideways');
            } finally {
                await admin.setViewportSize(vp);
            }

            // A student opens in the panel with its own answers
            await openEntry(admin, rowOf(x.alpha));
            const ann = admin.locator('#entryPanel table[data-kind="sub-form"] tbody tr', { has: admin.locator('.rf-sub-name', { hasText: /^Ann$/ }) });
            await openInPanel(admin, await ann.getAttribute('data-submission-id'));
            await admin.locator('#entryPanel .rf-entry-answers dt', { hasText: 'Student Name' }).waitFor({ timeout: 10000 });
            assert((await admin.locator('#entryPanelTitle').innerText()) === 'Ann' && (await admin.locator('#entryPanelCrumbs li').first().innerText()).trim() === 'Alpha', 'student title / crumb');
            await admin.keyboard.press('Escape');
        } finally {
            cli('delete');
        }
    });

    await test('admin: submissions with a team field - every team listed, filters (status, linked form, answer, test, search) in the URL, stat buttons, tabs', async () => {
        const cli = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--overview-fixture', 'browser', ...args]).toString();
        const x = JSON.parse(cli());
        try {
            const url = `${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`;
            await admin.goto(url);
            const shown = () => admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row:not(.regforms-hidden)').evaluateAll(
                (rows) => rows.map((r) => r.cells[0].dataset.sort + ':' + (r.dataset.status || '')));
            const count = async () => (await admin.locator('#filterCount').innerText()).trim();
            assert(await count() === 'Showing 7 of 7', 'initial: ' + await count());
            assert((await shown()).join() === 'Alpha:duplicate,Alpha:duplicate,Beta:not_registered,Beta:test,Gamma:registered,Delta:not_registered,Zeta:not_on_list',
                'rows: ' + (await shown()).join());

            await admin.selectOption('#filterStatus', 'not_registered');
            assert((await shown()).join() === 'Beta:not_registered,Delta:not_registered', 'status filter: ' + (await shown()).join());
            assert(new URL(admin.url()).hash === '#status=not_registered', 'hash: ' + new URL(admin.url()).hash);
            await admin.click('#filterClear');
            assert(await count() === 'Showing 7 of 7' && new URL(admin.url()).hash === '', 'Clear filters');

            // Linked form: Not submitted (rows with nothing to submit match neither), then test entries hidden (More filters)
            assert(await admin.locator(`#filterLinked${x.sched}`).isHidden(), 'More filters open at first');
            await moreFilters(admin);
            assert((await admin.locator(`#filterLinked${x.sched} option`).allInnerTexts()).join() === 'Any,Submitted,Not submitted', 'one-per-team wording');
            assert((await admin.locator(`#filterLinked${x.perm} option`).allInnerTexts()).join() === 'Any,All submitted,Not all submitted', 'several-per-team wording');
            await admin.selectOption(`#filterLinked${x.sched}`, 'missing');
            assert((await shown()).join() === 'Alpha:duplicate,Beta:test,Gamma:registered', 'schedule missing: ' + (await shown()).join());
            await admin.selectOption('#filterTest', 'hide');
            assert((await shown()).join() === 'Alpha:duplicate,Gamma:registered', 'test entries hidden: ' + (await shown()).join());
            await admin.click('#filterClear');

            // Answer: a Checkboxes question matches one of its choices; the answer list follows the question
            await admin.selectOption('#filterQuestion', String(x.f_tags));
            assert((await admin.locator('#filterAnswer option').allInnerTexts()).join() === 'Any answer,Red,Blue', 'answer choices');
            await admin.selectOption('#filterAnswer', 'Blue');
            assert((await shown()).join() === 'Alpha:duplicate,Beta:test', 'Tags = Blue: ' + (await shown()).join());
            await admin.selectOption('#filterQuestion', String(x.f_size));
            await admin.selectOption('#filterAnswer', 'Small');
            assert((await shown()).join() === 'Alpha:duplicate,Gamma:registered', 'Size = Small: ' + (await shown()).join());
            await admin.click('#filterClear');
            await admin.fill('#filterSearch', 'second alpha');
            assert((await shown()).join() === 'Alpha:duplicate' && await count() === 'Showing 1 of 7', 'search: ' + (await shown()).join());
            await admin.click('#filterClear');

            // A stat button sets the filters it stands for (test entries hidden, as the stats leave them out)
            await admin.locator(`#submissionStats [data-linked-form="${x.sched}"] .stat-filter-btn`).click();
            assert(await admin.inputValue(`#filterLinked${x.sched}`) === 'missing' && await admin.inputValue('#filterTest') === 'hide', 'stat button filters');
            assert((await shown()).length === 2, 'stat button rows: ' + (await shown()).join());
            // The hash brings the filters back on load (with the sort)
            await admin.goto(url + `#sort=0.desc&linked-${x.sched}=missing&test=hide`);
            await admin.reload();
            assert(await admin.inputValue(`#filterLinked${x.sched}`) === 'missing' && (await shown()).join() === 'Gamma:registered,Alpha:duplicate', 'from the hash: ' + (await shown()).join());
            await admin.click('#filterClear');

            // The side panel: the students with their family form's column; the panel stays while a filter hides its row
            const alpha = admin.locator(`#divisionSubmissionsTable tr[data-submission-id="${x.alpha}"]`);
            await openEntry(admin, alpha);
            assert((await admin.locator('#entryPanel table[data-kind="sub-form"] thead th').allInnerTexts()).map((t) => t.trim())[1] === 'Overview Permission', 'panel linked column');
            await admin.selectOption('#filterStatus', 'registered');
            assert(await admin.locator('#entryPanel').isVisible() && !(await alpha.isVisible()), 'panel / row after the filter');
            // The panel lies over the right of the page (the filter bar too at this width): close it to clear the filters
            await admin.keyboard.press('Escape');
            await admin.click('#filterClear');
            await openEntry(admin, alpha);
            // A reload keeps the entry the panel shows (#entry= in the URL)
            assert(new URL(admin.url()).hash.includes('entry=' + x.alpha), 'hash: ' + new URL(admin.url()).hash);
            await admin.reload();
            await admin.locator('#entryPanel .rf-entry-part').first().waitFor({ timeout: 10000 });
            assert((await admin.locator('#entryPanelTitle').innerText()) === 'Alpha', 'panel after reload');
            await admin.keyboard.press('Escape');

            // Tabs: one per root form
            await Promise.all([admin.waitForNavigation(), admin.locator('#divisionTabs a', { hasText: 'Overview Volunteer' }).click()]);
            assert(new URL(admin.url()).searchParams.get('root_form_id') === String(x.vol), 'tab URL: ' + admin.url());
            assert((await admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row').count()) === 1 && !(await admin.locator('#filterStatus').count()), 'volunteer tab');

            // The form editor: the Team field picker belongs to root forms
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formdefinition.edit&id=${x.team}`);
            assert(await admin.inputValue('#jform_team_field_id') === String(x.f_name), 'picker value');
            assert((await admin.locator('#jform_team_field_id option').allInnerTexts()).map((t) => t.trim()).join() === '— None —,Team Name,Size', 'picker offers one-choice questions only');
            // P11: the division has questions, so its type is fixed (the picker following a type change: the P10 test, on a new form)
            assert(await admin.locator('#formTypeFixed').isVisible() && await admin.locator('#teamFieldGroup').isVisible(), 'fixed division without its picker');
            await toolbar('formdefinition.cancel');
        } finally {
            cli('delete');
        }
    });

    await test('admin: reminders - from the stats card, ticks follow the emails and addresses, preview, send with results, then the Emails dialog', async () => {
        const cli = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--reminder-fixture', 'browser-rem', ...args]).toString();
        const x = JSON.parse(cli());
        // A fixed BCC on the invitation (N38): listed under To where someone is in To, not on a row without a To address
        execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--fixed-recipients', String(x.tpl_welcome), '', 'audit-rem@example.org']);
        try {
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`);
            await Promise.all([admin.waitForNavigation(), admin.locator(`#submissionStats [data-linked-form="${x.sched}"] .send-reminders-btn`).click()]);
            assert(new URL(admin.url()).searchParams.get('view') === 'reminders', 'not the reminders page: ' + admin.url());
            const row = (id) => admin.locator(`tr.reminder-row[data-entry-id="${id}"]`);
            const count = async () => (await admin.locator('#tickCount').innerText()).trim();

            // Second Alpha entry: no address, cannot be ticked; Gamma ticked with the on-submit email
            assert(await row(x.alpha2).locator('.row-tick').isDisabled() && /No address/.test(await row(x.alpha2).innerText()), 'no-address row');
            assert(await row(x.gamma).locator('.row-tick').isChecked() && (await row(x.gamma).locator('.reminder-subject').innerText()).trim() === 'Welcome Gamma', 'gamma row');
            assert(await count() === '1 entry ticked · 1 email', 'count: ' + await count());
            const toText = async (id) => (await row(id).locator('.reminder-to').innerText()).trim().replace(/\s+/g, ' ');
            assert(await toText(x.gamma) === 'g-browser-rem@example.org BCC audit-rem@example.org' && !/audit-rem/.test(await toText(x.alpha2)),
                'To / BCC cells: ' + JSON.stringify([await toText(x.gamma), await toText(x.alpha2)]));
            await admin.check(`#tpl${x.tpl_changed}`);
            await admin.check('#reminderPrefix');
            assert((await row(x.gamma).locator('.reminder-subject').innerText()).trim() === 'Reminder: Welcome Gamma\nReminder: Changed Gamma', 'two emails, prefixed');
            assert(await count() === '1 entry ticked · 2 emails', 'count with two emails: ' + await count());
            await admin.uncheck(`#tpl${x.tpl_changed}`);
            // The group's box ticks its rows; untick all leaves Send disabled
            await admin.click('#tickNone');
            assert(await admin.locator('#sendBtn').isDisabled(), 'Send enabled with nothing ticked');
            await row(x.gamma).locator('xpath=ancestor::tbody').locator('.group-tick').check();
            assert(await row(x.gamma).locator('.row-tick').isChecked(), 'group box');

            await admin.click('#previewBtn');
            await admin.locator('#previewSubject', { hasText: 'Reminder: Welcome Gamma' }).waitFor({ timeout: 10000 });
            assert((await admin.locator('#previewBcc').innerText()).trim() === 'audit-rem@example.org', 'preview BCC: ' + await admin.locator('#previewBcc').innerText());
            const srcdoc = await admin.locator('#previewFrame').getAttribute('srcdoc');
            assert(srcdoc.includes('linked_to=') && srcdoc.includes(`form=${x.sched}`), 'preview body: ' + srcdoc);
            assert((await admin.locator('#previewFrame').getAttribute('sandbox')) === '', 'preview frame not sandboxed');
            await admin.click('#previewDialogCloseBtn');

            await admin.click('#sendBtn');
            assert(/Send\s+1\s+email\s+to\s+1\s+entry/.test(await admin.locator('#sendDialogBody').innerText()), 'confirm text');
            await admin.click('#sendDialogConfirm');
            await admin.locator('#sendSummary:not(.regforms-hidden)').waitFor({ timeout: 20000 });
            assert(/1 sent/.test(await admin.locator('#sendSummary').innerText()), 'summary: ' + await admin.locator('#sendSummary').innerText());
            assert((await row(x.gamma).locator('.reminder-result').innerText()).trim() === 'Sent' && (await row(x.gamma).locator('.reminder-last').innerText()).trim() === 'Just now'
                && !(await row(x.gamma).locator('.row-tick').isChecked()), 'row after sending');

            // Reloaded: reminded today, so unticked; the Submissions page lists the email
            await admin.reload();
            assert(!(await row(x.gamma).locator('.row-tick').isChecked()), 'reminded today but ticked after reload');
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`);
            await openEntry(admin, admin.locator(`#divisionSubmissionsTable tr[data-submission-id="${x.gamma}"]`));
            await admin.locator('#entryPanel .emails-btn').click();
            await admin.locator('#emailsDialogBody table').waitFor({ timeout: 10000 });
            const cells = (await admin.locator('#emailsDialogBody tbody tr').first().locator('td').allInnerTexts()).map((t) => t.trim());
            assert(/^\d{1,2} \w{3} \d{4}, \d\d:\d\d$/.test(cells[0]), 'email date format: ' + cells[0]);
            // To: one line per address, with how it was sent (step 5)
            assert(cells[1] === 'Reminder' && cells[2] === 'Reminder: Welcome Gamma' && cells[3].replace(/\s+/g, ' ') === 'g-browser-rem@example.org audit-rem@example.org (BCC, fixed address)'
                && cells[4] === 'Sent', 'dialog: ' + cells.join(' | '));
            await admin.click('#emailsDialogCloseBtn');
            await admin.keyboard.press('Escape');
        } finally {
            cli('delete');
        }
    });

    await test('admin: Failures and bounces - chips by state (also on expanded rows), the Emails filter and card buttons, the per-address Emails dialog, values as text', async () => {
        const cli = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--reminder-fixture', 'browser-bv', ...args]).toString();
        const x = JSON.parse(cli('flags'));
        try {
            await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`);
            const chip = async (id) => (await admin.locator(`#divisionSubmissionsTable > tbody > tr[data-submission-id="${id}"] .regforms-email-flag`).innerText()).trim();
            const chipClass = async (id) => admin.locator(`#divisionSubmissionsTable > tbody > tr[data-submission-id="${id}"] .regforms-email-flag`).getAttribute('class');
            // Alpha: a failed email below it; Beta: failed, its notice failed too; Gamma: bounced, notified (amber)
            assert(await chip(x.alpha) === 'Email failed' && /rf-error/.test(await chipClass(x.alpha)), 'alpha: ' + await chip(x.alpha));
            assert(await chip(x.beta) === 'Notification failed' && /rf-error/.test(await chipClass(x.beta)), 'beta: ' + await chip(x.beta));
            assert(await chip(x.gamma) === 'Bounced · notified' && /rf-pending/.test(await chipClass(x.gamma)), 'gamma: ' + await chip(x.gamma));
            const title = await admin.locator(`#divisionSubmissionsTable > tbody > tr[data-submission-id="${x.gamma}"] .regforms-email-flag`).getAttribute('title');
            assert(title.includes('g-browser-bv@example.org: bounced') && title.includes('<img src=x onerror="window.__xss=1">') && !title.includes('org-browser-bv'),
                'gamma title: ' + title);

            // The card: entries, the tournament's own address, the filter buttons
            const card = (await admin.locator('#emailProblemsStat').innerText()).replace(/\s+/g, ' ');
            assert(/^Failures and bounces 3 entries/.test(card) && /org-browser-bv@example\.invalid/.test(card), 'card: ' + card);
            const visible = async () => (await admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row:not(.regforms-hidden)').evaluateAll((trs) => trs.map((tr) => Number(tr.dataset.submissionId)))).sort();
            await admin.locator('#emailProblemsStat .stat-filter-btn', { hasText: 'Notified (1)' }).click();
            assert(JSON.stringify(await visible()) === JSON.stringify([x.gamma]) && await admin.inputValue('#filterEmail') === 'notified', 'Notified button: ' + JSON.stringify(await visible()));
            await moreFilters(admin);
            await admin.selectOption('#filterEmail', 'not-notified');
            assert(JSON.stringify(await visible()) === JSON.stringify([x.alpha, x.beta].sort()), 'Not notified: ' + JSON.stringify(await visible()));
            await admin.selectOption('#filterEmail', 'failed');
            assert(JSON.stringify(await visible()) === JSON.stringify([x.alpha, x.beta].sort()), 'Failed: ' + JSON.stringify(await visible()));
            await admin.selectOption('#filterEmail', 'bounced');
            assert(JSON.stringify(await visible()) === JSON.stringify([x.gamma]) && new URL(admin.url()).hash.includes('email=bounced'), 'Bounced: ' + admin.url());
            await admin.click('#filterClear');

            // The side panel: the student's own chip comes from the page script
            await openEntry(admin, admin.locator(`#divisionSubmissionsTable > tbody > tr[data-submission-id="${x.alpha}"]`));
            const kid = admin.locator(`#entryPanel tr[data-submission-id="${x.alpha_kid2}"] .regforms-email-flag`);
            await kid.waitFor({ timeout: 10000 });
            assert((await kid.innerText()).trim() === 'Email failed' && /rf-error/.test(await kid.getAttribute('class')), 'expanded row chip');

            // The Emails dialog: per address, how it was sent, its bounce and notice; the notice names its email; text stays text
            await admin.evaluate(() => { window.__xss = 0; });
            await openEntry(admin, admin.locator(`#divisionSubmissionsTable > tbody > tr[data-submission-id="${x.gamma}"]`));
            await admin.locator('#entryPanel .emails-btn').click();
            await admin.locator('#emailsDialogBody table').waitFor({ timeout: 10000 });
            const rows = await admin.locator('#emailsDialogBody tbody tr').evaluateAll((trs) => trs.map((tr) => Array.from(tr.cells, (td) => td.innerText.replace(/\s+/g, ' ').trim())));
            const notice = rows.find((r) => r[1] === 'Failure notice');
            assert(notice && notice[2] === 'Email not delivered: Thanks browser-bv About: Thanks browser-bv' && notice[3] === 'org-browser-bv@example.org (fixed address)', 'notice row: ' + JSON.stringify(notice));
            const sent = rows.find((r) => r[1] === 'Submitted');
            assert(sent && sent[3].startsWith('g-browser-bv@example.org Bounced · notified') && sent[3].includes('<img src=x onerror="window.__xss=1"> "550 5.1.1" no such user · notice sent')
                && sent[3].includes('org-browser-bv@example.invalid (fixed address) Bounced') && sent[3].includes('not notified: a tournament address'), 'sent row: ' + JSON.stringify(sent));
            assert(await admin.evaluate(() => window.__xss) === 0 && await admin.locator('#emailsDialogBody img').count() === 0, 'markup in a bounce reason ran');
            await admin.click('#emailsDialogCloseBtn');
            await openEntry(admin, admin.locator(`#divisionSubmissionsTable > tbody > tr[data-submission-id="${x.beta}"]`));
            await admin.locator('#entryPanel .emails-btn').click();
            await admin.locator('#emailsDialogBody table').waitFor({ timeout: 10000 });
            const failed = (await admin.locator('#emailsDialogBody tbody tr').first().locator('td').nth(4).innerText()).replace(/\s+/g, ' ').trim();
            assert(failed === 'Failed The email could not be sent. (ref 0001) The notice could not be sent', 'failed row: ' + failed);
            await admin.click('#emailsDialogCloseBtn');
            await admin.keyboard.press('Escape');
        } finally {
            cli('delete');
        }
    });

    await test('vars.css leaves the host template\'s variables alone (Atum admin, Cassiopeia site; light and dark)', async () => {
        const src = require('fs').readFileSync(path.join(__dirname, '../../media/css/vars.css'), 'utf8');
        const declared = [...src.matchAll(/(?<![\w-])(--[A-Za-z][\w-]*)\s*:/g)].map((m) => m[1]);
        // the names a host template could read if our prefix were missing
        const bare = [...new Set(declared.map((n) => n.replace(/^--rf-/, '--')))];
        const probe = (names) => {
            const html = document.documentElement;
            const initial = html.getAttribute('data-bs-theme');
            const samples = ['btn btn-success', 'btn btn-danger', 'btn btn-outline-danger', 'badge bg-success', 'badge bg-danger', 'badge bg-warning'];
            const host = document.querySelector('#content, main') || document.body;
            const read = () => {
                const out = {};
                for (const theme of ['light', 'dark']) {
                    html.setAttribute('data-bs-theme', theme);
                    const root = getComputedStyle(html);
                    for (const n of names) out[`${theme} ${n}`] = root.getPropertyValue(n).trim();
                    for (const cls of samples) {
                        const el = document.createElement('span');
                        el.className = cls;
                        el.textContent = 'x';
                        host.append(el);
                        const s = getComputedStyle(el);
                        out[`${theme} .${cls.replace(/ /g, '.')}`] = [s.color, s.backgroundColor, s.borderTopColor].join(' / ');
                        el.remove();
                    }
                }
                return out;
            };
            const links = [...document.querySelectorAll('link[rel="stylesheet"][href*="com_regforms/css/vars"]')];
            if (!links.length) return { error: 'vars.css is not loaded on ' + location.href };
            const withVars = read();
            links.forEach((l) => l.remove());
            const without = read();
            if (initial === null) html.removeAttribute('data-bs-theme'); else html.setAttribute('data-bs-theme', initial);
            // rendered buttons/badges first, they are what a user sees
            return { diff: Object.keys(withVars).filter((k) => withVars[k] !== without[k]).sort((x, y) => y.includes(' .') - x.includes(' .')).map((k) => `${k}: ${without[k] || '(unset)'} -> ${withVars[k]}`) };
        };
        const problems = [];
        for (const [where, pg, url] of [
            ['admin', admin, `${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${f.t_sort}`],
            ['site', page, `${SITE}/registration/it-open`],
        ]) {
            await pg.goto(url);
            const r = await pg.evaluate(probe, bare);
            if (r.error) problems.push(r.error);
            else if (r.diff.length) problems.push(`${where}: vars.css changes ${r.diff.length} host values, e.g. ${r.diff.slice(0, 3).join('; ')}`);
        }
        assert(problems.length === 0, problems.join(' || '));
        assert(declared.length > 0 && declared.every((n) => n.startsWith('--rf-')), 'vars.css declares tokens outside --rf-');
    });

    // ── multi-column question (plan Phase 13b) ──
    const mcFixture = (tag, status = 'open', teams = false) => JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--mc-fixture', tag, status, teams ? 'teams' : '']).toString());
    const mcEditUrl = (x) => `${SITE}/administrator/index.php?option=com_regforms&task=formfield.edit&id=${x.f_team}&form_definition_id=${x.team}`;
    const mcRows = () => admin.locator('#mcRowsTable tbody tr').evaluateAll((trs) => trs.map((tr) => Array.from(tr.querySelectorAll('input.rf-mc-cell')).map((i) => i.value)));
    const mcColumns = () => admin.locator('#mcColumns .rf-mc-column').evaluateAll((rows) => rows.map((r) => ({ label: r.querySelector('.rf-mc-label').value, code: r.querySelector('.rf-mc-code').value, key: r.querySelector('input[type=radio]').checked })));
    const mcProblems = () => admin.locator('#mcRowProblems div').allInnerTexts();

    await test('admin: a multi-column team field - its key column is the pinned ID, its other columns follow; sortable (numbers as numbers), filterable by a column\'s value (the ID\'s too); the panel titled by the whole row', async () => {
        const x = mcFixture('browser-team', 'open', true);
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&view=submissions&tournament_id=${x.t}`);
        const heads = async () => (await admin.locator('#divisionSubmissionsTable thead th').allInnerTexts()).map((t) => t.trim());
        const h = await heads();
        assert(h.slice(0, 4).join('|') === 'Team Number|School Name|Main/Alternate|Status' && h.includes('Coach email') && !h.includes('Team'), 'headers: ' + h.join('|'));
        const col = async (name) => { const i = (await heads()).indexOf(name); return admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row').evaluateAll((rows, n) => rows.map((r) => (r.cells[n].dataset.sort ?? r.cells[n].textContent).trim()), i); };
        assert((await col('Team Number')).join() === '29,30,31', 'rows (placeholder 29 first, table order): ' + (await col('Team Number')).join());
        assert((await col('School Name')).join() === 'Oakbrook,Oakbrook Second,Lakeview', 'cells: ' + (await col('School Name')).join());
        const th = admin.locator('#divisionSubmissionsTable thead th', { hasText: 'Team Number' });
        await th.locator('.sort-btn').click();
        await th.locator('.sort-btn').click();
        assert((await col('Team Number')).join() === '31,30,29' && await th.getAttribute('aria-sort') === 'descending', 'descending: ' + (await col('Team Number')).join());
        await th.locator('.sort-btn').click();
        // Filter: a column of the team field is a question of the Answer filter, with its values
        await moreFilters(admin);
        const options = await admin.locator('#filterQuestion option').allInnerTexts();
        assert(options.includes('Team \u2014 Main/Alternate') && options.includes('Team \u2014 Team Number'), 'filter questions: ' + options.join('|'));
        await admin.selectOption('#filterQuestion', { label: 'Team \u2014 Main/Alternate' });
        assert((await admin.locator('#filterAnswer option').allInnerTexts()).join() === 'Any answer,Main,Alternate', 'answers: ' + (await admin.locator('#filterAnswer option').allInnerTexts()).join());
        await admin.selectOption('#filterAnswer', 'Alternate');
        const shown = async () => (await admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row:not(.regforms-hidden)').evaluateAll((rows) => rows.map((r) => r.cells[0].dataset.sort)));
        assert((await shown()).join() === '30', 'Main/Alternate = Alternate: ' + (await shown()).join());
        await admin.selectOption('#filterQuestion', { label: 'Team \u2014 Team Number' });
        await admin.selectOption('#filterAnswer', '31');
        assert((await shown()).join() === '31', 'Team Number = 31 (the ID column): ' + (await shown()).join());
        await admin.click('#filterClear');
        // The side panel's title: the team field's whole row
        await openEntry(admin, admin.locator('#divisionSubmissionsTable > tbody > tr.submission-row[data-submission-id]').first());
        assert(/—/.test(await admin.locator('#entryPanelTitle').innerText()) && (await admin.locator('#entryPanelEyebrow').innerText()).includes('Team'), 'panel title: ' + await admin.locator('#entryPanelTitle').innerText());
        await admin.keyboard.press('Escape');
    });

    await test('admin: the multi-column editor checks a table exactly as the server does (shared cases)', async () => {
        const json = JSON.stringify;
        const cases = JSON.parse(require('fs').readFileSync(path.join(__dirname, '../Unit/multi-column-cases.json'), 'utf8'));
        const x = mcFixture('browser-cases');
        await admin.goto(mcEditUrl(x));
        const got = await admin.evaluate((c) => ({
            problems: c.problems.map((x) => {
                const t = JSON.parse(JSON.stringify(x.table), (k, v) => (typeof v === 'string' && /^@x\d+$/.test(v) ? 'x'.repeat(parseInt(v.slice(2), 10)) : v));
                return RegForms.MultiColumn.problems(RegForms.MultiColumn.table({ table: t }));
            }),
            shown: c.shown.map((x) => RegForms.MultiColumn.shown(RegForms.MultiColumn.table({ table: x.table }), x.row)),
            cell: c.cell.map((x) => RegForms.MultiColumn.cell(RegForms.MultiColumn.table({ table: x.table }), x.stored, x.column)),
        }), cases);
        cases.cell.forEach((c, i) => assert(got.cell[i] === c.cell, `cell "${c.name}": ${json(got.cell[i])}`));
        cases.problems.forEach((c, i) => assert(json(got.problems[i]) === json(c.problems), `${c.name}: ${json(got.problems[i])}`));
        cases.shown.forEach((c, i) => assert(got.shown[i] === c.shown, `shown ${i}: ${got.shown[i]}`));
        await toolbar('formfield.cancel');
    });

    await test('multi-column show rule: the page shows a question for the rows whose column has the value; the field editor picks the column, then its values; no column or a column that is gone blocks Save', async () => {
        const run = (args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const json = JSON.stringify;
        const x = mcFixture('browser-rule');
        const rule = { fieldId: x.f_team, op: 'is', value: 'Alternate', column: 3 };
        run(['--field-config', String(x.f_note), json({ showWhen: rule })]);

        // The page: Note shows for the Alternate row only
        await page.goto(`${SITE}/registration/${x.slug}`);
        const note = page.locator(`.question[data-field-id="${x.f_note}"]`);
        const team = page.locator(`.question[data-field-id="${x.f_team}"] select`);
        assert(!(await note.isVisible()), 'shown before a team is chosen');
        await team.selectOption('30');
        assert(await note.isVisible(), 'hidden for the Alternate row');
        await team.selectOption('29');
        assert(!(await note.isVisible()), 'shown for a Main row');

        // The editor: the stored rule with its column; the values follow the column
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const stored = () => JSON.parse(run(['--field-config', String(x.f_note)])).showWhen;
        const values = () => admin.locator('#showRuleValue option').evaluateAll((os) => os.map((o) => o.value));
        const tryApply = async () => {
            await admin.evaluate(() => { window.__rfMessages.length = 0; Joomla.submitbutton('formfield.apply'); });
            await admin.waitForTimeout(500);
            return admin.evaluate(() => window.__rfMessages);
        };
        await admin.goto(`${A}&task=formfield.edit&id=${x.f_note}&form_definition_id=${x.team}`);
        assert(await admin.locator('#showRuleColumnWrap').isVisible() && await admin.inputValue('#showRuleColumn') === '3' && await admin.inputValue('#showRuleValue') === 'Alternate', 'stored rule not shown');
        assert(json(await admin.locator('#showRuleColumn option').allInnerTexts()) === json(['— Choose a column —', 'School Name', 'Team Number', 'Main/Alternate']), 'columns');
        assert(json(await admin.locator('#showRuleOp option').allInnerTexts()) === json(['is', 'is not']), 'conditions');
        assert(json(await values()) === json(['', 'Main', 'Alternate']), 'values: ' + json(await values()));
        await admin.selectOption('#showRuleColumn', '1');
        assert(json(await values()) === json(['', 'Oakbrook', 'Oakbrook Second', 'Lakeview']), 'school values: ' + json(await values()));
        await admin.selectOption('#showRuleColumn', '');
        assert((await tryApply()).some((a) => a.includes('Conditional: choose the column it depends on.')), 'Save not blocked without a column');
        await admin.selectOption('#showRuleColumn', '1');
        await admin.selectOption('#showRuleOp', 'is_not');
        await admin.selectOption('#showRuleValue', 'Lakeview');
        await toolbar('formfield.apply');
        assert(json(stored()) === json({ fieldId: x.f_team, op: 'is_not', value: 'Lakeview', column: 1 }), 'saved: ' + json(stored()));

        // A column that is gone: flagged and blocks Save; Always shown hides the Column select
        run(['--field-config', String(x.f_note), json({ showWhen: { ...rule, column: 9 } })]);
        await admin.goto(`${A}&view=formfield&layout=edit&id=${x.f_note}&form_definition_id=${x.team}`);
        assert(await admin.locator('#showRuleColumnWrap .rf-rule-missing').count() === 1, 'no Not available chip on the column');
        await admin.fill('#jform_help_text', 'changed');   // the save checks run on a changed form
        const goneAlerts = await tryApply();
        assert(goneAlerts.some((a) => a.includes('Conditional: the column it depends on is no longer in that question. Choose another.')), 'Save not blocked with a column that is gone: ' + json(goneAlerts));
        await admin.selectOption('#showRuleSource', '');
        assert(!(await admin.locator('#showRuleColumnWrap').isVisible()), 'Column shown without a multi-column question');
        await toolbar('formfield.cancel');
    });

    await test('admin: multi-column editor - a Limit per row, kept through sort and a key change, saved by key', async () => {
        const run = (args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = mcFixture('browser-limits');
        const config = JSON.parse(run(['--field-config', String(x.f_team)]));
        run(['--field-config', String(x.f_team), JSON.stringify({ ...config, optionLimits: { 30: 2 } })]);
        const limits = () => admin.locator('#mcRowsTable tbody .rf-mc-limit').evaluateAll((is) => is.map((i) => i.value));
        await admin.goto(mcEditUrl(x));
        assert(JSON.stringify(await limits()) === JSON.stringify(['', '2', '']), 'stored limits: ' + JSON.stringify(await limits()));
        await admin.locator('#mcRowsTable tbody tr').nth(2).locator('.rf-mc-limit').fill('5');
        await admin.selectOption('#mcSortColumn', '1');
        await admin.click('#mcSort');
        assert(JSON.stringify((await mcRows()).map((r) => r[1])) === JSON.stringify(['31', '29', '30']) && JSON.stringify(await limits()) === JSON.stringify(['5', '', '2']), 'after sort: ' + JSON.stringify(await limits()));
        await admin.locator('#mcRowsTable tbody tr').nth(2).locator('.rf-mc-cell').nth(1).fill('32');
        await toolbar('formfield.apply');
        const saved = JSON.parse(run(['--field-config', String(x.f_team)]));
        assert(JSON.stringify(saved.optionLimits) === JSON.stringify({ 31: 5, 32: 2 }), 'saved limits: ' + JSON.stringify(saved.optionLimits));
        assert(JSON.stringify(await limits()) === JSON.stringify(['5', '', '2']), 'reloaded limits: ' + JSON.stringify(await limits()));
        await toolbar('formfield.cancel');
    });

    await test('admin: Fill from between multi-column questions - offered, saved when the column codes and key match; another code blocks Save with the server\'s words', async () => {
        const run = (args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run(['--mc-fill-fixture', 'browser-fill']));
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        await admin.goto(`${A}&task=formfield.edit&id=${x.f_again}&form_definition_id=${x.linked}`);
        const offered = await admin.locator('#fillFromSource option').evaluateAll((os) => os.map((o) => o.value).filter(Boolean));
        assert(JSON.stringify(offered) === JSON.stringify([String(x.f_team)]), 'offered: ' + JSON.stringify(offered));
        await admin.selectOption('#fillFromSource', String(x.f_team));
        await admin.selectOption('#fillFromMode', 'writeback');
        await toolbar('formfield.apply');
        assert(JSON.stringify(JSON.parse(run(['--field-config', String(x.f_again)])).fillFrom) === JSON.stringify({ fieldId: x.f_team, mode: 'writeback' }), 'Fill from not saved');

        // A column code changed in this question's editor: Save blocked with the server's words
        await admin.locator('#mcColumns .rf-mc-code').first().fill('role');
        await admin.evaluate(() => { window.__rfMessages.length = 0; Joomla.submitbutton('formfield.apply'); });
        await admin.waitForTimeout(500);
        const alerts = await admin.evaluate(() => window.__rfMessages);
        assert(alerts.some((a) => a.includes('Prefill: “Team” has other columns; Prefill between multi-column questions needs the same column codes and the same key column.')), 'Save not blocked: ' + JSON.stringify(alerts));
        await toolbar('formfield.cancel');
    });

    await test('admin: multi-column editor - columns, key, rows, paste, sort by any column, drag; problems block Save; the saved table is canonical', async () => {
        const x = mcFixture('browser-edit');
        await admin.goto(mcEditUrl(x));
        await admin.locator('#mcColumns .rf-mc-column').first().waitFor();
        assert(await admin.locator('#optionsSection').isHidden() && await admin.locator('#tableColumnsSection').isVisible() && await admin.locator('#tableRowsSection').isVisible(), 'sections for the type');
        const cols = await mcColumns();
        assert(cols.map((c) => c.label + '/' + c.code + '/' + c.key).join() === 'School Name/school-name/false,Team Number/team-number/true,Main/Alternate/main-alternate/false', 'columns: ' + JSON.stringify(cols));
        assert((await mcRows()).length === 3 && (await mcRows())[1].join('|') === 'Oakbrook Second|30|Alternate', 'rows: ' + JSON.stringify(await mcRows()));
        assert((await admin.locator('#mcRowsTable thead th').allInnerTexts()).join('|').includes('Team Number Key'), 'Key chip: ' + await admin.locator('#mcRowsTable thead').innerText());
        assert(await admin.locator('#mcRowCount').innerText() === '3 rows', 'row count');

        // A new column: the code follows the label until it is edited by hand; every row gets the cell
        await admin.locator('#mcAddColumn').click();
        const last = admin.locator('#mcColumns .rf-mc-column').last();
        await last.locator('.rf-mc-label').fill('Coach Name');
        assert(await last.locator('.rf-mc-code').inputValue() === 'coach-name', 'code from the label');
        await last.locator('.rf-mc-code').fill('coach');
        await last.locator('.rf-mc-label').fill('Head Coach');
        assert(await last.locator('.rf-mc-code').inputValue() === 'coach', 'a code edited by hand stays');
        assert((await mcRows())[0].length === 4, 'the new column has no cell in the rows');

        // Paste: a line with more cells than columns refuses the whole paste
        await admin.locator('#mcTogglePaste').click();
        assert((await admin.locator('#mcPasteHelp').innerText()).includes('School Name, Team Number, Main/Alternate, Head Coach'), 'paste help');
        await admin.locator('#mcPasteInput').fill('Maple\t41\tMain\tAnn\nBirch\t12\tAlternate\tBob\tOops');
        await admin.locator('#mcPasteReplace').click();
        assert((await admin.locator('#mcPasteError').innerText()).startsWith('Line 2 has 5 cells, but the question has 4 columns') && (await mcRows()).length === 3, 'too many cells: ' + await admin.locator('#mcPasteError').innerText());
        await admin.locator('#mcPasteInput').fill('Maple\t41\tMain\tAnn\r\n\r\nBirch\t12\tAlternate\tBob\nOak\t7');
        await admin.locator('#mcPasteReplace').click();
        assert(JSON.stringify(await mcRows()) === JSON.stringify([['Maple', '41', 'Main', 'Ann'], ['Birch', '12', 'Alternate', 'Bob'], ['Oak', '7', '', '']]), 'pasted rows: ' + JSON.stringify(await mcRows()));
        await admin.locator('#mcTogglePaste').click();
        await admin.locator('#mcPasteInput').fill('Fir\t3\tMain\tCy');
        await admin.locator('#mcPasteAppend').click();
        assert((await mcRows()).length === 4 && (await mcRows())[3][0] === 'Fir', 'append');

        // Sort by any column; numbers sort as numbers
        await admin.selectOption('#mcSortColumn', { label: 'School Name' });
        await admin.locator('#mcSort').click();
        assert((await mcRows()).map((r) => r[0]).join() === 'Birch,Fir,Maple,Oak', 'sorted by school: ' + JSON.stringify(await mcRows()));
        await admin.selectOption('#mcSortColumn', { label: 'Team Number' });
        await admin.locator('#mcSort').click();
        assert((await mcRows()).map((r) => r[1]).join() === '3,7,12,41', 'sorted by number: ' + JSON.stringify(await mcRows()));

        // Drag a row by its handle (dispatched as the browser does: dragstart, dragover another row, dragend, no drop)
        await admin.evaluate(() => {
            const rows = document.querySelectorAll('#mcRowsTable tbody tr');
            const dt = new DataTransfer();
            rows[0].dispatchEvent(new DragEvent('dragstart', { bubbles: true, dataTransfer: dt }));
            const r = rows[2].getBoundingClientRect();
            rows[2].dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, clientY: r.bottom - 1, dataTransfer: dt }));
            rows[0].dispatchEvent(new DragEvent('dragend', { bubbles: true, dataTransfer: dt }));
        });
        assert((await mcRows()).map((r) => r[1]).join() === '7,12,3,41', 'dragged row: ' + JSON.stringify(await mcRows()));

        // Drag a column: the cells follow
        await admin.evaluate(() => {
            const cols = document.querySelectorAll('#mcColumns .rf-mc-column');
            const dt = new DataTransfer();
            cols[3].dispatchEvent(new DragEvent('dragstart', { bubbles: true, dataTransfer: dt }));
            const r = cols[0].getBoundingClientRect();
            cols[0].dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, clientY: r.top + 1, dataTransfer: dt }));
            cols[3].dispatchEvent(new DragEvent('dragend', { bubbles: true, dataTransfer: dt }));
        });
        assert((await mcColumns()).map((c) => c.label).join() === 'Head Coach,School Name,Team Number,Main/Alternate' && (await mcRows())[0].join('|') === '|Oak|7|', 'column drag: ' + JSON.stringify(await mcColumns()) + JSON.stringify(await mcRows()));
        assert((await admin.locator('#mcRowsTable thead th').allInnerTexts()).slice(1, 5).join('|').startsWith('Head Coach|School Name|Team Number'), 'header after a column drag: ' + await admin.locator('#mcRowsTable thead').innerText());

        // The key can be any column: the chip moves with it, and a repeated value in the new key column is a problem
        const keyChip = () => admin.locator('#mcRowsTable thead th', { has: admin.locator('.rf-chip') }).innerText();
        await admin.locator('#mcColumns .rf-mc-column').nth(1).locator('input[type=radio]').check();
        assert((await keyChip()).startsWith('School Name') && (await mcColumns()).find((c) => c.key).label === 'School Name', 'key moved to School Name: ' + await keyChip());
        await admin.locator('#mcColumns .rf-mc-column').nth(2).locator('input[type=radio]').check();
        assert((await keyChip()).startsWith('Team Number') && (await mcProblems()).length === 0, 'key back to Team Number: ' + await keyChip());

        // A repeated key blocks Save, with the server's words; nothing is sent
        const cell = admin.locator('#mcRowsTable tbody tr').nth(1).locator('input.rf-mc-cell').nth(2);
        await cell.fill('7');
        assert((await mcProblems()).join(' ') === 'The key column “Team Number” must be unique: “7” is in rows 1 and 2.', 'problems: ' + JSON.stringify(await mcProblems()));
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        const url = admin.url();
        await admin.evaluate(() => { Joomla.submitbutton('formfield.apply'); });
        await admin.waitForFunction(() => window.__rfMessages.length > 0, null, { timeout: 5000 });
        const alerts = await admin.evaluate(() => window.__rfMessages);
        assert(alerts.join(' ').includes('must be unique: “7” is in rows 1 and 2.') && admin.url() === url, 'Save not blocked: ' + JSON.stringify(alerts));
        await cell.fill('12');
        // Removing a column asks first when it holds data; the key column hands the key to the first column
        await answerMessages(admin, 'accept');
        await admin.evaluate(() => { window.__rfMessages.length = 0; });
        const columnsBefore = await admin.locator('#mcColumns .rf-mc-column').count();
        await admin.locator('#mcColumns .rf-mc-column').nth(2).locator('button.rf-btn-danger').click();
        await admin.waitForFunction((n) => document.querySelectorAll('#mcColumns .rf-mc-column').length === n - 1, columnsBefore, { timeout: 5000 });
        await answerMessages(admin, 'dismiss');
        const dialogs = await admin.evaluate(() => window.__rfMessages);
        assert(dialogs.length === 1 && dialogs[0] === 'Remove the column “Team Number”?\nIts 4 filled cells are removed from the rows.', 'confirm: ' + JSON.stringify(dialogs));
        assert((await mcColumns()).find((c) => c.key).label === 'Head Coach', 'key after removing the key column: ' + JSON.stringify(await mcColumns()));
        // Put the table back to something sound and save it
        await admin.locator('#mcColumns .rf-mc-column').nth(0).locator('input[type=radio]').check();
        const rows = await mcRows();
        for (let i = 0; i < rows.length; i++) await admin.locator('#mcRowsTable tbody tr').nth(i).locator('input.rf-mc-cell').nth(0).fill(`coach ${i + 1}`);
        await admin.locator('#mcAddRow').click();
        assert((await mcRows()).length === 5, 'a blank row added');
        assert((await mcProblems()).length === 0, 'a blank row is not a problem: ' + JSON.stringify(await mcProblems()));
        await toolbar('formfield.apply');
        const saved = JSON.parse(await admin.locator('#jform_field_config').inputValue());
        assert(saved.table.columns.map((c) => c.id + c.code).join() === '4coach,1school-name,3main-alternate' && saved.table.key === 4 && saved.table.nextId === 5 && saved.table.rows.length === 4, 'saved: ' + JSON.stringify(saved.table));
        assert(!('optionLimits' in saved) && (await admin.locator('#jform_options').inputValue()) === '', 'options');
        await toolbar('formfield.cancel');
    });

    await test('admin: a new multi-column question starts with one key column; changing the type away drops the table', async () => {
        const x = mcFixture('browser-new');
        await admin.goto(`${SITE}/administrator/index.php?option=com_regforms&task=formfield.add&form_definition_id=${x.team}`);
        await admin.selectOption('#jform_field_type', 'MULTI_COLUMN');
        assert(JSON.stringify(await mcColumns()) === JSON.stringify([{ label: 'Column 1', code: 'column-1', key: true }]) && (await mcRows()).length === 0, 'start: ' + JSON.stringify(await mcColumns()));
        await admin.fill('#jform_label', 'Table Q');
        await admin.locator('#mcAddRow').click();
        await admin.locator('#mcRowsTable tbody tr input.rf-mc-cell').first().fill('Only choice');
        await toolbar('formfield.apply');
        const id = new URL(admin.url()).searchParams.get('id');
        assert((await mcRows()).join() === 'Only choice' && await admin.locator('#jform_field_type').inputValue() === 'MULTI_COLUMN', 'saved new question: ' + admin.url());
        // To a plain Dropdown: the table leaves the config
        await admin.selectOption('#jform_field_type', 'LIST');
        assert(await admin.locator('#tableColumnsSection').isHidden() && await admin.locator('#optionsSection').isVisible(), 'sections after the type change');
        await admin.locator('#addOptionBtn').click();
        await admin.locator('#optionsList .option-input').last().fill('A');
        await toolbar('formfield.apply');
        assert(!('table' in JSON.parse((await admin.locator('#jform_field_config').inputValue()) || '{}')), 'table kept after the type change');
        await toolbar('formfield.cancel');
    });

    await test('site: a multi-column question - choose a row, the summary shows it, the edit page pre-selects it', async () => {
        const x = mcFixture('browser-site');
        const p = await ctx.newPage();
        collectErrors(p, jsErrors);
        try {
            await p.goto(`${SITE}/registration/${x.slug}`);
            const labels = await p.locator('#primary-q0 option').allInnerTexts();
            assert(labels.join('|') === '|Oakbrook — 29 — Main|Oakbrook Second — 30 — Alternate|Lakeview — 31', 'options: ' + JSON.stringify(labels));
            await p.click('#submitBtn');
            assert(await p.locator('#primary-q0').evaluate((el) => !el.checkValidity()), 'required select accepted empty');
            await p.selectOption('#primary-q0', { label: 'Oakbrook Second — 30 — Alternate' });
            assert(await p.locator('#primary-q0').inputValue() === '30', 'the option value is the key');
            await p.fill('#primary-q1', 'mc-browser@example.org');
            if (process.env.CAPTCHA_PLUGIN) await p.fill('#regformsCaptchaContainer input', 'pass');
            await p.click('#submitBtn');
            await confirmDialog(p);
            const uuid = await waitForSummary(p);
            assert((await p.locator('.summary-section').innerText()).includes('Oakbrook Second — 30 — Alternate'), 'summary: ' + await p.locator('.summary-section').innerText());
            await p.goto(`${SITE}/registration/${x.slug}?edit_form=${uuid}`);
            await p.waitForSelector('#regForm');
            assert(await p.locator('#primary-q0').inputValue() === '30', 'edit page: not pre-selected');
            await p.selectOption('#primary-q0', '31');
            await p.click('#submitBtn');
            await confirmDialog(p);
            await waitForSummary(p);
            assert((await p.locator('.summary-section').innerText()).includes('Lakeview — 31'), 'summary after the edit');
        } finally {
            await p.close();
        }
    });

    // ── shared timeslots (plan Phase 13c) ──
    await test('admin: shared timeslots in the field editor - one question per root form offered; a save writes this question\'s timeslots and length to the other (the dialog says so when they differ); a question not available blocks Save with the server\'s words; a form without single selection says so', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const json = JSON.stringify;
        const x = JSON.parse(run('--shared-fixture', 'browser'));
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        const edit = async (k) => { await admin.goto(`${A}&task=formfield.edit&id=${x[k].boom}&form_definition_id=${x[k].sched}`); await admin.waitForTimeout(500); };
        const offered = () => admin.locator('#sharedSlotsAdd option').evaluateAll((os) => os.filter((o) => o.value).map((o) => o.textContent));
        const rows = () => admin.locator('#sharedSlotsList .shared-slot-row .shared-slot-name').allInnerTexts();
        const config = (id) => JSON.parse(run('--field-config', String(id)));
        const dialog = admin.locator('#saveImpactDialog[open]');
        try {
            await edit('b');
            // In the forms' order (C Extra is the tournament's last form)
            assert(json(await offered()) === json(['C Schedule — Boomilever', 'E Schedule — Boomilever', 'C Extra — Boomilever']), 'offered: ' + json(await offered()));
            assert(await admin.locator('#sharedSlotsNote').isHidden(), 'a note without a list');
            await admin.selectOption('#sharedSlotsAdd', String(x.c.boom));
            assert(json(await rows()) === json(['C Schedule — Boomilever']), 'rows: ' + json(await rows()));
            assert(json(await offered()) === json(['E Schedule — Boomilever']), 'one question per root form: ' + json(await offered()));
            assert(await admin.locator('#sharedSlotsNote').innerText() === 'Shared with "C Schedule — Boomilever": saving changes their timeslots, length and Timeslot Use too.', 'note: ' + await admin.locator('#sharedSlotsNote').innerText());

            // Another length: C's is replaced, said in the save dialog
            await admin.fill('#schedEventLength', '25');
            await admin.locator('#toolbar-apply button').click();
            await dialog.waitFor({ timeout: 10000 });
            const text = (await dialog.innerText()).replace(/\s+/g, ' ');
            assert(text.includes('Sharing timeslots with “C Schedule — Boomilever”:') && text.includes('Its timeslots, length and Timeslot Use are replaced by this question\'s.'), 'dialog: ' + text);
            await Promise.all([admin.waitForNavigation(), dialog.locator('#saveImpactConfirm').click()]);
            const c = config(x.c.boom);
            assert(json(c.sharedWith) === json([x.b.boom]) && c.length === 25 && json(c.timeslots) === json(config(x.b.boom).timeslots), 'C after the save: ' + json(c));
            assert(json(await rows()) === json(['C Schedule — Boomilever']), 'rows after the save: ' + json(await rows()));
            // Removing a row offers the question again
            await admin.locator('#sharedSlotsList .remove-shared-slot-btn').click();
            assert(json(await rows()) === '[]' && (await offered()).includes('C Schedule — Boomilever'), 'after remove: ' + json(await offered()));
            await toolbar('formfield.cancel');

            // A listed question that is gone: flagged; Save blocked with the server's words until it is removed
            run('--field-config', String(x.b.boom), json({ ...config(x.b.boom), sharedWith: [x.c.boom, 999999] }));
            await edit('b');
            const stale = admin.locator('#sharedSlotsList .shared-slot-row', { hasText: 'question 999999' });
            assert(await stale.locator('.badge.rf-error', { hasText: 'Not available' }).isVisible(), 'not flagged');
            assert(await admin.locator('#sharedSlotsNote').innerText() === 'Shared with "C Schedule — Boomilever": saving changes their timeslots, length and Timeslot Use too.',
                'the note names only what a save writes to: ' + await admin.locator('#sharedSlotsNote').innerText());
            await admin.fill('#jform_help_text', 'changed');
            const alerts = await admin.evaluate(() => new Promise((resolve) => {
                window.__rfMessages.length = 0;
                Joomla.submitbutton('formfield.apply');
                setTimeout(() => resolve(window.__rfMessages), 600);
            }));
            assert(alerts.some((a) => a.includes('Shared timeslots: question 999999 is not a schedule question of this tournament. Remove it from the list.')), 'Save not blocked: ' + json(alerts));
            await stale.locator('.remove-shared-slot-btn').click();
            await Promise.all([admin.waitForNavigation(), admin.locator('#toolbar-apply button').click()]);
            assert(json(config(x.b.boom).sharedWith) === json([x.c.boom]), 'after removing it: ' + json(config(x.b.boom)));
            await toolbar('formfield.cancel');

            // A form without Single Timeslot Selection: the section says so and offers nothing
            await edit('d');
            const blocked = admin.locator('#sharedSlotsBlocked');
            assert(await blocked.isVisible() && (await blocked.innerText()).includes('“D Schedule” has no schedule configuration with Single Timeslot Selection')
                && await admin.locator('#sharedSlotsAdd').isHidden(), 'blocked: ' + await blocked.innerText());
            await toolbar('formfield.cancel');
        } finally {
            run('--shared-fixture', 'browser', 'delete');
        }
    });

    await test('admin: the Schedule Solver solves forms that share timeslots together - the run line, the Shared column chip, the pin dialog counts the other form\'s teams, Apply writes both forms', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const json = JSON.stringify;
        const x = JSON.parse(run('--shared-fixture', 'joint'));
        const config = (id) => JSON.parse(run('--field-config', String(id)));
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        try {
            run('--field-config', String(x.b.boom), json({ ...config(x.b.boom), sharedWith: [x.c.boom] }));
            run('--field-config', String(x.c.boom), json({ ...config(x.c.boom), sharedWith: [x.b.boom] }));
            await admin.goto(`${A}&view=schedulesolver&solve=1&id=${x.t}&form_id=${x.b.sched}`);
            const runLine = (await admin.locator('#solverRun').innerText()).replace(/\s+/g, ' ');
            assert(runLine === 'Solved together with "C Schedule", which share timeslots with it: 3 events placed and 1 not placed in all. No schedule places more required events, or more events in all with as many required ones.', 'run line: ' + runLine);
            assert(!(await admin.locator('#solverSummary').innerText()).includes('No schedule places more'), 'the proof is the run\'s, not on the form\'s line');
            const chip = admin.locator('thead .ss-shared');
            assert(await chip.count() === 1 && await chip.getAttribute('title') === 'Shares its timeslots with C Schedule — Boomilever', 'chip');
            assert(await chip.isVisible(), 'chip not visible');

            // The pin dialog of B's team 1: a time a C team is proposed at says so
            await admin.locator(`.ss-pick[data-entry="${x.b.sub['1']}"][data-field="${x.b.boom}"]`).click();
            const dialog = admin.locator('#pinDialog[open]');
            await dialog.locator('.schedulesolver-pin-time').first().waitFor({ timeout: 10000 });
            const times = (await dialog.locator('#pinDialogTimes').innerText()).replace(/\s+/g, ' ');
            assert(/1 of 1 place taken, 1 by C Schedule/.test(times), 'pin dialog: ' + times);
            await dialog.locator('[data-dialog-close]').first().click();

            // Apply: the dialog lists both forms; the message says both were written
            await admin.locator('#applyProposalBtn').click();
            const apply = admin.locator('#applyProposalDialog[open]');
            const text = (await apply.innerText()).replace(/\s+/g, ' ');
            assert(text.includes('Apply writes the proposal of every form solved together.') && text.includes('“B Schedule” entries') && text.includes('“C Schedule” entries'), 'apply dialog: ' + text);
            await Promise.all([admin.waitForNavigation(), apply.locator('#applyProposalConfirm').click()]);
            const msg = (await admin.locator('#system-message-container').innerText()).replace(/\s+/g, ' ');
            assert(/Proposal applied to \d teams of 2 forms solved together/.test(msg), 'message: ' + msg);
        } finally {
            run('--shared-fixture', 'joint', 'delete');
        }
    });

    await test('admin: Timeslot Use in the field editor - Cluster is saved, shown again and written to the question sharing the timeslots; the solver\'s column says Cluster', async () => {
        const run = (...args) => execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString();
        const x = JSON.parse(run('--shared-fixture', 'use'));
        const config = (id) => JSON.parse(run('--field-config', String(id)));
        const A = `${SITE}/administrator/index.php?option=com_regforms`;
        try {
            run('--field-config', String(x.b.boom), JSON.stringify({ ...config(x.b.boom), sharedWith: [x.c.boom] }));
            run('--field-config', String(x.c.boom), JSON.stringify({ ...config(x.c.boom), sharedWith: [x.b.boom] }));
            await admin.goto(`${A}&task=formfield.edit&id=${x.b.boom}&form_definition_id=${x.b.sched}`);
            const select = admin.locator('#schedTimePreference');
            assert(await select.inputValue() === '', 'default: Spread');
            await select.selectOption('cluster');
            // C's Timeslot Use changes too: already sharing, the line above the timeslots says so (the save dialog speaks
            // only when a question joins, as for a timeslot edit)
            const note = await admin.locator('#sharedSlotsNote').innerText();
            assert(note === 'Shared with "C Schedule — Boomilever": saving changes their timeslots, length and Timeslot Use too.', 'note: ' + note);
            await Promise.all([admin.waitForNavigation(), admin.locator('#toolbar-apply button').click()]);
            assert(await admin.locator('#saveImpactDialog[open]').count() === 0, 'no dialog for a question already sharing');
            assert(config(x.b.boom).timePreference === 'cluster', 'B: ' + JSON.stringify(config(x.b.boom)));
            assert(config(x.c.boom).timePreference === 'cluster', 'C follows: ' + JSON.stringify(config(x.c.boom)));
            assert(await admin.locator('#schedTimePreference').inputValue() === 'cluster', 'shown again after the save');
            await admin.goto(`${A}&view=schedulesolver&solve=1&id=${x.t}&form_id=${x.b.sched}`);
            const chip = admin.locator('thead .ss-cluster');
            assert(await chip.count() === 1 && await chip.isVisible(), 'cluster chip');
            assert(/^Timeslot Use: Cluster \(as few timeslots as possible, without gaps\)\. This proposal uses \d+ of 3 timeslots/.test(await chip.getAttribute('title')), 'chip title: ' + await chip.getAttribute('title'));
        } finally {
            run('--shared-fixture', 'use', 'delete');
        }
    });

    await require('./admin-ui.cjs').run(browser, { site: SITE, fixture: f, test, assert, watch: (p) => collectErrors(p, jsErrors) });

    await test('no JavaScript errors on any page', async () => {
        // the captcha test's deliberate rejection is logged by form-app.js
        // "Blocked script execution in 'about:…'": the suite's own init scripts (ADMIN_MESSAGES, RAW_KEYS) refused in a
        // sandboxed preview frame (an email's srcdoc), which is what the sandbox is for
        const relevant = jsErrors.filter((e) => !/favicon|404 \(Not Found\)|CAPTCHA check|Blocked script execution in 'about:(blank|srcdoc)'/.test(e));
        assert(relevant.length === 0, relevant.join(' | '));
    });

    await browser.close();
    const failed = results.filter((r) => r[0] === 'FAIL').length;
    const skipped = results.filter((r) => r[0] === 'SKIP').length;
    console.log(`\n${results.length - failed - skipped} passed, ${failed} failed` + (skipped ? `, ${skipped} skipped (TEST_FILTER)` : ''));
    process.exit(failed ? 1 : 0);
})();
