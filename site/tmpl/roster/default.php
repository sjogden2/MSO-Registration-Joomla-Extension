<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Uri\Uri;

/**
 * Roster review template — shows a root submission and its children recursively.
 *
 * @var \Joomla\Component\Regforms\Site\View\Roster\HtmlView $this
 */

$tournament = $this->tournament;
$rosterData = $this->rosterData;
$teamUuid = $this->teamUuid;

$jsConfig = [
    'tournamentId' => $tournament->id,
    'teamUuid' => $teamUuid,
    'ajaxUrl' => Uri::base() . 'index.php?option=com_regforms&format=json',
];
?>

<div id="titleSection"></div>
<div id="rosterContent" class="container"></div>

<script>
    const RosterConfig = <?php echo json_encode($jsConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const rosterData = <?php echo json_encode($rosterData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>

<script>
    (function() {
        const { constructSubmitDialog, openErrorDialog, loadingScreen } = RegForms.Dialogs;
        const {openDialog: openSubmitDialog} = constructSubmitDialog(() => {});

        function resendEmail(submissionUuid) {
            loadingScreen.setLoading(true, 'Sending Email...');

            fetch(RosterConfig.ajaxUrl + '&task=form.resendEmail', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: new URLSearchParams({
                    submission_uuid: submissionUuid,
                }),
            })
            .then(r => r.json())
            .then(json => {
                loadingScreen.setLoading(false);
                if (!json.success) {
                    openErrorDialog('Failed to send email: ' + json.message, JSON.stringify(json));
                }
            })
            .catch(err => {
                loadingScreen.setLoading(false);
                openErrorDialog('Failed to send email: ' + err.message, err.stack);
            });
        }

        const titleSection = document.getElementById('titleSection');
        const rosterContent = document.getElementById('rosterContent');

        if (!rosterData || !rosterData.values) {
            openErrorDialog('No submission data found.', JSON.stringify(rosterData));
        } else {
            // Title from root submission values
            const values = rosterData.values;
            const firstValue = Object.values(values)[0] || '';
            const h1 = document.createElement('h1');
            h1.textContent = rosterData.formTitle + (firstValue ? ': ' + firstValue : '');
            titleSection.appendChild(h1);

            // Render root values
            renderValues(rosterContent, rosterData);

            // Render children recursively
            renderChildren(rosterContent, rosterData.children || []);
        }

        function renderValues(container, node) {
            const dl = document.createElement('dl');
            dl.className = 'roster-values';
            for (const [key, value] of Object.entries(node.values)) {
                const dt = document.createElement('dt');
                dt.textContent = key;
                dl.appendChild(dt);
                const dd = document.createElement('dd');
                dd.textContent = value || '—';
                dl.appendChild(dd);
            }
            container.appendChild(dl);
        }

        function renderChildren(container, children) {
            if (!children.length) return;

            // Group children by formTitle
            const groups = {};
            children.forEach(child => {
                const key = child.formTitle || 'Entries';
                if (!groups[key]) groups[key] = [];
                groups[key].push(child);
            });

            for (const [groupTitle, entries] of Object.entries(groups)) {
                const section = document.createElement('div');
                section.className = 'roster-group';

                const h2 = document.createElement('h2');
                h2.textContent = groupTitle + ' (' + entries.length + ')';
                section.appendChild(h2);

                // Build table if entries have values
                if (entries.length > 0 && Object.keys(entries[0].values).length > 0) {
                    const table = document.createElement('table');
                    table.className = 'responsive-table';

                    const thead = document.createElement('thead');
                    const headerRow = document.createElement('tr');
                    const headers = Object.keys(entries[0].values);
                    headers.forEach(key => {
                        const th = document.createElement('th');
                        th.textContent = key;
                        headerRow.appendChild(th);
                    });
                    // Children status column
                    const hasGrandchildren = entries.some(e => e.children && e.children.length > 0);
                    if (hasGrandchildren || entries.some(e => e.relationshipType === 'sub_form')) {
                        const th = document.createElement('th');
                        th.textContent = 'Status';
                        headerRow.appendChild(th);
                    }
                    const actionsTh = document.createElement('th');
                    actionsTh.textContent = 'Actions';
                    headerRow.appendChild(actionsTh);
                    thead.appendChild(headerRow);
                    table.appendChild(thead);

                    const tbody = document.createElement('tbody');
                    entries.forEach(entry => {
                        const tr = document.createElement('tr');
                        headers.forEach((key, i) => {
                            const td = document.createElement(i === 0 ? 'th' : 'td');
                            if (i === 0) td.scope = 'row';
                            td.textContent = entry.values[key] || '';
                            tr.appendChild(td);
                        });

                        if (hasGrandchildren || entries.some(e => e.relationshipType === 'sub_form')) {
                            const statusTd = document.createElement('td');
                            const childCount = (entry.children || []).length;
                            statusTd.textContent = childCount > 0 ? childCount + ' linked' : '—';
                            tr.appendChild(statusTd);
                        }

                        const actionsTd = document.createElement('td');
                        const resendBtn = document.createElement('button');
                        resendBtn.textContent = 'Resend Email';
                        resendBtn.onclick = () => {
                            const name = entry.values[headers[0]] || 'this entry';
                            openSubmitDialog(
                                `Are you sure you want to resend the email to ${name}?`,
                                () => resendEmail(entry.uuid)
                            );
                        };
                        actionsTd.appendChild(resendBtn);
                        tr.appendChild(actionsTd);

                        tbody.appendChild(tr);
                    });
                    table.appendChild(tbody);
                    section.appendChild(table);
                }

                container.appendChild(section);

                // Render nested children
                entries.forEach(entry => {
                    if (entry.children && entry.children.length > 0) {
                        const nested = document.createElement('div');
                        nested.className = 'roster-nested';
                        renderChildren(nested, entry.children);
                        section.appendChild(nested);
                    }
                });
            }
        }
    })();
</script>
