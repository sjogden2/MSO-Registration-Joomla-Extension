document.addEventListener('DOMContentLoaded', function () {
    const opts = (window.Joomla && typeof Joomla.getOptions === 'function')
        ? Joomla.getOptions('com_regforms.schedulesolver') || {}
        : {};

    const applyBtn = document.getElementById('applyProposalBtn');
    if (!applyBtn) return;

    applyBtn.addEventListener('click', function () {
        if (!opts.applyUrl) return;
        if (!confirm('Write the proposed timeslots into each team\u2019s self-schedule submission? Existing values for solved cells will be overwritten.')) return;

        applyBtn.disabled = true;
        const original = applyBtn.innerHTML;
        applyBtn.innerHTML = 'Applying\u2026';

        const body = new FormData();
        body.append('id', String(opts.tournamentId || 0));
        body.append(opts.token || '0123456789abcdef0123456789abcdef', '1');

        fetch(opts.applyUrl, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (resp) { return resp.json(); })
            .then(function (payload) {
                if (payload && payload.success) {
                    const d = payload.data || {};
                    alert('Applied. ' + (d.written || 0) + ' cells written, '
                        + (d.created || 0) + ' new submissions, '
                        + (d.skipped || 0) + ' skipped.');
                    window.location.reload();
                } else {
                    alert('Apply failed: ' + (payload && payload.message ? payload.message : 'unknown error'));
                    applyBtn.disabled = false;
                    applyBtn.innerHTML = original;
                }
            })
            .catch(function (err) {
                alert('Apply failed: ' + err);
                applyBtn.disabled = false;
                applyBtn.innerHTML = original;
            });
    });
});
