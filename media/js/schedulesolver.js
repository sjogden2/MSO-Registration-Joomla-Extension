/**
 * Schedule Solver page (tech_docs/ADMIN.md, "Schedule Solver"): Solve loads the page with the proposal (it takes a
 * moment, so the button says so); Apply opens a confirm dialog that states what will be written; "Keep teams' own
 * picks" reloads with or without them; a time in the grid opens the pin dialog (U11), which reads the cell's timeslots
 * (schedulesolver.options) and posts schedulesolver.pin / .unpin; Clear pins confirms first.
 */
document.addEventListener('DOMContentLoaded', function () {
    /** A language string (Text::script in the view) with %s / %d / %1$s filled in */
    function t(key, ...args) {
        let i = 0;
        return Joomla.Text._(key).replace(/%(?:(\d+)\$)?[sd]/g, (m, n) => String(args[n ? n - 1 : i++]));
    }
    /** The _1 form for one, as Text::plural */
    const plural = (key, n, ...args) => t(n === 1 && Joomla.Text._(key + '_1') !== key + '_1' ? key + '_1' : key, n, ...args);

    // Solve: the search runs on the next page load
    const solve = document.getElementById('solveBtn');
    if (solve) {
        solve.addEventListener('click', function () {
            solve.classList.add('disabled');
            solve.setAttribute('aria-disabled', 'true');
            solve.lastChild.textContent = ' ' + t('COM_REGFORMS_SCHEDULESOLVER_SOLVING');
        });
    }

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
        let text = slot.places === null ? t('COM_REGFORMS_SCHEDULESOLVER_PLACES_NO_LIMIT') : (slot.places === 0 ? t('COM_REGFORMS_SCHEDULESOLVER_PLACES_NONE')
            : plural('COM_REGFORMS_SCHEDULESOLVER_PLACES_TAKEN', slot.places, taken));
        if (slot.pinned) text += ' ' + t('COM_REGFORMS_SCHEDULESOLVER_PLACES_PINNED', slot.pinned);
        // Shared timeslots (Phase 13c): the places other forms' teams take
        (slot.others || []).forEach(function (o) { text += ', ' + t('COM_REGFORMS_SCHEDULESOLVER_PLACES_OTHERS', o.teams, o.form); });
        if (slot.places !== null && slot.places > 0 && taken >= slot.places && slot.pinned < slot.places) text += '; ' + t('COM_REGFORMS_SCHEDULESOLVER_PLACES_MOVES');
        return text;
    }

    function render(data) {
        title.textContent = t('COM_REGFORMS_SCHEDULESOLVER_PIN_DIALOG_TEAM', data.team, data.event);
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
                label.appendChild(el('span', 'badge rf-chip rf-tag ms-2', t(data.pin.source === 'own' ? 'COM_REGFORMS_SCHEDULESOLVER_OWN_PICK' : 'COM_REGFORMS_SCHEDULESOLVER_PINNED')));
            } else if (data.proposal === slot.start) {
                label.appendChild(el('span', 'text-muted small ms-2', t('COM_REGFORMS_SCHEDULESOLVER_PROPOSED_NOW')));
            }
            label.appendChild(el('span', 'd-block small text-muted', placesText(slot)));
            slot.problems.forEach(function (text) { label.appendChild(el('span', 'd-block small rf-admin-warning-text', t('COM_REGFORMS_SCHEDULESOLVER_PIN_BREAKS', text))); });
            slot.accepted.forEach(function (text) { label.appendChild(el('span', 'd-block small text-muted', t('COM_REGFORMS_SCHEDULESOLVER_PIN_ACCEPTED', text))); });
            row.append(input, label);
            times.appendChild(row);
        });
        times.hidden = false;
        status.textContent = data.slots.length ? '' : t('COM_REGFORMS_SCHEDULESOLVER_NO_TIMESLOTS');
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
            status.textContent = t('COM_REGFORMS_SCHEDULESOLVER_READING_TIMES');
            pinDialog.showModal();
            fetch(pinDialog.dataset.optionsUrl + '&entry=' + encodeURIComponent(cell.dataset.entry) + '&field=' + encodeURIComponent(cell.dataset.field),
                { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (r) {
                    if (mine !== request) return;
                    if (!r.success) throw new Error(r.message || t('COM_REGFORMS_SCHEDULESOLVER_TIMES_FAILED'));
                    render(r.data);
                })
                .catch(function (e) {
                    if (mine === request) status.textContent = e.message || t('COM_REGFORMS_SCHEDULESOLVER_TIMES_FAILED');
                });
        });
    });

    removeBtn.addEventListener('click', function () {
        form.elements.task.value = 'schedulesolver.unpin';
        form.submit();
    });
    form.addEventListener('submit', function () { pinBtn.disabled = true; });
});
