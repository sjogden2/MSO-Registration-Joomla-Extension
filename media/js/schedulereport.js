/**
 * Schedule report page (tech_docs/ADMIN.md "Schedule report"): the Show filter hides the team rows, and the lines of
 * the Flags table, without the chosen flag (each row lists its flags in data-flags).
 */
document.addEventListener('DOMContentLoaded', function () {
    const filter = document.getElementById('reportFilter');
    const table = document.getElementById('scheduleReportTable');
    const flagLines = document.getElementById('reportFlags');
    const showing = document.getElementById('reportShowing');
    if (!filter || !table) return;

    const matches = function (tr, want) {
        const flags = (tr.dataset.flags || '').split(' ').filter(Boolean);
        return want === '' || (want === 'any' ? flags.some(function (f) { return f !== 'not_submitted'; }) : flags.includes(want));
    };

    function apply() {
        const want = filter.value;
        const rows = table.querySelectorAll('tbody tr');
        let shown = 0;
        rows.forEach(function (tr) {
            tr.hidden = !matches(tr, want);
            if (!tr.hidden) shown++;
        });
        if (flagLines) {
            flagLines.querySelectorAll('tbody tr').forEach(function (tr) { tr.hidden = !matches(tr, want); });
        }
        showing.textContent = showing.dataset.template.replace('%1$d', shown).replace('%2$d', rows.length);
    }

    filter.addEventListener('change', apply);
    apply();
});
