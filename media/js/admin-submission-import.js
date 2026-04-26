// Map-stage helpers for the CSV import wizard.
// Wires the Reset-to-auto-map, Ignore-unmapped, and filter controls.
(function () {
    'use strict';

    function refreshStatusBadge(row) {
        var select = row.querySelector('.map-target-select');
        var badge = row.querySelector('.map-status');
        if (!select || !badge) return;

        var auto = row.dataset.autoTarget || 'ignore';
        var current = select.value || 'ignore';

        badge.classList.remove(
            'bg-secondary', 'bg-success', 'bg-warning', 'text-dark',
            'bg-info', 'bg-primary'
        );

        if (current === 'ignore') {
            badge.classList.add('bg-secondary');
            badge.textContent = 'Ignored';
        } else if (current === auto && auto !== 'ignore') {
            badge.classList.add('bg-success');
            badge.textContent = 'Auto';
        } else {
            badge.classList.add('bg-primary');
            badge.textContent = 'Manual';
        }
    }

    function init() {
        var table = document.getElementById('mapTable');
        if (!table) return;

        var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr'));

        rows.forEach(function (row) {
            var select = row.querySelector('.map-target-select');
            if (!select) return;
            select.addEventListener('change', function () { refreshStatusBadge(row); });
        });

        var btnReset = document.getElementById('btnResetAuto');
        if (btnReset) {
            btnReset.addEventListener('click', function () {
                rows.forEach(function (row) {
                    var select = row.querySelector('.map-target-select');
                    if (!select) return;
                    select.value = row.dataset.autoTarget || 'ignore';
                    refreshStatusBadge(row);
                });
            });
        }

        var btnIgnore = document.getElementById('btnIgnoreUnmapped');
        if (btnIgnore) {
            btnIgnore.addEventListener('click', function () {
                rows.forEach(function (row) {
                    var select = row.querySelector('.map-target-select');
                    if (!select) return;
                    if (select.value === '' || select.value === 'ignore') {
                        select.value = 'ignore';
                        refreshStatusBadge(row);
                    }
                });
            });
        }

        var filter = document.getElementById('mapFilter');
        if (filter) {
            filter.addEventListener('input', function () {
                var q = filter.value.trim().toLowerCase();
                rows.forEach(function (row) {
                    var hay = row.dataset.filter || '';
                    row.style.display = q === '' || hay.indexOf(q) !== -1 ? '' : 'none';
                });
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
