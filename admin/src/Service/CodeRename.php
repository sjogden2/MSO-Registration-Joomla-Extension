<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\Placeholders;
use Joomla\Database\DatabaseInterface;

/**
 * Renaming a field code or a form code rewrites the email placeholders that use it, in
 * every template of the tournament (tech_docs/EMAIL_SYSTEM.md, "Renaming codes"; decided rules in the
 * N19 notes). Resolution follows EmailService (DefinitionSnapshot::resolutionPath):
 *  - field x of form F renamed to y: [[F:x]] everywhere; a bare [[x]] where F is the
 *    only form on that token's path with a field x. Where another form on the path also has an x, the
 *    token is listed for review and not changed.
 *  - form code renamed: [[old:…]] and [[#list|#table|#each|#linkedFormURL:old]].
 *  - refused when an existing placeholder already uses the new code where it would then start to mean the
 *    renamed field or form.
 * Email recipients are not rewritten: they are stored as field ids (RecipientFields).
 */
class CodeRename
{
    public function __construct(private DefinitionSnapshot $def)
    {
    }

    /**
     * What renaming field $fieldId to $newCode does:
     * ['refusals' => [string], 'templates' => [id => ['parts' => [column => text], 'changes' => [[old, new]…]]],
     *  'ambiguous' => [string], 'from' => old code, 'to' => new code]
     *
     * A multi-column question's placeholders [[code.column]] follow the field code too, and $columns (old column code =>
     * new column code: the columns whose code the save changes) renames their column part (Phase 13b).
     */
    public function fieldRename(int $fieldId, string $newCode, array $columns = []): array
    {
        $def = $this->def;
        $formId = 0;
        foreach ($def->fields as $fid => $fields) {
            if (isset($fields[$fieldId])) {
                $formId = $fid;
            }
        }
        $field = $def->fields[$formId][$fieldId] ?? null;
        $plan = ['refusals' => [], 'templates' => [], 'ambiguous' => [], 'from' => $field->name ?? '', 'to' => $newCode];
        $columns = array_filter($columns, fn ($to, $from) => $to !== $from, ARRAY_FILTER_USE_BOTH);
        if (!$field || ($field->name === $newCode && !$columns)) {
            return $plan;
        }
        if ($field->name === $newCode) {
            $plan['from'] = $plan['to'] = '';   // only columns change: the dialog names them per placeholder
        }
        $old = $field->name;
        // A key's field part and its column part: "code.column" (codes never hold a dot)
        $split = function (string $key): array {
            $dot = strpos($key, '.');
            return $dot === false ? [$key, null] : [substr($key, 0, $dot), substr($key, $dot + 1)];
        };
        $renamed = fn (?string $col) => $col === null ? '' : '.' . ($columns[$col] ?? $col);
        $fc = $def->forms[$formId]->code;

        // How a bare code resolves on a path: 'here' (only F), 'ambiguous' (F and another form), null (not F)
        $bare = function (array $path, string $code) use ($def, $formId): ?string {
            $holders = $def->formsWithField($path, $code);
            if (!in_array($formId, $holders, true)) {
                return null;
            }
            return count($holders) === 1 ? 'here' : 'ambiguous';
        };

        foreach ($def->templates as $tpl) {
            $tf = $tpl->form_definition_id;
            $label = $def->templateLabel($tpl);
            foreach ($def->templateTokens($tpl) as $t) {
                if ($t['kind'] !== 'simple' || $old === $newCode) {
                    continue;
                }
                $path = $def->resolutionPath($tf, $t['each']);
                [$tBase] = $split(str_starts_with($t['key'], "$fc:") ? substr($t['key'], strlen("$fc:")) : $t['key']);
                $prefixed = str_starts_with($t['key'], "$fc:");
                if (($prefixed && $tBase === $newCode) || (!$prefixed && $tBase === $newCode && !str_contains($t['key'], ':') && in_array($formId, $path, true))) {
                    $plan['refusals'][] = Text::sprintf('COM_REGFORMS_ERR_RENAME_FIELD_PLACEHOLDER', $label, '[[' . $t['key'] . ']]');
                }
            }
            $ambiguous = [];
            $rewrite = function (array $t) use ($def, $tf, $fc, $old, $newCode, $bare, $split, $renamed, &$ambiguous): ?string {
                if ($t['kind'] !== 'simple') {
                    return null;
                }
                if (str_starts_with($t['key'], "$fc:")) {
                    [$base, $col] = $split(substr($t['key'], strlen("$fc:")));
                    return $base === $old ? "$fc:$newCode" . $renamed($col) : null;
                }
                [$base, $col] = $split($t['key']);
                if ($base !== $old || str_contains($t['key'], ':')) {
                    return null;
                }
                $how = $bare($def->resolutionPath($tf, $t['each']), $old);
                if ($how === 'ambiguous') {
                    $ambiguous['[[' . $t['key'] . ']]' . ($t['each'] !== null ? ' inside [[#each:' . $t['each'] . ']]' : '')] = true;
                }
                return $how === 'here' ? $newCode . $renamed($col) : null;
            };
            $this->collect($plan, $tpl, $rewrite);
            foreach (array_keys($ambiguous) as $what) {
                $plan['ambiguous'][] = Text::sprintf('COM_REGFORMS_RENAME_AMBIGUOUS', $what, $label, $old);
            }
        }


        return $plan;
    }

