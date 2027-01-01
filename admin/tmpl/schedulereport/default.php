<?php

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Component\Regforms\Administrator\Service\ScheduleReport;

/** @var \Joomla\Component\Regforms\Administrator\View\Schedulereport\HtmlView $this */
$data = $this->data;
$form = $data['form'];
$report = $data['report'];
$base = 'index.php?option=com_regforms&view=schedulereport&id=' . (int) $this->tournamentId;
// Flag type => chip label, chip colour, count in the summary
$chips = [
    ScheduleReport::MISSING => ['COM_REGFORMS_SCHEDULEREPORT_MISSING', 'rf-error', 'COM_REGFORMS_SCHEDULEREPORT_N_MISSING'],
    ScheduleReport::CONFLICT => ['COM_REGFORMS_SCHEDULEREPORT_CONFLICT', 'rf-error', 'COM_REGFORMS_SCHEDULEREPORT_N_CONFLICT'],
    ScheduleReport::CONFLICT_ACCEPTED => ['COM_REGFORMS_SCHEDULESOLVER_CONFLICT', 'rf-pending', 'COM_REGFORMS_SCHEDULEREPORT_N_ACCEPTED'],
    ScheduleReport::PAIR_RULE => ['COM_REGFORMS_SCHEDULEREPORT_PAIR_RULE', 'rf-pending', 'COM_REGFORMS_SCHEDULEREPORT_N_PAIR_RULE'],
    ScheduleReport::PASSING => ['COM_REGFORMS_SCHEDULEREPORT_PASSING', 'rf-pending', 'COM_REGFORMS_SCHEDULEREPORT_N_PASSING'],
];
$totals = $report['totals'] ?? [];
// The Pair rule flag (Phase 13a) is counted and filtered only on a form with pair settings
if (empty($data['paired'])) {
    unset($chips[ScheduleReport::PAIR_RULE]);
}
// Teams per filter (a team counts once per kind of flag)
$teamsWith = array_fill_keys(array_merge(ScheduleReport::FLAGS, [ScheduleReport::NOT_SUBMITTED, 'any']), 0);
foreach ($report['teams'] ?? [] as $t) {
    $any = false;
    foreach (ScheduleReport::FLAGS as $type) {
        if ($t['flags'][$type] > 0) {
            $teamsWith[$type]++;
            $any = true;
        }
    }
    $teamsWith['any'] += $any ? 1 : 0;
    $teamsWith[ScheduleReport::NOT_SUBMITTED] += $t['entryId'] ? 0 : 1;
}
?>

