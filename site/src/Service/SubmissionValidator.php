<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Database\DatabaseInterface;

/**
 * Server-side checks for public submissions: identifiers, form/field ownership,
 * required fields and per-type answer formats.
 */
class SubmissionValidator
{
    /** Lower-case RFC 4122 UUID (any version), as produced by crypto.randomUUID() and the server. */
    public const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /** Question types that store no answer */
    public const DISPLAY_ONLY_TYPES = ['SECTION_HEADER', 'PAGE_BREAK', 'IMAGE', 'VIDEO'];

    public const MAX_VALUE_LENGTH = 10000;

    private array $formDefCache = [];
    private array $fieldCache = [];

    public function __construct(private DatabaseInterface $db)
    {
    }

    public static function isUuid(?string $value): bool
    {
        return is_string($value) && preg_match(self::UUID_PATTERN, $value) === 1;
    }

    /**
     * Generate a random (version 4) UUID from a CSPRNG.
     */
    public static function newUuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    public static function assertUuid(mixed $value): string
    {
        if (!is_string($value) || !self::isUuid($value)) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
        }

        return $value;
    }

    /**
     * Load a form definition and require that it belongs to the tournament.
     */
    public function getFormDefinition(int $tournamentId, int $formDefId): object
    {
        if (!isset($this->formDefCache[$formDefId])) {
            $db = $this->db;
            $this->formDefCache[$formDefId] = $db->setQuery(
                $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName('#__regforms_form_definitions'))
                    ->where($db->quoteName('id') . ' = ' . (int) $formDefId)
            )->loadObject() ?: null;
        }

        $formDef = $this->formDefCache[$formDefId];
        if (!$formDef || (int) $formDef->tournament_id !== $tournamentId) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
        }

        return $formDef;
    }

    /**
     * Fields of a form definition keyed by field ID, with options/field_config decoded.
     */
    public function getFields(int $formDefId): array
    {
        if (!isset($this->fieldCache[$formDefId])) {
            $db = $this->db;
            $rows = $db->setQuery(
                $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName('#__regforms_form_fields'))
                    ->where($db->quoteName('form_definition_id') . ' = ' . (int) $formDefId)
                    ->order($db->quoteName('sort_order') . ' ASC')
            )->loadObjectList() ?: [];

            $fields = [];
            foreach ($rows as $row) {
                $row->optionsList = $row->options ? (json_decode($row->options, true) ?: []) : [];
                $row->config = $row->field_config ? (json_decode($row->field_config, true) ?: []) : [];
                $fields[(int) $row->id] = $row;
            }
            $this->fieldCache[$formDefId] = $fields;
        }

        return $this->fieldCache[$formDefId];
    }

    /** One question by id (any form), options and config decoded; null when it does not exist. */
    public function fieldById(int $fieldId): ?object
    {
        if (!array_key_exists($fieldId, $this->fieldById)) {
            $db = $this->db;
            $formId = (int) $db->setQuery($db->getQuery(true)
                ->select($db->quoteName('form_definition_id'))
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('id') . ' = ' . $fieldId))->loadResult();
            $this->fieldById[$fieldId] = $formId ? ($this->getFields($formId)[$fieldId] ?? null) : null;
        }

        return $this->fieldById[$fieldId];
    }

    /** @var array<int, object|null> */
    private array $fieldById = [];

    /**
     * How a question answers (#79-80): null (its own answer, Starting value included), 'display' (no answer) or
     * 'writeback' (the answer of the question it fills from).
     */
    public function oneCopyMode(object $field): ?string
    {
        $fill = FillFrom::of($field->config);

        return FillFrom::isOneCopy($fill) ? $fill['mode'] : null;
    }

    /**
     * A Write back question as its answer is checked: the question it fills from (type, choices, format rules, option
     * limits) under this question's label. Null when that question is gone (the admin editors flag it).
     */
    public function writeBackField(object $field): ?object
    {
        $source = $this->fieldById((int) (FillFrom::of($field->config)['fieldId'] ?? 0));
        if (!$source) {
            return null;
        }
        $checked = clone $source;
        $checked->label = $field->label;

        return $checked;
    }

    /**
     * The Write back answers among an entry's normalised answers: [question id => answer]. The rest are the entry's own.
     *
     * @return array{0: array<int, string>, 1: array<int, string>} [own answers, write back answers]
     */
    public function splitWriteBack(object $formDef, array $values): array
    {
        $own = $writeBack = [];
        $fields = $this->getFields((int) $formDef->id);
        foreach ($values as $fieldId => $value) {
            if (isset($fields[$fieldId]) && $this->oneCopyMode($fields[$fieldId]) === 'writeback') {
                $writeBack[$fieldId] = $value;
            } else {
                $own[$fieldId] = $value;
            }
        }

        return [$own, $writeBack];
    }

    /**
     * An edit that sends a multi-column question's key unchanged keeps the row stored with it, so cells the admin edited
     * in the table meanwhile do not show as a change the family made.
     *
     * @param array<int, string> $values   field id => normalised answer
     * @param array<int, string> $previous field id => stored answer
     * @return array<int, string>
     */
    public function keepStoredRows(object $formDef, array $values, array $previous): array
    {
        foreach ($this->getFields((int) $formDef->id) as $id => $field) {
            if ($field->field_type === MultiColumn::TYPE && isset($values[$id])) {
                $values[$id] = MultiColumn::keepStored(MultiColumn::table($field->config), $values[$id], $previous[$id] ?? null);
            }
        }

        return $values;
    }

    /**
     * The show rules of a form in field order: [[field id, rule|null], ...] (#6). A rule counts only when its
     * source is a question of the form (before or after it, N26) or of a form above it; any other rule (stale, or
     * broken by an import) shows its question, and the admin editors flag it. ShowRules evaluates them in rule order.
     */
    public function formRules(object $formDef): array
    {
        $fields = $this->getFields((int) $formDef->id);
        $allowed = array_flip(array_merge($this->ancestorFieldIds($formDef), array_keys($fields)));
        $rules = [];
        foreach ($fields as $id => $field) {
            $rule = ShowRules::rule($field->config);
            $rules[] = [$id, $rule !== null && isset($allowed[$rule['fieldId']]) ? $this->withSourceTable($rule) : null];
        }

        return $rules;
    }

    /**
     * A rule on a multi-column question carries the question's table (ShowRules::matches() reads the column's cell);
     * a column rule whose source is not multi-column, or a multi-column source without a column, is broken: null.
     */
    private function withSourceTable(array $rule): ?array
    {
        $source = $this->fieldById((int) $rule['fieldId']);
        $multi = $source !== null && $source->field_type === MultiColumn::TYPE;
        if ($multi !== isset($rule['column'])) {
            return $source === null ? $rule : null;
        }

        return $multi ? $rule + ['table' => MultiColumn::table($source->config)] : $rule;
    }

    /** Ids of the questions of the forms above $formDef (parent, grandparent, ...). */
    private function ancestorFieldIds(object $formDef): array
    {
        $ids = [];
        $seen = [];
        $parentId = (int) ($formDef->parent_form_id ?? 0);
        while ($parentId && !isset($seen[$parentId])) {
            $seen[$parentId] = true;
            $parent = $this->getFormDefinition((int) $formDef->tournament_id, $parentId);
            $ids = array_merge($ids, array_keys($this->getFields($parentId)));
            $parentId = (int) ($parent->parent_form_id ?? 0);
        }

        return $ids;
    }

    /**
     * Validate one section's answers against its form definition.
     *
     * Show rules (#6): questions hidden by a rule are not required, and an answer sent for one is dropped
     * without an error; their ids are returned in $hidden.
     *
     * @param  object $formDef        The section's form definition
     * @param  array  $payloadFields  [{fieldId, answer, ...}, ...] as sent by the browser
     * @param  array  $parentAnswers  field id => answer of the entries above this one (show rule sources)
     * @param  array|null $hidden     out: ids of the questions a rule hides
     * @param  array|null $soft       pass an array to collect answer-check and Required problems (fieldId => message)
     *                                instead of refusing; the answers are kept as given (CSV import: listed, and the
     *                                admin may import anyway). Every other problem still refuses.
     * @return array  fieldId => normalised string value (only shown fields of this form)
     */
    public function normaliseAnswers(object $formDef, array $payloadFields, array $parentAnswers = [], ?array &$hidden = null, ?array &$soft = null): array
    {
        $fields = $this->getFields((int) $formDef->id);
        $values = [];

        foreach ($payloadFields as $entry) {
            if (!is_array($entry)) {
                throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
            }

            $fieldId = (int) ($entry['fieldId'] ?? 0);
            if (!$fieldId) {
                // System entries (e.g. TIMESTAMP) carry no field ID and are not stored
                continue;
            }

            $field = $fields[$fieldId] ?? null;
            if (!$field) {
                throw new ValidationException(Text::_('COM_REGFORMS_FORM_CHANGED'));
            }
            if (in_array($field->field_type, self::DISPLAY_ONLY_TYPES, true)) {
                throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
            }
            if ($this->oneCopyMode($field) === 'display') {
                // Display only has no answer; a page from before the question became Display only still sends one
                throw new ValidationException(Text::_('COM_REGFORMS_FORM_CHANGED'));
            }
            if (array_key_exists($fieldId, $values)) {
                throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_DUPLICATE', $field->label));
            }

            $answer = $entry['answer'] ?? '';
            if (is_array($answer)) {
                $answer = implode(' | ', array_map('strval', $answer));
            }
            if (!is_scalar($answer)) {
                throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_MALFORMED', $field->label));
            }
            $answer = (string) $answer;

            if (mb_strlen($answer) > self::MAX_VALUE_LENGTH) {
                throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_TOO_LONG', $field->label));
            }

            $values[$fieldId] = $answer;
        }

        // A Write back answer is the answer of the question it fills from, for the rules too (#80)
        $writtenBack = [];
        foreach ($values as $fieldId => $answer) {
            if ($this->oneCopyMode($fields[$fieldId]) === 'writeback') {
                $writtenBack[(int) (FillFrom::of($fields[$fieldId]->config)['fieldId'] ?? 0)] = $answer;
            }
        }

        // Questions a show rule hides: no answer, not required
        $shown = ShowRules::visibility($this->formRules($formDef), $values + $writtenBack + $parentAnswers);
        $hidden = array_keys(array_filter($shown, fn ($s) => !$s));
        foreach ($hidden as $fieldId) {
            unset($values[$fieldId]);
        }

        foreach ($values as $fieldId => $answer) {
            if (trim($answer) !== '') {
                // A Write back answer is checked as the question it fills from (its choices and format rules)
                $checked = $this->oneCopyMode($fields[$fieldId]) === 'writeback' ? $this->writeBackField($fields[$fieldId]) : $fields[$fieldId];
                if ($checked === null) {
                    throw new ValidationException(Text::_('COM_REGFORMS_FORM_CHANGED'));
                }
                try {
                    $this->validateValue($checked, $answer);
                } catch (ValidationException $e) {
                    if ($soft === null) {
                        throw $e;
                    }
                    $soft[$fieldId] = $e->getMessage();
                }
            }
        }

        // A multi-column answer is stored as the whole row it names (a rejected one stays as given: the import lists it);
        // a Write back answer as a row of the question it fills from, whose table it is (13b step 5c)
        foreach ($values as $fieldId => $answer) {
            if ($fields[$fieldId]->field_type === MultiColumn::TYPE && trim($answer) !== '') {
                $owner = $this->oneCopyMode($fields[$fieldId]) === 'writeback' ? ($this->writeBackField($fields[$fieldId]) ?? $fields[$fieldId]) : $fields[$fieldId];
                $values[$fieldId] = MultiColumn::answerToStored(MultiColumn::table($owner->config), $answer) ?? $answer;
            }
        }

        foreach ($fields as $fieldId => $field) {
            if (!$field->required || in_array($field->field_type, self::DISPLAY_ONLY_TYPES, true) || !($shown[$fieldId] ?? true)
                || $this->oneCopyMode($field) === 'display') {
                continue;
            }
            if (trim($values[$fieldId] ?? '') === '') {
                if ($soft === null) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_IS_REQUIRED', $field->label));
                }
                $soft[$fieldId] = Text::sprintf('COM_REGFORMS_VALID_IS_REQUIRED', $field->label);
            }
        }

        return $values;
    }

    /**
     * First non-empty EMAIL answer in a normalised value map.
     */
    public function findSubmitterEmail(int $formDefId, array $values): ?string
    {
        foreach ($this->getFields($formDefId) as $fieldId => $field) {
            if ($field->field_type === 'EMAIL' && trim($values[$fieldId] ?? '') !== '') {
                return trim($values[$fieldId]);
            }
        }

        return null;
    }

    private function validateValue(object $field, string $answer): void
    {
        $label = $field->label;
        $options = array_map('strval', $field->optionsList);
        $config = $field->config;

        switch ($field->field_type) {
            case 'EMAIL':
                if (!filter_var(trim($answer), FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $answer)) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_EMAIL', $label));
                }
                break;

            case 'NUMBER':
                if (!is_numeric(trim($answer))) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_NUMBER', $label));
                }
                $num = (float) $answer;
                if (isset($config['min']) && $config['min'] !== '' && $num < (float) $config['min']) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_MIN', $label, $config['min']));
                }
                if (isset($config['max']) && $config['max'] !== '' && $num > (float) $config['max']) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_MAX', $label, $config['max']));
                }
                break;

            case 'PHONE':
                if (!preg_match('/^\+?[\d\s\-\(\)]{7,20}$/', trim($answer))) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_PHONE', $label));
                }
                break;

            case 'DATE':
                if (!$this->matchesDate($answer, ['!Y-m-d'])) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_DATE', $label));
                }
                break;

            case 'DATETIME':
                if (!$this->matchesDate($answer, ['!Y-m-d\TH:i', '!Y-m-d\TH:i:s'])) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_DATETIME', $label));
                }
                break;

            case 'TIME':
            case 'DURATION':
                if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $answer)) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_TIME', $label));
                }
                break;

            case 'MULTIPLE_CHOICE':
            case 'LIST':
            case 'DROPDOWN':
                if (!in_array($answer, $options, true)) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_NOT_CHOICE', $label, $answer));
                }
                break;

            case MultiColumn::TYPE:
                if (MultiColumn::answerToStored(MultiColumn::table($config), $answer) === null) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_NOT_CHOICE', $label, MultiColumn::keyOf(MultiColumn::table($config), $answer)));
                }
                break;

            case 'CHECKBOX':
            case 'RANK':
                $parts = array_map('trim', explode('|', $answer));
                foreach ($parts as $part) {
                    if (!in_array($part, $options, true)) {
                        throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_NOT_CHOICE', $label, $part));
                    }
                }
                if (count($parts) !== count(array_unique($parts))) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_DUPLICATE_CHOICE', $label));
                }
                break;

            case 'SCALE':
                $min = (int) ($config['min'] ?? 1);
                $max = (int) ($config['max'] ?? 5);
                if (!ctype_digit($answer) || (int) $answer < $min || (int) $answer > $max) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_BETWEEN', $label, $min, $max));
                }
                break;

            case 'GRID':
            case 'CHECKBOX_GRID':
                $this->validateGrid($field, $answer);
                break;
        }
    }

    /**
     * Grid answers are stored as "Row: Column | Row: Column" (checkbox grids: "Row: A, B").
     */
    private function validateGrid(object $field, string $answer): void
    {
        $rows = array_map('strval', $field->config['rows'] ?? []);
        $columns = array_map('strval', $field->config['columns'] ?? []);
        $isCheckbox = $field->field_type === 'CHECKBOX_GRID';

        $seen = [];
        foreach (self::parseGridAnswer($answer, $rows, $isCheckbox) as [$row, $cols]) {
            if ($row === null) {
                throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_UNKNOWN_ROW', $field->label));
            }
            if (isset($seen[$row])) {
                throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_ROW_TWICE', $field->label));
            }
            $seen[$row] = true;
            foreach ($cols as $col) {
                if (!in_array($col, $columns, true)) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_VALID_NOT_CHOICE', $field->label, $col));
                }
            }
        }
    }

    /**
     * Parse a stored grid answer into a list of [rowLabel|null, [columns...]], matching row labels
     * exactly (null = segment matches no known row). Checkbox-grid columns are split on ", ".
     */
    public static function parseGridAnswer(string $answer, array $rows, bool $isCheckbox): array
    {
        $result = [];
        // Longest labels first so a row label that prefixes another cannot steal its segment
        usort($rows, fn ($a, $b) => strlen($b) <=> strlen($a));

        foreach (explode(' | ', $answer) as $segment) {
            if ($segment === '') {
                continue;
            }
            $matched = null;
            foreach ($rows as $row) {
                if (str_starts_with($segment, $row . ': ')) {
                    $matched = $row;
                    break;
                }
            }
            if ($matched === null) {
                $result[] = [null, [$segment]];
                continue;
            }
            $rest = substr($segment, strlen($matched) + 2);
            $result[] = [$matched, $isCheckbox ? explode(', ', $rest) : [$rest]];
        }

        return $result;
    }

    private function matchesDate(string $value, array $formats): bool
    {
        foreach ($formats as $format) {
            $d = \DateTime::createFromFormat($format, $value);
            if ($d && $d->format(ltrim($format, '!')) === $value) {
                return true;
            }
        }

        return false;
    }
}
