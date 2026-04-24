<?php

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/** @var \Joomla\Component\Regforms\Administrator\View\Schedulesolver\HtmlView $this */
$report = $this->report ?? [];
$tournament = $report['tournament'] ?? null;
$events = $report['events'] ?? [];
$teams = $report['teams'] ?? [];
$solver = $report['solverResult'] ?? ['status' => 'solved', 'proposals' => [], 'conflicts' => [], 'stats' => []];
$warnings = $report['warnings'] ?? [];
$existing = $report['existingAssignments'] ?? [];
$stats = $solver['stats'] ?? [];

// Natural-sort team numbers so "2" comes before "10".
$teamNumbers = array_keys($teams);
usort($teamNumbers, function ($a, $b) {
    $an = is_numeric($a) ? (int) $a : PHP_INT_MAX;
    $bn = is_numeric($b) ? (int) $b : PHP_INT_MAX;
    if ($an !== $bn) return $an <=> $bn;
    return strcmp((string) $a, (string) $b);
});

$eventKeys = array_keys($events);
$hasProposal = !empty($solver['proposals']);
?>

<div class="schedulesolver-report">
    <div class="schedulesolver-header d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
        <div>
            <h3 class="mb-1"><?php echo $this->escape($tournament->title ?? ''); ?></h3>
            <div>
                <?php if (($solver['status'] ?? '') === 'solved') : ?>
                    <span class="badge bg-success"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_STATUS_SOLVED'); ?></span>
                <?php elseif (($solver['status'] ?? '') === 'partial') : ?>
                    <span class="badge bg-warning text-dark"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_STATUS_PARTIAL'); ?></span>
                <?php endif; ?>
                <?php if (!empty($stats['timedOut'])) : ?>
                    <span class="badge bg-danger"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_TIMED_OUT'); ?></span>
                <?php endif; ?>
                <span class="text-muted small ms-2">
                    <?php echo (int) ($stats['cellsAssigned'] ?? 0); ?> assigned,
                    <?php echo (int) ($stats['cellsInfeasible'] ?? 0); ?> infeasible,
                    <?php echo (int) ($stats['elapsedMs'] ?? 0); ?> ms
                </span>
            </div>
        </div>
        <div>
            <?php if ($hasProposal) : ?>
                <button type="button" id="applyProposalBtn" class="btn btn-primary">
                    <span class="icon-save" aria-hidden="true"></span>
                    <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_APPLY'); ?>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($warnings)) : ?>
        <div class="alert alert-warning">
            <ul class="mb-0">
                <?php foreach ($warnings as $w) : ?>
                    <li><?php echo $this->escape($w); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="schedulesolver-legend small text-muted mb-2">
        <span class="legend-swatch legend-assigned">&nbsp;&nbsp;&nbsp;</span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_ASSIGNED'); ?>
        &nbsp;
        <span class="legend-swatch legend-infeasible">&nbsp;&nbsp;&nbsp;</span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_INFEASIBLE'); ?>
        &nbsp;
        <span class="legend-swatch legend-absent">&nbsp;&nbsp;&nbsp;</span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_ABSENT'); ?>
        &nbsp;
        <span class="legend-swatch legend-mismatch">&nbsp;&nbsp;&nbsp;</span> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_LEGEND_MISMATCH'); ?>
    </div>

    <?php if (empty($eventKeys)) : ?>
        <div class="alert alert-info"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NO_EVENTS'); ?></div>
    <?php elseif (empty($teamNumbers)) : ?>
        <div class="alert alert-info"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NO_TEAMS'); ?></div>
    <?php else : ?>
    <div class="schedulesolver-table-wrap">
        <table class="schedulesolver-table">
            <thead>
                <tr>
                    <th class="ss-sticky-col ss-sticky-head"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_TEAM'); ?></th>
                    <?php foreach ($eventKeys as $evKey) :
                        $ev = $events[$evKey];
                        $abbr = $ev['abbreviation'] ?? '';
                        $label = $ev['label'] ?? ($ev['fullName'] ?? '');
                        $display = $abbr !== '' ? $abbr : $label;
                        $tooltip = $label !== '' ? $label : $evKey;
                        ?>
                        <th class="ss-sticky-head" title="<?php echo $this->escape($tooltip); ?>">
                            <?php echo $this->escape($display); ?>
                        </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($teamNumbers as $tn) :
                    $team = $teams[$tn];
                    $teamConflicts = $solver['conflicts'][$tn] ?? [];
                    $teamProposals = $solver['proposals'][$tn] ?? [];
                    ?>
                    <tr>
                        <th class="ss-sticky-col">
                            <?php echo $this->escape($tn); ?>
                            <div class="small text-muted">
                                <?php echo count($team['students']); ?> <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_STUDENTS'); ?>
                            </div>
                        </th>
                        <?php foreach ($eventKeys as $evKey) :
                            $ev = $events[$evKey];
                            $evFullName = $ev['fullName'] ?? '';
                            $participants = 0;
                            foreach ($team['students'] as $st) {
                                if (in_array($evFullName, $st['events'], true)) $participants++;
                            }
                            $proposal = $teamProposals[$evKey] ?? null;
                            $conflict = $teamConflicts[$evKey] ?? null;
                            $existingValue = $existing[$tn][$evKey] ?? null;

                            $cls = 'ss-cell';
                            if ($participants === 0) {
                                $cls .= ' ss-absent';
                            } elseif ($conflict) {
                                $cls .= ' ss-infeasible';
                            } elseif ($proposal) {
                                $cls .= ' ss-assigned';
                            }
                            if ($existingValue && $proposal && $existingValue !== $proposal) {
                                $cls .= ' ss-mismatch';
                            }
                            ?>
                            <td class="<?php echo $cls; ?>">
                                <?php if ($participants === 0) : ?>
                                    <span class="ss-dash">—</span>
                                <?php elseif ($conflict) : ?>
                                    <span class="ss-fail" title="<?php echo $this->escape($conflict); ?>">
                                        <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_FAIL_MARK'); ?>
                                    </span>
                                    <div class="ss-reason small"><?php echo $this->escape($conflict); ?></div>
                                <?php elseif ($proposal) : ?>
                                    <span class="ss-slot"><?php echo $this->escape($proposal); ?></span>
                                    <?php if ($existingValue && $existingValue !== $proposal) : ?>
                                        <div class="ss-existing small">
                                            <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_WAS'); ?>:
                                            <?php echo $this->escape($existingValue); ?>
                                        </div>
                                    <?php endif; ?>
                                <?php else : ?>
                                    <span class="ss-dash">—</span>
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
