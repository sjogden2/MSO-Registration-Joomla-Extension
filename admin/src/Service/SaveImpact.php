<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Model\FormfieldModel;
use Joomla\Component\Regforms\Administrator\Table\TournamentTable;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;
use Joomla\Component\Regforms\Site\Service\SharedSlots;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;
use Joomla\Database\DatabaseInterface;

/**
 * What a save in an admin editor would do to saved data or references, computed from the posted form
 * before the save (plan Phase 9c, layer C; tech_docs/ADMIN.md, "Saving"). Each method returns
 * ['refusals' => [string], 'impacts' => [['title' => string, 'lines' => [string]]]]: refusals block the
 * save (the table refuses it too), impacts need a confirmation in the editor's dialog.
 */
class SaveImpact
{
    private const CHOICE_TYPES = ['MULTIPLE_CHOICE', 'CHECKBOX', 'LIST', 'RANK'];
    private const MULTI_VALUE_TYPES = ['CHECKBOX', 'RANK'];

    public function __construct(private DatabaseInterface $db)
    {
    }

    /**
     * The AJAX endpoint behind each editor's "<controller>s.saveImpact" task: POST + token, core.edit or
     * core.create; $kind is field|form|tournament, applied to the posted jform. Echoes JSON and closes.
     */
    public static function respond(string $kind): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        try {
            if (!Session::checkToken('post')) {
                throw new \RuntimeException(Text::_('JINVALID_TOKEN'));
            }
            $user = $app->getIdentity();
            if (!$user->authorise('core.edit', 'com_regforms') && !$user->authorise('core.create', 'com_regforms')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }
            $impact = new self(Factory::getContainer()->get(DatabaseInterface::class));
            echo new JsonResponse($impact->{$kind}($app->getInput()->get('jform', [], 'array')));
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }
        $app->close();
    }

    /** Field editor: code rename, type change with answers, removed options with answers or used as schedule event names. */
    public function field(array $jform): array
    {
        $out = ['refusals' => [], 'impacts' => []];
        $id = (int) ($jform['id'] ?? 0);
        $db = $this->db;
        $row = $id ? $db->setQuery($db->getQuery(true)->select('*')->from($db->quoteName('#__regforms_form_fields'))->where('id = ' . $id))->loadObject() : null;
        if (!$row) {
            return $out;
        }

        // Show rules (#6): the same refusals as FormfieldTable::check()
        [, $tid] = DefinitionSnapshot::formOfField($db, $id);
        $out['refusals'] = DependencyCheck::fieldSaveRefusals($db, $tid, $id, DependencyCheck::fieldRow(
            $jform['form_definition_id'] ?? $row->form_definition_id, $row->sort_order, $jform['label'] ?? $row->label,
            $jform['field_type'] ?? $row->field_type, $jform['options'] ?? $row->options, $jform['field_config'] ?? $row->field_config));

        // Code (sanitised as FormfieldTable::check() does)
        $code = OutputFilter::stringURLSafe(trim((string) ($jform['name'] ?? '')) !== '' ? $jform['name'] : ($jform['label'] ?? $row->label));
        // ... and a multi-column question's renamed column codes (Phase 13b: [[code.column]])
        $columns = ($jform['field_type'] ?? $row->field_type) === MultiColumn::TYPE && $row->field_type === MultiColumn::TYPE && isset($jform['field_config'])
            ? MultiColumn::columnRenames(MultiColumn::table($row->field_config), MultiColumn::table((string) $jform['field_config'])) : [];
        if ($code !== $row->name || $columns) {
            [, $tournamentId] = DefinitionSnapshot::formOfField($db, $id);
            $plan = (new CodeRename(new DefinitionSnapshot($db, $tournamentId)))->fieldRename($id, $code, $columns);
            $out['refusals'] = array_values(array_unique(array_merge($out['refusals'], $plan['refusals'])));
            $out['impacts'] = CodeRename::impactGroups($plan, Text::_($code !== $row->name ? 'COM_REGFORMS_RENAME_WHAT_QUESTION_CODE' : 'COM_REGFORMS_RENAME_WHAT_COLUMN_CODES'));
        }

        $answers = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('value'))->from($db->quoteName('#__regforms_submission_values'))
            ->where('field_id = ' . $id)->where($db->quoteName('value') . " != ''"))->loadColumn() ?: [];
        $types = FormfieldModel::getFieldTypes();
        $label = fn (string $type) => $types[$type]['label'] ?? $type;

        // Type change
        $newType = (string) ($jform['field_type'] ?? $row->field_type);
        if ($newType !== $row->field_type && $answers) {
            $out['impacts'][] = ['title' => Text::sprintf('COM_REGFORMS_IMPACT_TYPE_TITLE', $label($row->field_type), $label($newType)), 'lines' => [
                Text::plural('COM_REGFORMS_IMPACT_TYPE_ANSWERS', count($answers)),
                Text::sprintf('COM_REGFORMS_IMPACT_TYPE_REFIT', $label($newType)),
            ]];
        }

        // Removed options (choice type before and after)
        if (in_array($row->field_type, self::CHOICE_TYPES, true) && in_array($newType, self::CHOICE_TYPES, true) && isset($jform['options'])) {
            $old = array_map('strval', json_decode((string) $row->options, true) ?: []);
            $new = array_map('strval', json_decode((string) $jform['options'], true) ?: []);
            $multi = in_array($row->field_type, self::MULTI_VALUE_TYPES, true);
            $lines = [];
            foreach (array_diff($old, $new) as $option) {
                $n = count(array_filter($answers, fn ($v) => $multi ? in_array($option, array_map('trim', explode(' | ', $v)), true) : $v === $option));
                if ($n) {
                    $lines[] = Text::plural('COM_REGFORMS_IMPACT_N_ANSWERS_OF', $n, $option);
                }
            }
            if ($lines) {
                $lines[] = Text::_('COM_REGFORMS_IMPACT_CHOICES_LINE');
                $out['impacts'][] = ['title' => Text::_('COM_REGFORMS_IMPACT_CHOICES_TITLE'), 'lines' => $lines];
            }
        }

        // Multi-column question: rows (or a key column) that saved answers use and the new table does not have
        if ($row->field_type === MultiColumn::TYPE && $newType === MultiColumn::TYPE && isset($jform['field_config'])) {
            $old = MultiColumn::table($row->field_config);
            $new = MultiColumn::table((string) $jform['field_config']);
            $lost = [];
            foreach ($answers as $answer) {
                $before = MultiColumn::resolve($old, $answer);
                if ($before['known'] && !MultiColumn::resolve($new, $answer)['known']) {
                    $lost[$before['key']] = ($lost[$before['key']] ?? 0) + 1;
                }
            }
            if ($lost) {
                $lines = [];
                foreach ($lost as $key => $n) {
                    $lines[] = Text::plural('COM_REGFORMS_IMPACT_N_ANSWERS_OF', $n, MultiColumn::text($old, (string) $key));
                }
                $lines[] = Text::_('COM_REGFORMS_IMPACT_ROWS_LINE');
                $out['impacts'][] = ['title' => Text::_('COM_REGFORMS_IMPACT_ROWS_TITLE'), 'lines' => $lines];
            }
        }

        // Shared timeslots (Phase 13c): the refusals of FormfieldTable::check(), and what the save does to the other
        // questions of the group and to saved picks
        $posted = json_decode((string) ($jform['field_config'] ?? $row->field_config), true);
        [$refusals, $impacts] = $this->shared($id, (int) ($jform['form_definition_id'] ?? $row->form_definition_id), $newType,
            is_array($posted) ? $posted : [], $tid);
        $out['refusals'] = array_values(array_unique(array_merge($out['refusals'], $refusals)));
        array_push($out['impacts'], ...$impacts);

        // Choices used as schedule event names (the schedule matches them by text): removed, renamed, or all of
        // them when the field stops being a choice field
        if (in_array($row->field_type, self::CHOICE_TYPES, true)) {
            $old = array_map(fn ($o) => trim((string) $o), json_decode((string) $row->options, true) ?: []);
            $new = !in_array($newType, self::CHOICE_TYPES, true) ? []
                : array_map(fn ($o) => trim((string) $o), isset($jform['options']) ? (json_decode((string) $jform['options'], true) ?: []) : $old);
            [, $tournamentId] = DefinitionSnapshot::formOfField($db, $id);
            $used = ScheduleEvents::usages($db, $tournamentId, $id, array_diff($old, $new));
            if ($used) {
                $lines = [];
                foreach ($used as $name => $where) {
                    $lines[] = Text::sprintf('COM_REGFORMS_IMPACT_EVENT_USED', $name, implode(', ', $where));
                }
                $lines[] = Text::_('COM_REGFORMS_IMPACT_EVENTS_LINE');
                $out['impacts'][] = ['title' => Text::_('COM_REGFORMS_IMPACT_EVENTS_TITLE'), 'lines' => $lines];
            }
        }

        return $out;
    }

    /**
     * Shared timeslots of question $id saved as $type with $config: [refusals, impacts]. Impacts: a question that joins
     * gets other timeslots; one that leaves counts its places alone again; saved picks at times the group no longer has.
     */
    private function shared(int $id, int $formId, string $type, array $config, int $tournamentId): array
    {
        ['forms' => $forms, 'fields' => $fields] = SharedSlots::snapshot($this->db, $tournamentId);
        $name = fn (int $m) => '“' . SharedSlots::name($m, $fields, $forms) . '”';
        $stored = $fields[$id]['config'] ?? [];
        $before = SharedSlots::group($id, $stored);
        if ($type !== 'SCHEDULE') {
            return [count($before) > 1 ? [Text::sprintf('COM_REGFORMS_ERR_QUESTION_SHARED',
                implode('”, “', array_map(fn (int $m) => SharedSlots::name($m, $fields, $forms), array_diff($before, [$id]))))] : [], []];
        }
        $refusals = SharedSlots::problems($id, $formId, SharedSlots::of($config), $fields, $forms);
        if ($refusals) {
            return [$refusals, []];
        }
        $after = SharedSlots::group($id, $config);
        $impacts = [];
        foreach (array_diff($after, $before) as $m) {
            if (!SharedSlots::same($config, $fields[$m]['config'])) {
                $impacts[] = ['title' => Text::sprintf('COM_REGFORMS_IMPACT_SHARE_TITLE', $name($m)), 'lines' => [Text::_('COM_REGFORMS_IMPACT_SHARE_LINE')]];
            }
        }
        foreach (array_diff($before, $after) as $m) {
            if (!isset($fields[$m])) {
                continue;   // a question that is gone: nothing keeps a copy
            }
            $impacts[] = ['title' => Text::sprintf('COM_REGFORMS_IMPACT_UNSHARE_TITLE', $name($m)), 'lines' => [Text::_('COM_REGFORMS_IMPACT_UNSHARE_LINE')]];
        }
        // Saved picks at a time the question will not have (its own and those of the other questions that get this list)
        $newTimes = SharedSlots::times($config);
        $lines = [];
        foreach ($after as $m) {
            $gone = array_diff(SharedSlots::times($m === $id ? $stored : $fields[$m]['config']), $newTimes);
            if (!$gone) {
                continue;
            }
            $picks = ScheduleValidator::tallySlotValues($this->db->setQuery($this->db->getQuery(true)
                ->select($this->db->quoteName('value'))->from($this->db->quoteName('#__regforms_submission_values'))
                ->where($this->db->quoteName('field_id') . ' = ' . $m)->where($this->db->quoteName('value') . " != ''"))->loadColumn() ?: []);
            foreach ($gone as $time) {
                if ($n = $picks[$time] ?? 0) {
                    $lines[] = Text::plural('COM_REGFORMS_IMPACT_N_PICKS_AT', $n, $name($m), $time);
                }
            }
        }
        if ($lines) {
            $lines[] = Text::_('COM_REGFORMS_IMPACT_SLOTS_LINE');
            $impacts[] = ['title' => Text::_('COM_REGFORMS_IMPACT_SLOTS_TITLE'), 'lines' => $lines];
        }

        return [[], $impacts];
    }

    /** Form definition editor: code rename, Form Type and Attached to (P11), Self-scheduling turned off (P13). */
    public function form(array $jform): array
    {
        $out = ['refusals' => [], 'impacts' => []];
        $id = (int) ($jform['id'] ?? 0);
        $tournamentId = $id ? DefinitionSnapshot::tournamentOfForm($this->db, $id) : 0;
        if (!$tournamentId) {
            return $out;
        }
        $def = new DefinitionSnapshot($this->db, $tournamentId);
        // A new parent or relationship that breaks a dependant: the same refusal as FormdefinitionTable::check()
        if (isset($jform['relationship_type'])) {
            $out['refusals'] = DependencyCheck::load($this->db, $tournamentId)
                ->formChangeRefusals($id, (int) ($jform['parent_form_id'] ?? 0), (string) $jform['relationship_type']);
        }
        // Shared timeslots of its questions: the same refusal as FormdefinitionTable::check()
        $form = $def->forms[$id];
        foreach (SharedSlots::formChangeProblems($this->db, $tournamentId, $id, (string) ($jform['title'] ?? $form->title),
            (int) (($jform['relationship_type'] ?? $form->relationship_type) === 'division' ? 0 : ($jform['parent_form_id'] ?? $form->parent_form_id)),
            (string) ($jform['relationship_type'] ?? $form->relationship_type),
            array_key_exists('schedule_config', $jform) ? $jform['schedule_config'] : $form->schedule_config) as $problem) {
            $out['refusals'][] = $problem;
        }
        // P11: a fixed Form Type, a form attached below itself, a move with entries: the same refusals as FormdefinitionTable::check();
        // a move lists the forms that go with it
        $structure = FormStructure::load($this->db, $id);
        $type = (string) ($jform['relationship_type'] ?? $form->relationship_type);
        $parent = (int) ($jform['parent_form_id'] ?? $form->parent_form_id);
        $out['refusals'] = array_merge($out['refusals'], $structure->refusals($parent, $type));
        if ($move = $structure->moveImpact($parent, $type)) {
            $out['impacts'][] = $move;
        }
        // P13: Self-scheduling turned off removes the schedule configuration
        if (array_key_exists('self_scheduling', $jform) && !(int) $jform['self_scheduling'] && FormRoles::hasSchedule($form->schedule_config)) {
            $out['impacts'][] = self::scheduleOffImpact((string) $form->schedule_config);
        }
        // Sanitised as FormdefinitionTable::check() does
        $code = OutputFilter::stringURLSafe(trim((string) ($jform['code'] ?? '')) !== '' ? $jform['code'] : ($jform['title'] ?? $def->forms[$id]->title));
        if ($code !== $def->forms[$id]->code) {
            $plan = (new CodeRename($def))->formRename($id, $code);
            $out['refusals'] = array_values(array_unique(array_merge($out['refusals'], $plan['refusals'])));
            $out['impacts'] = array_merge($out['impacts'], CodeRename::impactGroups($plan, Text::_('COM_REGFORMS_RENAME_WHAT_FORM_CODE')));
        }
        // The question order (N25): the same refusal as FormdefinitionTable::check()
        $order = is_array($jform['field_order'] ?? null) ? ListOrder::questionsPlan($this->db, $id, $jform['field_order']) : null;
        if (is_string($order)) {
            $out['refusals'][] = $order;
        }

        return $out;
    }

    /** What turning Self-scheduling off removes (P13): the counts of the stored schedule configuration. */
    private static function scheduleOffImpact(string $raw): array
    {
        $c = json_decode($raw, true);
        $c = is_array($c) ? $c : [];
        $blocks = array_values(array_filter(is_array($c['blockEvents'] ?? null) ? $c['blockEvents'] : [], 'is_array'));
        $slots = array_sum(array_map(fn (array $b) => is_array($b['timeslots'] ?? null) ? count($b['timeslots']) : 0, $blocks));
        $pairs = is_array($c['pairing']['pairs'] ?? null) ? count($c['pairing']['pairs']) : 0;
        $cutoffs = is_array($c['solverConfig']['teamCutoffs'] ?? null) ? count($c['solverConfig']['teamCutoffs']) : 0;

        return ['title' => Text::_('COM_REGFORMS_FD_SCHEDULE_OFF_TITLE'), 'lines' => [
            Text::sprintf('COM_REGFORMS_FD_SCHEDULE_OFF_LINE', Text::plural('COM_REGFORMS_FD_N_BLOCK_EVENTS', count($blocks)),
                Text::plural('COM_REGFORMS_FD_N_TIMESLOTS', $slots), Text::plural('COM_REGFORMS_FD_N_PAIRS', $pairs),
                Text::plural('COM_REGFORMS_FD_N_CUTOFFS', $cutoffs)),
            Text::_('COM_REGFORMS_FD_SCHEDULE_OFF_AGAIN'),
        ]];
    }

    /** Tournament editor: slug change, status moved to closed or hidden, opened with setup check warnings. */
    public function tournament(array $jform): array
    {
        $out = ['refusals' => [], 'impacts' => []];
        $id = (int) ($jform['id'] ?? 0);
        $db = $this->db;
        $row = $id ? $db->setQuery($db->getQuery(true)->select(['slug', 'status', 'title'])->from($db->quoteName('#__regforms_tournaments'))->where('id = ' . $id))->loadObject() : null;
        if (!$row) {
            return $out;
        }
        $registrations = (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__regforms_submissions'))
            ->where('tournament_id = ' . $id)->where('parent_submission_id IS NULL')->where('is_test = 0'))->loadResult();
        $counted = Text::plural('COM_REGFORMS_IMPACT_N_REGISTRATIONS', $registrations);

        $slug = TournamentTable::cleanSlug((string) ($jform['slug'] ?? $row->slug), (string) ($jform['title'] ?? $row->title));
        if ($slug !== $row->slug) {
            $out['impacts'][] = ['title' => Text::sprintf('COM_REGFORMS_IMPACT_SLUG_TITLE', $row->slug, $slug), 'lines' => [
                Text::sprintf('COM_REGFORMS_IMPACT_SLUG_PAGE', $slug, $row->slug),
                Text::sprintf('COM_REGFORMS_IMPACT_SLUG_LINKS', $counted),
            ]];
        }

        $status = (string) ($jform['status'] ?? $row->status);
        if ($status !== $row->status && in_array($status, [TournamentStatus::CLOSED, TournamentStatus::HIDDEN], true)) {
            $labels = RegformsHelper::getStatusLabels();
            $lines = [RegformsHelper::getStatusDescriptions()[$status] ?? ''];
            if ($status === TournamentStatus::HIDDEN) {
                $lines[] = Text::_('COM_REGFORMS_IMPACT_HIDDEN_LINE');
            }
            $lines[] = Text::sprintf('COM_REGFORMS_IMPACT_IT_HAS', $counted);
            $out['impacts'][] = ['title' => Text::sprintf('COM_REGFORMS_IMPACT_STATUS_TITLE', $labels[$row->status] ?? $row->status, $labels[$status] ?? $status),
                'lines' => array_values(array_filter($lines))];
        }
        // N51: opening with setup check warnings (when the check is on in the posted form) asks first
        if ($status !== $row->status && $status === TournamentStatus::OPEN && (int) ($jform['setup_check'] ?? SetupCheck::settings($db, $id)[0])) {
            [$shown] = SetupCheck::split(SetupCheck::warnings($db, $id), SetupCheck::settings($db, $id)[1]);
            if ($shown) {
                $out['impacts'][] = ['title' => Text::plural('COM_REGFORMS_IMPACT_OPEN_WARNINGS', count($shown)), 'lines' => array_map([SetupCheck::class, 'line'], $shown)];
            }
        }
        // The form order (N25): the same refusal as TournamentTable::check()
        $order = is_array($jform['form_order'] ?? null) ? ListOrder::formsPlan($db, $id, $jform['form_order']) : null;
        if (is_string($order)) {
            $out['refusals'][] = $order;
        }

        return $out;
    }
}
