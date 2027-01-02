<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Model\SubmissionsModel;
use Joomla\Component\Regforms\Administrator\Service\SubmissionProblems;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissions\HtmlView $this */

// The Submissions page (Phase 10 redesign): tiles, filters, the division table (pinned ID column, no Actions), and a
// side panel that shows any entry (admin-submissions.js). tech_docs/ADMIN.md "Submissions".
$fields = $this->divisionData['fields'] ?? [];
$submissions = $this->divisionData['submissions'] ?? [];
$linkedForms = $this->divisionData['linkedForms'] ?? [];
$rows = $this->divisionData['rows'] ?? [];
$team = $this->divisionData['team'] ?? null;
$stats = $this->divisionData['stats'] ?? null;
$hasTeams = $team !== null && $team['problem'] === null;
// A multi-column team field (Phase 13b): its key column is the ID, its other columns follow it
$teamColumns = $hasTeams ? ($team['columns'] ?? null) : null;
$teamFieldId = $hasTeams ? (int) $team['fieldId'] : 0;
$keyColumn = $teamColumns ? (array_values(array_filter($teamColumns, fn ($c) => $c['key']))[0] ?? $teamColumns[0]) : null;
$otherTeamColumns = $teamColumns ? array_values(array_filter($teamColumns, fn ($c) => $c['id'] !== $keyColumn['id'])) : [];
// The ID column: the team field, else the first question (its answer is then not repeated as a column)
$idField = !$hasTeams && $fields ? $fields[array_key_first($fields)] : null;
$idLabel = $hasTeams ? ($keyColumn ? $keyColumn['label'] : $team['label']) : ($idField ? $idField->label : Text::_('COM_REGFORMS_SUBMISSIONS_ENTRY'));
$answerFields = array_values(array_filter($fields, fn ($f) => (int) $f->id !== $teamFieldId && (!$idField || (int) $f->id !== (int) $idField->id)));
$countTests = $this->tournament->status === TournamentStatus::DRAFT;
$hasTestEntries = (bool) array_filter($submissions, fn ($s) => $s['isTest']);
$e = fn (?string $s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

// A row's team status: language key (its title: the key + _TITLE), sort rank (problems first), chip class
$statusInfo = [
    'not_registered' => ['COM_REGFORMS_SUBMISSIONS_STATUS_NOT_REGISTERED', 1, 'rf-pending'],
    'duplicate'      => ['COM_REGFORMS_SUBMISSIONS_STATUS_DUPLICATE', 2, 'rf-error'],
    'not_on_list'    => ['COM_REGFORMS_SUBMISSIONS_STATUS_NOT_ON_LIST', 3, 'rf-pending'],
    'test'           => ['COM_REGFORMS_SUBMISSIONS_STATUS_TEST', 4, 'rf-neutral'],
    'registered'     => ['COM_REGFORMS_SUBMISSIONS_STATUS_REGISTERED', 5, 'rf-done'],
];
$statusChip = fn (string $status) => '<span class="badge rf-chip ' . $statusInfo[$status][2] . '" title="' . $e(Text::_($statusInfo[$status][0] . '_TITLE')) . '">'
    . $e(Text::_($statusInfo[$status][0])) . '</span>';

// A linked form's completion (one wording everywhere): Submitted / Not submitted when at most one is expected, else
// "n of m submitted"; a dash when nothing is expected
$linkedCell = function (array $form, array $c) use ($e): string {
    if ($c['expected'] === 0) {
        return '<td class="text-center" data-sort="" data-linked-state="none"><span class="text-muted">&mdash;</span></td>';
    }
    $done = $c['done'] === $c['expected'];
    $text = $form['single'] ? Text::_($done ? 'COM_REGFORMS_SUBMISSIONS_SUBMITTED' : 'COM_REGFORMS_SUBMISSIONS_NOT_SUBMITTED')
        : Text::sprintf('COM_REGFORMS_SUBMISSIONS_N_OF_M_SUBMITTED', $c['done'], $c['expected']);

    return '<td class="text-center rf-card-field" data-label="' . $e($form['title']) . '" data-sort="' . sprintf('%.6F', $c['done'] / $c['expected'])
        . '" data-linked-state="' . ($done ? 'done' : 'missing') . '"><span class="badge rf-chip ' . ($done ? 'rf-done' : 'rf-pending') . '">' . $e($text) . '</span></td>';
};

// Choice questions for the Answer filter (their options; Checkboxes hold several, separated by |)
$choiceFields = [];
foreach ($fields as $field) {
    if ($field->field_type === MultiColumn::TYPE) {
        // A multi-column question filters by what a cell holds: each column of the team field, else the row as shown
        $table = MultiColumn::table($field->field_config ?? null);
        if ((int) $field->id === $teamFieldId) {
            foreach ($table['columns'] as $c) {
                $values = array_values(array_unique(array_filter(array_map(fn ($r) => trim((string) ($r[$c['id']] ?? '')), $table['rows']), fn ($v) => $v !== '')));
                $choiceFields[] = ['id' => $field->id . '-c' . $c['id'], 'label' => $field->label . ' — ' . $c['label'], 'multi' => false, 'options' => $values];
            }
        } else {
            $choiceFields[] = ['id' => (int) $field->id, 'label' => $field->label, 'multi' => false,
                'options' => array_map(fn ($r) => MultiColumn::shown($table, $r), $table['rows'])];
        }
        continue;
    }
    if (in_array($field->field_type, ['LIST', 'MULTIPLE_CHOICE', 'CHECKBOX'], true)) {
        $options = json_decode((string) $field->options, true);
        $choiceFields[] = ['id' => (int) $field->id, 'label' => $field->label, 'multi' => $field->field_type === 'CHECKBOX',
            'options' => array_map('strval', is_array($options) ? $options : [])];
    }
}
$tournamentId = $this->tournamentId;

// The entry's chips (under its ID): Test, emails, conflicts, block clashes, pair rule, Edited; the title says why
$chip = fn (string $class, string $text, string $title, string $extra = '') => '<span class="badge rf-chip ' . $class . '"' . $extra . ' title="' . $e($title) . '">' . $e($text) . '</span>';
$chips = function (array $sub) use ($chip): string {
    $out = $sub['isTest'] ? $chip('rf-pending regforms-test-badge', Text::_('COM_REGFORMS_SUBMISSIONS_TEST'), Text::_('COM_REGFORMS_SUBMISSIONS_TEST_TITLE')) : '';
    if ($f = $sub['emailFlag']) {
        $out .= $chip('rf-' . $f['tone'] . ' regforms-email-flag', $f['label'], $f['title']);
    }
    if ($f = $sub['scheduleConflict']) {
        $out .= $f['accepted']
            ? $chip('rf-pending regforms-conflict', Text::_('COM_REGFORMS_PROBLEM_KIND_CONFLICT_ACCEPTED'), implode("\n", $f['lines']), ' data-conflict="accepted"')
            : $chip('rf-error regforms-conflict', Text::_('COM_REGFORMS_PROBLEM_KIND_CONFLICT'), implode("\n", $f['lines']), ' data-conflict="refused"');
    }
    if ($sub['blockClash']) {
        $out .= $chip('rf-error regforms-block-clash', Text::_('COM_REGFORMS_PROBLEM_KIND_BLOCK_CLASH'), implode("\n", $sub['blockClash']));
    }
    if ($sub['pairRule']) {
        $out .= $chip('rf-pending regforms-pair-rule', Text::_('COM_REGFORMS_PROBLEM_KIND_PAIR_RULE'), implode("\n", $sub['pairRule']));
    }
    if ($f = $sub['edited']) {
        $out .= $chip('rf-tag regforms-edited', Text::_('COM_REGFORMS_SUBMISSIONS_EDITED'), $f['title']);
    }

    return $out;
};
$hasEdited = (bool) array_filter($submissions, fn ($s) => $s['edited'] !== null);

// Problems (N36): per division row, from the data its chips carry
$teamCount = array_count_values(array_map(fn ($r) => (string) $r['team'], array_filter($rows, fn ($r) => $r['entry'] !== null && $r['team'] !== null)));
$problems = [];
foreach ($rows as $row) {
    $sub = $row['entry'] !== null ? $submissions[$row['entry']] : null;
    $list = SubmissionProblems::of($sub, $row['status'], (string) $row['team'], $teamCount[(string) $row['team']] ?? 0);
    if ($list && $sub !== null) {
        $first = $idField ? (string) ($sub['values'][$idField->label] ?? '') : '';
        $problems[$sub['id']] = ['entry' => $hasTeams ? (string) $row['team'] : ($first !== '' ? $first : Text::sprintf('COM_REGFORMS_SUBMISSIONS_ENTRY_N', $sub['id'])), 'list' => $list];
    }
}
$problemKinds = [];
foreach ($problems as $p) {
    foreach ($p['list'] as $item) {
        $problemKinds[$item['kind']] = ($problemKinds[$item['kind']] ?? 0) + 1;
    }
}

$jsConfig = [
    'token' => Session::getFormToken(),
    'siteRoot' => $this->siteRoot,
    'slug' => $this->slug,
    'tournamentId' => $tournamentId,
    'formTree' => $this->formTree,
    'canDelete' => $this->canDelete,
    'choiceFields' => $choiceFields,
    // a division entry's problems in the side panel are those of its row
    'problems' => array_map(fn ($p) => $p['list'], $problems),
];
// Header: its text wraps within its column kind's width, 3 lines at most (full text in the title) (N37)
$th = fn (string $text, string $kind, string $attrs = '') => '<th scope="col" class="rf-col-' . $kind . '"' . $attrs . '><span class="rf-th-text" title="'
    . $e($text) . '">' . $e($text) . '</span></th>';
// An answer: 2 lines at most; a cut one opens the entry in the side panel at that answer (admin-submissions.js)
$answerCell = fn (string $text) => '<td class="rf-answer"><div class="rf-clamp">' . $e($text) . '</div></td>';
// The ID cell: the open button (none on a team without an entry), the ID, (on a card) the next answer, the chips
$idCell = function (string $value, ?array $sub, string $sort, string $second = '') use ($e, $idLabel, $chips): string {
    $open = $sub === null ? '<span class="rf-open-spacer" aria-hidden="true"></span>'
        : '<button type="button" class="btn btn-sm rf-btn rf-icon-btn rf-open-entry" aria-controls="entryPanel" aria-expanded="false" title="'
            . $e(Text::_('COM_REGFORMS_SUBMISSIONS_OPEN')) . '" aria-label="' . $e(Text::sprintf('COM_REGFORMS_SUBMISSIONS_OPEN_ENTRY', $idLabel, $value)) . '">'
            . '<span class="icon-chevron-right" aria-hidden="true"></span></button>';

    return '<th scope="row" class="rf-col-id" data-sort="' . $e($sort) . '"><div class="rf-entry-cell">' . $open . '<div class="rf-entry-main">'
        . '<div class="rf-entry-id">' . ($value !== '' ? $e($value) : '<span class="text-muted">&mdash;</span>') . '</div>'
        . ($second !== '' ? '<div class="rf-card-only">' . $e($second) . '</div>' : '')
        . ($sub !== null ? '<div class="rf-chips">' . $chips($sub) . '</div>' : '') . '</div></div></th>';
};
$n = fn (int $v) => number_format($v);
?>

<div class="row submissions-hierarchy-wrap">
    <div class="col-md-12 submissions-hierarchy-wrap">
        <div id="j-main-container" class="j-main-container submissions-hierarchy">

            <?php if (count($this->divisionForms) > 1) : ?>
                <ul class="nav nav-tabs mb-3" id="divisionTabs">
                    <?php foreach ($this->divisionForms as $rf) : ?>
                        <?php $active = (int) $rf->id === (int) $this->divisionFormId; ?>
                        <li class="nav-item">
                            <a class="nav-link<?php echo $active ? ' active' : ''; ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>
                               href="<?php echo Route::_('index.php?option=com_regforms&view=submissions&tournament_id=' . (int) $tournamentId . '&root_form_id=' . (int) $rf->id); ?>">
                                <?php echo $this->escape($rf->title); ?> <span class="badge rf-chip rf-neutral"><?php echo (int) $rf->entries; ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($team && $team['problem'] !== null) : ?>
                <div class="alert alert-danger" id="teamFieldProblem">
                    <?php echo Text::sprintf('COM_REGFORMS_SUBMISSIONS_TEAM_FIELD_PROBLEM', $this->escape($team['problem']),
                        '<a href="' . Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . (int) $this->divisionFormId) . '">'
                        . $this->escape(Text::_('COM_REGFORMS_SUBMISSIONS_FORM_SETTINGS')) . '</a>'); ?>
                </div>
            <?php endif; ?>

            <?php if ($stats !== null) : ?>
                <?php
                // Stats leave test entries out outside a draft: so do the rows a stat button shows
                $notTest = (!$countTests && $hasTestEntries) ? '&test=hide' : '';
                $filterBtn = fn (string $filter, string $label) => '<button type="button" class="btn btn-sm rf-btn stat-filter-btn" data-filter="'
                    . $this->escape($filter) . '">' . $this->escape($label) . '</button>';
                ?>
                <div class="rf-stats mb-3" id="submissionStats">
                    <?php if ($hasTeams) : ?>
                        <?php $t = $stats['teams']; ?>
                        <div class="rf-stat rf-panel">
                            <div class="rf-stat-label"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_TEAMS_REGISTERED'); ?></div>
                            <div class="rf-stat-value"><?php echo $n($t['registered']); ?> <span class="rf-stat-of"><?php echo Text::sprintf('COM_REGFORMS_SUBMISSIONS_OF_N', $n($t['expected'])); ?></span></div>
                            <div class="rf-stat-actions">
                                <?php if ($t['expected'] > $t['registered']) echo $filterBtn('status=not_registered' . $notTest, Text::sprintf('COM_REGFORMS_SUBMISSIONS_BTN_NOT_REGISTERED', $n($t['expected'] - $t['registered']))); ?>
                                <?php if ($t['duplicates']) echo $filterBtn('status=duplicate' . $notTest, Text::sprintf('COM_REGFORMS_SUBMISSIONS_BTN_DUPLICATES', $n($t['duplicates']))); ?>
                                <?php if ($t['notOnList']) echo $filterBtn('status=not_on_list' . $notTest, Text::sprintf('COM_REGFORMS_SUBMISSIONS_BTN_NOT_ON_LIST', $n($t['notOnList']))); ?>
                            </div>
                        </div>
                    <?php else : ?>
                        <div class="rf-stat rf-panel">
                            <div class="rf-stat-label"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_ENTRIES'); ?></div>
                            <div class="rf-stat-value"><?php echo $n($stats['entries']); ?></div>
                            <?php if (!$team) : ?>
                                <div class="rf-stat-note"><?php echo Text::sprintf('COM_REGFORMS_SUBMISSIONS_SET_TEAM_FIELD',
                                    '<a href="' . Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . (int) $this->divisionFormId) . '">'
                                    . $this->escape(Text::_('COM_REGFORMS_SUBMISSIONS_FORM_SETTINGS')) . '</a>'); ?></div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php foreach ($stats['linked'] as $l) : ?>
                        <div class="rf-stat rf-panel" data-linked-form="<?php echo (int) $l['id']; ?>">
                            <div class="rf-stat-label"><?php echo $this->escape($l['title']); ?></div>
                            <div class="rf-stat-value"><?php echo $n($l['done']); ?> <span class="rf-stat-of"><?php echo Text::sprintf('COM_REGFORMS_SUBMISSIONS_OF_N_SUBMITTED', $n($l['expected'])); ?></span></div>
                            <?php if (!$l['single']) : ?>
                                <div class="rf-stat-note"><?php echo Text::sprintf($hasTeams ? 'COM_REGFORMS_SUBMISSIONS_ALL_SUBMITTED_TEAMS' : 'COM_REGFORMS_SUBMISSIONS_ALL_SUBMITTED_ENTRIES',
                                    '<strong>' . $n($l['complete']) . '</strong>', $n($l['withExpected'])); ?></div>
                            <?php endif; ?>
                            <div class="rf-stat-actions">
                                <?php if ($l['complete'] < $l['withExpected']) echo $filterBtn('linked-' . (int) $l['id'] . '=missing' . $notTest,
                                    Text::sprintf($l['single'] ? 'COM_REGFORMS_SUBMISSIONS_BTN_NOT_SUBMITTED' : 'COM_REGFORMS_SUBMISSIONS_BTN_NOT_ALL_SUBMITTED', $n($l['withExpected'] - $l['complete']))); ?>
                                <?php if ($this->canRemind && $l['done'] < $l['expected']) : ?>
                                    <a class="btn btn-sm rf-btn send-reminders-btn" href="<?php echo Route::_('index.php?option=com_regforms&view=reminders&tournament_id=' . (int) $tournamentId . '&linked_form_id=' . (int) $l['id']); ?>">
                                        <span class="icon-envelope" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SUBMISSIONS_SEND_REMINDERS'); ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php
                    // Failures and bounces (plan Phase 12 step 5): entries with an address whose latest email failed or
                    // bounced, the tournament's own addresses that bounced, and the bounce check
                    $emails = $stats['emails'];
                    $bounces = $this->bounces;
                    $last = $bounces['last'];
                    $at = fn (?string $utc) => SubmissionsModel::dateTime($utc);
                    ?>
                    <?php if ($emails['rows'] || $emails['tournament'] || $bounces['enabled']) : ?>
                        <div class="rf-stat rf-panel" id="emailProblemsStat">
                            <div class="rf-stat-label"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_FAILURES_BOUNCES'); ?></div>
                            <div class="rf-stat-value"><?php echo $n($emails['entries']); ?> <span class="rf-stat-of"><?php echo Text::plural('COM_REGFORMS_SUBMISSIONS_N_ENTRIES_WORD', $emails['entries']); ?></span></div>
                            <?php if ($emails['entries']) : ?>
                                <div class="rf-stat-note"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_NOT_DELIVERED_NOTE'); ?></div>
                            <?php endif; ?>
                            <?php if ($emails['tournament']) : ?>
                                <div class="rf-stat-note" id="tournamentBounces">
                                    <?php echo Text::_('COM_REGFORMS_SUBMISSIONS_TOURNAMENT_BOUNCES'); ?>
                                    <ul class="rf-stat-list">
                                        <?php foreach ($emails['tournament'] as $b) : ?>
                                            <li><strong><?php echo $this->escape($b['address']); ?></strong> · <?php echo $this->escape($at($b['when'])); ?><?php if ($b['reason'] !== '') : ?> · <?php echo $this->escape($b['reason']); ?><?php endif; ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>
                            <div class="rf-stat-note" id="bounceCheckState">
                                <?php if (!$bounces['enabled']) : ?>
                                    <?php echo Text::sprintf('COM_REGFORMS_SUBMISSIONS_BOUNCES_OFF', '<a href="' . Route::_('index.php?option=com_config&view=component&component=com_regforms') . '">'
                                        . $this->escape(Text::_('COM_REGFORMS_SUBMISSIONS_BOUNCE_OPTIONS')) . '</a>'); ?>
                                <?php elseif ($this->tournament->status === TournamentStatus::HIDDEN) : ?>
                                    <?php echo Text::_('COM_REGFORMS_SUBMISSIONS_BOUNCES_HIDDEN'); ?>
                                <?php elseif (!$last || !$last->last_run) : ?>
                                    <?php echo Text::_('COM_REGFORMS_SUBMISSIONS_BOUNCES_NOT_READ'); ?>
                                <?php elseif ($last->last_error !== null) : ?>
                                    <span class="rf-text-error"><?php echo $this->escape(Text::sprintf('COM_REGFORMS_SUBMISSIONS_BOUNCE_FAILED', $at($last->last_run), $last->last_error)); ?></span>
                                <?php else : ?>
                                    <?php echo $this->escape(Text::sprintf('COM_REGFORMS_SUBMISSIONS_BOUNCES_LAST_READ', $at($last->last_ok))); ?>
                                <?php endif; ?>
                            </div>
                            <div class="rf-stat-actions">
                                <?php foreach (['failed' => 'FAILED', 'bounced' => 'BOUNCED', 'not-notified' => 'NOT_NOTIFIED', 'notified' => 'NOTIFIED'] as $key => $label) : ?>
                                    <?php if ($emails['byFilter'][$key]) echo $filterBtn('email=' . $key, Text::_('COM_REGFORMS_SUBMISSIONS_EMAILS_' . $label) . ' (' . $n($emails['byFilter'][$key]) . ')'); ?>
                                <?php endforeach; ?>
                                <?php if ($bounces['enabled'] && $this->canRemind) : ?>
                                    <form method="post" action="<?php echo Route::_('index.php?option=com_regforms'); ?>" id="checkBouncesForm">
                                        <input type="hidden" name="task" value="submissions.checkBounces">
                                        <input type="hidden" name="tournament_id" value="<?php echo (int) $tournamentId; ?>">
                                        <input type="hidden" name="root_form_id" value="<?php echo (int) $this->divisionFormId; ?>">
                                        <?php echo HTMLHelper::_('form.token'); ?>
                                        <button type="submit" class="btn btn-sm rf-btn" id="checkBouncesBtn" title="<?php echo $this->escape(Text::_('COM_REGFORMS_SUBMISSIONS_CHECK_NOW_TITLE')); ?>">
                                            <span class="icon-refresh" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SUBMISSIONS_CHECK_NOW'); ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($problems) : ?>
                        <div class="rf-stat rf-panel" id="problemsStat">
                            <div class="rf-stat-label"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_PROBLEMS'); ?></div>
                            <div class="rf-stat-value"><?php echo $n(count($problems)); ?> <span class="rf-stat-of"><?php echo Text::plural('COM_REGFORMS_SUBMISSIONS_N_ENTRIES_WORD', count($problems)); ?></span></div>
                            <div class="rf-stat-note"><?php echo $this->escape(implode(' · ', array_map(fn ($k, $c) => SubmissionProblems::label($k) . ' ' . $c, array_keys($problemKinds), $problemKinds))); ?></div>
                            <div class="rf-stat-actions">
                                <?php echo $filterBtn('problem=any', Text::sprintf('COM_REGFORMS_SUBMISSIONS_SHOW_ONLY_THESE', $n(count($problems)))); ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if (!$countTests && $hasTestEntries) : ?>
                    <p class="small text-muted" id="testEntriesNote"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_TEST_NOT_COUNTED'); ?></p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (empty($rows)) : ?>
                <div class="alert alert-info">
                    <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
                </div>
            <?php else : ?>
              <?php if ($problems) : ?>
                <details class="rf-problems mb-3" id="problemsPanel">
                    <summary class="fw-semibold mb-2"><?php echo Text::sprintf('COM_REGFORMS_SUBMISSIONS_PROBLEMS_N', count($problems), Text::plural('COM_REGFORMS_SUBMISSIONS_N_ENTRIES_WORD', count($problems))); ?></summary>
                    <table class="table table-sm rf-rows-middle mb-0" id="problemsTable">
                        <thead>
                            <tr>
                                <th scope="col"><?php echo $this->escape($idLabel); ?></th>
                                <th scope="col"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_PROBLEM'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_DETAILS'); ?></th>
                                <th scope="col"><span class="visually-hidden"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_SHOW'); ?></span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($problems as $id => $p) : ?>
                                <?php foreach ($p['list'] as $item) : ?>
                                    <tr data-problem="<?php echo $item['kind']; ?>">
                                        <td><?php echo $this->escape($p['entry']); ?></td>
                                        <td><span class="badge rf-chip <?php echo $item['class']; ?>"><?php echo $this->escape($item['label']); ?></span></td>
                                        <td class="rf-problem-text"><?php echo $this->escape($item['text']); ?></td>
                                        <td>
                                            <button type="button" class="btn btn-sm rf-btn rf-icon-btn problem-jump" data-submission-id="<?php echo (int) $id; ?>" title="<?php echo $this->escape(Text::_('COM_REGFORMS_SUBMISSIONS_SHOW_IN_TABLE')); ?>" aria-label="<?php echo $this->escape(Text::sprintf('COM_REGFORMS_SUBMISSIONS_SHOW_X_IN_TABLE', $p['entry'])); ?>">
                                                <span class="icon-arrow-down" aria-hidden="true"></span>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
              <?php endif; ?>
              <?php
              $sel = fn (string $id, string $key, string $label, array $options, string $extra = '') => '<div><label class="form-label small mb-0" for="' . $id . '">' . $e($label) . '</label>'
                  . '<select class="form-select form-select-sm" id="' . $id . '" data-filter-key="' . $e($key) . '"' . $extra . '>'
                  . implode('', array_map(fn ($v, $t) => '<option value="' . $e((string) $v) . '">' . $e($t) . '</option>', array_keys($options), $options)) . '</select></div>';
              $any = Text::_('COM_REGFORMS_SUBMISSIONS_ANY');
              ?>
              <div id="submissionFilters" class="mb-2">
                <div class="rf-filter-bar d-flex flex-wrap align-items-end gap-2">
                    <div class="rf-filter-search">
                        <label class="form-label small mb-0" for="filterSearch"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_SEARCH'); ?></label>
                        <input type="search" class="form-control form-control-sm" id="filterSearch" data-filter-key="q">
                    </div>
                    <?php if ($hasTeams) : ?>
                        <?php echo $sel('filterStatus', 'status', Text::_('COM_REGFORMS_SUBMISSIONS_COL_STATUS'), ['' => $any] + array_map(fn ($i) => Text::_($i[0]), $statusInfo)); ?>
                    <?php endif; ?>
                    <button type="button" class="btn btn-sm rf-btn" id="filterMore" aria-expanded="false" aria-controls="filterMorePanel">
                        <span class="icon-filter" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SUBMISSIONS_MORE_FILTERS'); ?>
                        <span class="badge rf-chip rf-tag ms-1" id="filterMoreCount" hidden></span>
                    </button>
                    <button type="button" class="btn btn-sm rf-btn" id="filterClear"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_CLEAR_FILTERS'); ?></button>
                    <span class="small text-muted ms-auto rf-filter-count" id="filterCount" aria-live="polite"></span>
                </div>
                <div class="rf-filter-panel rf-panel mt-2" id="filterMorePanel" hidden>
                    <?php foreach ($linkedForms as $l) : ?>
                        <?php echo $sel('filterLinked' . (int) $l['id'], 'linked-' . (int) $l['id'], $l['title'], ['' => $any,
                            'done' => Text::_($l['single'] ? 'COM_REGFORMS_SUBMISSIONS_SUBMITTED' : 'COM_REGFORMS_SUBMISSIONS_ALL_SUBMITTED'),
                            'missing' => Text::_($l['single'] ? 'COM_REGFORMS_SUBMISSIONS_NOT_SUBMITTED' : 'COM_REGFORMS_SUBMISSIONS_NOT_ALL_SUBMITTED')]); ?>
                    <?php endforeach; ?>
                    <?php if ($choiceFields) : ?>
                        <div class="rf-filter-answer">
                            <label class="form-label small mb-0" for="filterQuestion"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_ANSWER'); ?></label>
                            <div class="d-flex gap-1">
                                <select class="form-select form-select-sm" id="filterQuestion" data-filter-key="field">
                                    <option value=""><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_ANY_QUESTION'); ?></option>
                                    <?php foreach ($choiceFields as $cf) : ?>
                                        <option value="<?php echo $this->escape((string) $cf['id']); ?>"><?php echo $this->escape($cf['label']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select class="form-select form-select-sm" id="filterAnswer" data-filter-key="answer" aria-label="<?php echo $this->escape(Text::_('COM_REGFORMS_SUBMISSIONS_ANSWER')); ?>" disabled>
                                    <option value=""><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_ANY_ANSWER'); ?></option>
                                </select>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($stats['emails']['rows'])) : ?>
                        <?php echo $sel('filterEmail', 'email', Text::_('COM_REGFORMS_SUBMISSIONS_EMAILS'), ['' => $any, 'failed' => Text::_('COM_REGFORMS_SUBMISSIONS_EMAILS_FAILED'),
                            'bounced' => Text::_('COM_REGFORMS_SUBMISSIONS_EMAILS_BOUNCED'), 'not-notified' => Text::_('COM_REGFORMS_SUBMISSIONS_EMAILS_NOT_NOTIFIED'),
                            'notified' => Text::_('COM_REGFORMS_SUBMISSIONS_EMAILS_NOTIFIED')]); ?>
                    <?php endif; ?>
                    <?php if ($problems) : ?>
                        <?php
                        $kinds = ['' => $any, 'any' => Text::sprintf('COM_REGFORMS_SUBMISSIONS_ANY_PROBLEM', count($problems))];
                        foreach (array_keys(SubmissionProblems::KINDS) as $kind) {
                            if (!empty($problemKinds[$kind])) {
                                $kinds[$kind] = SubmissionProblems::label($kind) . ' (' . (int) $problemKinds[$kind] . ')';
                            }
                        }
                        echo $sel('filterProblem', 'problem', Text::_('COM_REGFORMS_SUBMISSIONS_PROBLEM'), $kinds);
                        ?>
                    <?php endif; ?>
                    <?php if ($hasEdited) : ?>
                        <?php echo $sel('filterEdited', 'edited', Text::_('COM_REGFORMS_SUBMISSIONS_EDITED'), ['' => $any, 'yes' => Text::_('COM_REGFORMS_SUBMISSIONS_EDITED_YES'),
                            'no' => Text::_('COM_REGFORMS_SUBMISSIONS_EDITED_NO')], ' title="' . $e(Text::_('COM_REGFORMS_SUBMISSIONS_EDITED_HELP')) . '"'); ?>
                    <?php endif; ?>
                    <?php if ($hasTestEntries) : ?>
                        <?php echo $sel('filterTest', 'test', Text::_('COM_REGFORMS_SUBMISSIONS_TEST_ENTRIES'), ['' => Text::_('COM_REGFORMS_SUBMISSIONS_TEST_SHOW'),
                            'hide' => Text::_('COM_REGFORMS_SUBMISSIONS_TEST_HIDE'), 'only' => Text::_('COM_REGFORMS_SUBMISSIONS_TEST_ONLY')]); ?>
                    <?php endif; ?>
                    <div class="rf-sort-by">
                        <label class="form-label small mb-0" for="sortBy"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_SORT_BY'); ?></label>
                        <select class="form-select form-select-sm" id="sortBy"></select>
                    </div>
                </div>
              </div>
              <div class="rf-sub-box">
                <table class="table rf-rows-middle" id="divisionSubmissionsTable">
                    <thead>
                        <tr>
                            <?php
                            // The ID column also answers to its question's filter key (the Answer filter)
                            $idAlias = $keyColumn ? 'field-' . $teamFieldId . '-c' . (int) $keyColumn['id'] : ($hasTeams ? 'field-' . $teamFieldId : ($idField ? 'field-' . (int) $idField->id : ''));
                            echo $th($idLabel, 'id', ' data-col-key="id" data-col-alias="' . $idAlias . '"');
                            ?>
                            <?php foreach ($otherTeamColumns as $c) : ?>
                                <?php echo $th($c['label'], 'answer', ' data-col-key="field-' . $teamFieldId . '-c' . (int) $c['id'] . '"'); ?>
                            <?php endforeach; ?>
                            <?php if ($hasTeams) : ?>
                                <?php echo $th(Text::_('COM_REGFORMS_SUBMISSIONS_COL_STATUS'), 'chip', ' data-col-key="status"'); ?>
                            <?php endif; ?>
                            <?php foreach ($linkedForms as $l) : ?>
                                <?php echo $th($l['title'], 'chip', ' data-col-key="linked-' . (int) $l['id'] . '"'); ?>
                            <?php endforeach; ?>
                            <?php foreach ($answerFields as $field) : ?>
                                <?php echo $th($field->label, 'answer', ' data-col-key="field-' . (int) $field->id . '"'); ?>
                            <?php endforeach; ?>
                            <?php echo $th(Text::_('COM_REGFORMS_SUBMISSIONS_COL_MODIFIED'), 'date', ' data-col-key="modified"'); ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row) : ?>
                            <?php
                            $sub = $row['entry'] !== null ? $submissions[$row['entry']] : null;
                            $id = $hasTeams ? (string) $row['team'] : ($sub !== null && $idField ? (string) ($sub['values'][$idField->label] ?? '') : '');
                            $attrs = $row['status'] !== null ? ' data-status="' . $row['status'] . '"' : '';
                            if ($sub !== null) {
                                $attrs .= ' data-submission-id="' . (int) $sub['id'] . '" data-uuid="' . $e($sub['uuid']) . '"'
                                    . ($sub['isTest'] ? ' data-test="1"' : '') . ($sub['emailFlag'] ? ' data-email="' . implode(' ', $sub['emailFlag']['tokens']) . '"' : '')
                                    . ($sub['edited'] ? ' data-edited="1"' : '')
                                    . (isset($problems[$sub['id']]) ? ' data-problems="' . implode(' ', array_unique(array_column($problems[$sub['id']]['list'], 'kind'))) . '"' : '');
                            }
                            ?>
                            <tr class="submission-row<?php echo $sub === null ? ' rf-placeholder-row' : ''; ?>"<?php echo $attrs; ?>>
                                <?php echo $idCell($id, $sub, $id, $sub !== null && $answerFields ? (string) ($sub['values'][$answerFields[0]->label] ?? '') : ''); ?>
                                <?php foreach ($otherTeamColumns as $c) : ?>
                                    <?php echo $answerCell((string) (($sub !== null ? $sub['teamCells'] : ($team['rowCells'][(string) $row['team']] ?? []))[$c['id']] ?? '')); ?>
                                <?php endforeach; ?>
                                <?php if ($hasTeams) : ?>
                                    <td class="rf-card-field" data-label="" data-sort="<?php echo $statusInfo[$row['status']][1]; ?>"><?php echo $statusChip($row['status']); ?></td>
                                <?php endif; ?>
                                <?php foreach ($linkedForms as $l) : ?>
                                    <?php echo $sub !== null ? $linkedCell($l, $sub['linked'][$l['id']] ?? ['done' => 0, 'expected' => 0])
                                        : '<td class="text-center" data-sort="" data-linked-state="none"><span class="text-muted">&mdash;</span></td>'; ?>
                                <?php endforeach; ?>
                                <?php foreach ($answerFields as $field) : ?>
                                    <?php echo $answerCell($sub !== null ? (string) ($sub['values'][$field->label] ?? '') : ''); ?>
                                <?php endforeach; ?>
                                <?php if ($sub !== null) : ?>
                                    <td class="rf-date rf-card-field" data-label="<?php echo $this->escape(Text::_('COM_REGFORMS_SUBMISSIONS_COL_MODIFIED')); ?>" data-sort="<?php echo $this->escape($sub['modified']); ?>"><?php echo $this->escape(SubmissionsModel::dateTime($sub['modified'])); ?></td>
                                <?php else : ?>
                                    <td class="rf-date" data-sort=""></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
              </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- The side panel: any entry of any form, below the header and toolbar; the table behind it does not move -->
