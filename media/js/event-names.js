/**
 * Schedule event-name dropdowns (SCHEDULE field "Full Event Name", block-event full name): the choices of the
 * Student Events Field, matched by text as the schedule matches students' answers. A stored name that is not a
 * choice stays selected, flagged "not a choice", and blocks Save; the server refuses it too
 * (admin/src/Service/ScheduleEvents.php — the same language keys). Rules: tech_docs/ADMIN.md.
 */
window.RegForms = window.RegForms || {};
RegForms.EventNames = (function () {
    const MISSING_CHIP = 'rf-event-missing';
    /** A message of the language file, %s / %1$s / %d filled in (the editor's view loads the keys). */
    function t(key, ...args) {
        let i = 0;
        return Joomla.Text._(key).replace(/%(?:(\d+)\$)?[sd]/g, (m, n) => String(args[n ? n - 1 : i++]));
    }

    /**
     * Fill `select` with `events.options` (events: {label, options} or null when the form names no Student
     * Events Field) and select `current`. The select sits in a `.rf-event-select` wrapper; the chip goes under it.
     */
    function fill(select, events, current) {
        current = String(current || '').trim();
        const options = events ? events.options.map((o) => String(o).trim()) : null;
        select.textContent = '';
        const blank = document.createElement('option');
        blank.value = '';
        blank.textContent = options === null ? '— Set the Student Events Field first —'
            : (options.length ? '— Select event —' : '— The Student Events Field has no choices —');
        select.appendChild(blank);
        (options || []).forEach((name) => {
            const opt = document.createElement('option');
            opt.value = name;
            opt.textContent = name;
            select.appendChild(opt);
        });
        const missing = current !== '' && !(options || []).includes(current);
        if (missing) {
            const opt = document.createElement('option');
            opt.value = current;
            opt.textContent = '⚠ ' + current + ' (not a choice)';
            opt.dataset.missing = '1';
            select.insertBefore(opt, blank.nextSibling);
        }
        select.value = current;
        flag(select);
    }

    /** Show or clear the "Not a choice" chip beside the select, following its current value. */
    function flag(select) {
        const opt = select.options[select.selectedIndex];
        const missing = !!(opt && opt.dataset.missing);
        const wrap = select.closest('.rf-event-select') || select.parentNode;
        let chip = wrap.querySelector('.' + MISSING_CHIP);
        select.classList.toggle('is-invalid', missing);
        if (missing && !chip) {
            chip = document.createElement('span');
            chip.className = 'badge rf-chip rf-error mt-1 ' + MISSING_CHIP;   // under the select, which keeps its width
            chip.textContent = 'Not a choice';
            chip.title = 'The schedule matches this name to the students\' event choices by text, and no choice has it. Pick one of the choices.';
            wrap.appendChild(chip);
        } else if (!missing && chip) {
            chip.remove();
        }
    }

    /** Why the name cannot be saved, or null (ScheduleEvents::nameError). */
    function problem(name, events, what) {
        if (!events) return t('COM_REGFORMS_ERR_EVENT_NO_EVENTS_FIELD', what);
        if (!events.options.length) return t('COM_REGFORMS_ERR_EVENT_NO_CHOICES', what, events.label);
        name = String(name || '').trim();
        if (name === '') return t('COM_REGFORMS_ERR_EVENT_NONE', what);
        if (!events.options.map((o) => String(o).trim()).includes(name)) {
            return t('COM_REGFORMS_ERR_EVENT_NOT_CHOICE', what, name, events.label);
        }
        return null;
    }

    /** Why a passing time cannot be saved, or null (ScheduleEvents::passingTimeError). */
    function passingProblem(value, what) {
        const n = parseInt(value, 10);
        return n < 0 ? t('COM_REGFORMS_ERR_PASSING_NEGATIVE', what, n) : null;
    }

    return { fill, flag, problem, passingProblem };
})();
