<?php

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Component\Regforms\Administrator\Service\ScheduleSolver;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;

/** @var \Joomla\Component\Regforms\Administrator\View\Schedulesolver\HtmlView $this */
$report = $this->report;
$events = $report['events'];
$teams = $report['teams'];
$solver = $report['solverResult'];
$existing = $report['existingAssignments'];
$plan = $report['plan'];
$stats = $solver['stats'] ?? [];
$form = $report['selfScheduleFormDef'];
// Phase 13c: the forms solved with this one (they share timeslots); the search's figures are the whole run's
$others = array_diff_key($report['run'], $form ? [(int) $form->id => true] : []);
$runStats = $report['runResult']['stats'] ?? $stats;
// Whether more could be placed: a statement about the whole run (with several forms, on the run line)
$proof = '';
if (empty($runStats['timedOut']) && (int) ($runStats['cellsInfeasible'] ?? 0) > 0) {
    $proof = !empty($runStats['optimal']) ? Text::_(!empty($runStats['allowsConflicts']) ? 'COM_REGFORMS_SCHEDULESOLVER_OPTIMAL_NO_CONFLICT' : 'COM_REGFORMS_SCHEDULESOLVER_OPTIMAL')
        : Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_NOT_PROVEN', (int) $runStats['cellsInfeasible'] - (int) ($runStats['unplacedLowerBound'] ?? 0));
}

