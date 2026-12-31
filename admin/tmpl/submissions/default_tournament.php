<?php

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissions\HtmlView $this */

$fields = $this->divisionData['fields'] ?? [];
$submissions = $this->divisionData['submissions'] ?? [];
$linkedForms = $this->divisionData['linkedForms'] ?? [];
$rows = $this->divisionData['rows'] ?? [];
$team = $this->divisionData['team'] ?? null;
$stats = $this->divisionData['stats'] ?? null;
$hasTeams = $team !== null && $team['problem'] === null;
// A multi-column team field (Phase 13b): one column per question column, at the front, in place of the one answer column
$teamColumns = $hasTeams ? ($team['columns'] ?? null) : null;
$teamFieldId = $teamColumns !== null ? (int) $team['fieldId'] : 0;
$answerFields = array_values(array_filter($fields, fn ($f) => (int) $f->id !== $teamFieldId));
$countTests = $this->tournament->status === \Joomla\Component\Regforms\Site\Service\TournamentStatus::DRAFT;
$hasTestEntries = (bool) array_filter($submissions, fn ($s) => $s['isTest']);

// Status of a row when the form has a team field: label, sort rank (problems first), chip class, title
$statusInfo = [
    'not_registered' => ['Not registered', 1, 'rf-pending', 'No entry chose this team yet'],
    'duplicate'      => ['Duplicate', 2, 'rf-error', 'More than one entry chose this team'],
    'not_on_list'    => ['Not on the list', 3, 'rf-pending', 'The answer to the team field is not one of its choices'],
    'test'           => ['Test entry', 4, 'rf-neutral', 'Made while the tournament was a draft: it does not register the team'],
    'registered'     => ['Registered', 5, 'rf-done', 'One entry chose this team'],
];
$statusChip = fn (string $status) => '<span class="badge rf-chip ' . $statusInfo[$status][2] . '" title="' . $statusInfo[$status][3] . '">' . $statusInfo[$status][0] . '</span>';

// A linked form's cell: Submitted / Missing when an entry has at most one, else submitted/expected
$linkedCell = function (array $form, array $c): string {
    if ($c['expected'] === 0) {
        return '<td class="text-center" data-sort="" data-linked-state="none"><span class="text-muted">&mdash;</span></td>';
    }
    $done = $c['done'] === $c['expected'];
    $text = $form['single'] ? ($done ? 'Submitted' : 'Missing') : $c['done'] . '/' . $c['expected'];
    return '<td class="text-center" data-sort="' . sprintf('%.6F', $c['done'] / $c['expected']) . '" data-linked-state="' . ($done ? 'done' : 'missing') . '">'
        . '<span class="badge rf-chip ' . ($done ? 'rf-done' : 'rf-pending') . '">' . $text . '</span></td>';
};

// Choice questions for the Answer filter (their options; Checkboxes hold several, separated by |)
$choiceFields = [];
foreach ($fields as $field) {
    if ($field->field_type === \Joomla\Component\Regforms\Site\Service\MultiColumn::TYPE) {
        // A multi-column question filters by what a cell holds: each column of the team field, else the row as shown
        $table = \Joomla\Component\Regforms\Site\Service\MultiColumn::table($field->field_config ?? null);
        if ((int) $field->id === $teamFieldId) {
            foreach ($table['columns'] as $c) {
                $values = array_values(array_unique(array_filter(array_map(fn ($r) => trim((string) ($r[$c['id']] ?? '')), $table['rows']), fn ($v) => $v !== '')));
                $choiceFields[] = ['id' => $field->id . '-c' . $c['id'], 'label' => $field->label . ' — ' . $c['label'], 'multi' => false, 'options' => $values];
            }
        } else {
            $choiceFields[] = ['id' => (int) $field->id, 'label' => $field->label, 'multi' => false,
                'options' => array_map(fn ($r) => \Joomla\Component\Regforms\Site\Service\MultiColumn::shown($table, $r), $table['rows'])];
        }
        continue;
    }
    if (in_array($field->field_type, ['LIST', 'MULTIPLE_CHOICE', 'CHECKBOX'], true)) {
        $options = json_decode((string) $field->options, true);
        $choiceFields[] = ['id' => (int) $field->id, 'label' => $field->label, 'multi' => $field->field_type === 'CHECKBOX',
            'options' => array_map('strval', is_array($options) ? $options : [])];
    }
}
$slug = $this->slug;
$siteRoot = $this->siteRoot;
$tournamentId = $this->tournamentId;
// Entries of a hidden tournament cannot be deleted (TournamentLock): no Delete buttons
$canDelete = Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_regforms')
    && $this->tournament->status !== \Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN;