<div class="schedulesolver-report schedulereport">
    <?php if (count($data['scheduleForms']) > 1) : ?>
        <p class="schedulesolver-forms">
            <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_FORMS'); ?>
            <?php foreach ($data['scheduleForms'] as $i => $sf) : ?>
                <?php echo $i ? ' · ' : ''; ?>
                <?php if ($form && (int) $sf->id === (int) $form->id) : ?>
                    <strong aria-current="page"><?php echo $this->escape($sf->title); ?></strong>
                <?php else : ?>
                    <a href="<?php echo Route::_($base . '&form_id=' . (int) $sf->id); ?>"><?php echo $this->escape($sf->title); ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>

    <?php if ($data['warnings']) : ?>
        <div class="alert alert-warning">
            <ul class="mb-0">
                <?php foreach ($data['warnings'] as $w) : ?>
                    <li><?php echo $this->escape($w); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($form && $report) : ?>
        <p class="mb-2" id="reportSummary">
            <?php echo $this->escape($form->title); ?><?php echo $data['variant'] === 'availability' ? ' (' . Text::_('COM_REGFORMS_SCHEDULEREPORT_AVAILABILITY') . ')' : ''; ?>:
            <?php echo Text::sprintf('COM_REGFORMS_SCHEDULEREPORT_SUMMARY', (int) $totals['teams'], (int) $totals['submitted']); ?>
            <?php foreach ($chips as $type => [, , $count]) : ?>
                · <?php echo Text::plural($count, (int) $totals[$type]); ?>
            <?php endforeach; ?>
        </p>

        <?php if (!$report['columns']) : ?>
            <div class="alert alert-info"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NO_EVENTS'); ?></div>
        <?php elseif (!$report['teams']) : ?>
            <div class="alert alert-info"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NO_TEAMS'); ?></div>
        <?php else : ?>
            <div class="rf-filter-bar d-flex align-items-center gap-2 mb-2 flex-wrap">
                <label for="reportFilter" class="small"><?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_SHOW'); ?></label>
                <select id="reportFilter" class="form-select form-select-sm">
                    <option value=""><?php echo Text::sprintf('COM_REGFORMS_SCHEDULEREPORT_FILTER_ALL', count($report['teams'])); ?></option>
                    <option value="any"><?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_FILTER_ANY'); ?> (<?php echo Text::plural('COM_REGFORMS_SCHEDULEREPORT_N_TEAMS', $teamsWith['any']); ?>)</option>
                    <?php foreach ($chips as $type => [$label]) : ?>
                        <option value="<?php echo $type; ?>"><?php echo Text::_($label); ?> (<?php echo Text::plural('COM_REGFORMS_SCHEDULEREPORT_N_TEAMS', $teamsWith[$type]); ?>)</option>
                    <?php endforeach; ?>
                    <option value="<?php echo ScheduleReport::NOT_SUBMITTED; ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_NOT_SUBMITTED'); ?> (<?php echo Text::plural('COM_REGFORMS_SCHEDULEREPORT_N_TEAMS', $teamsWith[ScheduleReport::NOT_SUBMITTED]); ?>)</option>
                </select>
                <span class="small text-muted" id="reportShowing" aria-live="polite" data-template="<?php echo $this->escape(Text::_('COM_REGFORMS_REPORT_SHOWING')); ?>"></span>
            </div>

            <?php if ($teamsWith['any']) : ?>
                <details class="schedulereport-flags mb-3" open>
                    <summary class="fw-semibold mb-2"><?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_FLAGS'); ?> (<?php echo Text::plural('COM_REGFORMS_SCHEDULEREPORT_N_TEAMS', $teamsWith['any']); ?>)</summary>
                    <table class="table table-sm rf-rows-middle mb-0" id="reportFlags">
                        <thead>
                            <tr>
                                <th scope="col"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_TEAM'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_FLAG'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_DETAILS'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($report['teams'] as $t) : ?>
                                <?php foreach ($t['lines'] as $line) : ?>
                                    <tr data-flags="<?php echo $line['type']; ?>">
                                        <td><?php echo $this->escape($t['number']); ?></td>
                                        <td><span class="badge rf-chip <?php echo $chips[$line['type']][1]; ?>"><?php echo Text::_($chips[$line['type']][0]); ?></span></td>
                                        <td><?php echo $this->escape($line['text']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            <?php endif; ?>

            <p class="schedulesolver-legend small text-muted mb-2">
                <span class="legend-swatch legend-absent"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_LEGEND_ABSENT'); ?>
                <span class="legend-swatch legend-infeasible"></span> <?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_LEGEND_ERROR'); ?>
            </p>

            <div class="schedulesolver-table-wrap">
                <table class="schedulesolver-table" id="scheduleReportTable">
                    <thead>
                        <tr>
                            <th scope="col" class="ss-sticky-col"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_TEAM'); ?></th>
                            <?php foreach ($report['columns'] as $key => $col) :
                                $title = $col['kind'] === 'block' ? Text::sprintf('COM_REGFORMS_SCHEDULEREPORT_BLOCK_TITLE', $col['title'])
                                    : $col['title'] . ($col['title'] !== $col['fullName'] ? ' (' . $col['fullName'] . ')' : '')
                                    . (!$col['required'] ? ' – ' . Text::_('COM_REGFORMS_SCHEDULESOLVER_OPTIONAL_TITLE') : ''); ?>
                                <th scope="col" title="<?php echo $this->escape($title); ?>"><?php echo $this->escape($col['short']); ?><?php
                                    if ($col['kind'] === 'block') : ?><br><span class="ss-optional"><?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_BLOCK'); ?></span><?php
                                    elseif (!$col['required']) : ?><br><span class="ss-optional"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_OPTIONAL'); ?></span><?php endif; ?><?php
                                    // Phase 13c: the other forms' questions sharing its timeslots (their teams fill the same places)
                                    if (isset($data['sharedWith'][$key])) : $sharedWith = Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_SHARED_WITH', implode(', ', $data['sharedWith'][$key])); ?><span class="d-block"><span class="badge rf-chip rf-tag ss-shared" title="<?php echo $this->escape($sharedWith); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_SHARED'); ?></span><span class="visually-hidden"><?php echo $this->escape($sharedWith); ?></span></span><?php endif; ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($report['teams'] as $t) :
                            $kinds = array_keys(array_filter($t['flags']));
                            if (!$t['entryId']) {
                                $kinds[] = ScheduleReport::NOT_SUBMITTED;
                            }
                            ?>
                            <tr data-flags="<?php echo implode(' ', $kinds); ?>">
                                <th scope="row" class="ss-sticky-col">
                                    <?php echo $this->escape($t['number']); ?>
                                    <?php if ($t['label'] !== null && $t['label'] !== '') : ?><span class="ss-students small"><?php echo $this->escape($t['label']); ?></span><?php endif; ?>
                                    <span class="ss-students small"><?php echo Text::plural('COM_REGFORMS_SCHEDULEREPORT_N_STUDENTS', $t['studentCount']); ?></span>
                                    <?php if (!$t['entryId']) : ?>
                                        <span class="d-block"><span class="badge rf-chip rf-pending" title="<?php echo $this->escape(Text::sprintf('COM_REGFORMS_SCHEDULEREPORT_NOT_SUBMITTED_TITLE', $form->title)); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT_NOT_SUBMITTED'); ?></span></span>
                                    <?php endif; ?>
                                </th>
                                <?php foreach ($report['columns'] as $key => $col) :
                                    $cell = $t['cells'][$key];
                                    $red = (bool) array_filter($cell['flags'], fn ($f) => $chips[$f['type']][1] === 'rf-error');
                                    $cls = ($red ? ' ss-infeasible' : '') . ($cell['noStudent'] || $cell['state'] === 'not_shown' ? ' ss-absent' : '');
                                    ?>
                                    <td class="ss-cell<?php echo $cls; ?>" data-col="<?php echo $key; ?>">
                                        <?php if ($cell['text'] !== '') : ?>
                                            <span class="<?php echo $cell['state'] === 'picked' || $cell['state'] === 'block' ? 'ss-slot' : 'ss-dash'; ?>"<?php
                                                if (!empty($cell['reason'])) : ?> title="<?php echo $this->escape($cell['reason']); ?>"<?php endif; ?>><?php echo $this->escape($cell['text']); ?></span>
                                        <?php else : ?>
                                            <span class="ss-dash">—</span>
                                        <?php endif; ?>
                                        <?php foreach ($chips as $type => [$label, $class]) :
                                            // The chip names the flag; the lines are in its tooltip and, once each, in the Flags table
                                            $lines = array_column(array_filter($cell['flags'], fn ($f) => $f['type'] === $type), 'text');
                                            if (!$lines) continue; ?>
                                            <span class="d-block"><span class="badge rf-chip <?php echo $class; ?>" data-flag="<?php echo $type; ?>"
                                                title="<?php echo $this->escape(implode("\n", $lines)); ?>"><?php echo Text::_($label); ?></span></span>
                                        <?php endforeach; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
