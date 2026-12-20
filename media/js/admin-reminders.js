/**
 * Reminders for a linked form (plan Phase 7, U8; tech_docs/ADMIN.md "Reminders"): tick entries and emails, preview,
 * send in batches with progress. Rows without an address for the ticked emails cannot be ticked.
 */
document.addEventListener('DOMContentLoaded', function () {
    const cfg = Joomla.getOptions('com_regforms.reminders');
    const table = document.getElementById('remindersTable');
    // No invitation email: the rows are listed, nothing can be sent (the page says why; the boxes are disabled)
    if (!cfg || !table || !cfg.invitations.length) return;

    const baseUrl = 'index.php?option=com_regforms';
    const templateBoxes = Array.from(document.querySelectorAll('.reminder-template'));
    const prefixBox = document.getElementById('reminderPrefix');
    const rows = Array.from(table.querySelectorAll('tr.reminder-row'));
    const sendBtn = document.getElementById('sendBtn');
    const countEl = document.getElementById('tickCount');
    // What the admin ticked, kept while a row cannot be ticked (no address for the ticked emails)
    const wanted = {};
    let sending = false;
    let stopRequested = false;

    const num = (n) => n.toLocaleString('en-US');
    // Text and attribute values: quotes too (a failure message quotes the subject, shown in a title="…")
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    const ticked = () => templateBoxes.filter((b) => b.checked).map((b) => Number(b.value));
    const subjectOf = (id) => (cfg.invitations.find((i) => i.id === id) || {}).subject || '';
    const prefix = () => (prefixBox && prefixBox.checked ? cfg.prefix : '');

    function envOf(tr) {
        const env = (cfg.rows[tr.dataset.entryId] || {}).env || {};
        const to = new Set();
        const bcc = new Set();
        const subjects = [];
        for (const t of ticked()) {
            const e = env[t];
            if (!e) continue;
            e.to.forEach((a) => to.add(a));
            // BCC recipients get the email only when someone is in To (as the sender does)
            if (e.to.length) (e.bcc || []).forEach((a) => bcc.add(a));
            if (e.to.length) subjects.push(prefix() + e.subject);
        }
        return { to: Array.from(to), bcc: Array.from(bcc).filter((a) => !to.has(a)), subjects };
    }

    function render() {
        let entries = 0;
        let emails = 0;
        for (const tr of rows) {
            const box = tr.querySelector('.row-tick');
            const env = envOf(tr);
            const can = env.to.length > 0 && !sending;
            tr.querySelector('.reminder-to').innerHTML = env.to.length
                ? env.to.map(esc).join('<br>') + env.bcc.map((a) => '<br><span class="text-muted">BCC</span> ' + esc(a)).join('')
                : '<span class="badge rf-chip rf-pending" title="None of the To recipients of the ticked emails has a valid address">No address</span>';
            tr.querySelector('.reminder-subject').innerHTML = env.subjects.map(esc).join('<br>');
            box.disabled = !can;
            box.checked = env.to.length > 0 && !!wanted[tr.dataset.entryId];
            tr.classList.toggle('rf-row-disabled', env.to.length === 0);
            if (box.checked) {
                entries++;
                emails += env.subjects.length;
            }
        }
        table.querySelectorAll('tbody.reminder-group').forEach((tb) => {
            const boxes = Array.from(tb.querySelectorAll('.row-tick')).filter((b) => !b.disabled);
            const on = boxes.filter((b) => b.checked).length;
            const g = tb.querySelector('.group-tick');
            g.disabled = boxes.length === 0 || sending;
            g.checked = boxes.length > 0 && on === boxes.length;
            g.indeterminate = on > 0 && on < boxes.length;
        });
        countEl.textContent = `${num(entries)} ${entries === 1 ? 'entry' : 'entries'} ticked · ${num(emails)} ${emails === 1 ? 'email' : 'emails'}`;
        sendBtn.disabled = sending || emails === 0;
        sendBtn.innerHTML = `<span class="icon-envelope" aria-hidden="true"></span> Send ${num(emails)} ${emails === 1 ? 'email' : 'emails'}`;
        document.getElementById('previewBtn').disabled = sending || entries === 0;
        templateBoxes.forEach((b) => { b.disabled = sending; });
        if (prefixBox) prefixBox.disabled = sending;
    }

    rows.forEach((tr) => {
        wanted[tr.dataset.entryId] = !!(cfg.rows[tr.dataset.entryId] || {}).ticked;
        tr.querySelector('.row-tick').addEventListener('change', (e) => {
            wanted[tr.dataset.entryId] = e.target.checked;
            render();
        });
    });
    table.querySelectorAll('tbody.reminder-group').forEach((tb) => {
        tb.querySelector('.group-tick').addEventListener('change', (e) => {
            tb.querySelectorAll('tr.reminder-row').forEach((tr) => {
                if (!tr.querySelector('.row-tick').disabled) wanted[tr.dataset.entryId] = e.target.checked;
            });
            render();
        });
    });
    const tickAll = (on) => {
        rows.forEach((tr) => { if (!tr.querySelector('.row-tick').disabled) wanted[tr.dataset.entryId] = on; });
        render();
    };
    document.getElementById('tickAll').addEventListener('click', () => tickAll(true));
    document.getElementById('tickNone').addEventListener('click', () => tickAll(false));
    templateBoxes.forEach((b) => b.addEventListener('change', render));
    prefixBox?.addEventListener('change', render);

    const tickedRows = () => rows.filter((tr) => tr.querySelector('.row-tick').checked);

    // ── Preview: the first ticked entry, one of the ticked emails ──
    const previewDialog = document.getElementById('previewDialog');
    const previewTemplate = document.getElementById('previewTemplate');
    let previewEntry = null;
    const closePreview = () => previewDialog.close();
    document.getElementById('previewDialogClose').addEventListener('click', closePreview);
    document.getElementById('previewDialogCloseBtn').addEventListener('click', closePreview);

    function loadPreview() {
        const qs = new URLSearchParams({
            task: 'reminders.preview', format: 'json', [cfg.token]: 1, tournament_id: cfg.tournamentId,
            linked_form_id: cfg.linkedFormId, template_id: previewTemplate.value, entry_id: previewEntry, prefix: prefix() ? 1 : 0, who: cfg.who,
        });
        document.getElementById('previewError').innerHTML = '';
        fetch(baseUrl + '&' + qs).then((r) => RegForms.parseJsonResponse(r)).then((json) => {
            if (!json.success) throw new Error(json.message || 'Preview failed');
            document.getElementById('previewTo').textContent = json.data.to.join(', ') || '—';
            document.getElementById('previewBcc').textContent = (json.data.to.length ? json.data.bcc : []).join(', ') || '—';
            document.getElementById('previewSubject').textContent = json.data.subject;
            document.getElementById('previewFrame').srcdoc = json.data.body;
        }).catch((err) => {
            document.getElementById('previewError').innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        });
    }

    document.getElementById('previewBtn').addEventListener('click', () => {
        const first = tickedRows()[0];
        if (!first) return;
        previewEntry = first.dataset.entryId;
        previewTemplate.replaceChildren(...ticked().filter((t) => ((cfg.rows[previewEntry].env[t] || {}).to || []).length)
            .map((t) => new Option(subjectOf(t), t)));
        previewDialog.querySelector('h5').textContent = 'Preview: ' + first.querySelector('label').textContent.trim();
        previewDialog.showModal();
        loadPreview();
    });
    previewTemplate.addEventListener('change', loadPreview);

    // ── Send: confirm, then batches with progress ──
    const sendDialog = document.getElementById('sendDialog');
    const closeSend = () => sendDialog.close();
    document.getElementById('sendDialogClose').addEventListener('click', closeSend);
    document.getElementById('sendDialogCancel').addEventListener('click', closeSend);

    sendBtn.addEventListener('click', () => {
        const list = tickedRows();
        const emails = list.reduce((n, tr) => n + envOf(tr).subjects.length, 0);
        const subjects = ticked().map((t) => `<li>${esc(prefix() + subjectOf(t))}</li>`).join('');
        document.getElementById('sendDialogBody').innerHTML = `<p>Send <strong>${num(emails)}</strong> ${emails === 1 ? 'email' : 'emails'} to
            <strong>${num(list.length)}</strong> ${list.length === 1 ? 'entry' : 'entries'} now?</p><ul>${subjects}</ul>
            <p class="small text-muted mb-0">Each is logged with the entry. An entry that submits meanwhile is skipped.</p>`;
        sendDialog.showModal();
    });

    const RESULT = {
        sent: ['rf-done', 'Sent'],
        failed: ['rf-error', 'Failed'],
        no_recipient: ['rf-pending', 'No address'],
        submitted: ['rf-neutral', 'Submitted meanwhile'],
        skipped: ['rf-neutral', 'Skipped'],
        limit: ['rf-pending', 'Not sent: hourly limit'],
    };

    function showResult(tr, r) {
        const [cls, label] = RESULT[r.status] || ['rf-neutral', r.status];
        tr.querySelector('.reminder-result').innerHTML = `<span class="badge rf-chip ${cls}"${r.message ? ` title="${esc(r.message)}"` : ''}>${label}</span>`
            + (r.status === 'failed' && r.message ? `<span class="d-block small">${esc(r.message)}</span>` : '');
        if (r.status === 'sent') {
            tr.querySelector('.reminder-last').textContent = 'Just now';
        }
        if (['sent', 'submitted', 'skipped'].includes(r.status)) {
            wanted[tr.dataset.entryId] = false;
        }
    }

    function summary(counts, note, kind) {
        const el = document.getElementById('sendSummary');
        const parts = [];
        if (counts.sent) parts.push(`${counts.sent} sent`);
        if (counts.failed) parts.push(`${counts.failed} failed`);
        if (counts.no_recipient) parts.push(`${counts.no_recipient} without an address`);
        if (counts.submitted) parts.push(`${counts.submitted} submitted meanwhile`);
        if (counts.limit) parts.push(`${counts.limit} not sent (hourly limit)`);
        el.className = 'alert alert-' + kind;
        el.innerHTML = `<strong>${parts.length ? esc(parts.join(', ')) + '.' : 'Nothing was sent.'}</strong>${note ? ' ' + note : ''}`;
    }

    document.getElementById('stopBtn').addEventListener('click', () => { stopRequested = true; });

    document.getElementById('sendDialogConfirm').addEventListener('click', async () => {
        sendDialog.close();
        const list = tickedRows().map((tr) => tr.dataset.entryId);
        const templates = ticked();
        const usePrefix = !!prefix();
        const byId = Object.fromEntries(rows.map((tr) => [tr.dataset.entryId, tr]));
        const progress = document.getElementById('sendProgress');
        const bar = document.getElementById('sendProgressBar');
        const text = document.getElementById('sendProgressText');
        const counts = {};
        let note = '';
        let kind = 'success';

        sending = true;
        stopRequested = false;
        render();
        progress.classList.remove('regforms-hidden');
        document.getElementById('sendSummary').classList.add('regforms-hidden');
        bar.max = list.length;
        bar.value = 0;

        for (let i = 0; i < list.length; i += cfg.batch) {
            if (stopRequested) {
                note = `Stopped: ${list.length - i} ticked ${list.length - i === 1 ? 'entry was' : 'entries were'} not sent and stay ticked.`;
                kind = 'warning';
                break;
            }
            text.textContent = `Sending ${num(Math.min(i + cfg.batch, list.length))} of ${num(list.length)}…`;
            const body = new URLSearchParams({ tournament_id: cfg.tournamentId, linked_form_id: cfg.linkedFormId, prefix: usePrefix ? 1 : 0, who: cfg.who, [cfg.token]: 1 });
            templates.forEach((t) => body.append('template_ids[]', t));
            list.slice(i, i + cfg.batch).forEach((id) => body.append('entry_ids[]', id));
            let data;
            try {
                const json = await fetch(baseUrl + '&task=reminders.send&format=json', { method: 'POST', body })
                    .then((r) => RegForms.parseJsonResponse(r));
                if (!json.success) throw new Error(json.message || 'Sending failed');
                data = json.data;
            } catch (err) {
                note = `Sending stopped: ${esc(err.message)} The entries not sent stay ticked.`;
                kind = 'danger';
                break;
            }
            for (const r of data.results) {
                counts[r.status] = (counts[r.status] || 0) + 1;
                if (byId[r.id]) showResult(byId[r.id], r);
            }
            bar.value = Math.min(i + cfg.batch, list.length);
            if (data.results.some((r) => r.status === 'limit')) {
                const at = data.limit.nextAt ? new Date(data.limit.nextAt.replace(' ', 'T') + 'Z').toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';
                const left = list.length - i - data.results.filter((r) => r.status !== 'limit').length;
                counts.limit = left;
                note = `The hourly limit (${data.limit.max} emails, Options → Email) is reached${at ? `; the next can go at ${esc(at)}` : ''}. The entries not sent stay ticked.`;
                kind = 'warning';
                break;
            }
        }
        if (kind === 'success' && counts.failed) kind = 'warning';

        sending = false;
        progress.classList.add('regforms-hidden');
        summary(counts, note, kind);
        render();
    });

    render();
});
