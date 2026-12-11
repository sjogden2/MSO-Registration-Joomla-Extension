<?php

defined('_JEXEC') or die;

use Joomla\CMS\Uri\Uri;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;

/**
 * Submission summary template — shows a submission and its children with
 * view/edit/resend buttons.
 *
 * @var \Joomla\Component\Regforms\Site\View\Form\HtmlView $this
 */

$tournament = $this->tournament;
$data = $this->summaryData;
$slug = $tournament->slug;
$baseUrl = Uri::root(true) . '/index.php?option=com_regforms&slug=' . urlencode($slug);
$rootUuid = $data['uuid'];
// Entries always link to their form page; it is read-only unless the tournament accepts writes
$canWrite = $this->canWrite;
$editLabel = $canWrite ? 'View/Edit' : 'View';
$statusNotice = TournamentStatus::notice($this->displayMode);

$jsConfig = [
    'ajaxUrl' => Uri::base() . 'index.php?option=com_regforms&format=json',
    'rootUuid' => $rootUuid,
    'baseUrl' => $baseUrl,
    'csrfToken' => $this->csrfToken,
];

/**
 * Build the edit URL for a submission UUID.
 */
function summaryEditUrl(string $baseUrl, string $uuid, string $rootUuid): string
{
    return $baseUrl . '&edit_form=' . urlencode($uuid) . '&return_to=' . urlencode($rootUuid);
}
?>

<div class="com-regforms com-regforms-summary">

<div id="titleSection">
    <h1><?= $this->escape($data['formTitle']) ?></h1>
</div>

<?php if ($statusNotice !== '') : ?>
<p class="regforms-status-notice regforms-status-notice--<?= $this->escape($this->displayMode) ?>" role="status"><?= $this->escape($statusNotice) ?></p>
<?php endif; ?>

<!-- Root submission values -->
<div class="summary-section">
    <h2><?= $this->escape($data['formTitle']) ?></h2>
    <?php if (!empty($data['fields'])) : ?>
        <dl class="summary-fields">
            <?php foreach ($data['fields'] as $field) : ?>
                <dt><?= $this->escape($field['label']) ?></dt>
                <dd><?= $this->escape(($v = str_replace(':selected', '', $field['value'])) && preg_match('/^\d{2}:\d{2}$/', $v) ? date('h:i A', strtotime($v)) : ($v ?: "\u{2014}")) ?></dd>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>

    <div class="summary-actions">
        <a href="<?= $this->escape(summaryEditUrl($baseUrl, $data['uuid'], $rootUuid)) ?>" class="btn btn-edit"><?= $editLabel ?></a>
        <?php if ($canWrite) : ?>
            <button type="button" class="btn btn-resend" data-uuid="<?= $this->escape($data['uuid']) ?>">Resend Email</button>
        <?php endif; ?>
    </div>

    <?php if (!empty($data['linkedForms'])) : ?>
        <div class="summary-linked-forms">
            <h3>Linked Forms</h3>
            <ul>
                <?php foreach ($data['linkedForms'] as $lf) : ?>
                    <li>
                        <?= $this->escape($lf['formTitle']) ?>:
                        <?php if ($lf['submitted']) : ?>
                            <span class="status-submitted">Submitted (<?= $this->escape($lf['status']) ?>)</span>
                        <?php else : ?>
                            <span class="status-not-submitted">Not submitted</span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
</div>

