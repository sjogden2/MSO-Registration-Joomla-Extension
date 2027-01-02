/**
 * Admin UI gate: every listed admin screen, in Atum light and dark, must pass
 *   - contrast: text >= 4.5:1; outline-button borders, icon-only buttons and drag handles >= 3:1
 *   - row alignment: chips, buttons, controls and text in one row share a vertical centre (±1.5 px)
 *   - sizes: content buttons are .btn-sm height, icon-only buttons are square,
 *            dense list rows (options, timeslots) are .form-control-sm height
 * Rules and colour map: tech_docs/ADMIN.md ("Colours and actions"). New admin screens join SCREENS.
 *
 * Runs inside regforms.browser.cjs, or alone: node tests/browser/admin-ui.cjs (same env vars).
 */
const path = require('path');
const { execFileSync } = require('child_process');

/** Screens to check; `prep` opens the hidden UI (panels, collapsed sections, dialogs). */
/**
 * CSV import screens: upload a small file into IT Sort through the Submissions page (codes, a label-matched column, a
 * column that matches nothing; as new copies, with a Created time that is not one and a student whose parent is not
 * in the tournament, so the preview shows a Check and a Refused problem), then stop on the map or go on to the preview.
 */
const importFile = () => {
    const team = '11111111-1111-4111-8111-' + String(Date.now()).slice(-12).padStart(12, '0');
    const orphan = '22222222-2222-4222-8222-222222222222';
    return [
        'uuid:team,created:team,field:team:team-number,,uuid:student,parent_uuid:student,,',
        'Sort Team,,,,Sort Student,,Sort Student,Old Form',
        'UUID,Created,Team Number,Team Number,UUID,Parent UUID,Student Name,Shoe size',
        `${team},yesterday,42,42,,,,7`,
        `,,,,33333333-3333-4333-8333-333333333333,${orphan},Kid,`,
    ].join('\n');
};
const importUpload = async (p, toPreview) => {
    await p.locator('#btnImportCsv').click();
    await p.locator('#importDialog[open] #importFileInput').setInputFiles({ name: 'gate.csv', mimeType: 'text/csv', buffer: Buffer.from(importFile()) });
    await p.check('#importCopies');
    await Promise.all([p.waitForNavigation(), p.click('#importUploadBtn')]);
    if (toPreview) await Promise.all([p.waitForNavigation(), p.click('#importPreviewBtn')]);
    await p.locator(toPreview ? '#importProblems' : '#importMapTable').waitFor({ timeout: 10000 });
};

