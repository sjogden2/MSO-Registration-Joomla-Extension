<?php

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Regforms\Site\Service\ShownAnswers;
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
$divisionUuid = $data['uuid'];
// Entries always link to their form page; it is read-only unless the tournament accepts writes
$canWrite = $this->canWrite;
$editLabel = $this->escape(Text::_($canWrite ? 'COM_REGFORMS_SUMMARY_VIEW_EDIT' : 'COM_REGFORMS_SUMMARY_VIEW'));
$statusNotice = TournamentStatus::notice($this->displayMode);

$jsConfig = [
    'ajaxUrl' => Uri::base() . 'index.php?option=com_regforms&format=json',
    'divisionUuid' => $divisionUuid,
    'baseUrl' => $baseUrl,
    'csrfToken' => $this->csrfToken,
];

/**
 * Build the edit URL for a submission UUID.
 */
function summaryEditUrl(string $baseUrl, string $uuid, string $divisionUuid): string
{
    return $baseUrl . '&edit_form=' . urlencode($uuid) . '&return_to=' . urlencode($divisionUuid);
}
?>

<div class="com-regforms com-regforms-summary" id="regformsSummary">
<?php // N30: the visitor's Table / List choice, applied before the entries are drawn (CSS shows one of the two) ?>
<script>
    try { if (localStorage.getItem('regforms.summaryView') === 'list') document.getElementById('regformsSummary').dataset.view = 'list'; } catch (e) {}
</script>

<div id="titleSection">
    <h1><?= $this->escape($data['formTitle']) ?></h1>
</div>

<?php if ($statusNotice !== '') : ?>
<p class="regforms-status-notice regforms-status-notice--<?= $this->escape($this->displayMode) ?>" role="status"><?= $this->escape($statusNotice) ?></p>
<?php endif; ?>

<?php if (array_filter($data['subFormGroups'], fn ($g) => !empty($g['entries']))) : ?>
<div class="summary-view-switch" role="group" aria-label="<?= $this->escape(Text::_('COM_REGFORMS_SUMMARY_SHOW_AS')) ?>" hidden>
    <button type="button" class="btn" data-view="table" aria-pressed="true"><?= Text::_('COM_REGFORMS_SUMMARY_TABLE') ?></button>
    <button type="button" class="btn" data-view="list" aria-pressed="false"><?= Text::_('COM_REGFORMS_SUMMARY_LIST') ?></button>
</div>
<?php endif; ?>