// Team numbers in natural order ("2" before "10")
$teamKeys = array_map('strval', array_keys($teams));
usort($teamKeys, fn ($a, $b) => strnatcasecmp($a, $b));
$eventKeys = array_keys($events);
$ready = $form && $eventKeys && $teamKeys;
$base = 'index.php?option=com_regforms&view=schedulesolver&id=' . (int) $this->tournamentId;
// Q4 (Phase 10): opened, the page shows the stored picks; Solve (solve=1) shows the proposal
$solved = $this->solve && empty($report['stale']);
// U11: pins (the admin's, and with "Keep teams' own picks" each team's stored pick) and the rules they break
$pins = $report['pins'];
$pinProblems = $solver['pinProblems'] ?? [];
$keep = $this->keepOwn;
$pageUrl = $base . ($form ? '&form_id=' . (int) $form->id : '') . ($keep ? '&keep=1' : '');
// Pins are set on a proposal (the pin dialog shows where the others are placed)
$canPin = $ready && $this->canApply && $solved;
$canUnpin = $ready && $this->canApply;
// Listed: the admin's pins, and teams' own picks only where they break a rule (the grid marks the rest)
$adminPins = [];
foreach ($pins as $key => $byEvent) {
    foreach ($byEvent as $evKey => $pin) {
        if ($pin['source'] === 'admin' || !empty($pinProblems[$key][$evKey])) {
            $adminPins[] = ['key' => (string) $key, 'evKey' => (string) $evKey] + $pin;
        }
    }
}
$column = array_flip(array_map('strval', $eventKeys));
usort($adminPins, fn ($a, $b) => strnatcasecmp($a['key'], $b['key']) ?: $column[$a['evKey']] <=> $column[$b['evKey']]);
$userName = function (?int $id): string {
    static $names = [];
    return $id ? $names[$id] ??= (string) Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id)->name : '';
};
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
    <div class="schedulesolver-status d-flex justify-content-between align-items-center mb-3 gap-2">
        <p class="d-flex align-items-center gap-2 mb-0" id="solverStatus">
            <?php if (!$solved) : ?>
                <span id="solverSummary"><?php echo Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_STORED_STATUS', $this->escape($form->title)); ?></span>
            <?php else : ?>
                <?php if (!empty($stats['timedOut'])) : ?>
                    <span class="badge rf-chip rf-error flex-shrink-0"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_TIMED_OUT'); ?></span>
                <?php elseif ($solver['status'] === 'solved') : ?>
                    <span class="badge rf-chip rf-done flex-shrink-0"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_STATUS_SOLVED'); ?></span>
                <?php else : ?>
                    <span class="badge rf-chip rf-pending flex-shrink-0"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_STATUS_PARTIAL'); ?></span>
                <?php endif; ?>
                <span id="solverSummary">
                    <?php // P37: how long the search took, then this form's counts
                    echo Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_SOLVED_IN', number_format(((int) ($runStats['elapsedMs'] ?? 0)) / 1000, 1)); ?>
                    <?php echo $this->escape($form->title); ?>:
                    <?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_N_PLACED', (int) ($stats['cellsAssigned'] ?? 0)); ?>,
                    <?php echo Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_N_NOT_PLACED', (int) ($stats['cellsInfeasible'] ?? 0)); ?><?php
                        if ((int) ($stats['placedInConflict'] ?? 0) > 0) : ?>; <?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_N_CONFLICTS', (int) $stats['placedInConflict']); ?><?php endif; ?>.
                    <?php echo $others ? '' : $proof; ?>
                    <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NOTHING_SAVED'); ?>
                </span>
            <?php endif; ?>
        </p>
        <div class="schedulesolver-status-actions d-flex align-items-center gap-2">
            <?php if (!$solved) : ?>
                <a class="btn btn-sm btn-primary" id="solveBtn" href="<?php echo $this->escape(Route::_($pageUrl . '&solve=1', false)); ?>">
                    <span class="icon-play" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_SOLVE'); ?>
                </a>
            <?php else : ?>
                <a class="btn btn-sm rf-btn" id="storedPicksBtn" href="<?php echo $this->escape(Route::_($pageUrl, false)); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_SHOW_STORED'); ?></a>
                <?php if ($this->canApply && $plan['writes'] && !$report['blockers']) : ?>
                    <button type="button" id="applyProposalBtn" class="btn btn-sm btn-primary">
                        <span class="icon-save" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_APPLY'); ?>
                    </button>
                <?php elseif ($this->canApply && !$report['blockers']) : ?>
                    <span class="text-muted small"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NOTHING_TO_APPLY'); ?></span>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($ready && $solved && $others) : ?>
        <p class="small text-muted" id="solverRun"><?php echo $this->escape(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_RUN', '"' . implode('", "', $others) . '"',
            (int) ($runStats['cellsAssigned'] ?? 0), (int) ($runStats['cellsInfeasible'] ?? 0))); ?> <?php echo $proof; ?></p>
    <?php endif; ?>

    <?php if ($ready && $this->canApply && !empty($report['lastApply'])) : ?>
        <p class="small text-muted" id="solverLastApply">
            <?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_LAST_APPLY', count($report['lastApply']['entries']), HTMLHelper::_('date', $report['lastApply']['appliedAt'], Text::_('DATE_FORMAT_LC2'))); ?>
            <a href="<?php echo Route::_('index.php?option=com_regforms&view=reminders&tournament_id=' . (int) $this->tournamentId . '&linked_form_id=' . (int) $form->id . '&who=changed'); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_EMAIL_CHANGED'); ?></a>
        </p>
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
    <?php if ($adminPins) :
        // N22: collapsed, open while a pin breaks a rule (its count in the summary)
        $breaking = count(array_filter($adminPins, fn ($p) => !empty($pinProblems[$p['key']][$p['evKey']]))); ?>
        <details class="schedulesolver-pins mb-3" id="solverPins"<?php echo $breaking ? ' open' : ''; ?>>
            <summary class="fw-semibold mb-2">
                <?php echo Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_PINS_N', count($adminPins)); ?>
                <?php if ($breaking) : ?><span class="badge rf-chip rf-error ms-1"><?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_N_PINS_BREAK', $breaking); ?></span><?php endif; ?>
            </summary>
            <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                <span class="text-muted small"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PINS_HELP'); ?></span>
                <?php if ($canUnpin && array_filter($adminPins, fn ($p) => $p['source'] === 'admin')) : ?>
                    <button type="button" class="btn btn-sm rf-btn-danger ms-auto" id="clearPinsBtn"><span class="icon-trash" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_CLEAR_PINS'); ?></button>
                <?php endif; ?>
            </div>
            <table class="table table-sm rf-rows-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_TEAM'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN_EVENT'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN_TIME'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN_BY'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN_PROBLEMS'); ?></th>
                        <th scope="col"><span class="visually-hidden"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN_DETAILS'); ?></span></th>
                        <?php if ($canUnpin) : ?><th scope="col"><span class="visually-hidden"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_REMOVE_PIN'); ?></span></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($adminPins as $p) :
                        $problems = $pinProblems[$p['key']][$p['evKey']] ?? [];
                        $ev = $events[$p['evKey']]; ?>
                        <tr data-team="<?php echo $this->escape($p['key']); ?>" data-field="<?php echo (int) $ev['fieldId']; ?>">
                            <td class="text-nowrap"><?php echo $this->escape($teams[$p['key']]['teamNumber']); ?></td>
                            <td class="text-nowrap"><?php echo $this->escape($ev['label']); ?></td>
                            <td class="text-nowrap"><?php echo $this->escape($p['start']); ?></td>
                            <td class="text-nowrap"><?php if ($p['source'] === 'own') : ?><span class="badge rf-chip rf-tag"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_OWN_PICK'); ?></span><?php else : ?><?php echo $this->escape(trim($userName($p['userId']) . ($p['created'] !== '' ? ', ' . HTMLHelper::_('date', $p['created'], Text::_('DATE_FORMAT_LC5')) : ''), ', ')); ?><?php endif; ?></td>
                            <td><?php if ($problems) : ?><span class="badge rf-chip rf-error"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_BREAKS_RULE'); ?></span><?php
                                elseif (!$solved) : ?><span class="text-muted small"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN_UNCHECKED'); ?></span><?php
                                else : ?><span class="text-muted">—</span><?php endif; ?></td>
                            <td class="small"><?php foreach ($problems as $text) : ?><span class="d-block"><?php echo $this->escape($text); ?></span><?php endforeach; ?></td>
                            <?php if ($canUnpin) : ?>
                                <td class="text-end">
                                    <?php if ($p['source'] === 'admin') : ?>
                                        <form action="<?php echo Route::_('index.php?option=com_regforms'); ?>" method="post" class="d-inline">
                                            <button type="submit" class="btn btn-sm rf-btn-danger rf-icon-btn" title="<?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_REMOVE_PIN'); ?>" aria-label="<?php echo $this->escape(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_REMOVE_PIN_OF', $teams[$p['key']]['teamNumber'], $ev['label'])); ?>"><span class="icon-trash" aria-hidden="true"></span></button>
                                            <input type="hidden" name="task" value="schedulesolver.unpin">
                                            <input type="hidden" name="id" value="<?php echo (int) $this->tournamentId; ?>">
                                            <input type="hidden" name="form_id" value="<?php echo (int) $form->id; ?>">
                                            <input type="hidden" name="entry" value="<?php echo (int) $teams[$p['key']]['divisionSubmissionId']; ?>">
                                            <input type="hidden" name="field" value="<?php echo (int) $ev['fieldId']; ?>">
                                            <?php if ($keep) : ?><input type="hidden" name="keep" value="1"><?php endif; ?>
                                            <?php echo HTMLHelper::_('form.token'); ?>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </details>
    <?php endif; ?>

    <div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" role="switch" id="keepOwnPicks"<?php echo $keep ? ' checked' : ''; ?>
            data-href="<?php echo $this->escape(Route::_($base . ($form ? '&form_id=' . (int) $form->id : '') . ($keep ? '' : '&keep=1') . ($solved ? '&solve=1' : ''), false)); ?>">
        <label class="form-check-label small" for="keepOwnPicks"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_KEEP_OWN'); ?></label>
        <span class="small text-muted">– <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_KEEP_OWN_TITLE'); ?></span>
    </div>

    <?php // N21: every state a cell can be in, always (before Solve: the ones a stored pick can show), cells then chips
    $legendItem = fn (string $mark, string $key) => '<li>' . $mark . ' <span>' . Text::_($key) . '</span></li>';
    $chip = fn (string $class, string $key) => '<span class="badge rf-chip ' . $class . '">' . Text::_($key) . '</span>';
    $cells = $solved ? [
        ['<span class="legend-swatch legend-assigned"></span>', 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_ASSIGNED'],
        ['<span class="legend-swatch legend-error"></span>', 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_ERROR'],
        ['<span class="legend-swatch legend-warning"></span>', 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_WARNING'],
        ['<span class="legend-swatch legend-mismatch"></span>', 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_MISMATCH'],
    ] : [['<span class="legend-swatch legend-assigned"></span>', 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_STORED']];
    array_push($cells,
        ['<span class="legend-swatch legend-absent"></span>', 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_ABSENT'],
        ['<span class="legend-swatch legend-absent"></span>', 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_NOT_SHOWN'],
        ['<span class="legend-swatch legend-pinned"></span>', 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_PINNED'],
        ['<span class="ss-optional">' . Text::_('COM_REGFORMS_SCHEDULESOLVER_OPTIONAL') . '</span>', 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_OPTIONAL']);
    $chips = [[$chip('rf-tag', 'COM_REGFORMS_SCHEDULESOLVER_PINNED'), 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_PIN_CHIP'],
        [$chip('rf-tag', 'COM_REGFORMS_SCHEDULESOLVER_OWN_PICK'), 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_OWN_PICK']];
    if ($solved) {
        array_push($chips, [$chip('rf-error', 'COM_REGFORMS_SCHEDULESOLVER_BREAKS_RULE'), 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_BREAKS'],
            [$chip('rf-pending', 'COM_REGFORMS_SCHEDULESOLVER_CONFLICT'), 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_CONFLICT'],
            [$chip('rf-pending', 'COM_REGFORMS_SCHEDULESOLVER_ASSUMED'), 'COM_REGFORMS_SCHEDULESOLVER_LEGEND_ASSUMED']);
    } ?>
    <div class="schedulesolver-legend small text-muted mb-2" id="solverLegend">
        <div class="rf-legend-group">
            <span class="rf-legend-title"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_CELLS'); ?></span>
            <ul class="rf-legend-items"><?php foreach ($cells as [$mark, $key]) { echo $legendItem($mark, $key); } ?></ul>
        </div>
        <div class="rf-legend-group">
            <span class="rf-legend-title"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_CHIPS'); ?></span>
            <ul class="rf-legend-items"><?php foreach ($chips as [$mark, $key]) { echo $legendItem($mark, $key); } ?></ul>
        </div>
        <?php if ($canPin || (!$solved && $this->canApply)) : ?>
            <p class="mb-0"><?php echo Text::_($canPin ? 'COM_REGFORMS_SCHEDULESOLVER_PIN_HOWTO' : 'COM_REGFORMS_SCHEDULESOLVER_PIN_AFTER_SOLVE'); ?></p>
        <?php endif; ?>
    </div>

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
                        // Phase 13c: the other forms' questions sharing this one's timeslots (and places)
                        $sharedWith = isset($report['sharedWith'][$evKey]) ? Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_SHARED_WITH', implode(', ', $report['sharedWith'][$evKey])) : '';
                        // Phase 13c step 3: Timeslot Use Cluster, with the timeslots this proposal uses
                        $span = $solver['spans'][$evKey] ?? null;
                        $cluster = $span === null ? '' : (!$span['used'] ? Text::_('COM_REGFORMS_SCHEDULESOLVER_CLUSTER_NONE')
                            : ($span['used'] === 1 ? Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_CLUSTER_ONE', $span['of'], $span['first'])
                            : Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_CLUSTER_TITLE', $span['used'], $span['of'], $span['first'], $span['last'])));
                        ?>
                        <th scope="col" title="<?php echo $this->escape($title); ?>"><?php echo $this->escape($display); ?><?php if ($optional) : ?><br><span class="ss-optional"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_OPTIONAL'); ?></span><?php endif; ?><?php
                            if ($sharedWith !== '') : ?><span class="d-block"><span class="badge rf-chip rf-tag ss-shared" title="<?php echo $this->escape($sharedWith); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_SHARED'); ?></span><span class="visually-hidden"><?php echo $this->escape($sharedWith); ?></span></span><?php endif;
                            if ($cluster !== '') : ?><span class="d-block"><span class="badge rf-chip rf-tag ss-cluster" title="<?php echo $this->escape($cluster); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_CLUSTER'); ?></span><span class="visually-hidden"><?php echo $this->escape($cluster); ?></span></span><?php endif; ?></th>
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
                            <span class="ss-students small"><?php echo Text::plural('COM_REGFORMS_SCHEDULEREPORT_N_STUDENTS', count($team['students'])); ?></span>
                        </th>
                        <?php foreach ($eventKeys as $evKey) :
                            $ev = $events[$evKey];
                            $need = ScheduleSolver::need($team, (string) $evKey, $ev);
                            $proposal = $solved ? ($solver['proposals'][$key][$evKey] ?? null) : null;
                            $conflict = $solved ? ($solver['conflicts'][$key][$evKey] ?? null) : null;
                            $was = $existing[$key][$evKey] ?? null;
                            // Planned on an assumption: the team has not answered the question this one's show rule depends on
                            $assumed = $solved && $need === ScheduleSolver::NEEDED && isset($team['assumed'][(string) $evKey]) ? $team['assumed'][(string) $evKey] : null;
                            // Placed in a conflict the event allows (U10): only when it could not be placed otherwise
                            $accepted = $proposal !== null ? ($solver['acceptedConflicts'][$key][$evKey] ?? []) : [];
                            $mismatch = $proposal !== null && $was !== null && $was !== $proposal;
                            // U11: pinned (by the admin, or the team's own pick kept), and the rules the pin breaks
                            $pin = $pins[$key][(string) $evKey] ?? null;
                            $broken = $pinProblems[$key][(string) $evKey] ?? [];
                            $pickable = $canPin && $need === ScheduleSolver::NEEDED;
                            // N21: one severity per cell, its worst flag: error (not placed, breaks a rule) and warning
                            // (accepted conflict, not answered yet) tint the cell; differs from the stored pick is a notice
                            $severity = $conflict || $broken ? ' ss-sev-error' : ($accepted || $assumed !== null ? ' ss-sev-warning' : '');
                            $cls = match (true) {
                                $need === ScheduleSolver::NOT_SHOWN => 'ss-absent ss-notshown',
                                $need === ScheduleSolver::NO_STUDENT => 'ss-absent',
                                (bool) $conflict => 'ss-infeasible',
                                $proposal !== null => 'ss-assigned',
                                !$solved => 'ss-stored',
                                default => '',
                            };
                            ?>
                            <td class="ss-cell <?php echo $cls . $severity . ($mismatch ? ' ss-mismatch' : '') . ($pin ? ' ss-pinned' : ''); ?>" data-event="<?php echo (int) $ev['fieldId']; ?>">
                                <?php if ($pickable) : ?>
                                    <button type="button" class="ss-pick" data-entry="<?php echo (int) $team['divisionSubmissionId']; ?>" data-field="<?php echo (int) $ev['fieldId']; ?>"
                                        aria-label="<?php echo $this->escape(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_PICK_TIME', $team['teamNumber'], $ev['label'])); ?>">
                                <?php endif; ?>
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
                                        <span class="ss-existing small"><span class="ss-notice-mark" aria-hidden="true"></span><?php echo Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_WAS', $this->escape($was)); ?></span>
                                    <?php endif; ?>
                                <?php elseif (!$solved && $was !== null && $was !== ScheduleValidator::NOT_PARTICIPATING) : ?>
                                    <span class="ss-slot"><?php echo $this->escape($was); ?></span>
                                <?php elseif (!$solved && $was !== null) : ?>
                                    <span class="ss-dash"><?php echo $this->escape($was); ?></span>
                                <?php else : ?>
                                    <span class="ss-dash" title="<?php echo $this->escape(Text::_($solved ? 'COM_REGFORMS_SCHEDULESOLVER_NOT_PLACED_TITLE' : 'COM_REGFORMS_SCHEDULESOLVER_NO_PICK_TITLE')); ?>">—</span>
                                <?php endif; ?>
                                <?php if ($pickable) : ?>
                                    </button>
                                <?php endif; ?>
                                <?php if ($pin) : ?>
                                    <span class="ss-pin d-block">
                                        <span class="badge rf-chip rf-tag"><?php echo Text::_($pin['source'] === 'own' ? 'COM_REGFORMS_SCHEDULESOLVER_OWN_PICK' : 'COM_REGFORMS_SCHEDULESOLVER_PINNED'); ?></span>
                                    </span>
                                <?php endif; ?>
                                <?php if ($broken) : ?>
                                    <span class="ss-broken d-block">
                                        <span class="badge rf-chip rf-error" title="<?php echo $this->escape(implode(' ', $broken)); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_BREAKS_RULE'); ?></span>
                                        <span class="visually-hidden"><?php echo $this->escape(implode(' ', $broken)); ?></span>
                                    </span>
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
            <button type="button" class="btn-close" data-dialog-close aria-label="<?php echo Text::_('JCLOSE'); ?>"></button>
        </div>
        <div class="dialog-body">
            <?php if ($others) : ?><p><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_RUN_APPLY'); ?></p><?php endif; ?>
            <?php // Per form of the run (Phase 13c), this one first
            foreach ([(int) $form->id => $form->title] + $report['run'] as $planForm => $planTitle) :
                $p = $report['plans'][$planForm] ?? $plan;
                if ($others && !$p['writes']) : ?>
                    <p class="apply-proposal-form"><?php echo Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_APPLY_NOTHING_IN', $this->escape($planTitle)); ?></p>
                <?php continue; endif; ?>
                <p class="apply-proposal-form"><?php echo Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_APPLY_WRITES_IN', $this->escape($planTitle)); ?></p>
                <ul class="apply-proposal-summary"<?php echo (int) $planForm === (int) $form->id ? ' id="applyProposalSummary"' : ''; ?>>
                    <li><?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_APPLY_SLOTS', $p['slots']); ?><?php
                        echo $p['changed'] ? ', ' . Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_APPLY_CHANGED', $p['changed']) : ''; ?><?php
                        echo $p['assumed'] ? ', ' . Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_APPLY_ASSUMED', $p['assumed']) : ''; ?></li>
                    <?php if ($p['cleared']) : ?><li><?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_APPLY_CLEARED', $p['cleared']); ?></li><?php endif; ?>
                    <?php if ($p['notShown']) : ?><li><?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_APPLY_NOT_SHOWN', $p['notShown']); ?></li><?php endif; ?>
                    <?php if ($p['notParticipating']) : ?><li><?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_APPLY_NOT_PARTICIPATING', $p['notParticipating']); ?></li><?php endif; ?>
                    <?php if ($p['newEntries']) : ?><li><?php echo Text::plural('COM_REGFORMS_SCHEDULESOLVER_APPLY_NEW_ENTRIES', $p['newEntries']); ?></li><?php endif; ?>
                </ul>
            <?php endforeach; ?>
            <p class="mb-0"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_APPLY_NO_EMAILS'); ?></p>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn rf-btn" data-dialog-close><?php echo Text::_('JCANCEL'); ?></button>
            <button type="submit" class="btn btn-primary" id="applyProposalConfirm">
                <span class="icon-save" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_APPLY'); ?>
            </button>
        </div>
        <input type="hidden" name="task" value="schedulesolver.apply">
        <input type="hidden" name="id" value="<?php echo (int) $this->tournamentId; ?>">
        <input type="hidden" name="form_id" value="<?php echo (int) $form->id; ?>">
        <input type="hidden" name="fingerprint" value="<?php echo $this->escape($plan['fingerprint']); ?>">
        <?php if ($keep) : ?><input type="hidden" name="keep" value="1"><?php endif; ?>
        <?php echo HTMLHelper::_('form.token'); ?>
    </form>
</dialog>
<?php endif; ?>

<?php if ($canPin) : ?>
<dialog id="pinDialog" class="regforms-admin-dialog" closedby="any" aria-labelledby="pinDialogTitle"
    data-options-url="<?php echo $this->escape(Route::_('index.php?option=com_regforms&task=schedulesolver.options&format=json&id=' . (int) $this->tournamentId
        . '&form_id=' . (int) $form->id . ($keep ? '&keep=1' : '') . '&' . Session::getFormToken() . '=1', false)); ?>">
    <form action="<?php echo Route::_('index.php?option=com_regforms'); ?>" method="post">
        <div class="dialog-header">
            <h5 id="pinDialogTitle"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN_TITLE'); ?></h5>
            <button type="button" class="btn-close" data-dialog-close aria-label="<?php echo Text::_('JCLOSE'); ?>"></button>
        </div>
        <div class="dialog-body">
            <p class="small text-muted"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN_DIALOG_HELP'); ?></p>
            <p id="pinDialogStatus" class="mb-0" role="status"></p>
            <fieldset id="pinDialogTimes" class="schedulesolver-pin-times" hidden>
                <legend class="visually-hidden"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN_TIME'); ?></legend>
            </fieldset>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn rf-btn" data-dialog-close><?php echo Text::_('JCANCEL'); ?></button>
            <button type="button" class="btn rf-btn-danger" id="pinDialogRemove" hidden><span class="icon-trash" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_REMOVE_PIN'); ?></button>
            <button type="submit" class="btn btn-primary" id="pinDialogPin" disabled><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PIN'); ?></button>
        </div>
        <input type="hidden" name="task" value="schedulesolver.pin">
        <input type="hidden" name="id" value="<?php echo (int) $this->tournamentId; ?>">
        <input type="hidden" name="form_id" value="<?php echo (int) $form->id; ?>">
        <input type="hidden" name="entry" value="">
        <input type="hidden" name="field" value="">
        <?php if ($keep) : ?><input type="hidden" name="keep" value="1"><?php endif; ?>
        <?php echo HTMLHelper::_('form.token'); ?>
    </form>
</dialog>
<?php if (array_filter($adminPins, fn ($p) => $p['source'] === 'admin')) : ?>
<dialog id="clearPinsDialog" class="regforms-admin-dialog" closedby="any" aria-labelledby="clearPinsDialogTitle">
    <form action="<?php echo Route::_('index.php?option=com_regforms'); ?>" method="post">
        <div class="dialog-header">
            <h5 id="clearPinsDialogTitle"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_CLEAR_PINS'); ?></h5>
            <button type="button" class="btn-close" data-dialog-close aria-label="<?php echo Text::_('JCLOSE'); ?>"></button>
        </div>
        <div class="dialog-body">
            <p class="mb-0"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_CLEAR_PINS_CONFIRM'); ?></p>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn rf-btn" data-dialog-close><?php echo Text::_('JCANCEL'); ?></button>
            <button type="submit" class="btn btn-danger"><span class="icon-trash" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_CLEAR_PINS'); ?></button>
        </div>
        <input type="hidden" name="task" value="schedulesolver.clearPins">
        <input type="hidden" name="id" value="<?php echo (int) $this->tournamentId; ?>">
        <input type="hidden" name="form_id" value="<?php echo (int) $form->id; ?>">
        <?php if ($keep) : ?><input type="hidden" name="keep" value="1"><?php endif; ?>
        <?php echo HTMLHelper::_('form.token'); ?>
    </form>
</dialog>
<?php endif; ?>
<?php endif; ?>