// CSV import: Create and Edit, and not in a hidden tournament (the controller checks both again)
$user = Factory::getApplication()->getIdentity();
$canImport = $user->authorise('core.create', 'com_regforms') && $user->authorise('core.edit', 'com_regforms')
    && $this->tournament->status !== \Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN;
// Reminders (U8): Edit, and not in a hidden tournament (the controller checks both again)
$canRemind = $user->authorise('core.edit', 'com_regforms')
    && $this->tournament->status !== \Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN;
// Failed and bounced emails of the entry or one below it (EmailState::flag); the title lists every address
$emailChip = fn (?array $flag) => $flag === null ? '' : '<span class="badge rf-chip rf-' . $flag['tone'] . ' regforms-email-flag" title="'
    . htmlspecialchars($flag['title'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($flag['label'], ENT_QUOTES, 'UTF-8') . '</span>';
// Schedule conflicts (U10) of the entry or one below it; the title lists them
$conflictChip = fn (?array $flag) => $flag === null ? '' : ($flag['accepted']
    ? '<span class="badge rf-chip rf-pending regforms-conflict" data-conflict="accepted" title="' . htmlspecialchars(implode("\n", $flag['lines']), ENT_QUOTES, 'UTF-8') . '">Conflict accepted</span>'
    : '<span class="badge rf-chip rf-error regforms-conflict" data-conflict="refused" title="' . htmlspecialchars(implode("\n", $flag['lines']), ENT_QUOTES, 'UTF-8') . '">Schedule conflict</span>');
// Block-event clashes (N8) stored before the refusal, of the entry or one below it; the title lists them
$clashChip = fn (?array $lines) => $lines === null ? '' : '<span class="badge rf-chip rf-error regforms-block-clash" title="'
    . htmlspecialchars(implode("\n", $lines), ENT_QUOTES, 'UTF-8') . '">Block clash</span>';
// Edited by the family (N40): a label, not a problem; the title gives the last edit
// A stored pick that breaks the pair rule (Phase 13a): a warning for the director; the title lists them
$pairChip = fn (?array $lines) => $lines === null ? '' : '<span class="badge rf-chip rf-pending regforms-pair-rule" title="'
    . htmlspecialchars(implode("\n", $lines), ENT_QUOTES, 'UTF-8') . '">Pair rule</span>';
$editedChip = fn (?array $flag) => $flag === null ? '' : '<span class="badge rf-chip rf-tag regforms-edited" title="'
    . htmlspecialchars($flag['title'], ENT_QUOTES, 'UTF-8') . '">Edited</span>';
$hasEdited = (bool) array_filter($submissions, fn ($s) => $s['edited'] !== null);
// Problems (N36): per division row, from the data its chips carry
$teamCount = array_count_values(array_map(fn ($r) => (string) $r['team'], array_filter($rows, fn ($r) => $r['entry'] !== null && $r['team'] !== null)));
$problems = [];
foreach ($rows as $i => $row) {
    $sub = $row['entry'] !== null ? $submissions[$row['entry']] : null;
    $list = \Joomla\Component\Regforms\Administrator\Service\SubmissionProblems::of($sub, $row['status'], (string) $row['team'], $teamCount[(string) $row['team']] ?? 0);
    if ($list && $sub !== null) {
        $first = $fields ? (string) ($sub['values'][$fields[array_key_first($fields)]->label] ?? '') : '';
        $problems[$sub['id']] = ['entry' => $hasTeams ? (string) $row['team'] : ($first !== '' ? $first : 'Entry ' . $sub['id']), 'list' => $list];
    }
}
$problemKinds = [];
foreach ($problems as $p) {
    foreach ($p['list'] as $item) {
        $problemKinds[$item['kind']] = ($problemKinds[$item['kind']] ?? 0) + 1;
    }
}
$emailsButton = fn (int $id, int $count) => $count > 0
    ? '<button type="button" class="btn btn-sm rf-btn rf-icon-btn emails-btn" data-submission-id="' . $id . '" title="Emails (' . $count . ')" aria-label="Emails (' . $count . ')"><span class="icon-envelope" aria-hidden="true"></span></button>'
    : '';

$jsConfig = [
    'token' => Session::getFormToken(),
    'siteRoot' => $siteRoot,
    'slug' => $slug,
    'tournamentId' => $tournamentId,
    'formTree' => $this->formTree,
    'canDelete' => $canDelete,
    'choiceFields' => $choiceFields,
];
$testBadge = '<span class="badge rf-chip rf-pending regforms-test-badge" title="Test entry: made while the tournament was a draft">Test</span>';
// Table layout (N37): a header's text wraps within its column kind's width, 3 lines at most (full text in the title)
$th = fn (string $text, string $kind, string $attrs = '') => '<th scope="col" class="rf-col-' . $kind . '"' . $attrs . '><span class="rf-th-text" title="'
    . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span></th>';
// An answer: 2 lines at most; a cut one opens the row's Answers at it (admin-submissions.js)
$answerCell = fn (string $text) => '<td class="rf-answer"><div class="rf-clamp">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div></td>';
?>

<div class="row submissions-hierarchy-wrap">
    <div class="col-md-12 submissions-hierarchy-wrap">
        <div id="j-main-container" class="j-main-container submissions-hierarchy">

            <div class="mb-3 d-flex justify-content-end gap-2">
                <?php if ($canImport) : ?>
                    <button type="button" class="btn btn-sm rf-btn" id="btnImportCsv">
                        <span class="icon-upload" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_IMPORT_ENTRIES'); ?>
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-primary" id="btnExportCsv">
                    <span class="icon-download" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_EXPORT_ENTRIES'); ?>
                </button>
            </div>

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
                $n = fn (int $v) => number_format($v);
                // Stats leave test entries out outside a draft: so do the rows a stat button shows
                $notTest = (!$countTests && $hasTestEntries) ? '&test=hide' : '';
                $filterBtn = fn (string $filter, string $label) => '<button type="button" class="btn btn-sm rf-btn stat-filter-btn" data-filter="'
                    . $this->escape($filter) . '">' . $this->escape($label) . '</button>';
                ?>
                <div class="rf-stats mb-3" id="submissionStats">
                    <?php if ($hasTeams) : ?>
                        <?php $t = $stats['teams']; ?>
                        <div class="rf-stat rf-panel">
                            <div class="rf-stat-label">Teams registered</div>
                            <div class="rf-stat-value"><?php echo $n($t['registered']); ?> <span class="rf-stat-of">of <?php echo $n($t['expected']); ?></span></div>
                            <div class="rf-stat-actions">
                                <?php if ($t['expected'] > $t['registered']) echo $filterBtn('status=not_registered' . $notTest, 'Not registered (' . $n($t['expected'] - $t['registered']) . ')'); ?>
                                <?php if ($t['duplicates']) echo $filterBtn('status=duplicate' . $notTest, 'Duplicates (' . $n($t['duplicates']) . ')'); ?>
                                <?php if ($t['notOnList']) echo $filterBtn('status=not_on_list' . $notTest, 'Not on the list (' . $n($t['notOnList']) . ')'); ?>
                            </div>
                        </div>
                    <?php else : ?>
                        <div class="rf-stat rf-panel">
                            <div class="rf-stat-label">Entries</div>
                            <div class="rf-stat-value"><?php echo $n($stats['entries']); ?></div>
                            <?php if (!$team) : ?>
                                <div class="rf-stat-note">Set a team field in the <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . (int) $this->divisionFormId); ?>">form’s settings</a> to see which teams have not registered.</div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php foreach ($stats['linked'] as $l) : ?>
                        <div class="rf-stat rf-panel" data-linked-form="<?php echo (int) $l['id']; ?>">
                            <div class="rf-stat-label"><?php echo $this->escape($l['title']); ?></div>
                            <div class="rf-stat-value"><?php echo $n($l['done']); ?> <span class="rf-stat-of">of <?php echo $n($l['expected']); ?> submitted</span></div>
                            <?php if ($hasTeams && !$l['single']) : ?>
                                <div class="rf-stat-note">Teams with all submitted: <strong><?php echo $n($l['complete']); ?></strong> of <?php echo $n($l['withExpected']); ?></div>
                            <?php endif; ?>
                            <div class="rf-stat-actions">
                                <?php if ($l['complete'] < $l['withExpected']) echo $filterBtn('linked-' . (int) $l['id'] . '=missing' . $notTest,
                                    ($l['single'] ? 'Missing' : ($hasTeams ? 'Teams missing some' : 'Entries missing some')) . ' (' . $n($l['withExpected'] - $l['complete']) . ')'); ?>
                                <?php if ($canRemind && $l['done'] < $l['expected']) : ?>
                                    <a class="btn btn-sm rf-btn send-reminders-btn" href="<?php echo Route::_('index.php?option=com_regforms&view=reminders&tournament_id=' . (int) $tournamentId . '&linked_form_id=' . (int) $l['id']); ?>">
                                        <span class="icon-envelope" aria-hidden="true"></span> Send reminders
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
                    $hidden = $this->tournament->status === \Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN;
                    $last = $bounces['last'];
                    $at = fn (?string $utc) => $utc ? HTMLHelper::_('date', $utc, 'j M Y, H:i') : '';
                    ?>
                    <?php if ($emails['rows'] || $emails['tournament'] || $bounces['enabled']) : ?>
                        <div class="rf-stat rf-panel" id="emailProblemsStat">
                            <div class="rf-stat-label">Failures and bounces</div>
                            <div class="rf-stat-value"><?php echo $n($emails['entries']); ?> <span class="rf-stat-of"><?php echo $emails['entries'] === 1 ? 'entry' : 'entries'; ?></span></div>
                            <?php if ($emails['entries']) : ?>
                                <div class="rf-stat-note">Not delivered, and nothing has got through to that address since: see the entry’s envelope button.</div>
                            <?php endif; ?>
                            <?php if ($emails['tournament']) : ?>
                                <div class="rf-stat-note" id="tournamentBounces">
                                    The tournament’s own addresses that bounced (a template’s fixed address or the BCC list):
                                    <ul class="rf-stat-list">
                                        <?php foreach ($emails['tournament'] as $b) : ?>
                                            <li><strong><?php echo $this->escape($b['address']); ?></strong> · <?php echo $this->escape($at($b['when'])); ?><?php if ($b['reason'] !== '') : ?> · <?php echo $this->escape($b['reason']); ?><?php endif; ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>
                            <div class="rf-stat-note" id="bounceCheckState">
                                <?php if (!$bounces['enabled']) : ?>
                                    Bounces are not read: switch it on in <a href="<?php echo Route::_('index.php?option=com_config&view=component&component=com_regforms'); ?>">Options → Bounce Mailbox</a>.
                                <?php elseif ($hidden) : ?>
                                    This tournament is hidden: bounces of its emails are not read.
                                <?php elseif (!$last || !$last->last_run) : ?>
                                    The bounce mailbox has not been read yet.
                                <?php elseif ($last->last_error !== null) : ?>
                                    <span class="rf-text-error"><?php echo $this->escape(Text::sprintf('COM_REGFORMS_SUBMISSIONS_BOUNCE_FAILED', $at($last->last_run), $last->last_error)); ?></span>
                                <?php else : ?>
                                    Bounces last read <?php echo $this->escape($at($last->last_ok)); ?>.
                                <?php endif; ?>
                            </div>
                            <div class="rf-stat-actions">
                                <?php foreach (['failed' => 'Failed', 'bounced' => 'Bounced', 'not-notified' => 'Not notified', 'notified' => 'Notified'] as $key => $label) : ?>
                                    <?php if ($emails['byFilter'][$key]) echo $filterBtn('email=' . $key, $label . ' (' . $n($emails['byFilter'][$key]) . ')'); ?>
                                <?php endforeach; ?>
                                <?php if ($bounces['enabled'] && $canRemind) : ?>
                                    <form method="post" action="<?php echo Route::_('index.php?option=com_regforms'); ?>" id="checkBouncesForm">
                                        <input type="hidden" name="task" value="submissions.checkBounces">
                                        <input type="hidden" name="tournament_id" value="<?php echo (int) $tournamentId; ?>">
                                        <input type="hidden" name="root_form_id" value="<?php echo (int) $this->divisionFormId; ?>">
                                        <?php echo HTMLHelper::_('form.token'); ?>
                                        <button type="submit" class="btn btn-sm rf-btn" id="checkBouncesBtn" title="Read the bounce mailbox now (it is also read by the cron URL)">
                                            <span class="icon-refresh" aria-hidden="true"></span> Check now
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($problems) : ?>
                        <div class="rf-stat rf-panel" id="problemsStat">
                            <div class="rf-stat-label">Problems</div>
                            <div class="rf-stat-value"><?php echo $n(count($problems)); ?> <span class="rf-stat-of"><?php echo count($problems) === 1 ? 'entry' : 'entries'; ?></span></div>
                            <div class="rf-stat-note"><?php echo $this->escape(implode(' · ', array_map(fn ($k, $c) => \Joomla\Component\Regforms\Administrator\Service\SubmissionProblems::label($k) . ' ' . $c, array_keys($problemKinds), $problemKinds))); ?></div>
                            <div class="rf-stat-actions">
                                <?php echo $filterBtn('problem=any', 'Show only these (' . $n(count($problems)) . ')'); ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if (!$countTests && $hasTestEntries) : ?>
                    <p class="small text-muted" id="testEntriesNote">Test entries (made while the tournament was a draft) are not counted.</p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (empty($rows)) : ?>
                <div class="alert alert-info">
                    <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
                </div>
            <?php else : ?>
              <?php if ($problems) : ?>
                <details class="rf-problems mb-3" id="problemsPanel">
                    <summary class="fw-semibold mb-2">Problems (<?php echo count($problems); ?> <?php echo count($problems) === 1 ? 'entry' : 'entries'; ?>)</summary>
                    <table class="table table-sm rf-rows-middle mb-0" id="problemsTable">
                        <thead>
                            <tr>
                                <th scope="col"><?php echo $hasTeams ? $this->escape($team['label']) : 'Entry'; ?></th>
                                <th scope="col">Problem</th>
                                <th scope="col">Details</th>
                                <th scope="col"><span class="visually-hidden">Show</span></th>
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
                                            <button type="button" class="btn btn-sm rf-btn rf-icon-btn problem-jump" data-submission-id="<?php echo (int) $id; ?>" title="Show the entry in the table" aria-label="Show <?php echo $this->escape($p['entry']); ?> in the table">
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
              <div class="rf-filter-bar d-flex flex-wrap align-items-end gap-2 mb-2" id="submissionFilters">
                <div>
                    <label class="form-label small mb-0" for="filterSearch">Search</label>
                    <input type="search" class="form-control form-control-sm" id="filterSearch" data-filter-key="q">
                </div>
                <?php if ($hasTeams) : ?>
                    <div>
                        <label class="form-label small mb-0" for="filterStatus">Status</label>
                        <select class="form-select form-select-sm" id="filterStatus" data-filter-key="status">
                            <option value="">Any</option>
                            <?php foreach ($statusInfo as $key => [$label]) : ?>
                                <option value="<?php echo $key; ?>"><?php echo $label; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <?php foreach ($linkedForms as $l) : ?>
                    <div>
                        <label class="form-label small mb-0" for="filterLinked<?php echo (int) $l['id']; ?>"><?php echo $this->escape($l['title']); ?></label>
                        <select class="form-select form-select-sm" id="filterLinked<?php echo (int) $l['id']; ?>" data-filter-key="linked-<?php echo (int) $l['id']; ?>">
                            <option value="">Any</option>
                            <option value="done"><?php echo $l['single'] ? 'Submitted' : 'All submitted'; ?></option>
                            <option value="missing"><?php echo $l['single'] ? 'Missing' : 'Some missing'; ?></option>
                        </select>
                    </div>
                <?php endforeach; ?>
                <?php if ($choiceFields) : ?>
                    <div>
                        <label class="form-label small mb-0" for="filterQuestion">Answer</label>
                        <div class="d-flex gap-1">
                            <select class="form-select form-select-sm" id="filterQuestion" data-filter-key="field">
                                <option value="">Any question</option>
                                <?php foreach ($choiceFields as $cf) : ?>
                                    <option value="<?php echo $this->escape((string) $cf['id']); ?>"><?php echo $this->escape($cf['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select class="form-select form-select-sm" id="filterAnswer" data-filter-key="answer" aria-label="Answer" disabled>
                                <option value="">Any answer</option>
                            </select>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if (!empty($stats['emails']['rows'])) : ?>
                    <div>
                        <label class="form-label small mb-0" for="filterEmail">Emails</label>
                        <select class="form-select form-select-sm" id="filterEmail" data-filter-key="email">
                            <option value="">Any</option>
                            <option value="failed">Failed</option>
                            <option value="bounced">Bounced</option>
                            <option value="not-notified">Not notified</option>
                            <option value="notified">Notified</option>
                        </select>
                    </div>
                <?php endif; ?>
                <?php if ($problems) : ?>
                    <div>
                        <label class="form-label small mb-0" for="filterProblem">Problem</label>
                        <select class="form-select form-select-sm" id="filterProblem" data-filter-key="problem">
                            <option value="">Any</option>
                            <option value="any">Any problem (<?php echo count($problems); ?>)</option>
                            <?php foreach (array_keys(\Joomla\Component\Regforms\Administrator\Service\SubmissionProblems::KINDS) as $kind) : ?>
                                <?php if (!empty($problemKinds[$kind])) : ?>
                                    <option value="<?php echo $kind; ?>"><?php echo $this->escape(\Joomla\Component\Regforms\Administrator\Service\SubmissionProblems::label($kind)); ?> (<?php echo (int) $problemKinds[$kind]; ?>)</option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <?php if ($hasEdited) : ?>
                    <div>
                        <label class="form-label small mb-0" for="filterEdited">Edited</label>
                        <select class="form-select form-select-sm" id="filterEdited" data-filter-key="edited" title="Changed by the family through the public form after it was submitted">
                            <option value="">Any</option>
                            <option value="yes">Edited by the family</option>
                            <option value="no">Not edited</option>
                        </select>
                    </div>
                <?php endif; ?>
                <?php if ($hasTestEntries) : ?>
                    <div>
                        <label class="form-label small mb-0" for="filterTest">Test entries</label>
                        <select class="form-select form-select-sm" id="filterTest" data-filter-key="test">
                            <option value="">Show</option>
                            <option value="hide">Hide</option>
                            <option value="only">Only</option>
                        </select>
                    </div>
                <?php endif; ?>
                <button type="button" class="btn btn-sm rf-btn" id="filterClear">Clear filters</button>
                <span class="small text-muted ms-auto" id="filterCount" aria-live="polite"></span>
              </div>
              <div class="table-responsive">
                <table class="table table-striped rf-rows-middle" id="divisionSubmissionsTable">
                    <thead>
                        <tr>
                            <th class="w-1"><span class="visually-hidden">Expand</span></th>
                            <?php echo $th('Flags', 'chip', ' data-col-key="flags"'); ?>
                            <?php if ($hasTeams) : ?>
                                <?php echo $th('Status', 'chip', ' data-col-key="status"'); ?>
                            <?php endif; ?>
                            <?php foreach ($teamColumns ?? [] as $c) : ?>
                                <?php echo $th($c['label'], 'answer', ' data-col-key="field-' . $teamFieldId . '-c' . (int) $c['id'] . '"'); ?>
                            <?php endforeach; ?>
                            <?php foreach ($linkedForms as $l) : ?>
                                <?php echo $th($l['title'], 'chip', ' data-col-key="linked-' . (int) $l['id'] . '"'); ?>
                            <?php endforeach; ?>
                            <?php foreach ($answerFields as $field) : ?>
                                <?php echo $th($field->label, 'answer', ' data-col-key="field-' . (int) $field->id . '"'); ?>
                            <?php endforeach; ?>
                            <th scope="col" class="text-center">Sub-forms</th>
                            <th scope="col">Created</th>
                            <th scope="col">Modified</th>
                            <th scope="col" class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row) : ?>
                            <?php $sub = $row['entry'] !== null ? $submissions[$row['entry']] : null; ?>
                            <?php if ($sub === null) : ?>
                                <tr class="submission-row rf-placeholder-row" data-status="<?php echo $row['status']; ?>">
                                    <td></td>
                                    <td class="rf-flags"></td>
                                    <td data-sort="<?php echo $statusInfo[$row['status']][1]; ?>"><?php echo $statusChip($row['status']); ?></td>
                                    <?php foreach ($teamColumns ?? [] as $c) : ?>
                                        <?php echo $answerCell((string) ($team['rowCells'][(string) $row['team']][$c['id']] ?? '')); ?>
                                    <?php endforeach; ?>
                                    <?php foreach ($linkedForms as $l) : ?>
                                        <td class="text-center" data-sort="" data-linked-state="none"><span class="text-muted">&mdash;</span></td>
                                    <?php endforeach; ?>
                                    <?php foreach ($answerFields as $field) : ?>
                                        <?php echo $answerCell($teamColumns === null && (int) $field->id === (int) $team['fieldId'] ? (string) $row['team'] : ''); ?>
                                    <?php endforeach; ?>
                                    <td></td><td></td><td></td><td></td>
                                </tr>
                                <?php continue; ?>
                            <?php endif; ?>
                            <tr class="submission-row" data-submission-id="<?php echo $sub['id']; ?>" data-uuid="<?php echo $this->escape($sub['uuid']); ?>"<?php
                                echo $row['status'] !== null ? ' data-status="' . $row['status'] . '"' : ''; ?><?php echo $sub['isTest'] ? ' data-test="1"' : ''; ?><?php echo $sub['emailFlag'] ? ' data-email="' . implode(' ', $sub['emailFlag']['tokens']) . '"' : ''; ?><?php
                                echo $sub['edited'] ? ' data-edited="1"' : ''; ?><?php
                                echo isset($problems[$sub['id']]) ? ' data-problems="' . implode(' ', array_unique(array_column($problems[$sub['id']]['list'], 'kind'))) . '"' : ''; ?>>
                                <td>
                                    <button type="button" class="btn btn-sm btn-link rf-toggle toggle-expand p-0" title="Expand" aria-expanded="false">
                                        <span class="icon-chevron-right toggle-icon" aria-hidden="true"></span>
                                    </button>
                                </td>
                                <td class="rf-flags"><?php
                                    echo $sub['isTest'] ? $testBadge : '';
                                    echo $emailChip($sub['emailFlag']);
                                    echo $conflictChip($sub['scheduleConflict']);
                                    echo $clashChip($sub['blockClash']);
                                    echo $pairChip($sub['pairRule']);
                                    echo $editedChip($sub['edited']);
                                ?></td>
                                <?php if ($hasTeams) : ?>
                                    <td data-sort="<?php echo $statusInfo[$row['status']][1]; ?>"><?php echo $statusChip($row['status']); ?></td>
                                <?php endif; ?>
                                <?php foreach ($teamColumns ?? [] as $c) : ?>
                                    <?php echo $answerCell((string) ($sub['teamCells'][$c['id']] ?? '')); ?>
                                <?php endforeach; ?>
                                <?php foreach ($linkedForms as $l) : ?>
                                    <?php echo $linkedCell($l, $sub['linked'][$l['id']] ?? ['done' => 0, 'expected' => 0]); ?>
                                <?php endforeach; ?>
                                <?php foreach ($answerFields as $field) : ?>
                                    <?php echo $answerCell((string) ($sub['values'][$field->label] ?? '')); ?>
                                <?php endforeach; ?>
                                <td class="text-center">
                                    <?php if ($sub['subFormCount'] > 0) : ?>
                                        <?php echo (int) $sub['subFormCount']; ?>
                                    <?php else : ?>
                                        <span class="text-muted">0</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small submissions-date" data-sort="<?php echo $this->escape($sub['created']); ?>"><?php echo HTMLHelper::_('date', $sub['created'], Text::_('DATE_FORMAT_LC5')); ?></td>
                                <td class="small submissions-date" data-sort="<?php echo $this->escape($sub['modified']); ?>"><?php echo HTMLHelper::_('date', $sub['modified'], Text::_('DATE_FORMAT_LC5')); ?></td>
                                <td class="text-center">
                                    <a href="<?php echo $this->escape($siteRoot . '/registration/' . urlencode($slug) . '?edit=' . urlencode($sub['uuid'])); ?>"
                                       target="_blank" class="btn btn-sm rf-btn rf-icon-btn" title="View Summary" aria-label="View Summary"></a>
                                    <?php if ($sub['historyCount'] > 0) : ?>
                                        <?php $historyLabel = 'Change history (' . (int) $sub['historyCount'] . ')'; ?>
                                        <button type="button" class="btn btn-sm rf-btn rf-icon-btn history-btn" data-submission-id="<?php echo (int) $sub['id']; ?>" title="<?php echo $historyLabel; ?>" aria-label="<?php echo $historyLabel; ?>">
                                            <span class="icon-clock" aria-hidden="true"></span>
                                        </button>
                                    <?php endif; ?>
                                    <?php echo $emailsButton((int) $sub['id'], (int) $sub['emailCount']); ?>
                                    <?php if ($canDelete) : ?>
                                        <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn delete-entry-btn" data-submission-id="<?php echo (int) $sub['id']; ?>" title="Delete entry" aria-label="Delete entry">
                                            <span class="icon-trash" aria-hidden="true"></span>
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
              </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Values Dialog -->
<dialog id="valuesDialog" class="regforms-admin-dialog" closedby="any">
    <div class="dialog-header">
        <h5><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_VALUES_TITLE'); ?></h5>
        <button type="button" class="btn-close" id="valuesDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body" id="valuesDialogBody">
        <div class="text-center"><span class="spinner-border spinner-border-sm"></span> <?php echo Text::_('COM_REGFORMS_LOADING'); ?></div>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="valuesDialogCloseBtn">Close</button>
        <a class="btn btn-primary" id="valuesDialogEdit" href="#" target="_blank" rel="noopener" hidden>View/Edit</a>
    </div>
</dialog>

<!-- Change History Dialog (#81) -->
<dialog id="historyDialog" class="regforms-admin-dialog regforms-history-dialog" closedby="any">
    <div class="dialog-header">
        <h5><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_HISTORY_TITLE'); ?></h5>
        <button type="button" class="btn-close" id="historyDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body" id="historyDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="historyDialogCloseBtn">Close</button>
    </div>
</dialog>

<!-- Emails Dialog (U8: the entry's email log) -->
<dialog id="emailsDialog" class="regforms-admin-dialog regforms-history-dialog" closedby="any">
    <div class="dialog-header">
        <h5><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_EMAILS_TITLE'); ?></h5>
        <button type="button" class="btn-close" id="emailsDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body" id="emailsDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="emailsDialogCloseBtn">Close</button>
    </div>
</dialog>

<!-- Delete Dialog -->
<dialog id="deleteDialog" class="regforms-admin-dialog" closedby="any">
    <div class="dialog-header">
        <h5><?php echo Text::_('COM_REGFORMS_SUBMISSIONS_DELETE_TITLE'); ?></h5>
        <button type="button" class="btn-close" id="deleteDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body" id="deleteDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="deleteDialogCancel">Cancel</button>
        <button type="button" class="btn btn-danger" id="deleteDialogConfirm">
            <span class="icon-trash" aria-hidden="true"></span> Delete permanently
        </button>
    </div>
</dialog>

<?php if ($canImport) : ?>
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

<!-- Export entries (CSV) dialog -->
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
