<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * An email template's recipients: the EMAIL fields whose answers it is sent to, stored as field ids
 * (tech_docs/EMAIL_SYSTEM.md, "Recipients"). A code or label is display only, so renaming a field
 * never changes who is emailed.
 *
 * Stored JSON (`email_templates.recipient_fields`):
 *   {"field_id": 12}                         a field of the template's form or one of its ancestors, sent as To
 *   {"field_id": 12, "bcc": true}            the same, sent as BCC (1.37.0)
 *   {"field_id": 0, "field_name": "code"}    flagged: the field it pointed at no longer exists
 *   {"field_name": "code"}                   before 1.16.0 — resolved by migrate*() and then never stored again
 * decode() gives each row as ['field_id' => int, 'field_name' => string, 'legacy' => bool, 'bcc' => bool].
 */
final class RecipientFields
{
    /** @return array<int, array{field_id: int, field_name: string, legacy: bool, bcc: bool}> */
    public static function decode(?string $json): array
    {
        $decoded = json_decode((string) $json, true);
        $rows = [];
        foreach (is_array($decoded) ? $decoded : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['field_id'] ?? 0);
            $name = (string) ($row['field_name'] ?? '');
            $legacy = !array_key_exists('field_id', $row) && $name !== '';
            if ($id === 0 && $name === '') {
                continue;
            }
            $rows[] = ['field_id' => $id, 'field_name' => $name, 'legacy' => $legacy, 'bcc' => !empty($row['bcc'])];
        }

        return $rows;
    }

    /** The JSON to store, or null when there are no recipients. A resolved row keeps its id (and `bcc` when set); a not yet migrated row stays as it was. */
    public static function encode(array $rows): ?string
    {
        $out = [];
        foreach ($rows as $row) {
            $id = (int) ($row['field_id'] ?? 0);
            $name = (string) ($row['field_name'] ?? '');
            $bcc = !empty($row['bcc']) ? ['bcc' => true] : [];
            if ($id > 0) {
                $out[] = ['field_id' => $id] + $bcc;
            } elseif ($name !== '') {
                $out[] = (!empty($row['legacy']) ? ['field_name' => $name] : ['field_id' => 0, 'field_name' => $name]) + $bcc;
            }
        }

        return $out ? json_encode($out) : null;
    }

    /** @return int[] the ids of the resolved rows */
    public static function fieldIds(array $rows): array
    {
        return array_values(array_filter(array_map(fn ($row) => (int) $row['field_id'], $rows)));
    }

    /**
     * Point the rows at the copies of their fields (duplicate, import): $fieldIdMap is old id => new id.
     * An id with no copy becomes a flagged row, never a silent drop.
     *
     * @return array{0: array, 1: int} [rows, number of ids that could not be mapped]
     */
    public static function remap(array $rows, array $fieldIdMap): array
    {
        $unmapped = 0;
        foreach ($rows as &$row) {
            if ($row['field_id'] <= 0) {
                continue;
            }
            if (isset($fieldIdMap[$row['field_id']])) {
                $row['field_id'] = (int) $fieldIdMap[$row['field_id']];
            } else {
                $row['field_name'] = 'field #' . $row['field_id'];
                $row['field_id'] = 0;
                $unmapped++;
            }
        }

        return [$rows, $unmapped];
    }

    /**
     * Resolve the pre-1.16.0 rows (a field code, bare or `form-code:field-code`) to ids.
     * $chain lists the template's form and its ancestors, nearest first:
     * [['code' => form code, 'fields' => [field code => field id]], …]. A bare code is the nearest form's field
     * (what the old replacement map did); a row that matches nothing is kept, flagged, and reported.
     *
     * @return array{0: array, 1: string[]} [rows, the codes that did not resolve]
     */
    public static function migrateRows(array $rows, array $chain): array
    {
        $missing = [];
        foreach ($rows as &$row) {
            if (!$row['legacy']) {
                continue;
            }
            $row['legacy'] = false;
            $row['field_id'] = self::resolve($row['field_name'], $chain);
            if ($row['field_id'] === 0) {
                $missing[] = $row['field_name'];
            }
        }

        return [$rows, $missing];
    }

    private static function resolve(string $name, array $chain): int
    {
        $prefix = '';
        $code = $name;
        if (str_contains($name, ':')) {
            [$prefix, $code] = explode(':', $name, 2);
        }
        foreach ($chain as $form) {
            if (($prefix === '' || $form['code'] === $prefix) && isset($form['fields'][$code])) {
                return (int) $form['fields'][$code];
            }
        }

        return 0;
    }

    /**
     * Convert the stored pre-1.16.0 rows of one tournament (or of every tournament) in the database.
     * Idempotent: converted rows are no longer legacy.
     *
     * @return array{templates: int, missing: array<int, array{template: int, code: string}>} templates changed; each row that did not resolve
     */
    public static function migrateDatabase(DatabaseInterface $db, ?int $tournamentId = null): array
    {
        $forms = [];
        $query = $db->getQuery(true)
            ->select(['id', 'parent_form_id', 'code'])
            ->from($db->quoteName('#__regforms_form_definitions'));
        if ($tournamentId !== null) {
            $query->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId);
        }
        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $form) {
            $forms[(int) $form->id] = ['parent' => (int) $form->parent_form_id, 'code' => (string) $form->code, 'fields' => []];
        }
        if (!$forms) {
            return ['templates' => 0, 'missing' => []];
        }
        $ids = implode(',', array_keys($forms));
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id', 'name'])
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . " IN ($ids)"))->loadObjectList() ?: [] as $field) {
            $forms[(int) $field->form_definition_id]['fields'][(string) $field->name] = (int) $field->id;
        }

        $changed = 0;
        $missing = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id', 'recipient_fields'])
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('form_definition_id') . " IN ($ids)")
            ->where($db->quoteName('recipient_fields') . ' IS NOT NULL'))->loadObjectList() ?: [] as $tpl) {
            $rows = self::decode($tpl->recipient_fields);
            if (!array_filter($rows, fn ($row) => $row['legacy'])) {
                continue;
            }
            $chain = [];
            for ($id = (int) $tpl->form_definition_id; $id && isset($forms[$id]) && count($chain) <= count($forms); $id = $forms[$id]['parent']) {
                $chain[] = ['code' => $forms[$id]['code'], 'fields' => $forms[$id]['fields']];
            }
            [$rows, $notFound] = self::migrateRows($rows, $chain);
            $json = self::encode($rows);
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__regforms_email_templates'))
                ->set($db->quoteName('recipient_fields') . ' = ' . ($json === null ? 'NULL' : $db->quote($json)))
                ->where($db->quoteName('id') . ' = ' . (int) $tpl->id))->execute();
            $changed++;
            foreach ($notFound as $code) {
                $missing[] = ['template' => (int) $tpl->id, 'code' => $code];
            }
        }

        return ['templates' => $changed, 'missing' => $missing];
    }
}
