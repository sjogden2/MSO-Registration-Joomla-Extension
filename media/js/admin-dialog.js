/**
 * The admin's one message dialog (P48): every editor message, refusal and confirmation opens in the same <dialog>
 * (.regforms-admin-dialog, as the page dialogs), never the browser's alert() / confirm().
 *   RegForms.AdminDialog.alert({ title, text, lines, after })            → Promise (closed)
 *   RegForms.AdminDialog.confirm({ title, text, lines, after, ok, danger }) → Promise<boolean>
 * text: a paragraph; lines: a list; after: a closing paragraph (what to do next). The button words come from the
 * language file (RegformsHelper::useAdminDialog). Each opened dialog fires `regforms:message` on document (detail: dialog,
 * kind). Rules: tech_docs/ADMIN.md, "Messages and dialogs".
 */
window.RegForms = window.RegForms || {};
RegForms.AdminDialog = (function () {
    'use strict';

    const word = (key) => Joomla.Text._(key);

    function el(tag, text, cls) {
        const e = document.createElement(tag);
        if (text !== undefined && text !== null) e.textContent = text;
        if (cls) e.className = cls;
        return e;
    }

    /** Builds, opens and removes one dialog; resolves with the answer (true only for the OK button). */
    function open(o, withOk) {
        return new Promise((resolve) => {
            const dialog = el('dialog', undefined, 'regforms-admin-dialog');
            dialog.id = o.id || 'rfMessageDialog';
            dialog.dataset.rfMessage = withOk ? 'confirm' : 'alert';
            dialog.setAttribute('aria-labelledby', dialog.id + 'Title');
            const header = el('div', undefined, 'dialog-header');
            const h = el('h5', o.title);
            h.id = dialog.id + 'Title';
            header.append(h);
            const body = el('div', undefined, 'dialog-body');
            if (o.text) body.append(el('p', o.text, (o.lines || []).length || o.after || o.content ? undefined : 'mb-0'));
            if ((o.lines || []).length) {
                const list = el('ul', undefined, o.after ? undefined : 'mb-0');
                o.lines.forEach((line) => list.append(el('li', line)));
                body.append(list);
            }
            if (o.content) body.append(o.content);
            if (o.after) body.append(el('p', o.after, 'mb-0'));
            const footer = el('div', undefined, 'dialog-footer');
            const cancel = el('button', o.cancel || word(withOk ? 'COM_REGFORMS_DIALOG_CANCEL' : 'COM_REGFORMS_DIALOG_CLOSE'), 'btn rf-btn');
            cancel.type = 'button';
            cancel.dataset.rfCancel = '';
            footer.append(cancel);
            let ok = null;
            if (withOk) {
                ok = el('button', o.ok, o.danger ? 'btn btn-danger' : 'btn btn-primary');
                ok.type = 'button';
                ok.dataset.rfOk = '';
                if (o.okId) ok.id = o.okId;
                footer.append(ok);
            }
            dialog.append(header, body, footer);
            document.body.append(dialog);
            let answer = false;
            cancel.addEventListener('click', () => dialog.close());
            if (ok) ok.addEventListener('click', () => { answer = true; dialog.close(); });
            dialog.addEventListener('close', () => { dialog.remove(); resolve(answer); });
            dialog.showModal();
            // A destructive OK is not the default: Enter must not delete
            (ok && !o.danger ? ok : cancel).focus();
            // For scripts that watch the admin's messages (the browser tests record and answer them through it)
            document.dispatchEvent(new CustomEvent('regforms:message', { detail: { dialog, kind: dialog.dataset.rfMessage } }));
        });
    }

    return {
        alert(o) { return open(o, false).then(() => undefined); },
        confirm(o) { return open(o, true); },
    };
})();