<!-- Division entry values -->
<div class="summary-section">
    <h2><?= $this->escape($data['formTitle']) ?></h2>
    <?php if (!empty($data['fields'])) : ?>
        <dl class="summary-fields">
            <?php foreach ($data['fields'] as $field) : ?>
                <dt><?= $this->escape($field['label']) ?></dt>
                <dd><?= $this->escape($field['text'] !== '' ? $field['text'] : "\u{2014}") ?></dd>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>

    <div class="summary-actions">
        <a href="<?= $this->escape(summaryEditUrl($baseUrl, $data['uuid'], $divisionUuid)) ?>" class="btn btn-edit"><?= $editLabel ?></a>
        <?php if ($canWrite) : ?>
            <button type="button" class="btn btn-resend" data-uuid="<?= $this->escape($data['uuid']) ?>"><?= Text::_('COM_REGFORMS_SUMMARY_RESEND') ?></button>
        <?php endif; ?>
    </div>

    <?php if (!empty($data['linkedForms'])) : ?>
        <div class="summary-linked-forms">
            <h3><?= Text::_('COM_REGFORMS_SUMMARY_LINKED_FORMS') ?></h3>
            <ul>
                <?php foreach ($data['linkedForms'] as $lf) : ?>
                    <li>
                        <?= $this->escape($lf['formTitle']) ?>:
                        <?php if ($lf['submitted']) : ?>
                            <span class="status-submitted"><?= $this->escape(Text::sprintf('COM_REGFORMS_SUMMARY_SUBMITTED_STATUS', $lf['status'])) ?></span>
                        <?php else : ?>
                            <span class="status-not-submitted"><?= Text::_('COM_REGFORMS_SUMMARY_NOT_SUBMITTED') ?></span>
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
            // The same columns and values as the email's [[#table]] (ShownAnswers::table)
            $table = ShownAnswers::table(array_column($group['entries'], 'fields'));
            $headers = $table['columns'];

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
            <table class="responsive-table summary-view-table">
                <thead>
                    <tr>
                        <?php foreach ($headers as $header) : ?>
                            <th><?= $this->escape($header) ?></th>
                        <?php endforeach; ?>
                        <?php foreach ($linkedFormTitles as $lfTitle) : ?>
                            <th><?= $this->escape($lfTitle) ?></th>
                        <?php endforeach; ?>
                        <th><?= Text::_('COM_REGFORMS_SUMMARY_ACTIONS') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($group['entries'] as $e => $entry) :
                        $cells = array_values($table['rows'][$e]);
                        // Build a title => linked form map
                        $lfMap = [];
                        foreach ($entry['linkedForms'] as $lf) {
                            $lfMap[$lf['formTitle']] = $lf;
                        }
                    ?>
                        <tr>
                            <?php foreach ($cells as $i => $cell) : ?>
                                <?php if ($i === 0) : ?>
                                    <th scope="row"><?= $this->escape($cell) ?></th>
                                <?php else : ?>
                                    <td><?= $this->escape($cell) ?></td>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php foreach ($linkedFormTitles as $lfTitle) :
                                $lf = $lfMap[$lfTitle] ?? null;
                            ?>
                                <td>
                                    <?php if ($lf && $lf['submitted']) : ?>
                                        <span class="status-submitted"><?= Text::_('COM_REGFORMS_SUMMARY_SUBMITTED') ?></span>
                                    <?php else : ?>
                                        <span class="status-not-submitted"><?= Text::_('COM_REGFORMS_SUMMARY_NOT_SUBMITTED') ?></span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                            <td>
                                <div class="actions-cell">
                                    <a href="<?= $this->escape(summaryEditUrl($baseUrl, $entry['uuid'], $divisionUuid)) ?>" class="btn btn-edit btn-sm"><?= $editLabel ?></a>
                                    <?php if ($canWrite) : ?>
                                        <button type="button" class="btn btn-resend btn-sm" data-uuid="<?= $this->escape($entry['uuid']) ?>"><?= Text::_('COM_REGFORMS_SUMMARY_RESEND') ?></button>
                                        <button type="button" class="btn btn-delete btn-sm" data-uuid="<?= $this->escape($entry['uuid']) ?>"><?= Text::_('COM_REGFORMS_SUMMARY_DELETE') ?></button>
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
                                                    $firstVal = !empty($nested['fields']) ? $nested['fields'][0]['text'] : '';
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

            <?php // List view (N30): each entry as its own list, the questions it shows, as on the division entry ?>
            <div class="summary-view-list">
                <?php foreach ($group['entries'] as $e => $entry) :
                    $name = array_values($table['rows'][$e])[0] ?? '';
                ?>
                    <section class="summary-entry">
                        <h3><?= $this->escape($name !== '' ? $name : $group['formTitle'] . ' ' . ($e + 1)) ?></h3>
                        <dl class="summary-fields">
                            <?php foreach ($entry['fields'] as $field) : ?>
                                <dt><?= $this->escape($field['label']) ?></dt>
                                <dd><?= $this->escape($field['text'] !== '' ? $field['text'] : "\u{2014}") ?></dd>
                            <?php endforeach; ?>
                            <?php foreach ($entry['linkedForms'] as $lf) : ?>
                                <dt><?= $this->escape($lf['formTitle']) ?></dt>
                                <dd><?php if ($lf['submitted']) : ?><span class="status-submitted"><?= Text::_('COM_REGFORMS_SUMMARY_SUBMITTED') ?></span><?php else : ?><span class="status-not-submitted"><?= Text::_('COM_REGFORMS_SUMMARY_NOT_SUBMITTED') ?></span><?php endif; ?></dd>
                            <?php endforeach; ?>
                            <?php foreach ($entry['subFormGroups'] ?? [] as $nestedGroup) :
                                if (empty($nestedGroup['entries'])) {
                                    continue;
                                }
                            ?>
                                <dt><?= $this->escape($nestedGroup['formTitle']) ?> (<?= count($nestedGroup['entries']) ?>)</dt>
                                <dd><?= $this->escape(implode(', ', array_map(fn ($n) => (!empty($n['fields']) ? $n['fields'][0]['text'] : '') ?: $n['uuid'], $nestedGroup['entries']))) ?></dd>
                            <?php endforeach; ?>
                        </dl>
                        <div class="summary-actions">
                            <a href="<?= $this->escape(summaryEditUrl($baseUrl, $entry['uuid'], $divisionUuid)) ?>" class="btn btn-edit btn-sm"><?= $editLabel ?></a>
                            <?php if ($canWrite) : ?>
                                <button type="button" class="btn btn-resend btn-sm" data-uuid="<?= $this->escape($entry['uuid']) ?>"><?= Text::_('COM_REGFORMS_SUMMARY_RESEND') ?></button>
                                <button type="button" class="btn btn-delete btn-sm" data-uuid="<?= $this->escape($entry['uuid']) ?>"><?= Text::_('COM_REGFORMS_SUMMARY_DELETE') ?></button>
                            <?php endif; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php else : ?>
            <p><?= Text::_('COM_REGFORMS_SUMMARY_NO_ENTRIES') ?></p>
        <?php endif; ?>

        <?php if ($canWrite) : ?>
            <div class="summary-actions">
                <a href="<?= $this->escape($baseUrl . '&form=' . (int) $group['formDefinitionId'] . '&linked_to=' . urlencode($data['uuid']) . '&return_to=' . urlencode($divisionUuid)) ?>" class="btn btn-add"><?= $this->escape(Text::sprintf('COM_REGFORMS_FORM_ADD', $group['formTitle'])) ?></a>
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
        title.textContent = RegForms.t('COM_REGFORMS_SUMMARY_SUCCESS');
        header.append(title);
        body.append(document.createTextNode(message));
        const closeBtn = document.createElement('button');
        closeBtn.textContent = RegForms.t('COM_REGFORMS_CLOSE');
        closeBtn.onclick = () => dialog.close();
        actions.append(closeBtn);
        dialog.showModal();
    }

    function resendEmail(submissionUuid) {
        loadingScreen.setLoading(true, RegForms.t('COM_REGFORMS_SUMMARY_SENDING'));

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
                showSuccessDialog(json.message || RegForms.t('COM_REGFORMS_EMAIL_RESENT'));
            } else {
                openErrorDialog(RegForms.t('COM_REGFORMS_SUMMARY_SEND_FAILED', json.message), JSON.stringify(json));
            }
        })
        .catch(err => {
            loadingScreen.setLoading(false);
            openErrorDialog(RegForms.t('COM_REGFORMS_SUMMARY_SEND_FAILED', err.message), err.stack);
        });
    }

    function deleteSubmission(submissionUuid) {
        loadingScreen.setLoading(true, RegForms.t('COM_REGFORMS_SUMMARY_DELETING'));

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
                openErrorDialog(RegForms.t('COM_REGFORMS_SUMMARY_DELETE_FAILED', json.message), JSON.stringify(json));
            }
        })
        .catch(err => {
            loadingScreen.setLoading(false);
            openErrorDialog(RegForms.t('COM_REGFORMS_SUMMARY_DELETE_FAILED', err.message), err.stack);
        });
    }

    // Table / List (N30): per visitor, remembered in this browser
    const summary = document.getElementById('regformsSummary');
    const viewSwitch = summary.querySelector('.summary-view-switch');
    if (viewSwitch) {
        const show = (view) => {
            if (view === 'list') summary.dataset.view = 'list';
            else delete summary.dataset.view;
            viewSwitch.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.view === (view === 'list' ? 'list' : 'table'))));
        };
        show(summary.dataset.view);
        viewSwitch.hidden = false;
        viewSwitch.addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-view]');
            if (!btn) return;
            show(btn.dataset.view);
            try { localStorage.setItem('regforms.summaryView', btn.dataset.view); } catch (err) {}
        });
    }

    document.querySelectorAll('.btn-resend').forEach(btn => {
        btn.addEventListener('click', () => {
            const uuid = btn.dataset.uuid;
            openConfirmDialog(
                RegForms.t('COM_REGFORMS_SUMMARY_CONFIRM_RESEND'),
                () => resendEmail(uuid)
            );
        });
    });

    document.querySelectorAll('.btn-delete').forEach(btn => {
        btn.addEventListener('click', () => {
            const uuid = btn.dataset.uuid;
            openConfirmDialog(
                RegForms.t('COM_REGFORMS_SUMMARY_CONFIRM_DELETE'),
                () => deleteSubmission(uuid)
            );
        });
    });
});
</script>
