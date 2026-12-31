<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Component\Regforms\Administrator\Service\ScheduleReport;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\Answers;
use Joomla\Component\Regforms\Site\Service\PairCheck;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;
use Joomla\Component\Regforms\Site\Service\SharedSlots;
use Joomla\Component\Regforms\Site\Service\TeamKeys;
use Joomla\Component\Regforms\Site\Service\TeamList;

/**
 * The Schedule report (plan Phase 7, U7; tech_docs/ADMIN.md "Schedule report"): the stored self-schedule picks of one
 * schedule form against the block events, per team, with the flags (ScheduleReport). Teams as the Schedule Solver
 * sees them (SchedulesolverModel's readers): division entries with a team number, test entries while a draft.
 */
class SchedulereportModel extends BaseDatabaseModel
{
    /**
     * @return array ['tournament', 'scheduleForms', 'form' (or null), 'variant', 'labelTitle' (team field column or
     *               null), 'report' (ScheduleReport::build(), or null), 'warnings', 'sharedWith' (column key => the
     *               other forms' questions sharing its timeslots, "Form — Question"; Phase 13c)]
     */
    public function build(int $tournamentId, int $formId = 0): array
    {
        $db = $this->getDatabase();
        /** @var SchedulesolverModel $solver */
        $solver = $this->getMVCFactory()->createModel('Schedulesolver', 'Administrator', ['ignore_request' => true]);

        $tournament = $solver->loadTournament($tournamentId);
        if (!$tournament) {
            throw new ValidationException(Text::_('COM_REGFORMS_GONE_TOURNAMENT'));
        }
        $forms = $solver->findScheduleForms($tournamentId);
        $form = null;
        foreach ($forms as $f) {
            if (!$formId || (int) $f->id === $formId) {
                $form = $f;
                break;
            }
        }
        $out = ['tournament' => $tournament, 'scheduleForms' => $forms, 'form' => $form, 'variant' => 'single_select',
            'labelTitle' => null, 'report' => null, 'warnings' => [], 'sharedWith' => []];
        if (!$form) {
            $out['warnings'][] = $formId ? 'That form is not a schedule form of this tournament.' : 'This tournament has no form with a schedule configuration.';
            return $out;
        }

        $config = ScheduleValidator::scheduleConfigOf($form);
        $out['variant'] = ($config['variant'] ?? 'single_select') === 'availability' ? 'availability' : 'single_select';
        $fields = [];
        foreach ($solver->loadScheduleFields((int) $form->id) as $sf) {
            $c = json_decode((string) $sf->field_config, true) ?: [];
            $fields[(int) $sf->id] = ['label' => (string) $sf->label, 'fullName' => trim((string) ($c['fullName'] ?? '')),
                'abbreviation' => (string) ($c['abbreviation'] ?? ''), 'length' => (int) ($c['length'] ?? 0),
                'passingTime' => max(0, (int) ($c['passingTime'] ?? 0)), 'allow' => !empty($c['allowConflicts']), 'required' => !empty($sf->required)];
            if ($shared = SharedSlots::of($c)) {
                $out['sharedWith']['f' . (int) $sf->id] = $shared;
            }
        }
        if ($out['sharedWith']) {
            $snapshot = SharedSlots::snapshot($db, $tournamentId);
            $out['sharedWith'] = array_map(fn (array $ids) => array_map(fn ($id) => SharedSlots::name($id, $snapshot['fields'], $snapshot['forms']), $ids), $out['sharedWith']);
        }
        $blockEvents = is_array($config['blockEvents'] ?? null) ? $config['blockEvents'] : [];

        $divisionForm = $solver->findDivisionForLinked($form);
        $teamFieldId = (int) ($config['fieldRefs']['teamNumberFieldId'] ?? 0);
        if (!$divisionForm || !$teamFieldId) {
            $out['warnings'][] = !$divisionForm ? 'Could not find the division above "' . $form->title . '".'
                : 'Set the Team Number field in the schedule configuration of "' . $form->title . '"; until then no team is matched.';
            $out['report'] = ScheduleReport::build($fields, $blockEvents, $out['variant'], []);
            return $out;
        }

        $entries = $solver->loadDivisionEntries($tournamentId, (int) $divisionForm->id, $tournament->status === 'draft');
        $divisionEntryIds = array_map(fn ($e) => (int) $e->id, $entries);
        $contexts = (new ScheduleValidator($db))->teamContexts($divisionEntryIds, $config);

        // The team field (plan U6) as a second column when it is not the team number itself
        $labelFieldId = (int) ($divisionForm->team_field_id ?? 0);
        $labels = [];
        if ($labelFieldId && $labelFieldId !== $teamFieldId) {
            $out['labelTitle'] = (string) $db->setQuery($db->getQuery(true)->select($db->quoteName('label'))
                ->from($db->quoteName('#__regforms_form_fields'))->where($db->quoteName('id') . ' = ' . $labelFieldId))->loadResult();
            $labels = $this->values($divisionEntryIds, [$labelFieldId]);
            $keys = new TeamKeys($db);
            foreach ($labels as $divisionEntryId => $byField) {
                $labels[$divisionEntryId][$labelFieldId] = $keys->text($labelFieldId, (string) ($byField[$labelFieldId] ?? ''));
            }
        }

        // Each team's latest self-schedule entry (as the solver and the site read it) and its answers
        $entryOf = [];
        foreach (array_chunk($divisionEntryIds, 1000) as $chunk) {
            foreach ($db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'parent_submission_id']))
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $form->id)
                ->whereIn($db->quoteName('parent_submission_id'), $chunk)
                ->order([$db->quoteName('created') . ' DESC', $db->quoteName('id') . ' DESC']))->loadObjectList() ?: [] as $row) {
                $entryOf[(int) $row->parent_submission_id] ??= (int) $row->id;
            }
        }
        $answers = $this->values(array_values($entryOf), array_keys($fields));

        $teams = [];
        $withoutNumber = 0;
        $seen = [];
        $twice = [];
        foreach ($divisionEntryIds as $divisionEntryId) {
            $number = trim((string) $contexts[$divisionEntryId]['team']);
            if ($number === '') {
                $withoutNumber++;
                continue;
            }
            if (isset($seen[TeamList::key($number)])) {
                $twice[$number] = true;
            }
            $seen[TeamList::key($number)] = true;
            $entryId = $entryOf[$divisionEntryId] ?? null;
            $teams[] = ['number' => $number, 'label' => $labelFieldId && $out['labelTitle'] !== null ? ($labels[$divisionEntryId][$labelFieldId] ?? '') : null,
                'entryId' => $entryId, 'divisionSubmissionId' => $divisionEntryId, 'selfScheduleSubmissionId' => $entryId,
                'students' => $contexts[$divisionEntryId]['students'], 'answers' => $entryId ? ($answers[$entryId] ?? []) : []];
        }
        if ($withoutNumber) {
            $out['warnings'][] = $withoutNumber . ($withoutNumber === 1 ? ' team entry has' : ' team entries have') . ' no team number and ' . ($withoutNumber === 1 ? 'is' : 'are') . ' left out.';
        }
        if ($twice) {
            $out['warnings'][] = 'Team numbers entered more than once (each entry is a row): ' . implode(', ', array_keys($twice)) . '.';
        }

        // Questions a team's show rules hide, by field id (the solver's reading; its event keys are the field ids)
        $solver->markNotShown($teams, $tournamentId, $divisionForm, $form, array_combine(array_map('strval', array_keys($fields)), array_keys($fields)));

        usort($teams, fn ($a, $b) => strnatcasecmp($a['number'], $b['number']) ?: $a['divisionSubmissionId'] <=> $b['divisionSubmissionId']);
        // Stored picks that break the pair rule (Phase 13a), on both teams of the pair
        $pairBreaks = [];
        foreach ((new PairCheck($db))->breaksOfForm($form, array_map(fn ($f) => $f['label'], $fields), array_map(fn ($f) => $f['length'], $fields)) as $b) {
            foreach ([$b['main'], $b['alternate']] as $i => $key) {
                $pairBreaks[$key][] = ['fieldId' => $b['fieldId'], 'text' => $b['text'], 'count' => $i === 0];
            }
        }
        $out['report'] = ScheduleReport::build($fields, $blockEvents, $out['variant'], $teams, $pairBreaks);
        $out['paired'] = PairCheck::settingsOf($form) !== null;   // the Pair rule count and filter only for forms with pairs

        return $out;
    }

    /** submission id => field id => answer (Answers: the read path), for the given entries and fields. */
    private function values(array $submissionIds, array $fieldIds): array
    {
        $keep = array_flip(array_map('intval', $fieldIds));

        return array_map(fn (array $answers) => array_intersect_key($answers, $keep), (new Answers($this->getDatabase()))->of($submissionIds));
    }
}