const SCREENS = (site, f) => {
    const A = `${site}/administrator/index.php?option=com_regforms`;
    return [
        ['tournaments list', `${A}&view=tournaments`],
        ['tournaments list (cards on a phone)', `${A}&view=tournaments`, async (p) => { await p.setViewportSize({ width: 390, height: 1000 }); }],
        ['tournaments list (Import Tournament Definition dialog)', `${A}&view=tournaments`, async (p) => {
            const toggle = p.locator('.toggler-toolbar').first();
            if (await toggle.isVisible().catch(() => false)) await toggle.click();
            await p.locator('#toolbar-upload button, joomla-toolbar-button#toolbar-upload').first().click();
            await p.locator('#importDefinitionDialog[open] #importFileInput').waitFor({ timeout: 10000 });
        }],
        ['options (Bounce Mailbox: setup, Cron Job)', `${site}/administrator/index.php?option=com_config&view=component&component=com_regforms`, async (p) => {
            await p.locator('button:has-text("Bounce Mailbox"):visible').first().click();
            await p.locator('label[for="jform_bounce_enabled1"]').click();
            await p.locator('#jform_bounce_cron_command code').waitFor({ state: 'visible', timeout: 10000 });
        }],
        ['tournament editor', `${A}&task=tournament.edit&id=${f.t}`],
        ['tournament editor (delete form dialog open)', `${A}&task=tournament.edit&id=${f.t}`, async (p) => {
            await p.locator(`.form-def-row[data-form-def-id="${f.student}"] .form-def-delete-btn`).click();
            await p.locator('#deleteFormConfirmInput').waitFor({ state: 'visible', timeout: 10000 });
            await p.fill('#deleteFormConfirmInput', 'Student');
        }],
        ['form definition (fields, email templates)', `${A}&task=formdefinition.edit&id=${f.team}`],
        ['form definition (schedule configuration)', `${A}&task=formdefinition.edit&id=${f.sched}`, async (p) => {
            await p.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
            await p.locator('.toggle-be-paste-btn').first().click();
        }],
        ['form definition (block-event team lists: counts, a duplicate team)', `${A}&task=formdefinition.edit&id=${f.sched}`, async (p) => {
            await p.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
            await p.locator('.block-event-entry .add-timeslot-btn').first().click();
            const row = p.locator('.block-event-entry').first().locator('.timeslot-row').last();
            await row.locator('.ts-time').fill('10:30');
            await row.locator('.ts-teams').fill('100-102');   // 101 is also at 10:00
            await p.locator('.ts-teams-chip.rf-error').first().waitFor({ timeout: 5000 });
        }],
        ['schedule field (event name that is not a choice)', `${A}&task=formfield.edit&id=${f.n9.f_oral}&form_definition_id=${f.n9.sched}`],
        ['form definition (block event whose name is not a choice)', `${A}&task=formdefinition.edit&id=${f.n9.sched}`, async (p) => {
            await p.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
        }],
        ['choice field (paste panel open)', `${A}&task=formfield.edit&id=${f.f_shirt}&form_definition_id=${f.team}`, async (p) => {
            await p.locator('#togglePasteBtn').click();
        }],
        ['schedule field (paste panel open)', `${A}&task=formfield.edit&id=${f.f_oral}&form_definition_id=${f.sched}`, async (p) => {
            await p.locator('#toggleSchedPasteBtn').click();
        }],
        ['email template', `${A}&task=emailtemplate.edit&id=${f.tpl_team_edit}&form_definition_id=${f.team}`],
        ['email template (a recipient whose field is gone)', `${A}&task=emailtemplate.edit&id=${f.tpl_flagged}&form_definition_id=${f.draft_team}`],
        ['email template (Failures and bounces section on)', `${A}&task=emailtemplate.edit&id=${f.tpl_notice}&form_definition_id=${f.draft_team}`],
        ['email template (new: no To recipient yet)', `${A}&task=emailtemplate.add&form_definition_id=${f.team}`],
        // Multi-column question (plan Phase 13b): columns, rows, the paste panel, and a repeated key (the problem text)
        ['field editor (multi-column question: columns and rows)', `${A}&task=formfield.edit&id=${f.mc.f_team}&form_definition_id=${f.mc.team}`, async (p) => {
            await p.locator('#mcRowsTable tbody tr').first().waitFor({ timeout: 10000 });
            await p.locator('#mcTogglePaste').click();
        }],
        ['field editor (multi-column question: a repeated key)', `${A}&task=formfield.edit&id=${f.mc.f_team}&form_definition_id=${f.mc.team}`, async (p) => {
            await p.locator('#mcRowsTable tbody tr').first().waitFor({ timeout: 10000 });
            await p.locator('#mcRowsTable tbody tr').nth(1).locator('input.rf-mc-cell').nth(1).fill('29');
            await p.locator('#mcRowProblems div').first().waitFor({ timeout: 5000 });
        }],
        ['submissions (multi-column team field: the key column is the ID, the others follow)', `${A}&view=submissions&tournament_id=${f.mcTeam.t}`, async (p) => {
            await p.locator('#divisionSubmissionsTable tbody tr.submission-row').first().waitFor({ timeout: 10000 });
        }],
        // Paired teams (Phase 13a): the Pair rule flag on the Schedule report and the Submissions page
        ['schedule report (Pair rule)', `${A}&view=schedulereport&id=${f.pair.t}&form_id=${f.pair.sched}`],
        ['submissions (Pair rule chip and Problem)', `${A}&view=submissions&tournament_id=${f.pair.t}`, async (p) => {
            await p.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
        }],
        ['field editor (save-impact dialog open)', `${A}&task=formfield.edit&id=${f.f_team_number}&form_definition_id=${f.team}`, async (p) => {
            await p.waitForTimeout(600);
            await p.fill('#jform_name', 'team-id');   // a rename that rewrites placeholders and lists shared codes
            await p.locator('#toolbar-apply button').click();
            await p.locator('#saveImpactDialog[open] #saveImpactConfirm').waitFor({ timeout: 10000 });
        }],
        // The message dialog (P48): a confirmation with a list, and a refusal (media/js/admin-dialog.js)
        ['form definition (Delete question dialog)', `${A}&task=formdefinition.edit&id=${f.team}`, async (p) => {
            await p.waitForTimeout(600);
            await p.locator('.field-row .field-delete-btn').last().click();
            await p.locator('dialog[data-rf-message][open] [data-rf-cancel]').waitFor({ timeout: 10000 });
        }],
        ['form definition (Leave without saving? dialog)', `${A}&task=formdefinition.edit&id=${f.team}`, async (p) => {
            await p.waitForTimeout(600);
            await p.fill('#jform_title', 'Team Registration (changed)');
            await p.locator('a', { hasText: 'Add Question' }).click();
            await p.locator('#leaveDialog[open] [data-rf-ok]').waitFor({ timeout: 10000 });
        }],
        // A hidden tournament: every editor read-only (N20)
        ['hidden tournament: tournament editor', `${A}&task=tournament.edit&id=${f.lock.t}`],
        ['hidden tournament: form definition', `${A}&task=formdefinition.edit&id=${f.lock.kid}`],
        ['hidden tournament: field editor', `${A}&task=formfield.edit&id=${f.lock.f_kid_events}&form_definition_id=${f.lock.kid}`],
        ['hidden tournament: email template', `${A}&task=emailtemplate.edit&id=${f.lock.tpl_kid}&form_definition_id=${f.lock.kid}`],
        // Schedule Solver (Phase 4): the grid has proposed, differing, unplaced and not-registered cells
        ['schedule solver (tournaments)', `${A}&view=schedulesolver`],
        ['schedule solver (stored picks, before Solve)', `${A}&view=schedulesolver&id=${f.solver.t}`],
        ['schedule solver (proposal grid)', `${A}&view=schedulesolver&solve=1&id=${f.solver.t}`],
        ['schedule solver (Not needed, and Not answered yet: show rules)', `${A}&view=schedulesolver&solve=1&id=${f.solverRules.t}`],
        ['schedule solver (Apply dialog open)', `${A}&view=schedulesolver&solve=1&id=${f.solver.t}`, async (p) => {
            await p.locator('#applyProposalBtn').click();
            await p.locator('#applyProposalDialog[open] #applyProposalConfirm').waitFor({ timeout: 10000 });
        }],
        ['form definition (paired teams and schedule solver settings)', `${A}&task=formdefinition.edit&id=${f.solver.sched}`, async (p) => {
            await p.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
        }],
        // Teams from the rows of a multi-column Team Number Field (13b step 4): row chips (one Not a row), the Pick teams dialog
        ['form definition (pairs and timeslots from a multi-column team field)', `${A}&task=formdefinition.edit&id=${f.pairRows.sched}`, async (p) => {
            await p.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
            await p.locator('#addPairBtn').click();
            await p.locator('.pair-row').nth(1).locator('.pr-main').fill('99');
        }],
        ['form definition (Pick teams dialog open)', `${A}&task=formdefinition.edit&id=${f.pairRows.sched}`, async (p) => {
            await p.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
            await p.locator('.ts-pick').first().click();
            await p.locator('.rf-team-pick-dialog[open] .rf-team-pick-ok').waitFor({ timeout: 10000 });
        }],
        // A show rule on a column of a multi-column question (13b step 5): the Column select beside the Question
        ['field editor (show rule on a multi-column question\'s column)', `${A}&task=formfield.edit&id=${f.mc.f_note}&form_definition_id=${f.mc.team}`],
        // Shared timeslots (Phase 13c): the list with a question, and one that is not available
        ['field editor (shared timeslots)', `${A}&task=formfield.edit&id=${f.shared.b.boom}&form_definition_id=${f.shared.b.sched}`],
        ['field editor (shared timeslots: a question not available)', `${A}&task=formfield.edit&id=${f.shared.e.boom}&form_definition_id=${f.shared.e.sched}`],
        // Phase 13c step 2: forms solved together (the run line, the Shared column chip), and the report's chip
        ['schedule solver (shared timeslots)', `${A}&view=schedulesolver&solve=1&id=${f.shared.t}&form_id=${f.shared.b.sched}`],
        ['schedule report (shared timeslots)', `${A}&view=schedulereport&id=${f.shared.t}&form_id=${f.shared.b.sched}`],
        // Show rules (#6): the field editor's picker (and a rule whose choice is gone), the Conditional / Rule broken chips
        ['field editor (show only when)', `${A}&task=formfield.edit&id=${f.rules.f_partner_ok}&form_definition_id=${f.rules.perm}`],
        ['field editor (show rule whose choice is gone)', `${A}&task=formfield.edit&id=${f.rules.f_seat}&form_definition_id=${f.rules.student}`],
        ['form definition (Conditional and Rule broken chips)', `${A}&task=formdefinition.edit&id=${f.rules.student}`],
        // Prefill (#79): the picker, a question that is not available, the Prefill / Prefill broken chips
        ['field editor (Fill from)', `${A}&task=formfield.edit&id=${f.fill.p_student}&form_definition_id=${f.fill.perm}`],
        ['field editor (Fill from, question not available)', `${A}&task=formfield.edit&id=${f.fill.p_team}&form_definition_id=${f.fill.perm}`],
        ['field editor (Fill from, choices the question lacks)', `${A}&task=formfield.edit&id=${f.fill.p_events}&form_definition_id=${f.fill.perm}`],
        ['form definition (Prefill and Prefill broken chips)', `${A}&task=formdefinition.edit&id=${f.fill.perm}`],
        // Display only and Write back (#78, #80): the Write back warning, Required turned off, a recipient families can change
        ['field editor (Write back to an address that receives emails)', `${A}&task=formfield.edit&id=${f.oneCopy.w_coach}&form_definition_id=${f.oneCopy.perm}`],
        ['field editor (Display only)', `${A}&task=formfield.edit&id=${f.oneCopy.d_team}&form_definition_id=${f.oneCopy.perm}`],
        ['email template (a recipient families can change)', `${A}&task=emailtemplate.edit&id=${f.oneCopy.tpl_team}&form_definition_id=${f.oneCopy.team}`],
        ['submissions picker', `${A}&view=submissions`],
        // Submissions page with a team field (plan Phase 7): tabs, stats, every status, filters, a column per linked form
        ['submissions (team field: tabs, stats, statuses, filters)', `${A}&view=submissions&tournament_id=${f.overview.t}`],
        ['submissions (filtered by a stat button, More filters open, the side panel on a team)', `${A}&view=submissions&tournament_id=${f.overview.t}`, async (p) => {
            await p.locator(`#submissionStats [data-linked-form="${f.overview.perm}"] .stat-filter-btn`).click();
            await p.click('#filterMore');
            await p.selectOption('#filterQuestion', String(f.overview.f_tags));
            await p.locator(`#divisionSubmissionsTable tr[data-submission-id="${f.overview.alpha}"] .rf-open-entry`).click();
            await p.locator('#entryPanel .rf-sub-table').first().waitFor({ timeout: 10000 });
        }],
        ['submissions (side panel: a student, breadcrumbs, its family form)', `${A}&view=submissions&tournament_id=${f.overview.t}`, async (p) => {
            await p.locator(`#divisionSubmissionsTable tr[data-submission-id="${f.overview.alpha}"] .rf-open-entry`).click();
            await p.locator('#entryPanel table[data-kind="sub-form"] [data-entry-id]').first().click();
            await p.locator('#entryPanelCrumbs li').first().waitFor({ timeout: 10000 });
            await p.locator('#entryPanel table[data-kind="linked"]').waitFor({ timeout: 10000 });
        }],
        // Problems (N36): the panel open (Duplicate, Not on the list) and the row a Show button points to
        ['submissions (Problems panel open, a row it points to)', `${A}&view=submissions&tournament_id=${f.overview.t}`, async (p) => {
            await p.click('#problemsPanel > summary');
            await p.locator('#problemsTable .problem-jump').last().click();
            await p.locator('#divisionSubmissionsTable tr.rf-row-target').waitFor({ timeout: 10000 });
        }],
        ['submissions (second root form, no team field)', `${A}&view=submissions&tournament_id=${f.overview.t}&root_form_id=${f.overview.vol}`],
        ['form definition (team field)', `${A}&task=formdefinition.edit&id=${f.overview.team}`],
        // Reminders (plan Phase 7, U8): the page, its preview, and the Submissions page's email flags and dialog
        ['reminders (ticks, recipients, no address)', `${A}&view=reminders&tournament_id=${f.reminders.t}&linked_form_id=${f.reminders.sched}`, async (p) => {
            await p.check(`#tpl${f.reminders.tpl_changed}`);
        }],
        ['reminders (preview dialog)', `${A}&view=reminders&tournament_id=${f.reminders.t}&linked_form_id=${f.reminders.sched}`, async (p) => {
            await p.click('#tickAll');   // the fixture reminded Gamma today: unticked
            await p.click('#previewBtn');
            await p.locator('#previewSubject').filter({ hasText: /\S/ }).waitFor({ timeout: 10000 });
        }],
        ['reminders (sent: results, summary)', `${A}&view=reminders&tournament_id=${f.reminders.t}&linked_form_id=${f.reminders.perm}`, async (p) => {
            await p.click('#tickAll');   // the second theme's run: already reminded, so unticked
            await p.click('#sendBtn');
            await p.click('#sendDialogConfirm');
            await p.locator('#sendSummary:not(.regforms-hidden)').waitFor({ timeout: 20000 });
        }],
        // Schedule conflicts (plan Phase 7, U10): the chips, the solver's flag, the field option
        ['submissions (schedule conflict chips: team row, linked entry in the side panel)', `${A}&view=submissions&tournament_id=${f.conflicts.t}`, async (p) => {
            await p.locator(`#divisionSubmissionsTable tr[data-submission-id="${f.conflicts.team_id}"] .rf-open-entry`).click();
            await p.locator('#entryPanel .regforms-conflict').first().waitFor({ timeout: 10000 });
        }],
        ['schedule solver (Conflict accepted)', `${A}&view=schedulesolver&solve=1&id=${f.conflictSolver.t}`],
        // Solver pins (plan Phase 7, U11): Pinned times list, Pinned and Breaks a rule in the grid, the pin dialog
        ['schedule solver (Pinned times, Pinned, Breaks a rule)', `${A}&view=schedulesolver&solve=1&id=${f.pins.t}`],
        ['schedule solver (Pinned times before Solve)', `${A}&view=schedulesolver&id=${f.pins.t}`],
        ['schedule solver (pin dialog open: a time that breaks a rule)', `${A}&view=schedulesolver&solve=1&id=${f.pins.t}`, async (p) => {
            await p.locator(`.schedulesolver-table tr[data-team="1"] .ss-pick[data-field="${f.pins.f_oral}"]`).click();
            await p.locator('#pinDialog[open] #pinDialogTimes:not([hidden])').waitFor({ timeout: 30000 });
        }],
        ['reminders (teams the last solver Apply changed)', `${A}&view=reminders&tournament_id=${f.pins.t}&linked_form_id=${f.pins.sched}&who=changed`],
        // Schedule report (plan Phase 7, U7): every flag at once, the Flags table, Not submitted
        ['schedule report (every flag, Flags table, Not submitted)', `${A}&view=schedulereport&id=${f.report.t}`],
        ['form field (schedule: Allow conflicts)', `${A}&task=formfield.edit&id=${f.conflicts.f_oral}&form_definition_id=${f.conflicts.sched}`],
        ['submissions (failures and bounces: chips, card, filter, Emails dialog)', `${A}&view=submissions&tournament_id=${f.reminders.t}`, async (p) => {
            await p.locator(`#divisionSubmissionsTable tr[data-submission-id="${f.reminders.gamma}"] .rf-open-entry`).click();
            await p.locator('#entryPanel .emails-btn').click();
            await p.locator('#emailsDialogBody table').waitFor({ timeout: 10000 });
        }],
        ['submissions (side panel on an entry without answers, then the delete dialog)', `${A}&view=submissions&tournament_id=${f.t_sort}`, async (p) => {
            await p.locator('#divisionSubmissionsTable .rf-open-entry').first().click();
            await p.locator('#entryPanel .rf-entry-part').first().waitFor({ timeout: 10000 });
            await p.locator('#entryPanel .rf-entry-actions .delete-entry-btn').click();
            await p.locator('#deleteDialog[open] #deleteDialogConfirm:not([disabled])').waitFor({ timeout: 10000 });
        }],
        ['submissions (export dialog open)', `${A}&view=submissions&tournament_id=${f.t_sort}`, async (p) => {
            await p.locator('#btnExportCsv').click();
            await p.locator('#exportDialog[open] #includeMetadataCheckbox').waitFor({ timeout: 10000 });
        }],
        ['submissions (import dialog open)', `${A}&view=submissions&tournament_id=${f.t_sort}`, async (p) => {
            await p.locator('#btnImportCsv').click();
            await p.locator('#importDialog[open] #importFileInput').waitFor({ timeout: 10000 });
        }],
        ['CSV import: columns (by code, by label, not imported)', `${A}&view=submissions&tournament_id=${f.t_sort}`, (p) => importUpload(p, false)],
        ['CSV import: preview (Check and Refused problems)', `${A}&view=submissions&tournament_id=${f.t_sort}`, (p) => importUpload(p, true)],
        ['submissions (change history dialog open)', `${A}&view=submissions&tournament_id=${f.t_sort}`, async (p) => {
            // The first entry with changes: its side panel has a Change history button
            const opens = p.locator('#divisionSubmissionsTable .rf-open-entry');
            for (let i = 0; i < await opens.count(); i++) {
                await opens.nth(i).click();
                await p.locator('#entryPanel .rf-entry-answers, #entryPanel .rf-entry-part p').first().waitFor({ timeout: 10000 });
                if (await p.locator('#entryPanel .history-btn').count()) break;
            }
            await p.locator('#entryPanel .history-btn').click();
            await p.locator('#historyDialog[open] .rf-history-table').waitFor({ timeout: 10000 });
        }],
        // Last: bounce reading on and its last check failed (the card's error line, Check now); run() turns it off after
        ['submissions (bounce check failed, Check now)', `${A}&view=submissions&tournament_id=${f.reminders.t}`, async (p) => {
            execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--bounce-state', 'failed']);
            await p.reload();
            await p.locator('#bounceCheckState .rf-text-error').waitFor({ timeout: 10000 });
            await p.locator('#checkBouncesBtn').waitFor({ timeout: 10000 });
        }],
    ];
};

