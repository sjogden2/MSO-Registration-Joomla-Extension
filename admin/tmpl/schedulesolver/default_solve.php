<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Component\Regforms\Administrator\Service\ScheduleSolver;

/** @var \Joomla\Component\Regforms\Administrator\View\Schedulesolver\HtmlView $this */
$report = $this->report;
$events = $report['events'];
$teams = $report['teams'];
$solver = $report['solverResult'];
$existing = $report['existingAssignments'];
$plan = $report['plan'];
$stats = $solver['stats'] ?? [];
$form = $report['selfScheduleFormDef'];

// Team numbers in natural order ("2" before "10")
$teamKeys = array_map('strval', array_keys($teams));
usort($teamKeys, fn ($a, $b) => strnatcasecmp($a, $b));
$eventKeys = array_keys($events);
$ready = $form && $eventKeys && $teamKeys;
$base = 'index.php?option=com_regforms&view=schedulesolver&id=' . (int) $this->tournamentId;
$n = fn (int $count, string $one, string $many) => $count . ' ' . ($count === 1 ? $one : $many);
?>

<div class="schedulesolver-report">
    <?php if (count($report['scheduleForms']) > 1) : ?>
        <p class="schedulesolver-forms">
            <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_FORMS'); ?>
            <?php foreach ($report['scheduleForms'] as $i => $sf) : ?>
                <?php echo $i ? ' · ' : ''; ?>
                <?php if ($form && (int) $sf->id === (int) $form->id) : ?>
                    <strong aria-current="page"><?php echo $this->escape($sf->title); ?></strong>
                <?php else : ?>
                    <a href="<?php echo Route::_($base . '&form_id=' . (int) $sf->id); ?>"><?php echo $this->escape($sf->title); ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>

    <?php if ($ready) : ?>
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <?php if (!empty($stats['timedOut'])) : ?>
                <span class="badge rf-chip rf-error"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_TIMED_OUT'); ?></span>
            <?php elseif ($solver['status'] === 'solved') : ?>
                <span class="badge rf-chip rf-done"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_STATUS_SOLVED'); ?></span>
            <?php else : ?>
                <span class="badge rf-chip rf-pending"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_STATUS_PARTIAL'); ?></span>
            <?php endif; ?>
            <span class="text-muted small" id="solverSummary">
                <?php echo $this->escape($form->title); ?>:
                <?php echo $n((int) ($stats['cellsAssigned'] ?? 0), 'event placed', 'events placed'); ?>,
                <?php echo (int) ($stats['cellsInfeasible'] ?? 0); ?> not placed<?php
                    if ((int) ($stats['placedInConflict'] ?? 0) > 0) : ?>; <?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_N_CONFLICTS', (int) $stats['placedInConflict']); ?><?php endif; ?>.
                <?php if (empty($stats['timedOut']) && (int) ($stats['cellsInfeasible'] ?? 0) > 0) :
                    $more = (int) $stats['cellsInfeasible'] - (int) ($stats['unplacedLowerBound'] ?? 0); ?>
                    <?php echo !empty($stats['optimal']) ? Text::_(!empty($stats['allowsConflicts']) ? 'COM_REGFORMS_SCHEDULESOLVER_OPTIMAL_NO_CONFLICT' : 'COM_REGFORMS_SCHEDULESOLVER_OPTIMAL')
                        : Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_NOT_PROVEN', $more); ?>
                <?php endif; ?>
                (<?php echo round(((int) ($stats['elapsedMs'] ?? 0)) / 1000, 1); ?> s)
            </span>
        </div>
        <?php if ($this->canApply && $plan['writes'] && !$report['blockers']) : ?>
            <button type="button" id="applyProposalBtn" class="btn btn-sm btn-primary">
                <span class="icon-save" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_APPLY'); ?>
            </button>
        <?php elseif ($this->canApply && !$report['blockers']) : ?>
            <span class="text-muted small"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NOTHING_TO_APPLY'); ?></span>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($this->locked) : ?>
        <div class="alert alert-info"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LOCKED'); ?></div>
    <?php endif; ?>

    <?php if ($form && $report['blockers']) : ?>
        <div class="alert alert-danger" id="applyBlockers">
            <p class="mb-1"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_BLOCKED'); ?></p>
            <ul class="mb-0">
                <?php foreach ($report['blockers'] as $b) : ?>
                    <li><?php echo $this->escape($b); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($report['warnings']) : ?>
        <div class="alert alert-warning">
            <ul class="mb-0">
                <?php foreach ($report['warnings'] as $w) : ?>
                    <li><?php echo $this->escape($w); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (!empty($report['blockClashes'])) : ?>
        <div class="alert alert-warning" id="solverBlockClashes">
            <p class="mb-1"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_BLOCK_CLASHES'); ?></p>
            <ul class="mb-0">
                <?php foreach ($report['blockClashes'] as $c) : ?>
                    <li><?php echo $this->escape(Text::sprintf($c['gap'] < 0 ? 'COM_REGFORMS_SCHEDULESOLVER_BLOCK_OVERLAP' : 'COM_REGFORMS_SCHEDULESOLVER_BLOCK_TOO_CLOSE',
                        $c['team'], $c['student'], $c['first'], $c['firstStart'], $c['second'], $c['secondStart'], $c['gap'], $c['needed'])); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (!$form) : ?>
    <?php elseif (!$eventKeys) : ?>
        <div class="alert alert-info"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NO_EVENTS'); ?></div>
    <?php elseif (!$teamKeys) : ?>
        <div class="alert alert-info"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NO_TEAMS'); ?></div>
    <?php else : ?>
    <p class="schedulesolver-legend small text-muted mb-2">
        <span class="legend-swatch legend-assigned"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_ASSIGNED'); ?>
        <span class="legend-swatch legend-mismatch"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_MISMATCH'); ?>
        <span class="legend-swatch legend-infeasible"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_INFEASIBLE'); ?>
        <span class="legend-swatch legend-absent"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_ABSENT'); ?>
        <span class="badge rf-chip rf-pending"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_ASSUMED'); ?></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_ASSUMED'); ?>
        <?php if (array_filter($events, fn ($ev) => !empty($ev['allowConflicts']))) : ?>
            <span class="badge rf-chip rf-pending"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_CONFLICT'); ?></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_CONFLICT'); ?>
        <?php endif; ?>
    </p>

    <div class="schedulesolver-table-wrap">
        <table class="schedulesolver-table">
            <thead>
                <tr>
                    <th scope="col" class="ss-sticky-col"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_TEAM'); ?></th>
                    <?php foreach ($eventKeys as $evKey) :
                        $ev = $events[$evKey];
                        $display = $ev['abbreviation'] !== '' ? $ev['abbreviation'] : $ev['label'];
                        $optional = empty($ev['required']);
                        $title = $ev['label'] . ($ev['label'] !== $ev['fullName'] ? ' (' . $ev['fullName'] . ')' : '')
                            . ($optional ? ' – ' . Text::_('COM_REGFORMS_SCHEDULESOLVER_OPTIONAL_TITLE') : '');
                        ?>
                        <th scope="col" title="<?php echo $this->escape($title); ?>"><?php echo $this->escape($display); ?><?php if ($optional) : ?><br><span class="ss-optional"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_OPTIONAL'); ?></span><?php endif; ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($teamKeys as $key) :
                    $team = $teams[$key];
                    ?>
                    <tr data-team="<?php echo $this->escape($key); ?>">
                        <th scope="row" class="ss-sticky-col">
                            <?php echo $this->escape($team['teamNumber']); ?>
                            <span class="ss-students small"><?php echo $n(count($team['students']), Text::_('COM_REGFORMS_SCHEDULESOLVER_STUDENT'), Text::_('COM_REGFORMS_SCHEDULESOLVER_STUDENTS')); ?></span>
                        </th>
                        <?php foreach ($eventKeys as $evKey) :
                            $ev = $events[$evKey];
                            $need = ScheduleSolver::need($team, (string) $evKey, $ev);
                            $proposal = $solver['proposals'][$key][$evKey] ?? null;
                            $conflict = $solver['conflicts'][$key][$evKey] ?? null;
                            $was = $existing[$key][$evKey] ?? null;
                            // Planned on an assumption: the team has not answered the question this one's show rule depends on
                            $assumed = $need === ScheduleSolver::NEEDED && isset($team['assumed'][(string) $evKey]) ? $team['assumed'][(string) $evKey] : null;
                            // Placed in a conflict the event allows (U10): only when it could not be placed otherwise
                            $accepted = $proposal !== null ? ($solver['acceptedConflicts'][$key][$evKey] ?? []) : [];
                            $mismatch = $proposal !== null && $was !== null && $was !== $proposal;
                            $cls = match (true) {
                                $need === ScheduleSolver::NOT_SHOWN => 'ss-absent ss-notshown',
                                $need === ScheduleSolver::NO_STUDENT => 'ss-absent',
                                (bool) $conflict => 'ss-infeasible',
                                $proposal !== null => 'ss-assigned',
                                default => '',
                            };
                            ?>
                            <td class="ss-cell <?php echo $cls . ($mismatch ? ' ss-mismatch' : ''); ?>" data-event="<?php echo (int) $ev['fieldId']; ?>">
                                <?php if ($need === ScheduleSolver::NOT_SHOWN) : ?>
                                    <span class="ss-dash" title="<?php echo $this->escape(Text::_('COM_REGFORMS_SCHEDULESOLVER_NOT_SHOWN_TITLE')); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NOT_SHOWN'); ?></span>
                                    <span class="ss-reason small"><?php echo $this->escape($team['notShown'][(string) $evKey]); ?></span>
                                <?php elseif ($need === ScheduleSolver::NO_STUDENT) : ?>
                                    <span class="ss-dash" title="<?php echo $this->escape(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_ABSENT_TITLE', $ev['fullName'])); ?>">—</span>
                                <?php elseif ($conflict) : ?>
                                    <span class="ss-fail"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_FAIL_MARK'); ?></span>
                                    <span class="ss-reason small"><?php echo $this->escape($conflict); ?></span>
                                <?php elseif ($proposal !== null) : ?>
                                    <span class="ss-slot"><?php echo $this->escape($proposal); ?></span>
                                    <?php if ($mismatch) : ?>
                                        <span class="ss-existing small"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_WAS'); ?> <?php echo $this->escape($was); ?></span>
                                    <?php endif; ?>
                                <?php else : ?>
                                    <span class="ss-dash">—</span>
                                <?php endif; ?>
                                <?php if ($accepted) : ?>
                                    <span class="ss-conflict d-block">
                                        <span class="badge rf-chip rf-pending" title="<?php echo $this->escape(Text::_('COM_REGFORMS_SCHEDULESOLVER_CONFLICT_TITLE')); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_CONFLICT'); ?></span>
                                        <?php foreach ($accepted as $c) :
                                            // Student names carry " #<entry id>" to keep them unique within a team
                                            $who = preg_replace('/ #\d+$/', '', $c['student']); ?>
                                            <span class="ss-reason small d-block"><?php echo $this->escape($c['gap'] < 0
                                                ? Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_CONFLICT_OVERLAP', $who, $c['with'])
                                                : Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_CONFLICT_PASSING', $who, $c['gap'], $c['with'], $c['needed'])); ?></span>
                                        <?php endforeach; ?>
                                    </span>
                                <?php endif; ?>
                                <?php if ($assumed !== null) : ?>
                                    <span class="ss-assumed d-block">
                                        <span class="badge rf-chip rf-pending" title="<?php echo $this->escape(Text::_('COM_REGFORMS_SCHEDULESOLVER_ASSUMED_TITLE')); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_ASSUMED'); ?></span>
                                        <span class="ss-reason small"><?php echo $this->escape(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_ASSUMED_REASON', $assumed)); ?></span>
                                    </span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php if ($ready && $this->canApply && $plan['writes'] && !$report['blockers']) : ?>
<dialog id="applyProposalDialog" class="regforms-admin-dialog" closedby="any" aria-labelledby="applyProposalDialogTitle">
    <form action="<?php echo Route::_('index.php?option=com_regforms'); ?>" method="post">
        <div class="dialog-header">
            <h5 id="applyProposalDialogTitle"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_APPLY'); ?></h5>
            <button type="button" class="btn-close" data-dialog-close aria-label="Close"></button>
        </div>
        <div class="dialog-body">
            <p>Writes into the teams' "<?php echo $this->escape($form->title); ?>" entries:</p>
            <ul id="applyProposalSummary">
                <li><?php echo $n($plan['slots'], 'timeslot', 'timeslots'); ?><?php echo $plan['changed'] ? ', ' . $plan['changed'] . ' of them replacing a different pick' : ''; ?><?php echo $plan['assumed'] ? ', ' . $plan['assumed'] . ' for questions assumed shown (the team has not answered the question that decides)' : ''; ?></li>
                <?php if ($plan['cleared']) : ?><li><?php echo $n($plan['cleared'], 'pick', 'picks'); ?> cleared (events the solver could not place)</li><?php endif; ?>
                <?php if ($plan['notShown']) : ?><li><?php echo $n($plan['notShown'], 'pick', 'picks'); ?> removed (questions their show rule hides)</li><?php endif; ?>
                <?php if ($plan['notParticipating']) : ?><li><?php echo $n($plan['notParticipating'], 'event', 'events'); ?> set to "Will not participate" (no student registered)</li><?php endif; ?>
                <?php if ($plan['newEntries']) : ?><li><?php echo $n($plan['newEntries'], 'new self-schedule entry', 'new self-schedule entries'); ?></li><?php endif; ?>
            </ul>
            <p class="mb-0">No emails are sent. If entries changed since this page was opened, nothing is written.</p>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn rf-btn" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary" id="applyProposalConfirm">
                <span class="icon-save" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_APPLY'); ?>
            </button>
        </div>
        <input type="hidden" name="task" value="schedulesolver.apply">
        <input type="hidden" name="id" value="<?php echo (int) $this->tournamentId; ?>">
        <input type="hidden" name="form_id" value="<?php echo (int) $form->id; ?>">
        <input type="hidden" name="fingerprint" value="<?php echo $this->escape($plan['fingerprint']); ?>">
        <?php echo HTMLHelper::_('form.token'); ?>
    </form>
</dialog>
<?php endif; ?>