    /** What renaming form $formId's code to $newCode does (same shape as fieldRename()). */
    public function formRename(int $formId, string $newCode): array
    {
        $def = $this->def;
        $old = $def->forms[$formId]->code ?? '';
        $plan = ['refusals' => [], 'templates' => [], 'ambiguous' => [], 'from' => $old, 'to' => $newCode];
        if ($old === '' || $old === $newCode) {
            return $plan;
        }
        if (($other = $def->formByCode($newCode)) && $other !== $formId) {
            $plan['refusals'][] = Text::sprintf('COM_REGFORMS_ERR_RENAME_FORM_CODE_TAKEN', $def->forms[$other]->title, $newCode);
        }
        $prefix = fn (string $key, string $code) => str_starts_with($key, $code . ':');

        foreach ($def->templates as $tpl) {
            $label = $def->templateLabel($tpl);
            foreach ($def->templateTokens($tpl) as $t) {
                if (($t['kind'] === 'simple' && $prefix($t['key'], $newCode)) || ($t['kind'] === 'block' && $t['code'] === $newCode)) {
                    $plan['refusals'][] = Text::sprintf('COM_REGFORMS_ERR_RENAME_FORM_PLACEHOLDER', $label,
                        '[[' . ($t['kind'] === 'simple' ? $t['key'] : '#' . $t['block'] . ':' . $t['code']) . ']]');
                }
            }
            $rewrite = function (array $t) use ($old, $newCode, $prefix): ?string {
                if ($t['kind'] === 'simple' && $prefix($t['key'], $old)) {
                    return $newCode . substr($t['key'], strlen($old));
                }
                return $t['kind'] === 'block' && $t['code'] === $old ? $newCode : null;
            };
            $this->collect($plan, $tpl, $rewrite);
        }

        return $plan;
    }

    /** Write the rewritten templates of a plan (call inside the transaction that stores the rename). */
    public static function apply(DatabaseInterface $db, array $plan): void
    {
        foreach ($plan['templates'] as $id => $tpl) {
            $set = [];
            foreach ($tpl['parts'] as $column => $text) {
                $set[] = $db->quoteName($column) . ' = ' . $db->quote($text);
            }
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__regforms_email_templates'))
                ->set($set)
                ->where($db->quoteName('id') . ' = ' . (int) $id))->execute();
        }
    }

    /** The plan as dialog groups: [['title' => …, 'lines' => […]], …] (empty when the rename touches nothing). */
    public static function impactGroups(array $plan, string $what): array
    {
        $groups = [];
        if ($plan['templates']) {
            $lines = [];
            foreach ($plan['templates'] as $tpl) {
                $counts = [];
                foreach ($tpl['changes'] as [$from, $to]) {
                    $counts["$from → $to"] = ($counts["$from → $to"] ?? 0) + 1;
                }
                $lines[] = $tpl['label'] . ': ' . implode(', ', array_map(fn ($k, $n) => $k . ($n > 1 ? " ($n×)" : ''), array_keys($counts), $counts));
            }
            $groups[] = ['title' => $plan['from'] === '' ? Text::sprintf('COM_REGFORMS_RENAME_REWRITES', $what)
                : Text::sprintf('COM_REGFORMS_RENAME_REWRITES_FROM_TO', $what, $plan['from'], $plan['to']), 'lines' => $lines];
        }
        if ($plan['ambiguous']) {
            $groups[] = ['title' => Text::_('COM_REGFORMS_RENAME_AMBIGUOUS_TITLE'), 'lines' => $plan['ambiguous']];
        }

        return $groups;
    }

    /** Rewrite every text part of a template (its own and its failure notice's) and keep the ones that changed */
    private function collect(array &$plan, object $tpl, callable $rewrite): void
    {
        $parts = [];
        $changes = [];
        foreach (DefinitionSnapshot::TEXT_PARTS as $part) {
            [$text, $c] = Placeholders::rewrite((string) ($tpl->{$part} ?? ''), $rewrite);
            if ($c) {
                $parts[$part] = $text;
                array_push($changes, ...$c);
            }
        }
        if (!$changes) {
            return;
        }
        $plan['templates'][$tpl->id] = [
            'label'   => $this->def->templateLabel($tpl),
            'parts'   => $parts,
            'changes' => $changes,
        ];
    }
}
