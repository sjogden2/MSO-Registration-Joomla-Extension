/**
 * CSV import screens (tech_docs/ADMIN.md "CSV import"): in-page buttons set the form's task; Import stays disabled
 * until "Import anyway" is ticked when answers have problems (the server checks it again).
 */
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('adminForm');
    if (!form) {
        return;
    }
    form.querySelectorAll('button[data-task]').forEach((btn) => {
        btn.addEventListener('click', () => { form.task.value = btn.dataset.task; });
        const needs = btn.dataset.needs && document.getElementById(btn.dataset.needs);
        if (needs) {
            const sync = () => { btn.disabled = !needs.checked; };
            needs.addEventListener('change', sync);
            sync();
        }
    });
});