<aside id="entryPanel" class="rf-entry-panel" hidden aria-labelledby="entryPanelTitle">
    <div class="rf-entry-panel-head">
        <div class="rf-entry-panel-title">
            <div>
                <div class="rf-entry-eyebrow" id="entryPanelEyebrow"></div>
                <h2 id="entryPanelTitle" tabindex="-1"></h2>
            </div>
            <button type="button" class="btn-close" id="entryPanelClose" aria-label="<?php echo $this->escape(Text::_('JCLOSE')); ?>"></button>
        </div>
        <nav class="rf-crumbs-row" aria-label="<?php echo $this->escape(Text::_('COM_REGFORMS_SUBMISSIONS_WHERE')); ?>"><ol class="rf-crumbs" id="entryPanelCrumbs"></ol></nav>
    </div>
    <div class="rf-entry-panel-body" id="entryPanelBody"></div>
</aside>

<!-- Change History Dialog (#81) -->
<dialog id="historyDialog" class="regforms-admin-dialog regforms-history-dialog" closedby="any">
    <div class="dialog-header">
        <h5><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_HISTORY_TITLE'); ?></h5>
        <button type="button" class="btn-close" id="historyDialogClose" aria-label="<?php echo $this->escape(Text::_('JCLOSE')); ?>"></button>
    </div>
    <div class="dialog-body" id="historyDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="historyDialogCloseBtn"><?php echo Text::_('JCLOSE'); ?></button>
    </div>
</dialog>

<!-- Emails Dialog (U8: the entry's email log) -->
<dialog id="emailsDialog" class="regforms-admin-dialog regforms-history-dialog" closedby="any">
    <div class="dialog-header">
        <h5><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_EMAILS_TITLE'); ?></h5>
        <button type="button" class="btn-close" id="emailsDialogClose" aria-label="<?php echo $this->escape(Text::_('JCLOSE')); ?>"></button>
    </div>
    <div class="dialog-body" id="emailsDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="emailsDialogCloseBtn"><?php echo Text::_('JCLOSE'); ?></button>
    </div>
</dialog>

<!-- Delete Dialog: names the entry (P41) -->
<dialog id="deleteDialog" class="regforms-admin-dialog" closedby="any" aria-labelledby="deleteDialogTitle">
    <div class="dialog-header">
        <h5 id="deleteDialogTitle"><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_DELETE_TITLE'); ?></h5>
        <button type="button" class="btn-close" id="deleteDialogClose" aria-label="<?php echo $this->escape(Text::_('JCLOSE')); ?>"></button>
    </div>
    <div class="dialog-body" id="deleteDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="deleteDialogCancel"><?php echo Text::_('JCANCEL'); ?></button>
        <button type="button" class="btn btn-danger" id="deleteDialogConfirm">
            <span class="icon-trash" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_SUBMISSIONS_DELETE_PERMANENTLY'); ?>
        </button>
    </div>
</dialog>

<?php if ($this->canImport) : ?>
<!-- Import entries (CSV) dialog: what the file is and what happens next (P45) -->
<dialog id="importDialog" class="regforms-admin-dialog" closedby="any" aria-labelledby="importDialogTitle">
    <form method="post" action="index.php?option=com_regforms" enctype="multipart/form-data">
        <div class="dialog-header">
            <h5 id="importDialogTitle"><?php echo Text::_('COM_REGFORMS_IMPORT_ENTRIES'); ?></h5>
            <button type="button" class="btn-close" id="importDialogClose" aria-label="<?php echo $this->escape(Text::_('JCLOSE')); ?>"></button>
        </div>
        <div class="dialog-body">
            <p id="importDialogHelp"><?php echo Text::_('COM_REGFORMS_IMPORT_ENTRIES_HELP'); ?></p>
            <div class="mb-3">
                <label for="importFileInput" class="form-label"><?php echo Text::_('COM_REGFORMS_IMPORT_ENTRIES_FILE'); ?></label>
                <input type="file" id="importFileInput" name="import_file" accept=".csv,text/csv" class="form-control" required>
            </div>
            <div class="form-check">
                <input type="checkbox" id="importCopies" name="copies" value="1" class="form-check-input" aria-describedby="importCopiesHelp">
                <label for="importCopies" class="form-check-label"><?php echo Text::_('COM_REGFORMS_IMPORT_ENTRIES_COPIES'); ?></label>
                <div class="form-text" id="importCopiesHelp"><?php echo Text::_('COM_REGFORMS_IMPORT_ENTRIES_COPIES_HELP'); ?></div>
            </div>
            <input type="hidden" name="task" value="submissions.importUpload">
            <input type="hidden" name="tournament_id" value="<?php echo (int) $tournamentId; ?>">
            <?php echo HTMLHelper::_('form.token'); ?>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn rf-btn" id="importDialogCloseBtn"><?php echo Text::_('JCANCEL'); ?></button>
            <button type="submit" class="btn btn-primary" id="importUploadBtn">
                <span class="icon-upload" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_IMPORT_ENTRIES_UPLOAD'); ?>
            </button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<!-- Export entries (CSV) dialog: the forms by name and role (P42) -->
<dialog id="exportDialog" class="regforms-admin-dialog" closedby="any" aria-labelledby="exportDialogTitle">
    <div class="dialog-header">
        <h5 id="exportDialogTitle"><?php echo Text::_('COM_REGFORMS_EXPORT_ENTRIES'); ?></h5>
        <button type="button" class="btn-close" id="exportDialogClose" aria-label="<?php echo $this->escape(Text::_('JCLOSE')); ?>"></button>
    </div>
    <div class="dialog-body">
        <p><?php echo Text::_('COM_REGFORMS_EXPORT_ENTRIES_FORMS'); ?></p>
        <div id="formTreeContainer"></div>
        <hr>
        <div class="form-check">
            <input type="checkbox" id="includeMetadataCheckbox" class="form-check-input" aria-describedby="includeMetadataHelp">
            <label for="includeMetadataCheckbox" class="form-check-label"><?php echo Text::_('COM_REGFORMS_EXPORT_ENTRIES_METADATA'); ?></label>
            <div class="form-text" id="includeMetadataHelp">
                <?php echo Text::_('COM_REGFORMS_EXPORT_ENTRIES_METADATA_HELP'); ?>
                <strong><?php echo Text::_('COM_REGFORMS_EXPORT_ENTRIES_PRIVATE'); ?></strong>
            </div>
        </div>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="exportDialogCloseBtn"><?php echo Text::_('JCANCEL'); ?></button>
        <button type="button" class="btn btn-primary" id="btnDownloadCsv">
            <span class="icon-download" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_EXPORT_ENTRIES_DOWNLOAD'); ?>
        </button>
    </div>
</dialog>

<script>
    window.SubmissionsConfig = <?php echo json_encode($jsConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
