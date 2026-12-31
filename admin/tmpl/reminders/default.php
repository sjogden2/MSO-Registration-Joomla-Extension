<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;

/** @var \Joomla\Component\Regforms\Administrator\View\Reminders\HtmlView $this */

$d = $this->data;
$linked = $this->escape($d['linked']->title);
$parent = $this->escape($d['parent']->title);
$total = array_sum(array_map(fn ($g) => count($g['rows']), $d['groups']));
$events = RegformsHelper::getEmailEventLabels();
$limit = $d['limit'];
$changed = $d['who'] === 'changed';
$pageUrl = 'index.php?option=com_regforms&view=reminders&tournament_id=' . (int) $this->tournamentId . '&linked_form_id=' . (int) $this->linkedFormId;
$appliedAt = $d['lastApply'] ? HTMLHelper::_('date', $d['lastApply']['appliedAt'], Text::_('DATE_FORMAT_LC2')) : '';
?>
<div id="remindersPage" class="regforms-reminders">
    <?php if ($d['lastApply']) : ?>
        <p class="small mb-2" id="remindersWho">
            <?php echo Text::_('COM_REGFORMS_REMINDERS_SEND_TO'); ?>
            <?php $whoMissing = Text::sprintf('COM_REGFORMS_REMINDERS_WHO_MISSING', $linked);
            $whoChanged = Text::sprintf('COM_REGFORMS_REMINDERS_WHO_CHANGED', $this->escape($appliedAt)); ?>
            <?php if ($changed) : ?>
                <a href="<?php echo Route::_($pageUrl); ?>"><?php echo $whoMissing; ?></a> ·
                <strong aria-current="page"><?php echo $whoChanged; ?></strong>
            <?php else : ?>
                <strong aria-current="page"><?php echo $whoMissing; ?></strong> ·
                <a href="<?php echo Route::_($pageUrl . '&who=changed'); ?>"><?php echo $whoChanged; ?></a>
            <?php endif; ?>
        </p>
    <?php endif; ?>
    <?php $n = count($d['groups']); ?>
    <p class="lead mb-2" id="remindersLead">
        <?php if ($changed) : ?>
            <?php echo Text::plural('COM_REGFORMS_REMINDERS_CHANGED_N', $n, number_format($n), $this->escape($appliedAt), $linked); ?>
        <?php elseif ($total) : ?>
            <?php echo Text::plural('COM_REGFORMS_REMINDERS_MISSING_N', $total, number_format($total), $parent,
                Text::plural($d['byTeam'] ? 'COM_REGFORMS_REMINDERS_N_TEAMS' : 'COM_REGFORMS_REMINDERS_N_REGISTRATIONS', $n, number_format($n)), $linked); ?>
        <?php else : ?>
            <?php // P46: nobody to remind, and why ?>
            <?php echo Text::sprintf($d['parentEntries'] ? 'COM_REGFORMS_REMINDERS_ALL_SUBMITTED' : 'COM_REGFORMS_REMINDERS_NO_ENTRIES', $parent, $linked); ?>
        <?php endif; ?>
    </p>
    <?php if ($d['testsLeftOut']) : ?>
        <p class="small text-muted" id="testsLeftOut"><?php echo Text::plural('COM_REGFORMS_REMINDERS_TESTS_LEFT_OUT', (int) $d['testsLeftOut']); ?></p>
    <?php endif; ?>

    <?php if (!$d['invitations'] && $changed) : ?>
        <div class="alert alert-danger" id="noInvitation">
            <?php echo Text::sprintf('COM_REGFORMS_REMINDERS_NO_INVITATION_CHANGED', $linked,
                '<a href="' . Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . (int) $d['linked']->id) . '">“' . $linked . '”</a>',
                '<code>[[editURL]]</code>'); ?>
        </div>
    <?php elseif (!$d['invitations']) : ?>
        <div class="alert alert-danger" id="noInvitation">
            <?php echo Text::sprintf('COM_REGFORMS_REMINDERS_NO_INVITATION', $parent, $linked,
                '<code>[[#linkedFormURL:' . $this->escape($d['linked']->code) . ']]</code>',
                '<a href="' . Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . (int) $d['parent']->id) . '">“' . $parent . '”</a>'); ?>
        </div>
    <?php elseif ($total) : ?>
        <fieldset class="rf-panel mb-3" id="reminderEmails">
            <legend class="h6"><?php echo Text::_('COM_REGFORMS_REMINDERS_EMAILS_LEGEND'); ?></legend>
            <p class="small text-muted mb-2"><?php echo $changed ? Text::sprintf('COM_REGFORMS_REMINDERS_EMAILS_HELP_CHANGED', $linked) : Text::sprintf('COM_REGFORMS_REMINDERS_EMAILS_HELP', $parent, $linked); ?></p>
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
                <label class="form-check-label" for="reminderPrefix"><?php echo Text::sprintf('COM_REGFORMS_REMINDERS_PREFIX', $this->escape(trim($d['prefix']))); ?></label>
            </div>
        </fieldset>
        <?php if ($limit['max'] > 0) : ?>
            <p class="small text-muted" id="limitNote">
                <?php echo Text::sprintf('COM_REGFORMS_REMINDERS_LIMIT', (int) $limit['max'], (int) $limit['left']); ?>
            </p>
        <?php endif; ?>

        <div class="d-flex flex-wrap align-items-center gap-2 mb-2" id="reminderActions">
            <button type="button" class="btn btn-sm rf-btn" id="tickAll"><?php echo Text::_('COM_REGFORMS_REMINDERS_TICK_ALL'); ?></button>
            <button type="button" class="btn btn-sm rf-btn" id="tickNone"><?php echo Text::_('COM_REGFORMS_REMINDERS_UNTICK_ALL'); ?></button>
            <button type="button" class="btn btn-sm rf-btn" id="previewBtn"><span class="icon-eye" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_REMINDERS_PREVIEW'); ?></button>
            <button type="button" class="btn btn-sm btn-primary" id="sendBtn"><span class="icon-envelope" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_REMINDERS_SEND'); ?></button>
            <span class="small text-muted ms-auto" id="tickCount" aria-live="polite"></span>
        </div>
        <div class="mb-2 regforms-hidden" id="sendProgress">
            <progress class="w-100" id="sendProgressBar" value="0" max="1"></progress>
            <div class="d-flex align-items-center gap-2">
                <span class="small" id="sendProgressText" aria-live="polite"></span>
                <button type="button" class="btn btn-sm rf-btn ms-auto" id="stopBtn"><?php echo Text::_('COM_REGFORMS_REMINDERS_STOP'); ?></button>
            </div>
        </div>
        <div id="sendSummary" class="regforms-hidden" role="status"></div>
    <?php endif; ?>

    <?php if ($total) : ?>
        <div class="table-responsive">
            <table class="table table-sm rf-rows-middle" id="remindersTable">
                <thead>
                    <tr>
                        <th class="w-1"><span class="visually-hidden"><?php echo Text::_('COM_REGFORMS_REMINDERS_COL_SEND'); ?></span></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_REMINDERS_COL_ENTRY'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_REMINDERS_COL_RECIPIENTS'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_REMINDERS_COL_SUBJECT'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_REMINDERS_COL_LAST'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_REMINDERS_COL_RESULT'); ?></th>
                    </tr>
                </thead>
                <?php foreach ($d['groups'] as $gi => $g) : ?>
                    <tbody class="reminder-group" data-division="<?php echo (int) $g['division']; ?>">
                        <tr class="rf-group-row">
                            <td><input class="form-check-input group-tick" type="checkbox" id="group<?php echo $gi; ?>"<?php echo $d['invitations'] ? '' : ' disabled'; ?> aria-label="<?php echo $this->escape(Text::sprintf('COM_REGFORMS_REMINDERS_TICK_GROUP', $g['label'])); ?>"></td>
                            <th colspan="5" scope="rowgroup"><label for="group<?php echo $gi; ?>"><?php echo $this->escape($g['label'] !== '' ? $g['label'] : Text::sprintf('COM_REGFORMS_REMINDERS_ENTRY_N', $g['division'])); ?></label>
                                <?php if ($g['detail'] !== '') : ?><span class="text-muted"> · <?php echo $this->escape($g['detail']); ?></span><?php endif; ?>
                                <span class="small text-muted">(<?php echo count($g['rows']); ?>)</span></th>
                        </tr>
                        <?php foreach ($g['rows'] as $row) : ?>
                            <tr class="reminder-row" data-entry-id="<?php echo (int) $row['id']; ?>">
                                <td><input class="form-check-input row-tick" type="checkbox" id="entry<?php echo (int) $row['id']; ?>"<?php echo $d['invitations'] ? '' : ' disabled'; ?> aria-label="<?php echo $this->escape(Text::_('COM_REGFORMS_REMINDERS_TICK_ROW')); ?>"></td>
                                <td><label for="entry<?php echo (int) $row['id']; ?>"><?php echo $this->escape($row['label'] !== '' ? $row['label'] : Text::sprintf('COM_REGFORMS_REMINDERS_ENTRY_N', $row['id'])); ?></label></td>
                                <td class="small reminder-to"></td>
                                <td class="small reminder-subject"></td>
                                <td class="small reminder-last"><?php if ($row['lastReminded']) : ?><?php echo HTMLHelper::_('date', $row['lastReminded'], Text::_('DATE_FORMAT_LC5')); ?><?php else : ?><span class="text-muted">&mdash;</span><?php endif; ?></td>
                                <td class="reminder-result"><?php if ($row['lastStatus'] === 'failed') : ?><span class="badge rf-chip rf-error" title="<?php echo $this->escape(Text::_('COM_REGFORMS_REMINDERS_LAST_FAILED_TITLE')); ?>"><?php echo Text::_('COM_REGFORMS_REMINDERS_LAST_FAILED'); ?></span><?php endif; ?></td>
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
        <h5><?php echo Text::_('COM_REGFORMS_REMINDERS_PREVIEW'); ?></h5>
        <button type="button" class="btn-close" id="previewDialogClose" aria-label="<?php echo $this->escape(Text::_('JCLOSE')); ?>"></button>
    </div>
    <div class="dialog-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <label class="small" for="previewTemplate"><?php echo Text::_('COM_REGFORMS_REMINDERS_PREVIEW_EMAIL'); ?></label>
            <select class="form-select form-select-sm w-auto" id="previewTemplate"></select>
        </div>
        <dl class="row small mb-2">
            <dt class="col-sm-2"><?php echo Text::_('COM_REGFORMS_REMINDERS_TO'); ?></dt><dd class="col-sm-10" id="previewTo"></dd>
            <dt class="col-sm-2"><?php echo Text::_('COM_REGFORMS_REMINDERS_BCC'); ?></dt><dd class="col-sm-10" id="previewBcc"></dd>
            <dt class="col-sm-2"><?php echo Text::_('COM_REGFORMS_REMINDERS_SUBJECT'); ?></dt><dd class="col-sm-10" id="previewSubject"></dd>
        </dl>
        <div id="previewError"></div>
        <iframe class="rf-preview-frame" id="previewFrame" sandbox="" title="<?php echo $this->escape(Text::_('COM_REGFORMS_REMINDERS_BODY_TITLE')); ?>"></iframe>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="previewDialogCloseBtn"><?php echo Text::_('JCLOSE'); ?></button>
    </div>
</dialog>

<dialog id="sendDialog" class="regforms-admin-dialog" closedby="any">
    <div class="dialog-header">
        <h5><?php echo Text::_('COM_REGFORMS_REMINDERS_SEND_DIALOG'); ?></h5>
        <button type="button" class="btn-close" id="sendDialogClose" aria-label="<?php echo $this->escape(Text::_('JCLOSE')); ?>"></button>
    </div>
    <div class="dialog-body" id="sendDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="sendDialogCancel"><?php echo Text::_('JCANCEL'); ?></button>
        <button type="button" class="btn btn-primary" id="sendDialogConfirm"><span class="icon-envelope" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_REMINDERS_SEND'); ?></button>
    </div>
</dialog>
