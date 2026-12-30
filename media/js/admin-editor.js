/**
 * Admin editors (plan Phase 10): dismissible notices and copy buttons. tech_docs/ADMIN.md "Editor layout".
 */
document.addEventListener('DOMContentLoaded', () => {
    // P2: a notice shown until this admin dismisses it in this browser (data-dismiss-key)
    document.querySelectorAll('[data-dismiss-key]').forEach((box) => {
        const key = box.dataset.dismissKey;
        let dismissed = false;
        try { dismissed = localStorage.getItem(key) === '1'; } catch (e) { /* storage off: always shown */ }
        if (dismissed) {
            box.remove();
            return;
        }
        box.classList.remove('regforms-hidden');
        box.querySelector('[data-dismiss]')?.addEventListener('click', () => {
            try { localStorage.setItem(key, '1'); } catch (e) { /* storage off: gone for this page only */ }
            box.remove();
        });
    });

    // P7: copy a value (the public address) to the clipboard; the button says so for a moment
    document.querySelectorAll('[data-copy]').forEach((btn) => {
        btn.addEventListener('click', () => {
            navigator.clipboard.writeText(btn.dataset.copy).then(() => {
                const before = btn.innerHTML;
                btn.replaceChildren(Object.assign(document.createElement('span'), { className: 'icon-check', ariaHidden: 'true' }),
                    ' ' + Joomla.Text._('COM_REGFORMS_PUBLIC_URL_COPIED'));
                setTimeout(() => { btn.innerHTML = before; }, 1500);
            });
        });
    });
});
