<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Joomla\Component\Regforms\Administrator\View\Reminders\HtmlView $this */

$d = $this->data;
$linked = $this->escape($d['linked']->title);
$parent = $this->escape($d['parent']->title);
$total = array_sum(array_map(fn ($g) => count($g['rows']), $d['groups']));
$events = ['on_submit' => 'On submit', 'on_edit' => 'On edit'];
$limit = $d['limit'];
$changed = $d['who'] === 'changed';
$pageUrl = 'index.php?option=com_regforms&view=reminders&tournament_id=' . (int) $this->tournamentId . '&linked_form_id=' . (int) $this->linkedFormId;
$appliedAt = $d['lastApply'] ? HTMLHelper::_('date', $d['lastApply']['appliedAt'], Text::_('DATE_FORMAT_LC2')) : '';
?>
<div id="remindersPage" class="regforms-reminders">
    <?php if ($d['lastApply']) : ?>
        <p class="small mb-2" id="remindersWho">
            Send to:
            <?php if ($changed) : ?>
                <a href="<?php echo Route::_($pageUrl); ?>">entries that have not submitted “<?php echo $linked; ?>”</a> ·
                <strong aria-current="page">teams the Schedule Solver’s last Apply changed (<?php echo $this->escape($appliedAt); ?>)</strong>
            <?php else : ?>
                <strong aria-current="page">entries that have not submitted “<?php echo $linked; ?>”</strong> ·
                <a href="<?php echo Route::_($pageUrl . '&who=changed'); ?>">teams the Schedule Solver’s last Apply changed (<?php echo $this->escape($appliedAt); ?>)</a>
            <?php endif; ?>
        </p>
    <?php endif; ?>
    <p class="lead mb-2">
        <?php if ($changed) : ?>
            <?php $n = count($d['groups']); ?>
            The Schedule Solver’s last Apply (<?php echo $this->escape($appliedAt); ?>) changed “<?php echo $linked; ?>” for
            <strong><?php echo number_format($n); ?></strong> <?php echo $n === 1 ? 'team' : 'teams'; ?>.
        <?php elseif ($total) : ?>
            <strong><?php echo number_format($total); ?></strong> <?php echo $total === 1 ? 'entry' : 'entries'; ?> of “<?php echo $parent; ?>”
            <?php $n = count($d['groups']); ?>
            in <?php echo number_format($n); ?> <?php echo $d['byTeam'] ? ($n === 1 ? 'team' : 'teams') : ($n === 1 ? 'registration' : 'registrations'); ?>
            <?php echo $total === 1 ? 'has' : 'have'; ?> not submitted “<?php echo $linked; ?>”.
        <?php else : ?>
            Every entry of “<?php echo $parent; ?>” has submitted “<?php echo $linked; ?>”.
        <?php endif; ?>
    </p>
    <?php if ($d['testsLeftOut']) : ?>
        <p class="small text-muted" id="testsLeftOut"><?php echo (int) $d['testsLeftOut']; ?> test <?php echo $d['testsLeftOut'] === 1 ? 'entry is' : 'entries are'; ?> not listed (made while the tournament was a draft).</p>
    <?php endif; ?>

    <?php if (!$d['invitations'] && $changed) : ?>
        <div class="alert alert-danger" id="noInvitation">
            “<?php echo $linked; ?>” has no enabled email, so there is nothing to send. Add one (Email templates of
            <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . (int) $d['linked']->id); ?>">“<?php echo $linked; ?>”</a>),
            for example an On edit email with <code>[[editURL]]</code>, or enable the one there is.
        </div>
    <?php elseif (!$d['invitations']) : ?>
        <div class="alert alert-danger" id="noInvitation">
            No email of “<?php echo $parent; ?>” has the link to “<?php echo $linked; ?>”, so there is nothing to send.
            Add <code>[[#linkedFormURL:<?php echo $this->escape($d['linked']->code); ?>]]</code> to an email of
            <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . (int) $d['parent']->id); ?>">“<?php echo $parent; ?>”</a>
            (Email templates), or enable the one that has it.
        </div>
    <?php elseif ($total) : ?>
        <fieldset class="rf-panel mb-3" id="reminderEmails">
            <legend class="h6">Emails to send</legend>
            <?php if ($changed) : ?>
                <p class="small text-muted mb-2">The emails of “<?php echo $linked; ?>” (On edit ones start ticked: Apply marked the entries edited). Each goes to its own recipients, with the times the solver wrote.</p>
            <?php else : ?>
                <p class="small text-muted mb-2">The emails of “<?php echo $parent; ?>” with the link to “<?php echo $linked; ?>”. Each goes to its own recipients, with today’s answers.</p>
            <?php endif; ?>
            <?php foreach ($d['invitations'] as $inv) : ?>
                <div class="form-check">
                    <input class="form-check-input reminder-template" type="checkbox" id="tpl<?php echo $inv['id']; ?>" value="<?php echo $inv['id']; ?>"<?php echo $inv['ticked'] ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="tpl<?php echo $inv['id']; ?>">
                        <?php echo $this->escape($inv['subject']); ?>
                        <span class="badge rf-chip rf-tag"><?php echo $events[$inv['event']] ?? $this->escape($inv['event']); ?></span>
                    </label>
                </div>
            <?php endforeach; ?>
            <div class="form-check mt-2">
                <input class="form-check-input" type="checkbox" id="reminderPrefix">
                <label class="form-check-label" for="reminderPrefix">Start the subject with “<?php echo $this->escape(trim($d['prefix'])); ?>”</label>
            </div>
        </fieldset>
        <?php if ($limit['max'] > 0) : ?>
            <p class="small text-muted" id="limitNote">
                This site sends at most <?php echo (int) $limit['max']; ?> emails per hour (Options → Email):
                <?php echo (int) $limit['left']; ?> can go now. Sending stops at the limit; the rest stay ticked.
            </p>
        <?php endif; ?>

        <div class="d-flex flex-wrap align-items-center gap-2 mb-2" id="reminderActions">
            <button type="button" class="btn btn-sm rf-btn" id="tickAll">Tick all</button>
            <button type="button" class="btn btn-sm rf-btn" id="tickNone">Untick all</button>
            <button type="button" class="btn btn-sm rf-btn" id="previewBtn"><span class="icon-eye" aria-hidden="true"></span> Preview</button>
            <button type="button" class="btn btn-sm btn-primary" id="sendBtn"><span class="icon-envelope" aria-hidden="true"></span> Send</button>
            <span class="small text-muted ms-auto" id="tickCount" aria-live="polite"></span>
        </div>
        <div class="mb-2 regforms-hidden" id="sendProgress">
            <progress class="w-100" id="sendProgressBar" value="0" max="1"></progress>
            <div class="d-flex align-items-center gap-2">
                <span class="small" id="sendProgressText" aria-live="polite"></span>
                <button type="button" class="btn btn-sm rf-btn ms-auto" id="stopBtn">Stop</button>
            </div>
        </div>
        <div id="sendSummary" class="regforms-hidden" role="status"></div>
    <?php endif; ?>

    <?php if ($total) : ?>
        <div class="table-responsive">
            <table class="table table-sm rf-rows-middle" id="remindersTable">
                <thead>
                    <tr>
                        <th class="w-1"><span class="visually-hidden">Send</span></th>
                        <th scope="col">Entry</th>
                        <th scope="col">Recipients</th>
                        <th scope="col">Subject</th>
                        <th scope="col">Last reminded</th>
                        <th scope="col">Result</th>
                    </tr>
                </thead>
                <?php foreach ($d['groups'] as $gi => $g) : ?>
                    <tbody class="reminder-group" data-division="<?php echo (int) $g['division']; ?>">
                        <tr class="rf-group-row">
                            <td><input class="form-check-input group-tick" type="checkbox" id="group<?php echo $gi; ?>"<?php echo $d['invitations'] ? '' : ' disabled'; ?> aria-label="Tick <?php echo $this->escape($g['label']); ?>"></td>
                            <th colspan="5" scope="rowgroup"><label for="group<?php echo $gi; ?>"><?php echo $this->escape($g['label'] !== '' ? $g['label'] : 'Entry #' . $g['division']); ?></label>
                                <?php if ($g['detail'] !== '') : ?><span class="text-muted"> · <?php echo $this->escape($g['detail']); ?></span><?php endif; ?>
                                <span class="small text-muted">(<?php echo count($g['rows']); ?>)</span></th>
                        </tr>
                        <?php foreach ($g['rows'] as $row) : ?>
                            <tr class="reminder-row" data-entry-id="<?php echo (int) $row['id']; ?>">
                                <td><input class="form-check-input row-tick" type="checkbox" id="entry<?php echo (int) $row['id']; ?>"<?php echo $d['invitations'] ? '' : ' disabled'; ?> aria-label="Send to this entry"></td>
                                <td><label for="entry<?php echo (int) $row['id']; ?>"><?php echo $this->escape($row['label'] !== '' ? $row['label'] : 'Entry #' . $row['id']); ?></label></td>
                                <td class="small reminder-to"></td>
                                <td class="small reminder-subject"></td>
                                <td class="small reminder-last"><?php if ($row['lastReminded']) : ?><?php echo HTMLHelper::_('date', $row['lastReminded'], Text::_('DATE_FORMAT_LC5')); ?><?php else : ?><span class="text-muted">&mdash;</span><?php endif; ?></td>
                                <td class="reminder-result"><?php if ($row['lastStatus'] === 'failed') : ?><span class="badge rf-chip rf-error" title="The last email to this entry could not be sent">Last email failed</span><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>
</div>

<dialog id="previewDialog" class="regforms-admin-dialog regforms-preview-dialog" closedby="any">
    <div class="dialog-header">
        <h5>Preview</h5>
        <button type="button" class="btn-close" id="previewDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <label class="small" for="previewTemplate">Email</label>
            <select class="form-select form-select-sm w-auto" id="previewTemplate"></select>
        </div>
        <dl class="row small mb-2">
            <dt class="col-sm-2">To</dt><dd class="col-sm-10" id="previewTo"></dd>
            <dt class="col-sm-2">BCC</dt><dd class="col-sm-10" id="previewBcc"></dd>
            <dt class="col-sm-2">Subject</dt><dd class="col-sm-10" id="previewSubject"></dd>
        </dl>
        <div id="previewError"></div>
        <iframe class="rf-preview-frame" id="previewFrame" sandbox="" title="Email body"></iframe>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="previewDialogCloseBtn">Close</button>
    </div>
</dialog>

<dialog id="sendDialog" class="regforms-admin-dialog" closedby="any">
    <div class="dialog-header">
        <h5>Send reminders</h5>
        <button type="button" class="btn-close" id="sendDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body" id="sendDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="sendDialogCancel">Cancel</button>
        <button type="button" class="btn btn-primary" id="sendDialogConfirm"><span class="icon-envelope" aria-hidden="true"></span> Send</button>
    </div>
</dialog>
