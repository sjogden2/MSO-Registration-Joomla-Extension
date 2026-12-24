/**
 * Save state of the admin editors (tournament, form definition, field, email template).
 *  A. Save and Save & Close are enabled only while the form differs from its state after the page
 *     settled; reverting an edit makes it clean again. Leaving with unsaved changes (links, reload,
 *     back, toolbar actions that leave the page) asks first; Close does not.
 *  C. Before a save, the editor's impact check (a server preview) lists what the change will do to
 *     saved data or references; refusals block the save, warnings need a confirmation.
 * Editors that build part of their payload in JS register it with RegForms.DirtyForm.addSerializer(); editors
 * with their own checks register them with addCheck() (run before the impact check; problems block the save).
 * Page options: Joomla.getOptions('com_regforms.dirtyForm'). Rules: tech_docs/ADMIN.md, "Saving".
 */
window.RegForms = window.RegForms || {};
RegForms.DirtyForm = (function () {
    'use strict';

    const SAVE_ACTIONS = ['apply', 'save', 'save2new', 'save2copy'];
    const NO_CHANGES = 'No changes to save';
    const LEAVE = 'You have unsaved changes on this page. Leave without saving them?';

    const serializers = [];
    const checks = [];       // fn() => [problem, …] that block a save
    let form = null;
    let options = {};
    let baseline = null;     // {name: [values]} once the page has loaded
    let dirty = false;
    let leavingAt = 0;       // time of the last form submit (its unload must not ask)
    let JoomlaEditor = null;  // Joomla's editor API (ES module 'editor-api'), when the page has an editor
    const editorSeen = {};    // editor id => its value is in the baseline

    /** Run the editors' serializers on a copy of the state, then put every field back. */
    function withSerialized(fn) {
        const saved = Array.from(form.querySelectorAll('textarea, input[type="hidden"]')).map((el) => [el, el.value]);
        try {
            serializers.forEach((s) => s());
            return fn();
        } finally {
            saved.forEach(([el, value]) => { el.value = value; });
        }
    }

    /** Rich-text editors keep their content outside the textarea until submit. */
    function editorInstances() {
        const out = {};
        const instances = (JoomlaEditor && JoomlaEditor.instances) || {};
        Object.keys(instances).forEach((id) => {
            const el = document.getElementById(id);
            if (el && el.name && form.contains(el) && typeof instances[id].getValue === 'function') {
                out[id] = { name: el.name, value: instances[id].getValue() };
            }
        });
        return out;
    }

    function snapshot() {
        return withSerialized(() => {
            const data = {};
            for (const [name, value] of new FormData(form)) {
                if (name === 'task' || /^[a-f0-9]{32}$/.test(name)) continue;
                (data[name] = data[name] || []).push(typeof value === 'string' ? value : value.name);
            }
            Object.values(editorInstances()).forEach((e) => { data[e.name] = [e.value]; });
            return data;
        });
    }

    function check() {
        if (!form) return;
        const now = snapshot();
        if (baseline === null) {
            baseline = now;
        }
        // A rich-text editor rewrites its content when it initialises (often after page load): its part
        // of the baseline follows it until the editor itself reports a change (TinyMCE's isDirty() is not
        // set by loading content, only by typing, pasting or inserting); other editors are taken once
        Object.entries(editorInstances()).forEach(([id, e]) => {
            const mce = window.tinymce && tinymce.get(id);
            if (mce ? !mce.isDirty() : !editorSeen[id]) baseline[e.name] = [e.value];
            editorSeen[id] = true;
        });
        const changed = JSON.stringify(now) !== JSON.stringify(baseline);
        setDirty(options.startDirty || changed);
    }

    function setDirty(value) {
        dirty = !!value;
        form.classList.toggle('rf-form-dirty', dirty);
        SAVE_ACTIONS.forEach((action) => {
            const tb = document.querySelector(`joomla-toolbar-button[task="${options.controller}.${action}"]`);
            if (!tb) return;
            const btn = tb.querySelector('button, a');
            // joomla-toolbar-button skips its task while .disabled is set; the native attribute is not
            // used, so the button keeps its tooltip and its place in the tab order
            tb.disabled = !dirty;
            if (btn) {
                btn.setAttribute('aria-disabled', String(!dirty));
                btn.classList.toggle('rf-save-clean', !dirty);
                if (dirty) btn.removeAttribute('title'); else btn.title = options.cleanReason || NO_CHANGES;
            }
        });
    }

    let pending = false;
    function schedule() {
        if (pending) return;
        pending = true;
        setTimeout(() => { pending = false; check(); }, 0);
    }

    // ---- Layer C: impact check before a save ------------------------------------------------

    function el(tag, text, cls) {
        const e = document.createElement(tag);
        if (text !== undefined) e.textContent = text;
        if (cls) e.className = cls;
        return e;
    }

    /** Resolves true when the save may go ahead. */
    function confirmImpact() {
        if (!options.impactUrl) return Promise.resolve(true);
        const body = withSerialized(() => new FormData(form));
        body.delete('task');
        return fetch(options.impactUrl, { method: 'POST', body: body })
            .then((r) => RegForms.parseJsonResponse(r))
            .then((json) => {
                if (!json.success) throw new Error(json.message);
                const d = json.data || {};
                if (!(d.refusals || []).length && !(d.impacts || []).length) return true;
                return showImpactDialog(d.refusals || [], d.impacts || []);
            })
            .catch((err) => showImpactDialog(['The save was not sent: checking what it changes failed (' + err.message + ').'], []));
    }

    function showImpactDialog(refusals, impacts) {
        return new Promise((resolve) => {
            const dialog = el('dialog', undefined, 'regforms-admin-dialog');
            dialog.id = 'saveImpactDialog';
            const header = el('div', undefined, 'dialog-header');
            header.append(el('h5', refusals.length ? 'This cannot be saved' : 'Before you save'));
            const body = el('div', undefined, 'dialog-body');
            if (refusals.length) {
                const alert = el('div', undefined, 'alert alert-danger');
                const list = el('ul', undefined, 'mb-0');
                refusals.forEach((r) => list.append(el('li', r)));
                alert.append(list);
                body.append(alert);
            }
            impacts.forEach((group) => {
                const section = el('div', undefined, 'save-impact mb-3');
                section.append(el('h6', group.title));
                if ((group.lines || []).length) {
                    const list = el('ul', undefined, 'mb-0');
                    group.lines.forEach((line) => list.append(el('li', line)));
                    section.append(list);
                }
                body.append(section);
            });
            const footer = el('div', undefined, 'dialog-footer');
            const cancel = el('button', refusals.length ? 'Close' : 'Cancel', 'btn rf-btn');
            cancel.type = 'button';
            footer.append(cancel);
            let ok = null;
            if (!refusals.length) {
                ok = el('button', 'Save anyway', 'btn btn-danger');
                ok.type = 'button';
                ok.id = 'saveImpactConfirm';
                footer.append(ok);
            }
            dialog.append(header, body, footer);
            document.body.append(dialog);
            let result = false;
            cancel.addEventListener('click', () => dialog.close());
            if (ok) ok.addEventListener('click', () => { result = true; dialog.close(); });
            dialog.addEventListener('close', () => { dialog.remove(); resolve(result); });
            dialog.showModal();
            (ok || cancel).focus();
        });
    }

    // ---- wiring -----------------------------------------------------------------------------

    function init() {
        options = (window.Joomla && Joomla.getOptions('com_regforms.dirtyForm')) || {};
        form = document.getElementById('adminForm');
        if (!form || !options.controller) return;

        ['input', 'change', 'click', 'drop', 'dragend', 'keyup'].forEach((t) => document.addEventListener(t, schedule, true));
        new MutationObserver(schedule).observe(form, { childList: true, subtree: true });
        import('editor-api').then((m) => { JoomlaEditor = m.JoomlaEditor; schedule(); }).catch(() => { /* no editor on this page */ });
        if (window.tinymce) {
            const watch = (ed) => ed.on('input change undo redo keyup ExecCommand SetContent dirty', schedule);
            tinymce.get().forEach(watch);
            tinymce.on('AddEditor', (e) => watch(e.editor));
        }
        setInterval(check, 500);   // anything the events miss (editors that change values in code)

        form.addEventListener('submit', () => { leavingAt = Date.now(); }, true);
        window.addEventListener('beforeunload', (e) => {
            if (!dirty || Date.now() - leavingAt < 3000) return;
            e.preventDefault();
            e.returnValue = '';
        });
        document.addEventListener('click', (e) => {
            const a = e.target.closest && e.target.closest('a[href]');
            if (!a || e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey) return;
            if (a.target && a.target !== '_self') return;
            const href = a.getAttribute('href');
            if (!href || href.startsWith('#') || href.startsWith('javascript:') || !dirty) return;
            if (window.confirm(LEAVE)) {
                leavingAt = Date.now();
            } else {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
        }, true);

        const inner = Joomla.submitbutton;
        Joomla.submitbutton = function (task, formSelector, validate) {
            const action = String(task).split('.').pop();
            if (SAVE_ACTIONS.includes(action)) {
                check();
                if (!dirty) return undefined;
                if (validate !== false && document.formvalidator && !document.formvalidator.isValid(form)) return undefined;
                const problems = [].concat(...checks.map((fn) => fn() || []));
                if (problems.length) {
                    window.alert('This cannot be saved yet:\n\n' + problems.join('\n') + '\n\nFix these and save again.');
                    return undefined;
                }
                return confirmImpact().then((go) => { if (go) inner.call(this, task, formSelector, validate); });
            }
            const staysOnPage = action === 'cancel' || (options.stayTasks || []).includes(task);
            if (!staysOnPage && dirty && !window.confirm(LEAVE)) return undefined;
            if (!staysOnPage) leavingAt = Date.now();
            return inner.call(this, task, formSelector, validate);
        };

        check();
    }

    if (document.readyState === 'complete') {
        setTimeout(init, 0);
    } else {
        window.addEventListener('load', init);
    }

    return {
        /** fn() writes the editor's JS-built payload into its hidden fields (run before every comparison and save). */
        addSerializer(fn) { serializers.push(fn); },
        /** fn() returns the problems ([string]) that block a save; none = []. */
        addCheck(fn) { checks.push(fn); },
        isDirty() { return dirty; },
        /** A value saved by other means (e.g. a row deleted at once): drop it from the baseline, so it is not a change. */
        forget(name, value) {
            if (baseline && baseline[name]) baseline[name] = baseline[name].filter((v) => v !== String(value));
            schedule();
        },
        /** Names of the fields that differ from the baseline (for diagnosis). */
        changes() {
            const now = snapshot();
            const names = new Set(Object.keys(now).concat(Object.keys(baseline || {})));
            return Array.from(names).filter((n) => JSON.stringify(now[n]) !== JSON.stringify((baseline || {})[n]));
        },
    };
})();