/** In-page measurement. Returns { theme, contrast[], align[], sizes[] } failures. */
const MEASURE = () => {
    // Joomla's own controls are drawn by Atum and exempt: toolbar, Yes/No radio groups, the editor,
    // system messages, the password field's Show Password button (they are not the component's)
    const EXEMPT = '#toolbar, .btn-group.radio, .editor, .js-editor-tinymce, joomla-editor-codemirror, .toggle-editor, #system-message-container, .input-password-toggle';
    const parse = (c) => { const m = c && c.match(/rgba?\(([^)]+)\)/); if (!m) return null; const v = m[1].split(/[ ,/]+/).filter(Boolean).map(Number); return { r: v[0], g: v[1], b: v[2], a: v.length > 3 ? v[3] : 1 }; };
    const over = (t, b) => ({ r: t.r * t.a + b.r * (1 - t.a), g: t.g * t.a + b.g * (1 - t.a), b: t.b * t.a + b.b * (1 - t.a), a: 1 });
    const lum = (c) => { const f = (x) => { x /= 255; return x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b); };
    const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
    const bgOf = (el) => { const st = []; for (let e = el; e; e = e.parentElement) { const c = parse(getComputedStyle(e).backgroundColor); if (c && c.a > 0) { st.push(c); if (c.a >= 1) break; } } let bg = { r: 255, g: 255, b: 255, a: 1 }; for (let i = st.length - 1; i >= 0; i--) bg = over(st[i], bg); return bg; };
    const visible = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width >= 2 && r.height >= 2 && cs.visibility !== 'hidden' && cs.display !== 'none' && +cs.opacity !== 0; };
    const name = (el) => (el.textContent.trim() || el.getAttribute('aria-label') || el.title || el.className).replace(/\s+/g, ' ').slice(0, 30);
    const content = document.querySelector('#content') || document.body;
    const scopes = [content, ...document.querySelectorAll('dialog[open]')];
    const all = [...new Set(scopes.flatMap((s) => [...s.querySelectorAll('*')]))].filter((e) => !e.closest(EXEMPT));

    // ---- contrast ----
    const contrast = [];
    for (const el of all) {
        if (!visible(el) || el.matches(':disabled, .disabled')) continue;
        const cs = getComputedStyle(el);
        const own = [...el.childNodes].filter((n) => n.nodeType === 3).map((n) => n.textContent.trim()).join('').trim();
        const isBtn = el.matches('.btn, .badge');
        const iconOnly = el.matches('.btn') && !el.textContent.trim();
        const isHandle = el.matches('.drag-handle');
        if (!own && !isBtn) continue;
        const bg = bgOf(el);
        const fg = over(parse(cs.color), bg);
        const min = iconOnly || isHandle ? 3 : 4.5;
        const v = ratio(fg, bg);
        if (v < min && (own || iconOnly)) contrast.push(`${name(el)} ${v.toFixed(2)}:1 (needs ${min})`);
        const border = parse(cs.borderTopColor);
        if (el.matches('.btn') && parseFloat(cs.borderTopWidth) > 0 && border && border.a > 0 && (parse(cs.backgroundColor) || { a: 0 }).a === 0) {
            const pbg = bgOf(el.parentElement);
            const b = ratio(over(border, pbg), pbg);
            if (b < 3) contrast.push(`${name(el)} border ${b.toFixed(2)}:1 (needs 3)`);
        }
    }

    // ---- row alignment ----
    const align = [];
    const rows = new Set();
    scopes.forEach((s) => s.querySelectorAll('tbody > tr, .d-flex.align-items-center, .option-row, .timeslot-row, .rf-dense-row').forEach((r) => rows.add(r)));
    for (const row of rows) {
        if (!visible(row) || row.closest(EXEMPT)) continue;
        if (row.matches('tr') && getComputedStyle(row).display !== 'table-row') continue;   // a card (rf-card-list) is not one line
        const centres = [];
        for (const cell of row.children) {
            if (!visible(cell)) continue;
            const k = cell.matches('.btn, .badge, input, select, .drag-handle') ? cell
                : cell.querySelector(':scope > .btn, :scope > .badge, :scope > input, :scope > select');
            let r = null;
            if (k && visible(k)) r = k.getBoundingClientRect();
            else if (cell.textContent.trim()) {
                // text: the cell's whole content block (a two-line title + alias is centred as a block)
                // (lines a clamp hides are cut to its box: they are not on screen)
                const rg = document.createRange(); rg.selectNodeContents(cell);
                const clips = [...cell.querySelectorAll('*')].filter((e) => getComputedStyle(e).overflowY !== 'visible').map((e) => e.getBoundingClientRect());
                const rs = [...rg.getClientRects()].map((q) => clips.reduce((a, c) => ({ top: Math.max(a.top, c.top), bottom: Math.min(a.bottom, c.bottom), width: a.width }),
                    { top: q.top, bottom: q.bottom, width: q.width })).filter((q) => q.width > 0 && q.bottom - q.top > 0);
                if (rs.length) { const top = Math.min(...rs.map((q) => q.top)); r = { top, height: Math.max(...rs.map((q) => q.bottom)) - top }; }
            }
            if (r && r.height > 0) centres.push(r.top + r.height / 2);
        }
        if (centres.length < 2) continue;
        const spread = Math.max(...centres) - Math.min(...centres);
        if (spread > 1.5) align.push(`${name(row).slice(0, 24)}: centres ${spread.toFixed(1)} px apart`);
    }

    // ---- sizes ----
    const probe = (html) => { const d = document.createElement('div'); d.innerHTML = html; content.append(d); const h = d.firstChild.getBoundingClientRect().height; d.remove(); return h; };
    const btnH = probe('<button type="button" class="btn btn-sm">x</button>');
    const rowH = probe('<input class="form-control form-control-sm">');
    const sizes = [];
    for (const el of content.querySelectorAll('.btn')) {
        if (!visible(el) || el.closest(EXEMPT) || el.closest('dialog') || el.matches('.btn-link')) continue;
        const r = el.getBoundingClientRect();
        if (Math.abs(r.height - btnH) > 1) sizes.push(`button "${name(el)}" is ${r.height.toFixed(1)} px tall (buttons: ${btnH.toFixed(1)})`);
        if (!el.textContent.trim() && Math.abs(r.width - r.height) > 1) sizes.push(`icon button "${name(el)}" is ${r.width.toFixed(1)} x ${r.height.toFixed(1)} (square)`);
    }
    for (const el of content.querySelectorAll('.option-row, .timeslot-row, .rf-dense-row')) {
        if (!visible(el)) continue;
        const h = el.getBoundingClientRect().height;
        if (Math.abs(h - rowH) > 1) sizes.push(`dense row ${el.className.split(' ')[0]} is ${h.toFixed(1)} px tall (dense rows: ${rowH.toFixed(1)})`);
    }

    return { theme: document.documentElement.getAttribute('data-bs-theme'), contrast, align, sizes };
};

