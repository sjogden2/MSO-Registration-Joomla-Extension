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
            $out['impacts'] = CodeRename::impactGroups($plan, $code !== $row->name ? 'field code' : 'column codes');
        }

        $answers = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('value'))->from($db->quoteName('#__regforms_submission_values'))
            ->where('field_id = ' . $id)->where($db->quoteName('value') . " != ''"))->loadColumn() ?: [];
        $types = FormfieldModel::getFieldTypes();
        $label = fn (string $type) => $types[$type]['label'] ?? $type;

        // Type change
        $newType = (string) ($jform['field_type'] ?? $row->field_type);
        if ($newType !== $row->field_type && $answers) {
            $out['impacts'][] = ['title' => 'Changing the type from ' . $label($row->field_type) . ' to ' . $label($newType) . ':', 'lines' => [
                count($answers) . ' saved ' . (count($answers) === 1 ? 'answer stays' : 'answers stay') . ' as they were entered.',
                'An entry whose answer does not fit ' . $label($newType) . ' cannot be saved again until that answer is corrected.',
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
                    $lines[] = '"' . $option . '": ' . $n . ' saved ' . ($n === 1 ? 'answer' : 'answers');
                }
            }
            if ($lines) {
                $lines[] = 'Those answers stay as they were. Editing such an entry no longer offers the removed choice, '
                    . 'and an edit that keeps it is refused — the entrant has to choose again.';
                $out['impacts'][] = ['title' => 'Removing choices that saved answers use:', 'lines' => $lines];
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
                    $lines[] = '"' . MultiColumn::text($old, (string) $key) . '": ' . $n . ' saved ' . ($n === 1 ? 'answer' : 'answers');
                }
                $lines[] = 'Those answers stay as they were and still show the row they were answered with, but the table no longer has '
                    . 'that row: the Submissions page flags them, and an edit that keeps one is refused — the entrant has to choose again.';
                $out['impacts'][] = ['title' => 'Removing or changing rows that saved answers use:', 'lines' => $lines];
            }
        }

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
                    $lines[] = '"' . $name . '": ' . implode(', ', $where);
                }
                $lines[] = 'They are not changed. After the save each shows its event as "not a choice", and the schedule '
                    . 'field or form cannot be saved again until one of the choices is picked.';
                $out['impacts'][] = ['title' => 'Removing or renaming choices that the schedule uses as event names:', 'lines' => $lines];
            }
        }

        return $out;
    }

    /** Form definition editor: code rename. */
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
        // Sanitised as FormdefinitionTable::check() does
        $code = OutputFilter::stringURLSafe(trim((string) ($jform['code'] ?? '')) !== '' ? $jform['code'] : ($jform['title'] ?? $def->forms[$id]->title));
        if ($code !== $def->forms[$id]->code) {
            $plan = (new CodeRename($def))->formRename($id, $code);
            $out['refusals'] = array_values(array_unique(array_merge($out['refusals'], $plan['refusals'])));
            $out['impacts'] = CodeRename::impactGroups($plan, 'form code');
        }
        // The question order (N25): the same refusal as FormdefinitionTable::check()
        $order = is_array($jform['field_order'] ?? null) ? ListOrder::questionsPlan($this->db, $id, $jform['field_order']) : null;
        if (is_string($order)) {
            $out['refusals'][] = $order;
        }

        return $out;
    }

    /** Tournament editor: slug change, status moved to closed or hidden. */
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
        $counted = $registrations . ' ' . ($registrations === 1 ? 'registration' : 'registrations');

        $slug = TournamentTable::cleanSlug((string) ($jform['slug'] ?? $row->slug), (string) ($jform['title'] ?? $row->title));
        if ($slug !== $row->slug) {
            $out['impacts'][] = ['title' => 'Changing the URL slug from "' . $row->slug . '" to "' . $slug . '":', 'lines' => [
                'The registration page moves to /registration/' . $slug . '; /registration/' . $row->slug . ' stops working.',
                'Every link already shared or sent by email stops working: the registration link, and the edit, summary and '
                . 'linked-form links in the emails for its ' . $counted . '.',
            ]];
        }

        $status = (string) ($jform['status'] ?? $row->status);
        if ($status !== $row->status && in_array($status, [TournamentStatus::CLOSED, TournamentStatus::HIDDEN], true)) {
            $labels = RegformsHelper::getStatusLabels();
            $lines = [RegformsHelper::getStatusDescriptions()[$status] ?? ''];
            if ($status === TournamentStatus::HIDDEN) {
                $lines[] = 'In the admin, forms of a hidden tournament cannot be deleted until its status changes.';
            }
            $lines[] = 'It has ' . $counted . '.';
            $out['impacts'][] = ['title' => 'Changing the status from ' . ($labels[$row->status] ?? $row->status) . ' to ' . ($labels[$status] ?? $status) . ':', 'lines' => array_values(array_filter($lines))];
        }
        // The form order (N25): the same refusal as TournamentTable::check()
        $order = is_array($jform['form_order'] ?? null) ? ListOrder::formsPlan($db, $id, $jform['form_order']) : null;
        if (is_string($order)) {
            $out['refusals'][] = $order;
        }

        return $out;
    }
}
