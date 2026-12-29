/**
 * Schedule Solver page (tech_docs/ADMIN.md, "Schedule Solver"): Apply opens a confirm dialog that states what will be
 * written; "Keep teams' own picks" reloads with or without them; a time in the grid opens the pin dialog (U11), which
 * reads the cell's timeslots (schedulesolver.options) and posts schedulesolver.pin / .unpin; Clear pins confirms first.
 */
document.addEventListener('DOMContentLoaded', function () {
    function closable(dialog) {
        dialog.querySelectorAll('[data-dialog-close]').forEach(function (b) {
            b.addEventListener('click', function () { dialog.close(); });
        });
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    // Apply
    const btn = document.getElementById('applyProposalBtn');
    const dialog = document.getElementById('applyProposalDialog');
    if (btn && dialog) {
        btn.addEventListener('click', function () { dialog.showModal(); });
        closable(dialog);
        // One submit: the request re-solves and writes, which takes a moment
        dialog.querySelector('form').addEventListener('submit', function () {
            document.getElementById('applyProposalConfirm').disabled = true;
        });
    }

    // Keep teams' own picks: the page with or without them
    const keep = document.getElementById('keepOwnPicks');
    if (keep) {
        keep.addEventListener('change', function () { window.location.href = keep.dataset.href; });
    }

    // Clear pins
    const clearBtn = document.getElementById('clearPinsBtn');
    const clearDialog = document.getElementById('clearPinsDialog');
    if (clearBtn && clearDialog) {
        clearBtn.addEventListener('click', function () { clearDialog.showModal(); });
        closable(clearDialog);
    }

    // Pin dialog
    const pinDialog = document.getElementById('pinDialog');
    if (!pinDialog) return;
    closable(pinDialog);
    const form = pinDialog.querySelector('form');
    const title = document.getElementById('pinDialogTitle');
    const status = document.getElementById('pinDialogStatus');
    const times = document.getElementById('pinDialogTimes');
    const pinBtn = document.getElementById('pinDialogPin');
    const removeBtn = document.getElementById('pinDialogRemove');
    let request = 0;

    function placesText(slot) {
        const taken = slot.pinned + slot.proposed;
        let text = slot.places === null ? 'No place limit' : (slot.places === 0 ? 'No place left'
            : taken + ' of ' + slot.places + (slot.places === 1 ? ' place' : ' places') + ' taken');
        if (slot.pinned) text += ' (' + slot.pinned + ' pinned)';
        // Shared timeslots (Phase 13c): the places other forms' teams take
        (slot.others || []).forEach(function (o) { text += ', ' + o.teams + ' by ' + o.form; });
        if (slot.places !== null && slot.places > 0 && taken >= slot.places && slot.pinned < slot.places) text += '; a team placed there moves';
        return text;
    }

    function render(data) {
        title.textContent = 'Team ' + data.team + ': ' + data.event;
        times.querySelectorAll('.schedulesolver-pin-time').forEach(function (n) { n.remove(); });
        const chosen = data.pin ? data.pin.start : data.proposal;
        data.slots.forEach(function (slot, i) {
            const row = el('div', 'schedulesolver-pin-time form-check');
            const input = el('input', 'form-check-input');
            input.type = 'radio';
            input.name = 'start';
            input.value = slot.start;
            input.id = 'pinTime' + i;
            input.checked = slot.start === chosen;
            const label = el('label', 'form-check-label');
            label.htmlFor = input.id;
            label.appendChild(el('strong', '', slot.start));
            if (data.pin && data.pin.start === slot.start) {
                label.appendChild(el('span', 'badge rf-chip rf-tag ms-2', data.pin.source === 'own' ? "Team's pick" : 'Pinned'));
            } else if (data.proposal === slot.start) {
                label.appendChild(el('span', 'text-muted small ms-2', 'proposed now'));
            }
            label.appendChild(el('span', 'd-block small text-muted', placesText(slot)));
            slot.problems.forEach(function (text) { label.appendChild(el('span', 'd-block small rf-admin-warning-text', 'Breaks a rule: ' + text)); });
            slot.accepted.forEach(function (text) { label.appendChild(el('span', 'd-block small text-muted', 'Conflict accepted: ' + text)); });
            row.append(input, label);
            times.appendChild(row);
        });
        times.hidden = false;
        status.textContent = data.slots.length ? '' : 'This event has no timeslots.';
        pinBtn.disabled = !times.querySelector('input:checked');
        removeBtn.hidden = !(data.pin && data.pin.source === 'admin');
    }

    times.addEventListener('change', function () { pinBtn.disabled = false; });

    document.querySelectorAll('.ss-pick').forEach(function (cell) {
        cell.addEventListener('click', function () {
            const mine = ++request;
            form.elements.entry.value = cell.dataset.entry;
            form.elements.field.value = cell.dataset.field;
            title.textContent = cell.getAttribute('aria-label');
            times.hidden = true;
            pinBtn.disabled = true;
            removeBtn.hidden = true;
            status.textContent = 'Reading the times…';
            pinDialog.showModal();
            fetch(pinDialog.dataset.optionsUrl + '&entry=' + encodeURIComponent(cell.dataset.entry) + '&field=' + encodeURIComponent(cell.dataset.field),
                { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (r) {
                    if (mine !== request) return;
                    if (!r.success) throw new Error(r.message || 'The times could not be read.');
                    render(r.data);
                })
                .catch(function (e) {
                    if (mine === request) status.textContent = e.message || 'The times could not be read.';
                });
        });
    });

    removeBtn.addEventListener('click', function () {
        form.elements.task.value = 'schedulesolver.unpin';
        form.submit();
    });
    form.addEventListener('submit', function () { pinBtn.disabled = true; });
});