/** Summarise a list of failure strings: count + distinct examples. */
const summary = (label, list) => {
    if (!list.length) return null;
    const distinct = [...new Set(list)];
    return `${label} ${list.length} (${distinct.slice(0, 3).join('; ')}${distinct.length > 3 ? '; …' : ''})`;
};

async function adminPage(browser, site, scheme, watch) {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, colorScheme: scheme });
    const p = await ctx.newPage();
    if (watch) watch(p);
    p.on('dialog', (d) => d.accept());   // a screen left with unsaved changes (save-impact dialog) asks before the next one
    await p.goto(site + '/administrator/');
    await p.fill('#mod-login-username', process.env.ADMIN_USER);
    await p.fill('#mod-login-password', process.env.ADMIN_PASS);
    await Promise.all([p.waitForNavigation(), p.click('#btn-login-submit')]);
    // The message dialogs stay open for measuring (regforms.browser.cjs answers them on its own pages)
    await p.evaluate(() => sessionStorage.setItem('rfAnswer', 'manual'));
    return { ctx, p };
}

/** One test per screen; each covers light and dark. `watch(page)` sees each page (e.g. to collect JS errors). */
async function run(browser, { site, fixture, test, assert, watch }) {
    const cli = (...args) => JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), ...args]).toString());
    fixture = { ...fixture, lock: cli('--del-fixture', 'gate-lock', 'hidden'), solver: cli('--solver-fixture', 'gate', 'settings'), solverRules: cli('--solver-fixture', 'gate-rules', 'rules'), overview: cli('--overview-fixture', 'gate', 'edited'), reminders: cli('--reminder-fixture', 'gate-reminders', 'flags'),
        conflicts: cli('--conflict-fixture', 'gate', 'flags'), conflictSolver: cli('--conflict-fixture', 'gate-solver', 'solver'),
        report: cli('--report-fixture', 'gate-report', 'gate'), pins: cli('--pins-fixture', 'gate-pins', 'gate') };
    const pages = {};
    for (const scheme of ['light', 'dark']) pages[scheme] = await adminPage(browser, site, scheme, watch);
    try {
        for (const [screen, url, prep] of SCREENS(site, fixture)) {
            await test(`admin UI gate: ${screen} — contrast, row alignment, sizes (light, dark)`, async () => {
                const problems = [];
                for (const scheme of ['light', 'dark']) {
                    const p = pages[scheme].p;
                    await p.setViewportSize({ width: 1440, height: 1000 });   // a screen's prep may narrow it
                    await p.goto(url);
                    await p.waitForLoadState('networkidle').catch(() => {});
                    if (prep) await prep(p);
                    await p.waitForTimeout(200);
                    const m = await p.evaluate(MEASURE);
                    assert(m.theme === scheme, `${screen}: Atum theme is ${m.theme}, expected ${scheme}`);
                    const s = [summary('contrast', m.contrast), summary('misaligned rows', m.align), summary('sizes', m.sizes)].filter(Boolean);
                    if (s.length) problems.push(`${scheme}: ${s.join(' | ')}`);
                }
                assert(problems.length === 0, problems.join(' || '));
            });
        }
    } finally {
        execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--bounce-state', 'off']);
        for (const { ctx } of Object.values(pages)) await ctx.close();
    }
}

module.exports = { run, SCREENS, MEASURE };

if (require.main === module) {
    const { chromium } = require('playwright');
    const site = (process.env.SITE_URL || 'http://127.0.0.1:8080').replace(/\/$/, '');
    const fixture = JSON.parse(execFileSync('php', [path.join(__dirname, '../integration/run.php'), '--seed']).toString());
    const results = [];
    const only = process.env.TEST_FILTER ? new RegExp(process.env.TEST_FILTER) : null;   // run alone: only the screens whose name matches
    const test = async (name, fn) => {
        if (only && !only.test(name)) return;
        try { await fn(); results.push(true); console.log('PASS  ' + name); } catch (e) { results.push(false); console.log('FAIL  ' + name + '\n      ' + (e && e.message ? e.message.split('\n')[0] : e)); }
    };
    const assert = (cond, msg) => { if (!cond) throw new Error(msg); };
    (async () => {
        const browser = await chromium.launch();
        await run(browser, { site, fixture, test, assert });
        await browser.close();
        const failed = results.filter((r) => !r).length;
        console.log(`\n${results.length - failed} passed, ${failed} failed`);
        process.exit(failed ? 1 : 0);
    })();
}