<!-- Sub-form groups -->
<?php foreach ($data['subFormGroups'] as $group) : ?>
    <div class="summary-section">
        <h2><?= $this->escape($group['formTitle']) ?> (<?= count($group['entries']) ?>)</h2>

        <?php if (!empty($group['entries'])) :
            // Table headers: every field label any entry has, in form order (an entry's hidden questions have no
            // answer, so a column can come from a later entry)
            $headers = [];
            foreach ($group['entries'] as $entry) {
                foreach ($entry['fields'] as $f) {
                    $headers[$f['label']] = min($headers[$f['label']] ?? PHP_INT_MAX, $f['sort']);
                }
            }
            asort($headers, SORT_NUMERIC);
            $headers = array_map('strval', array_keys($headers));

            // Collect linked form titles for status columns
            $linkedFormTitles = [];
            foreach ($group['entries'] as $entry) {
                foreach ($entry['linkedForms'] as $lf) {
                    if (!in_array($lf['formTitle'], $linkedFormTitles, true)) {
                        $linkedFormTitles[] = $lf['formTitle'];
                    }
                }
            }
        ?>
            <table class="responsive-table">
                <thead>
                    <tr>
                        <?php foreach ($headers as $header) : ?>
                            <th><?= $this->escape($header) ?></th>
                        <?php endforeach; ?>
                        <?php foreach ($linkedFormTitles as $lfTitle) : ?>
                            <th><?= $this->escape($lfTitle) ?></th>
                        <?php endforeach; ?>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($group['entries'] as $entry) :
                        // Build a label => value map for quick lookup
                        $valMap = [];
                        foreach ($entry['fields'] as $f) {
                            $valMap[$f['label']] = $f['value'];
                        }
                        // Build a title => linked form map
                        $lfMap = [];
                        foreach ($entry['linkedForms'] as $lf) {
                            $lfMap[$lf['formTitle']] = $lf;
                        }
                    ?>
                        <tr>
                            <?php foreach ($headers as $i => $header) : ?>
                                <?php if ($i === 0) : ?>
                                    <th scope="row"><?= $this->escape($valMap[$header] ?? '') ?></th>
                                <?php else : ?>
                                    <td><?= $this->escape($valMap[$header] ?? '') ?></td>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php foreach ($linkedFormTitles as $lfTitle) :
                                $lf = $lfMap[$lfTitle] ?? null;
                            ?>
                                <td>
                                    <?php if ($lf && $lf['submitted']) : ?>
                                        <span class="status-submitted">Submitted</span>
                                    <?php else : ?>
                                        <span class="status-not-submitted">Not submitted</span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                            <td>
                                <div class="actions-cell">
                                    <a href="<?= $this->escape(summaryEditUrl($baseUrl, $entry['uuid'], $rootUuid)) ?>" class="btn btn-edit btn-sm"><?= $editLabel ?></a>
                                    <?php if ($canWrite) : ?>
                                        <button type="button" class="btn btn-resend btn-sm" data-uuid="<?= $this->escape($entry['uuid']) ?>">Resend Email</button>
                                        <button type="button" class="btn btn-delete btn-sm" data-uuid="<?= $this->escape($entry['uuid']) ?>">Delete</button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>

                        <?php // Render nested sub-form groups for this entry (if any)
                        if (!empty($entry['subFormGroups'])) :
                            foreach ($entry['subFormGroups'] as $nestedGroup) :
                                if (!empty($nestedGroup['entries'])) : ?>
                                    <tr class="nested-subform-row">
                                        <td colspan="<?= count($headers) + count($linkedFormTitles) + 1 ?>">
                                            <strong><?= $this->escape($nestedGroup['formTitle']) ?> (<?= count($nestedGroup['entries']) ?>)</strong>
                                            <ul class="nested-list">
                                                <?php foreach ($nestedGroup['entries'] as $nested) :
                                                    $firstVal = !empty($nested['fields']) ? $nested['fields'][0]['value'] : '';
                                                ?>
                                                    <li><?= $this->escape($firstVal ?: $nested['uuid']) ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </td>
                                    </tr>
                                <?php endif;
                            endforeach;
                        endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else : ?>
            <p>No entries yet.</p>
        <?php endif; ?>

        <?php if ($canWrite) : ?>
            <div class="summary-actions">
                <a href="<?= $this->escape($baseUrl . '&form=' . (int) $group['formDefinitionId'] . '&linked_to=' . urlencode($data['uuid']) . '&return_to=' . urlencode($rootUuid)) ?>" class="btn btn-add">Add <?= $this->escape($group['formTitle']) ?></a>
            </div>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

</div>

<script>
    const SummaryConfig = <?= json_encode($jsConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const { constructDialog, constructSubmitDialog, openErrorDialog, loadingScreen } = RegForms.Dialogs;
    const {openDialog: openConfirmDialog} = constructSubmitDialog(() => {});

    function showSuccessDialog(message) {
        const { dialog, header, body, actions } = constructDialog();
        const title = document.createElement('h2');
        title.textContent = 'Success';
        header.append(title);
        body.append(document.createTextNode(message));
        const closeBtn = document.createElement('button');
        closeBtn.textContent = 'Close';
        closeBtn.onclick = () => dialog.close();
        actions.append(closeBtn);
        dialog.showModal();
    }

    function resendEmail(submissionUuid) {
        loadingScreen.setLoading(true, 'Sending Email...');

        fetch(SummaryConfig.ajaxUrl + '&task=form.resendEmail', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                ...(SummaryConfig.csrfToken ? { 'X-CSRF-Token': SummaryConfig.csrfToken } : {}),
            },
            body: new URLSearchParams({
                submission_uuid: submissionUuid,
            }),
        })
        .then(r => RegForms.parseJsonResponse(r))
        .then(json => {
            loadingScreen.setLoading(false);
            if (json.success) {
                showSuccessDialog('Email sent successfully.');
            } else {
                openErrorDialog('Failed to send email: ' + json.message, JSON.stringify(json));
            }
        })
        .catch(err => {
            loadingScreen.setLoading(false);
            openErrorDialog('Failed to send email: ' + err.message, err.stack);
        });
    }

    function deleteSubmission(submissionUuid) {
        loadingScreen.setLoading(true, 'Deleting entry...');

        fetch(SummaryConfig.ajaxUrl + '&task=form.delete', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                ...(SummaryConfig.csrfToken ? { 'X-CSRF-Token': SummaryConfig.csrfToken } : {}),
            },
            body: new URLSearchParams({
                submission_uuid: submissionUuid,
            }),
        })
        .then(r => RegForms.parseJsonResponse(r))
        .then(json => {
            loadingScreen.setLoading(false);
            if (json.success) {
                window.location.reload();
            } else {
                openErrorDialog('Failed to delete entry: ' + json.message, JSON.stringify(json));
            }
        })
        .catch(err => {
            loadingScreen.setLoading(false);
            openErrorDialog('Failed to delete entry: ' + err.message, err.stack);
        });
    }

    document.querySelectorAll('.btn-resend').forEach(btn => {
        btn.addEventListener('click', () => {
            const uuid = btn.dataset.uuid;
            openConfirmDialog(
                'Are you sure you want to resend the email? Emails are automatically sent when you edit your registration submission, so you may not need to send again.',
                () => resendEmail(uuid)
            );
        });
    });

    document.querySelectorAll('.btn-delete').forEach(btn => {
        btn.addEventListener('click', () => {
            const uuid = btn.dataset.uuid;
            openConfirmDialog(
                'Are you sure you want to delete this entry? This action cannot be undone.',
                () => deleteSubmission(uuid)
            );
        });
    });
});
</script>
